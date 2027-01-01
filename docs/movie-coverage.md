# 星河电影长尾词覆盖、静态首页与标签上线手册

目标站点为 `www.zgglzh.com`。服务器目录仍按提供的 `/www/wwwroot/www.zglzh.com`、`/www/private/zglzh` 和 `www_zglzh_com` 举例。上线前核对实际路径、表前缀和库名。报告中的 67,348 是当时的已审核电影数。有效覆盖数须用当前库重新统计。

## 1　改动范围

- [电影覆盖](../scripts/metadata/MovieCoverage.php) 以 `type_id_1=1 AND vod_status=1` 为起点。要求分类归属启用的电影根、游客有详情和播放权、无锁定/版权/口令/跳转/积分等限制、非预告和未来上映片、至少有一条已启用播放器的有效 HTTP(S) 地址，片名能通过规范化与禁词检查。验证复用前台的 VideoTagRules、MoviePlayback、VodLongtail 和 MovieKeywords，不请求媒体资源，不能保证源站实时可播放。
- `MOVIES` 不看榜单、点击、更新时间排名、512 个候选或周预算。默认每部补到 1 词，允许 1–3 词。CLI `--per-movie` 优先于环境变量。先保留仍有依据的词，健康的旧 8 词不会被压到 1 词。优先使用播放线路、有资料支持的演员/剧情及年份地区类型组合。词已占用时尝试其他问法、真实版本或明确的影片编号。自动词失效时停用，重上架可复用原 slug。人工词保持原值，失效或冲突记待审，前台仍按实时条件判断。
- 电影模式不再调用旧整池替换，不负责给电视剧、综艺或动漫新增词。已有其他频道的词保留。旧模式供尚未迁移的站点使用。存在尚未撤回的电影批次或启用池超过 144 条时禁止回到旧整池发布。
- [词表](sql/2026-12-26-movie-longtail.sql) 保留原唯一键和排序索引。新增自动启用词使用唯一规范键 `word_key`，停用时释放，旧词和人工词可留 NULL。保留 `sha1(vod_id . '/' . 规范词)` 的 40 位地址。兼容旧键和人工停用词，避开标签主词与别名。标签同步对已迁移词按规范键查重，对旧词每次读 1,000 条并只保留命中项。任务共用数据库互斥锁，避免在运行时人工改表。
- [覆盖状态](sql/2027-01-01-movie-coverage.sql) 记录每部电影最近一次复核结果。增量在库内按主键检查小字段、配置指纹和启用词数，仅把新增、变动、有效但缺词、下架、已删或转类的托管片及到期重检的无效片交给 PHP。无效片约一天后复核，便于自然过上映日。权限、播放器、屏蔽词、标签别名或每片目标变动可触发全库复核。**若直接改播放串、正文、演员等资料而未更新 `vod_time`，须跑一次全量复核。** `scanned` 表示交给 PHP 复核的影片数，数据库仍要查索引、指纹和计数。
- 每页 1–1,000 部，默认 500。大字段每 25 部读取一次，提交前重读。写入每条 INSERT 至多 100 词，每页的词、状态与审计独立提交。[审计与撤回](../scripts/metadata/LongtailPool.php) 仅保存变更行，每条审计最多 50 词，校验分段数、顺序、校验和及当前值。进程退出或单页失败时，已提交页仍可继续使用。整个命令持有同库互斥锁，按维护窗口用 `--max-movies` 限制一次命令的工作量。
- 前台详情按当前 vod_id、status、score、id 读取最多 24 个候选，最终最多 3 个不同意图的链接。首页、列表和热搜等推荐查询最多 192 个候选，按需复核可见性。同片、片单当前页和搜索命中有独立查询。原三个 XML 的长尾部分最多取最新 500 个启用词，RSS 启用 P1 展示时再过滤近七天。全量入口为 [长尾站点地图](https://www.zgglzh.com/rss/longtail.xml)，按词主键每 500 个 ID 划一段，`?page=1` 对应 1–500，后续分片不因前面撤词而挪动。索引按启用 ID 区间聚合，不读取所有播放串，分片实时校验可见性。路由经 VideoLanding 注册，后台重写 route.php 不会抹掉它。

## 2　准备和只读预演

先备份数据库、站外脚本与配置、任务用户的 crontab、首页、当前版本及回退点。暂时注释旧长尾和标签任务，与采集、热榜等错峰。发布本次代码及 `docs/sql/`、标签 Schema 和候选 JSON，保留生产私有配置、路由和静态文件。阻止通过 HTTP 访问 scripts、docs 和站外目录。按站点流程清理编译与路由缓存，必要时重载 PHP-FPM。合并 robots.txt 中的四个 Sitemap 地址，保留线上其他规则。后台站点主域名 `site.site_url` 设为 `www.zgglzh.com`，规范网址仅信任这个值和兼容的旧域名，不从请求 Host 拼接。

下列命令均以站点任务用户执行。首次安装才复制示例环境文件，现有环境文件逐项合并，不覆盖已有过滤词或凭据。

```bash
cd /www/wwwroot/www.zglzh.com
private=/www/private/zglzh
php=/www/server/php/74/bin/php
words="$private/run-sync-longtail.sh"
tags="$private/run-sync-video-tags.sh"
install -d -m 0700 "$private" "$private/metadata"
install -m 0700 scripts/deploy/run-sync-{longtail,video-tags}.sh "$private/"
test -e "$private/longtail.env" || install -m 0600 scripts/deploy/longtail.env.example "$private/longtail.env"
test -e "$private/video-tags.env" || install -m 0600 scripts/deploy/video-tags.env.example "$private/video-tags.env"
```

推荐 `/www/private/zglzh/longtail.env` 内容如下，删除旧的 P1 与周限额行。把相同的 `VOD_INDEX_HOST` 也加到 `video-tags.env`，采集使用相同默认值。脚本用 Bash source，变量要 export。暂停电影补词须停 cron，周限额 0 对 MOVIES 无效。

```bash
export VOD_STATE_DIR=/www/private/zglzh/metadata
export VOD_INDEX_HOST=www.zgglzh.com
export LONGTAIL_PROFILE=MOVIES
export LONGTAIL_PER_MOVIE=1
export LONGTAIL_SUGGEST_ENABLED=0
```

```bash
"$words" --backfill-movies --dry-run --batch-size=500 --max-movies=500
"$tags" --dry-run --limit=8
```

核对输出的库名、试算关键词、`eligible`、`covered`、`missing`、`expired`、`reviews` 和候选审核结果。预览不建表、不写状态、不刷新，每批最多显示 3 条变更样例。跨页仅为新增词保留去重摘要。旧库首次出现 `needs_migration=true` 时可预演，尚不能实写。执行下面的数据库步骤。

## 3　既有表迁移及静态首页验证

在确认过的目标库中执行检查，表前缀按实际替换。DDL 会隐式提交，在维护窗口执行。已有表须保留 `vod_keyword`、`keyword_slug`、`detail_order`、`home_order`，长尾、审计、标签、状态表应为 InnoDB。

```sql
SELECT DATABASE(), @@max_allowed_packet;
SHOW CREATE TABLE mac_vod_longtail;
SHOW INDEX FROM mac_vod_longtail;
SHOW COLUMNS FROM mac_vod_longtail LIKE 'word_key';
```

**只在已有词表且列和索引均缺失时执行一次**。若只缺索引就只加索引。空站无词表时由首次正式同步读取项目 DDL 建表。状态表在首次正式电影同步时自动创建。

```sql
ALTER TABLE mac_vod_longtail
    ADD COLUMN word_key VARCHAR(96) COLLATE utf8mb4_bin DEFAULT NULL,
    ADD UNIQUE KEY normal_word (word_key);
```

```bash
"$words" --backfill-movies --dry-run --batch-size=500
"$words" --refresh-only
tail -n 1 "$private/sync-longtail.log"
"$tags" --refresh-only
tail -n 1 "$private/sync-video-tags.log"
stat index.html
```

两次补刷会执行真实缓存失效并各自确认已有待办。静态首页模式 `view.index=2` 要求 `exit_code=0`、`index_rebuilt=true`、`refresh_pending=false`。新请求对 `https://www.zgglzh.com/api.php/timming/index?name=bb&enforce=1` 使用同一主机的 `443:127.0.0.1` 解析，保留 SNI、证书验证、禁止代理和禁止跟随重定向。成功须同时有 HTTP 200、返回的首页链接、本次更新的非空 index.html、完整 HTML 和海螺首页标记。若仍为 301，核查本机 Nginx 虚拟主机和重定向。若 200 但校验失败，核查 bb 是否启用、WAF、模板与目录写权限。**先排除故障再开始回填。**

## 4　回填、续跑和回滚

可先按第 5 节预演并发布标签，保留审核过的别名，再做一次电影预演。以下使用 1 个词的默认目标。**只有 `--dry-run` 是预览，电影同步不带它就会实写。** 包装脚本将正式输出追加到站外日志。

```bash
"$words" --backfill-movies --batch-size=500 --max-movies=500
tail -n 3 "$private/sync-longtail.log"
```

验收首批，核对 `errors=0`、`conflicts=0`、`missing=0`、`refresh_pending=false`，抽查冷门、同名、旧热门词、无效源及下架电影。使用日志**实际**的 `last_vod_id`，中间有空洞时不能按 500 累加。设置下列 `LAST_ID`，每轮最多 5,000 部，内部仍是 500 部一批。每次确认摘要后更新 `LAST_ID`，直到 `has_more=false`。如维护窗口允许，去掉 `--max-movies=5000` 可一次命令跑完余下所有批次。

```bash
read -r -p '上次成功提交的 last_vod_id: ' LAST_ID
"$words" --backfill-movies --after-id="$LAST_ID" --batch-size=500 --max-movies=5000
tail -n 2 "$private/sync-longtail.log"
```

- 每页日志有 `run_id`、独立的 `batch_id`、`changes` 和游标。最终摘要的 `batch_id` 指最后一个变动页，零变更没有可撤回审计。只有带变更的已提交页可按批号撤回。不要用预演游标跳过未写入数据。
- 退出码 1 表示执行或刷新失败。写入失败时当前页整体回滚，前页保留。修复后用最后成功页的游标续跑。进程中断、丢失游标时可从 0 重跑，已覆盖的健康词不重复插入。待刷新记录和数据在同一事务中落库。若仅刷新失败，先执行 `"$words" --refresh-only` 并检查末行日志，下一次成功的增量即使无变动也会重试。MOVIES 每条命令最多清理一次相关整页和 SEO 内链缓存，保留原始影片列表、详情数据和采集断点。
- 退出码 2 表示仍有有效电影缺词或回滚冲突。按输出和站外 `metadata/<库标识>/<run_id>.review.jsonl` 复核。修正资料或词权属后再跑增量。不要取消过滤或自动恢复人工停用词。
- 需要撤回时先暂停同步。下列命令查询有变动的批次，按 `last_entry` 降序逐页执行。撤回会让涉及影片的覆盖状态失效，恢复任务后会重新检查。回退旧程序前要恢复匹配的表与审计备份，不能对扩容后的词表运行旧程序。

```sql
SELECT batch_id, MAX(entry_id) AS last_entry, COUNT(*) AS parts
FROM mac_vod_audit
WHERE target='longtail' AND vod_id=0 AND state IN ('pending','applied')
  AND evidence_json LIKE '%"scope":"movies"%'
GROUP BY batch_id ORDER BY last_entry DESC LIMIT 20;
```

```bash
read -r -p '要撤回的最新变动批号: ' BATCH
"$words" --rollback="$BATCH" --dry-run
# 确认无冲突及计划撤回数量后执行
"$words" --rollback="$BATCH"
tail -n 1 "$private/sync-longtail.log"
```

## 5　标签扩量与日常调度

内置清单的 `--limit=8` 表示检查前 8 个候选且全站最多启用 8 页。内容过少、重叠、占用词等审核条件依然生效，不能保证同时上线 8 页。先预演、核对每个标签的 decision 和数量，可固定本次摘要发布。

```bash
"$tags" --dry-run --limit=8
read -r -p '已审核的 input_sha256: ' TAG_SHA
"$tags" --publish --limit=8 --sha256="$TAG_SHA"
tail -n 1 "$private/sync-video-tags.log"
```

完成验收后用任务用户的 `crontab -e` **替换**旧的长尾和 `--limit=4` 标签行，保留其他任务。用 `crontab -l` 确认无重复。下例为用户级 crontab，不加用户名。错开占用同库锁的采集、热榜和校对任务。增量每次最多处理 5,000 部，若摘要持续显示 `has_more=true`，可在空闲窗口手动执行不限总数的 `"$words" --sync-movies` 追平。

```cron
35 */6 * * * /www/private/zglzh/run-sync-longtail.sh --sync-movies --batch-size=500 --max-movies=5000
32 3 * * * /www/private/zglzh/run-sync-video-tags.sh --publish --limit=8
```

超过 8 页时使用[标签 Schema](seo-video-landing/tags.schema.json) 和[示例](seo-video-landing/examples-20.json) 制作审核稿，保存在 Web 根外。旧版限制自定义文件也只能开 8 页。新版允许自定义稿显式设置 1–100 的全站启用上限，单文件最多 100 条、2 MiB。以下以 12 页为例。

```bash
file="$private/tags-reviewed.json"
"$php" scripts/preview-video-tags.php --validate "$file"
"$tags" --dry-run --input="$file" --limit=12
read -r -p '本次文件预览的 input_sha256: ' TAG_SHA
"$tags" --publish --input="$file" --limit=12 --sha256="$TAG_SHA"
tail -n 1 "$private/sync-video-tags.log"
```

实写必须匹配原文件摘要。编辑后重新验证和预演。全站上限包含已启用页，局部输入不撤回未提交页，调小数字也不会自动撤页。若改用自定义计划，把需持续维护的原标签一起写入完整清单，用上面的绝对路径、目标上限和已审核的 64 位摘要替换标签 cron 参数。不要并行保留两条标签任务。按需用 `"$tags" --rollback="$TAG_BATCH" --dry-run` 预演，确认后去掉 `--dry-run` 倒序撤回标签。

## 6　覆盖验收

全量写完后先不带游标执行增量，捕获回填期间新增或更新的电影。然后从 0 全量预演核对有效性和未处理的变更。正常应为 `has_more=false`、`missing=0`、`changes=0`、无错误或冲突。若预演仍有变更，先复核并实写相应批次，再验收。

```bash
"$words" --sync-movies --batch-size=500
tail -n 1 "$private/sync-longtail.log"
"$words" --backfill-movies --dry-run --batch-size=500
mysql www_zglzh_com < docs/sql/2027-01-01-verify-movie-coverage.sql
```

使用站点已有的安全连接配置。完整的[只读验收 SQL](sql/2027-01-01-verify-movie-coverage.sql) 同时检查已审核总数、覆盖状态是否齐全、小字段是否已变、有效与排除数、启用词数是否一致。**必须同时满足 `unchecked=0`、`changed=0`、`missing=0`、`count_mismatch=0`，且 `eligible + excluded = approved`。** 结合全量预演核对 `eligible` 和排除理由，不能只看 missing。以下 SQL 可单独复查缺口与排除分布。

```sql
SELECT COUNT(*) AS missing_valid_movies
FROM mac_vod v
JOIN mac_vod_longtail_movie m ON m.vod_id=v.vod_id AND m.eligible=1
WHERE v.type_id_1=1 AND v.vod_status=1
  AND (m.covered=0 OR NOT EXISTS (
    SELECT 1 FROM mac_vod_longtail t WHERE t.vod_id=v.vod_id AND t.status=1
  ));

SELECT m.reason, COUNT(*) AS movies, MIN(v.vod_id) AS example_id
FROM mac_vod v JOIN mac_vod_longtail_movie m ON m.vod_id=v.vod_id
WHERE v.type_id_1=1 AND v.vod_status=1 AND m.eligible=0
GROUP BY m.reason;

SELECT target,state,COUNT(*) AS waiting
FROM mac_vod_audit WHERE target IN ('longtail','tag_page') AND state IN ('pending','undo_pending')
GROUP BY target,state;
```

`category` 为分类或游客权限限制，`restricted` 为影片公开规则未通过，`no_source` 为没有合规线路，`filtered_title` 为片名未通过过滤，`offline` 为下架、删除或转类。`covered` 只计算上次复核时有依据的启用词。SQL 无法单独解析播放器配置和敏感词，须同时看全量预演。待刷新查询应返回空集。

上线后访问 `/kw/`、抽样电影详情、词页、`/tag/`、三个原 XML 及 `/rss/longtail.xml` 的首、中、末分片。核对 HTTP 200、规范网址为新域名、无串页、旧词地址仍可用，下架片不再入图。检查 CDN 和 Nginx 是否保留分片的 page 参数。

## 7　本地验证记录（2027-01-01）

验证使用本机隔离的 MySQL 5.7.26，`max_allowed_packet=1 MiB`，PHP 7.4.3，`memory_limit=128M`。回填使用随机前缀表，播放地址为合成测试数据，刷新回调隔离。测试命令需要显式传入本机测试库的 `MACCMS_DB_*` 环境，库名须含 test，不能用于生产库。

```bash
LONGTAIL_SCALE_TEST=67348 php scripts/tests/movie-coverage.php
php scripts/tests/longtail-scale.php --large
```

| 验证 | 本机结果 |
| --- | --- |
| 67,348 部额外合成旧片，每部 3 词，500 部一页 | 预演 37.925 秒，实写 72.391 秒，135 批、202,044 个启用词，验收 SQL 无缺口。随后增量 4.694 秒，PHP 复核 0 部、变更 0 条 |
| 预演与实写同一测试进程 | PHP 峰值 32 MiB。包含下架、撤回等小样本用例在内，单条审计的三段 JSON 合计最大 35,574 字节 |
| 前台独立大样本 | 67,822 部合成影片、203,464 条词、407 份分片。抽测第 401 片 500 条、末片 464 条。EXPLAIN 显示首页用 home_order、详情用 detail_order、分片用 PRIMARY。PHP 峰值 12 MiB |
| 前台小样本 | 1,444 条词，三片逐一读取 500、500、444 条，验证无重复、撤词和空区间。小表首页优化器可选择全表扫描，查询保留 LIMIT |
| 迁移、故障和撤回 | 旧库仅预览、旧词原值、跨页同名、敏感词及别名、删词后验收 SQL 报 1 部缺失且增量修复、下架重上、删除转类、模拟第二页 SQL 异常、续跑、失败待刷新重试、缺审计分段和并发改值阻止撤回均通过 |
| 标签及刷新 | 内置 8 页、站外第 9 页发布、摘要不符拒绝、规范键与历史别名冲突、回滚通过。Redis 3.0.504 隔离实例验证键范围与重复清理。bb 以模拟 HTTP 和临时 HTML 验证默认主机、配置覆盖、拒绝 301、无效 200 和未更新文件 |

PHP 7.4 还运行了 scripts/tests 下 movie-longtail、video-keywords、movie-keywords、tag-pool、video-tags、longtail-refresh、source-refresh、longtail-page、longtail-frontend、longtail-recommendations、longtail-template、seo-links、seo-feeds 和 tag-web。PHP 8.2.35 复核了电影覆盖、标签、前台、刷新等小样本。movie-lines 的线路及模板断言通过，离线模板触发了无数据库推荐的降级提示，数据库推荐另由 longtail-recommendations 验证。两个候选 JSON 共 70 条通过预检。

19 个变更或新增 PHP 文件通过 PHP 7.4 语法检查。两个任务包装脚本和两份环境示例通过 `bash -n`。以上是隔离样本结果，耗时受本机与测试库写入配置影响。没有操作生产数据库、线上定时任务、Redis、Nginx、bb 或 index.html，也没有在生产域名测量 HTTP 状态、收录或播放质量。
