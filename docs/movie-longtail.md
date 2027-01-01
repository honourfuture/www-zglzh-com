# 猪锅锅影视 · 当前热门电影长尾词

> 本页记录旧版热门池。2027-01-01 起，全量电影使用 [MOVIES 上线与验收手册](movie-coverage.md)。扩容后勿再用本页的整池发布命令。

## 1. 选片方案与数据流

```mermaid
flowchart TD
    A["每 6 小时第 15 分<br/>run-sync-rankings.sh"] --> B["sync-hot-rankings.php"]
    B --> C[("mac_vod_signal<br/>周热度、综合热度、TMDB 评分")]
    D[("mac_type / mac_vod<br/>分类、可播放性、年代、时效与有效点击")] --> E
    C --> E["每 6 小时第 35 分<br/>run-sync-longtail.sh → sync-movie-longtail.php"]
    E --> F["片名和资料生成模板词"]
    G["可选 HTTPS Suggest<br/>失败沿用模板词"] --> F
    F --> H["风险过滤、去重和总量限制"]
    H --> I{"预览模式？"}
    I -->|是| J["终端打印差异、待审与摘要，结束"]
    I -->|否| K["同一事务更新 vod_longtail 与 vod_audit"]
    K --> L{"有待刷新批次？"}
    L -->|否| Q["无变化，结束"]
    L -->|是| M["Redis SCAN 按 cache_flag 和键格式清理<br/>首页、详情、长尾页、三种 XML 及相关数据"]
    M --> N["view.index=2 时通过本机 HTTPS 请求 bb<br/>核验响应和 index.html"]
    N --> O["标记刷新完成"]
    K --> P["海螺首页、详情与三种 XML<br/>只链接有效的 /kw/ 独立页"]
    P --> R{"按 slug 复查词及影片"}
    R -->|启用且公开可播| S["200 · 读取整页缓存或聚合影片与相关推荐"]
    R -->|过期且影片仍发布| T["301 · 影片详情"]
    R -->|无词、下架或删除| U["404 · 不缓存"]
```

- 热榜写入的 `rank_week` 和 `rank_popular` 是热度分，越大越热。长尾任务只读取热榜结果，不请求 TMDB 或豆瓣榜单。复用 `Store` 对数据库和表前缀的互斥锁，和热榜、校对或回滚撞车会退出，稍后重跑。
- **全站默认 96 个启用词，每片最多 8 个。** `--top` 允许 6–100，`--per-movie` 允许 6–12。按影片分降序、同分按影片 ID 升序挑选，再按词权重取该片的词。全站去重，单片不足 6 个则记待审并跳过。剩余名额少于 6 时停止，因此 96 个词通常对应 12 部电影。实写缩小上限会下线多出的旧词。
- 热榜未命中的电影须为当年或上年，30 个自然日内上映或更新，且有当周或当月的有效点击。用 `vod_time_hits` 检查计数所在周期，并排除超过总点击的数值。热榜命中允许老片重新走热。两组都排除明确尚未上映、锁定、未发布、版权限制、跳转、口令和无有效播放源的影片。
- 掉榜后按近期条件重新计算，未入选的词设为 `status=0`。正常扫描确实没有合格电影时会清空启用池。电影主分类缺失、重名或选中影片在组词期间被锁定等异常会中止。热榜没有独立的更新时间字段，若上游任务长期失败，旧热度会保留，需同时监控热榜最后成功时间。

## 2. SQL 和索引

[完整建表 SQL](sql/2026-12-26-movie-longtail.sql) 是 CLI 实际加载的 DDL。首次实写按数据库配置替换 `mac_`，自动建表。部署时保留该文件并继续禁止 HTTP 访问 `docs/` 和 `scripts/`。复用现有 `vod_audit`、`vod_signal`，`Store` 会按原有逻辑补齐缺表。长尾任务不更新 `vod`、`type` 或 `vod_signal` 的记录。

| 用途 | 索引 |
| --- | --- |
| 影片内精确去重 | `UNIQUE (vod_id, keyword)`，关键词最多 96 个字符 |
| 规范化去重和重新激活 | `UNIQUE (slug)`，取影片 ID、斜杠和规范词键的 SHA-1 十六进制值，复用为 `/kw/<slug>.html` |
| 详情 | `detail_order (vod_id, status, score, id)` |
| 首页、相关词与站点地图 | `home_order (status, score, id)`，取启用池后按影片主键批量复核 |

在星河用实际命中的 ID 和实际表前缀复核。小表时优化器可能直接扫描，须同时查看实际行数和耗时。

```sql
SELECT vod_id, COUNT(*) AS words, MAX(score) AS best
FROM mac_vod_longtail WHERE status=1 GROUP BY vod_id ORDER BY best DESC;

EXPLAIN SELECT keyword,intent FROM mac_vod_longtail
WHERE vod_id=123 AND status=1 ORDER BY score DESC,id DESC LIMIT 12;

EXPLAIN SELECT slug,vod_id,keyword,intent,status,updated_at
FROM mac_vod_longtail WHERE status=1 ORDER BY score DESC,id DESC LIMIT 100;

EXPLAIN SELECT slug,vod_id,keyword,intent,status,updated_at
FROM mac_vod_longtail WHERE slug='替换成现有的40位slug';
```

## 3. 后端与读写边界

- [CLI](../scripts/sync-movie-longtail.php) 和 [命令入口](../scripts/metadata/LongtailCommand.php) 使用北京时间、现有 `application/database.php`、`database.local.php`、`MACCMS_DB_*` 和 `VOD_STATE_DIR`。预览只有 SELECT、连接级设置及互斥锁，不建表、不创建目录或报告、不刷新缓存。启用 Suggest 后预览也会向配置的网关发送片名。
- [CurrentMovies](../scripts/metadata/CurrentMovies.php) 递归取启用的电影分类，排除预告和解说等。分批扫描窄字段，仅按需读取播放串，调用热榜 `Rankings::playable` 检查启用播放器、分组和 HTTP(S) 地址。不会实际拉流。写入前再检查入选影片，降低组词期间变动的风险。MyISAM 主表不在写事务内。
- 影片基本分为热榜 `20000 + min(1000000, round(0.6 × 周热度 + 0.4 × 综合热度))` 或近期 `min(15000, 3 × 有效周点击 + 有效月点击)`。再加时效分（最近 30 天每天递减 10 分）和可信评分的 10 倍（豆瓣优先，其次 TMDB）。最终分为影片分乘 100 再加 1–99 的词权重。
- [MovieKeywords](../scripts/metadata/MovieKeywords.php) 清理片名附加标识、空格和全半角差异，英文展示保留单词间隔。去重键忽略标点、空格和大小写。过滤站点屏蔽词、采集过滤词、内置风险词和 `LONGTAIL_BLOCK_WORDS`。只在有剧情、演员或可信评分时生成对应词。单凭 HD 或零积分不生成“高清完整版”“未删减”“免费”。免费还须备注明确且影片和播放积分均为零。TMDB 分不标为豆瓣分。
- [MovieSuggest](../scripts/metadata/MovieSuggest.php) 默认关闭。需要时在站外设置 `LONGTAIL_SUGGEST_ENABLED=1` 和 `LONGTAIL_SUGGEST_URL=https://可信网关/suggest`。网关接收 `GET ?q=片名`，返回 `{"suggestions":["片名剧情简介","片名主演是谁"]}`。最多读取前 20 项，只接受匹配片名、资料和已知意图的变体。每秒最多一次，每轮最多 20 次，连接 1 秒、总计 3 秒，响应上限 32 KiB。校验证书，禁止跳转。首个失败记入待审，本轮后续只用模板词。
- [LongtailPool](../scripts/metadata/LongtailPool.php) 只写差异。每个有变动批次在 `vod_audit` 记一条 `target='longtail', vod_id=0` 的前后快照，包含本轮触及的过期行。`source=manual` 为预留来源，整个词池仍按本轮入选结果管理。确认词池和审计表均为 InnoDB 后在同一事务中锁行、更新、记录审计。零变更不创建回滚批次。回滚前逐行比对最新状态，任一冲突都不还原。
- [前台模型](../application/common/model/VodLongtail.php) 通过唯一索引查词，再按主键核对影片。首页、相关词和站点地图从最多 100 条启用词中提取去重后的影片 ID，一次批量查询影片。详情页仅查本片。入口、站点地图与独立页复核游客详情权限、限制字段、有效播放地址及豆瓣评分、免费或版本文案的依据。缺表和空池时隐藏入口并保留原详情 SEO 与原 XML。前台不建表、不请求外部服务。
- [播放源判断](../application/common/util/MoviePlayback.php) 由热榜、长尾任务与前台共用。保留原始线路和集序号，跳过未启用播放器及无效地址。独立页只显示线路名和选项数，播放按钮使用 `mac_url_vod_play`，沿用原播放页的权限和积分检查。

## 4. 独立路由、海螺页面与收录

### 路由和生命周期

生产规范地址为 `https://www.zglzh.com/kw/<slug>.html`。沿用 `ec68e80` 已写入的 40 位小写十六进制 `slug`。相同影片的相同规范词重新入选时仍使用原地址。无需改表、重算旧词或建静态目录。

[Init.php](../application/common/behavior/Init.php) 仅对前台 `kw/` 前缀注册 ThinkPHP 5 规则 `kw/<slug>$`，限定 `html` 和 `[0-9a-f]{40}`。即使生产 `rewrite.route_status` 关闭也会为该前缀启用路由。其余请求保持原配置。后台保存伪静态设置会重新生成 `application/route.php`，因此独立规则放在初始化行为内，保留受部署脚本保护的 `application/extra/maccms.php` 和原 `rewrite.route`。`robots.txt` 允许抓取 `/kw/`，新入口与 XML 均不使用 `/vodsearch/` 或 `/api.php/`。

[Kw 控制器](../application/index/controller/Kw.php) 按原路径解析，忽略 `?slug=`、追踪参数和查询顺序。旧路由缓存若把第二段当作操作名，`_empty()` 仍会执行同样的完整路径校验。每次先判定状态，再读取整页缓存。

| 条件 | 源站响应 |
| --- | --- |
| `status=1` 且影片已发布、可公开展示、可播，词有依据 | HTTP 200，独立 TDK、唯一 H1、自指 HTTPS canonical |
| `status=0` 且影片仍发布，或影片仍发布但锁定、受限、无有效线路、失去版本或价格等依据 | HTTP 301，`Location` 用 `mac_url_vod_detail` 生成，星河为 `/show/{vod_id}.html`。详情控制器处理权限 |
| 词不存在、路径不合法、长尾表未建、影片已删除或 `vod_status=0` | HTTP 404，`X-Robots-Tag: noindex`。下架时避免跳到失效详情页 |

301 和 404 都发送 `Cache-Control: no-store`。200 沿用 [All.php](../application/common/controller/All.php) 中 `app.cache_page` 和 `app.cache_time_page`，按 Host、PC/WAP、`cache_flag`、`kw/index` 和规范路径隔离，不把查询参数作为缓存维度。若使用 CDN，避免长期缓存状态跳转，并在同步后按站点策略刷新边缘缓存。

### 页面与相关电影

| 位置 | 展示逻辑 |
| --- | --- |
| [首页](../template/conch/html/index/index.html) 和 [共用模块](../template/conch/html/module/movie-longtail.html) | “热门电影搜索”最多 6 部，每片一词，交替展示观看、信息和组合意图 |
| [详情](../template/conch/html/vod/detail.html) 与 [SEO](../template/conch/html/public/seos.html) | “影迷常搜”每个意图最多一条，指向独立页。详情 keywords 取片名、最高两词与站名去重，保留原 canonical |
| [独立页](../template/conch/html/kw/index.html) 与 [样式](../template/conch/asset/css/style.css) | PC 和移动端共用面包屑、影片卡片、封面、资料、剧情、详情和播放按钮。最多链接本片其他 4 词及其他热门电影 6 词 |
| [RSS](../template/conch/html/rss/index.html) 和 [Sitemap 片段](../template/conch/html/rss/longtail.html) | 保留最新影片及文章。`/rss/index.xml` 增加带 link 和 guid 的条目，`/rss/baidu.xml`、`/rss/google.xml` 增加 url/loc。只列可公开访问的启用词，使用独立页的规范网址 |

观看词展示有效播放线路。信息词根据问题突出剧情、导演、演员、上映时间或有来源的评分。组合词列出实际年份、地区、类型与演职员条件。评分沿用豆瓣优先、TMDB 补充的规则，缺失时显示“暂无评分”。摘要取真实资料及去标签的剧情，最多 150 字。

[推荐模型](../application/common/model/LongtailRecommendations.php) 从主片所在电影分类树按分类、年份、地区、类型、主演、导演以及周榜和人气榜分组取候选，每组最多 48 条。按实际匹配项和词意图加权，为前 32 个候选批量核对播放串，排除主片、同名版本、非公开与不可播影片。最多展示 12 部并附匹配理由，资料不足时按实际数量展示。缺少热榜表仍可按影片资料推荐。默认识别名称含“电影”的主分类，若使用自定义 `LONGTAIL_MOVIE_TYPE_ID`，应让 PHP-FPM 和 CLI 读取同一个值，站外 Shell 环境只作用于 CLI。

## 5. 星河部署与调度

按 [CHANGELOG](CHANGELOG.md) 既有宝塔流程备份并部署，保留生产专用配置，清理模板编译缓存。先核对 CLI 的 pdo_mysql、mbstring、json、curl、redis、CA、数据库连接和建表权限。确认生产 `app.cache_type=redis`、`app.cache_flag` 非空且站点独占、`view.index=2`、`bb` 已启用且为 `make` / `ac=index`。仓库中的配置样本与生产不同，`enforce=1` 不能开启已关闭的任务。

### 从 `ec68e80` 升级，保留现有 96 条词

1. 备份站点和数据库，按现有流程快进部署。检查 [nginx.htaccess](../nginx.htaccess) 中 `location /` 的非文件兜底 `rewrite ^(.*)$ /index.php?s=$1 last;` 已生效，`/kw/` 没有冲突的静态文件或拦截规则。已使用此规则的星河无需增加 location 或改后台路由。若线上仅放行部分前缀，应让 `/kw/` 走相同入口。清理编译模板，有旧的 `runtime/route.php` 时先在站外备份并清除或重建路由缓存。关闭 OPcache 时间戳检查的环境还应平滑重载 PHP-FPM。
2. 以原任务用户执行一次 `--refresh-only`。此命令跳过选片和词池写入，强制清理缓存和重建静态首页，成功后补记待刷新批次。既有站外脚本、环境文件和定时任务都可沿用。

```bash
set -eo pipefail
cd /www/wwwroot/www.zglzh.com
git fetch origin refs/heads/master:refs/remotes/origin/master
git show origin/master:scripts/adopt-production-master.sh | bash
if [ -d runtime/temp ]; then
  find runtime/temp -xdev -type f -name '*.php' -delete
fi
```

```bash
job=/www/private/zglzh/run-sync-longtail.sh
"$job" --refresh-only
tail -n 2 /www/private/zglzh/sync-longtail.log
```

3. 核对 `exit_code=0`、`refresh_pending=false`、`index_rebuilt=true` 和非空 `index.html` 的新时间。`redis_deleted` 可以为零。`--refresh-only` 的 `changes=0` 为预期结果。若服务器存在同名静态 XML、静态详情或独立 WAP 首页，按原有 CMS 生成流程重新生成，另行清理 CDN。`bb` 只负责首页。之后按第 6 节抽查，已有词池无需重跑首批。

### 首次安装

以既有热榜任务用户执行。已有站外目录应允许该用户创建日志和待审文件。环境文件仅首次复制，保留管理员已配置的选项。

```bash
set -e
cd /www/wwwroot/www.zglzh.com
private=/www/private/zglzh
test -d "$private" || install -d -m 700 "$private"
install -m 700 scripts/deploy/run-sync-longtail.sh "$private/run-sync-longtail.sh"
if [ ! -e "$private/longtail.env" ]; then
  install -m 600 scripts/deploy/longtail.env.example "$private/longtail.env"
fi
"$private/run-sync-longtail.sh" --dry-run
```

[调度脚本](../scripts/deploy/run-sync-longtail.sh) 对已安装脚本的只读文件描述符执行 `flock -n`，切换到站点根目录并加载 [longtail.env](../scripts/deploy/longtail.env.example)，调用 `/www/server/php/74/bin/php`。生产数据库凭据若由环境变量提供，须让任务用户在站外文件中加载同一套 `MACCMS_DB_*`。`LONGTAIL_MOVIE_TYPE_ID` 可显式指定电影主分类 ID。实写和回滚日志追加到 `/www/private/zglzh/sync-longtail.log`，待审按库隔离在 `/www/private/zglzh/metadata/<目录哈希>/<批号>.review.jsonl`。按需轮转日志。

首次验证通过后加入该用户的 crontab。宝塔 Shell 任务与 crontab 二选一，避免重复安装。

```cron
35 */6 * * * /www/private/zglzh/run-sync-longtail.sh
```

### 缓存和本机回源

[LongtailRefresh](../scripts/metadata/LongtailRefresh.php) 在提交后用 Redis `SCAN`，再核对配置前缀、`cache_flag` 和键格式。数据键限列表散列及 `vod_detail_`。整页键还须匹配 `www.zglzh.com`、`m.zglzh.com` 或 `zglzh.com` 的 PC/WAP 首页、详情、`kw/index`、`rss/index`、`rss/baidu` 或 `rss/google`。保留其他站点和采集断点。数据键不含域名，站点间必须使用独立 `cache_flag`。

静态首页仍请求 `https://www.zglzh.com/api.php/timming/index?name=bb&enforce=1`。`CURLOPT_RESOLVE` 固定为 `www.zglzh.com:443:127.0.0.1`，禁用代理和跳转，保留域名、SNI、`VERIFYHOST=2` 和 `VERIFYPEER=true`。检查本机 Nginx 监听回环 443 且证书链受 PHP CLI 信任。成功要求 HTTP 200、`href="/index.html"` 和本机非空文件的修改时间均符合预期。失败时日志包含 HTTP 状态及可用的简短单行 cURL 原因，例如 `HTTP 0，cURL Empty reply from server`。排查端口、证书、任务开关和写权限，修复后重试 `--refresh-only`。

## 6. 回归、上线验收与回滚

本机测试指定独立的 MySQL 测试库，库名须含 `test`。数据库回归使用随机表前缀，需能创建表和测试触发器。执行后只清理本轮测试对象。

```bash
export MACCMS_DB_HOSTNAME=127.0.0.1 MACCMS_DB_DATABASE=zglzh_test
php scripts/tests/movie-keywords.php
php scripts/tests/movie-longtail.php
php scripts/tests/longtail-frontend.php
php scripts/tests/longtail-refresh.php
php scripts/tests/longtail-page.php
php scripts/tests/longtail-template.php
php scripts/tests/longtail-recommendations.php
php scripts/tests/longtail-recommendations.php --without-signals
```

1. **预览**　站外脚本执行 `--dry-run`，核对库名、`state_dir=null`、片名、词数、拟下线条数及待审行。确认没有新增数据库表、审计、目录和日志。若当前热榜意外为空，先排查上游热榜。
2. **首批**　运行以下命令，记录有变更的实写批号。核对末行 `scanned`、`selected`、`active`、`inserted`、`updated`、`expired`、`elapsed_ms`、`errors` 和 `exit_code`。外部词失败会统计错误并继续，正常返回 0。失败为 1，回滚冲突为 2。输入不变时重跑应为 `changes=0`。
3. **页面**　检查首页静态文件已产生 `/kw/` 内链，手机和桌面详情入口可访问。抽查三种意图的 TDK、唯一 H1、自指 canonical、片单理由和按钮。按下面的命令分别检查源站和公网，核对启用词 200、已过期且影片仍发布的词 301 并带正确 Location、无效路径或已删影片 404。不要为验收修改生产影片或词状态。无过期样本时使用隔离库回归。三份 XML 需包含公开启用词并排除过期词。

```sql
SELECT lt.status, lt.intent, lt.slug, lt.vod_id, lt.keyword
FROM mac_vod_longtail lt JOIN mac_vod v ON v.vod_id=lt.vod_id
WHERE v.vod_status=1 ORDER BY lt.status DESC, lt.score DESC;
```

```bash
domain=www.zglzh.com
slug='替换成待查词的40位slug'
# 保留原始响应头，检查 301 时不要跟随跳转
curl --noproxy '*' --resolve "$domain:443:127.0.0.1" -sS -D - -o /dev/null "https://$domain/kw/$slug.html"
curl -sS -D - -o /dev/null "https://$domain/kw/$slug.html"
curl -sS -D - -o /dev/null "https://$domain/kw/invalid.html"
for feed in index baidu google; do
  curl -fsS "https://$domain/rss/$feed.xml" | grep -oE '/kw/[0-9a-f]{40}\.html' | sort -u | wc -l
done
```

4. **故障恢复**　若 `committed=true` 且 `refresh_pending=true`，先检查 Redis、WAF、证书、定时任务开关和首页写权限。修复后执行 `--refresh-only`，也可等待下次成功同步自动重试。刷新成功后审计状态由 `pending` 变为 `applied`，回滚由 `undo_pending` 变为 `undone`。

```bash
job=/www/private/zglzh/run-sync-longtail.sh
"$job"
tail -n 2 /www/private/zglzh/sync-longtail.log
# 仅刷新缓存与首页时执行
# "$job" --refresh-only
```

5. **回滚演练**　在隔离环境先演练。生产需要撤回时先暂停长尾定时任务，使用最近一次真实变更的批号。先预览再执行，按倒序逐批撤回。首次回滚删除该批新增词，恢复原有行和状态，保留表及审计。遇 `rollback_conflict` 核对较新的批次或人工改动。再次回滚同批不重复写入。复查页面和数据库后再决定何时恢复定时任务。

```bash
job=/www/private/zglzh/run-sync-longtail.sh
batch='替换成有变动的长尾实写批号'
"$job" --rollback="$batch" --dry-run
"$job" --rollback="$batch"
tail -n 2 /www/private/zglzh/sync-longtail.log
```

```sql
SELECT batch_id,state,evidence_json,created_at
FROM mac_vod_audit WHERE vod_id=0 AND target='longtail'
ORDER BY entry_id DESC LIMIT 10;
```

**仅撤回本轮页面升级时**，通过受保护部署流程发布撤销页面变更的版本，清编译模板、刷新首页与 XML，保留已有词池和审计。保留本机回源修复，避免旧版再次遇到公网 HTTP 0。上面的 `--rollback` 仅用于词池数据回滚。
