# 猪锅锅影视 · 当前热门电影长尾词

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
    L -->|是| M["Redis SCAN 按 cache_flag 清理站点相关键"]
    M --> N["view.index=2 时请求 bb<br/>核验响应和 index.html"]
    N --> O["标记刷新完成"]
    K --> P["海螺详情页和首页读启用词<br/>沿用 RSS 的电影详情网址"]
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
| 规范化去重和重新激活 | `UNIQUE (slug)`，取影片 ID、斜杠和规范词键的 SHA-1 十六进制值，不生成对外 URL |
| 详情 | `detail_order (vod_id, status, score, id)` |
| 首页 | `home_order (status, score, id)`，关联影片表时按主键查状态 |

在星河用实际命中的 ID 和实际表前缀复核。小表时优化器可能直接扫描，须同时查看实际行数和耗时。

```sql
SELECT vod_id, COUNT(*) AS words, MAX(score) AS best
FROM mac_vod_longtail WHERE status=1 GROUP BY vod_id ORDER BY best DESC;

EXPLAIN SELECT keyword,intent FROM mac_vod_longtail
WHERE vod_id=123 AND status=1 ORDER BY score DESC,id DESC LIMIT 12;

EXPLAIN SELECT lt.keyword,lt.intent,v.vod_id,v.vod_en,v.vod_time,v.type_id
FROM mac_vod_longtail lt JOIN mac_vod v ON v.vod_id=lt.vod_id
WHERE lt.status=1 AND v.vod_status=1 AND v.vod_lock=0 AND v.vod_copyright=0
  AND v.vod_play_from<>'' AND v.vod_play_url<>''
ORDER BY lt.score DESC,lt.id DESC LIMIT 100;
```

## 3. 后端与读写边界

- [CLI](../scripts/sync-movie-longtail.php) 和 [命令入口](../scripts/metadata/LongtailCommand.php) 使用北京时间、现有 `application/database.php`、`database.local.php`、`MACCMS_DB_*` 和 `VOD_STATE_DIR`。预览只有 SELECT、连接级设置及互斥锁，不建表、不创建目录或报告、不刷新缓存。启用 Suggest 后预览也会向配置的网关发送片名。
- [CurrentMovies](../scripts/metadata/CurrentMovies.php) 递归取启用的电影分类，排除预告和解说等。分批扫描窄字段，仅按需读取播放串，调用热榜 `Rankings::playable` 检查启用播放器、分组和 HTTP(S) 地址。不会实际拉流。写入前再检查入选影片，降低组词期间变动的风险。MyISAM 主表不在写事务内。
- 影片基本分为热榜 `20000 + min(1000000, round(0.6 × 周热度 + 0.4 × 综合热度))` 或近期 `min(15000, 3 × 有效周点击 + 有效月点击)`。再加时效分（最近 30 天每天递减 10 分）和可信评分的 10 倍（豆瓣优先，其次 TMDB）。最终分为影片分乘 100 再加 1–99 的词权重。
- [MovieKeywords](../scripts/metadata/MovieKeywords.php) 清理片名附加标识、空格和全半角差异，英文展示保留单词间隔。去重键忽略标点、空格和大小写。过滤站点屏蔽词、采集过滤词、内置风险词和 `LONGTAIL_BLOCK_WORDS`。只在有剧情、演员或可信评分时生成对应词。单凭 HD 或零积分不生成“高清完整版”“未删减”“免费”。免费还须备注明确且影片和播放积分均为零。TMDB 分不标为豆瓣分。
- [MovieSuggest](../scripts/metadata/MovieSuggest.php) 默认关闭。需要时在站外设置 `LONGTAIL_SUGGEST_ENABLED=1` 和 `LONGTAIL_SUGGEST_URL=https://可信网关/suggest`。网关接收 `GET ?q=片名`，返回 `{"suggestions":["片名剧情简介","片名主演是谁"]}`。最多读取前 20 项，只接受匹配片名、资料和已知意图的变体。每秒最多一次，每轮最多 20 次，连接 1 秒、总计 3 秒，响应上限 32 KiB。校验证书，禁止跳转。首个失败记入待审，本轮后续只用模板词。
- [LongtailPool](../scripts/metadata/LongtailPool.php) 只写差异。每个有变动批次在 `vod_audit` 记一条 `target='longtail', vod_id=0` 的前后快照，包含本轮触及的过期行。`source=manual` 为预留来源，整个词池仍按本轮入选结果管理。确认词池和审计表均为 InnoDB 后在同一事务中锁行、更新、记录审计。零变更不创建回滚批次。回滚前逐行比对最新状态，任一冲突都不还原。
- [前台模型](../application/common/model/VodLongtail.php) 每页一次查询，缺表、空表、无启用词时返回空结果，主题保留原 SEO 并隐藏模块。首页会复查影片上架、锁定、版权及播放字段。前台不调用外部服务，不建表。

## 4. 海螺模板与收录

| 文件 | 展示逻辑 |
| --- | --- |
| [vod/detail.html](../template/conch/html/vod/detail.html) | 读取一次供 SEO 和“影迷常搜”共用，链接最多 3 个，不重复指向同一段落 |
| [public/seos.html](../template/conch/html/public/seos.html) | 命中时片名、最高两词与站名去重，最多 4 项，沿用原 canonical |
| [index/index.html](../template/conch/html/index/index.html) | 热门模块后展示“热门电影搜索”，最多 6 部，每片一词，交替展示观看、信息和组合意图 |
| [module/movie-longtail.html](../template/conch/html/module/movie-longtail.html) | PC 和移动端共用服务端 HTML，链接与文本转义，[style.css](../template/conch/asset/css/style.css) 控制换行和滚动偏移 |
| [module/content.html](../template/conch/html/module/content.html) 与 [module/related.html](../template/conch/html/module/related.html) | 提供剧情与相似影片锚点，和播放、概览、评分按实际启用情况取用 |

```html
<!-- public/seos.html 命中分支 -->
<meta name="keywords" content="{$movieTerms.keywords|htmlspecialchars}" />
<!-- 首页热榜之后 -->
{php}$movieLinks = model('VodLongtail')->home();{/php}
{include file="module/movie-longtail"}
<!-- 详情页相关推荐之后 -->
{php}$movieLinks = $movieTerms['links'] ?? [];{/php}
{include file="module/movie-longtail"}
```

首页和详情使用 `mac_url_vod_detail`。伪静态示例为 `/show/123.html` 和 `/show/123.html#playlist`，实际后缀遵循站点配置。详情锚点只用于定位。保持 [RSS](../template/conch/html/rss/index.html) 的现有最新 100 条影片和文章逻辑，落地页与 RSS 使用相同网址生成函数。老片重新上榜不保证出现在最新 100 条内。未修改 `robots.txt`、搜索推荐词或路由，长尾入口不指向 `/vodsearch/` 或 `/api.php/`。

## 5. 星河部署与调度

按 [CHANGELOG](CHANGELOG.md) 既有宝塔流程备份并部署，保留生产专用配置，清理模板编译缓存。先核对 CLI 的 pdo_mysql、mbstring、json、curl、redis、CA、数据库连接和建表权限。确认生产 `app.cache_type=redis`、`app.cache_flag` 非空且站点独占、`view.index=2`、`bb` 已启用且为 `make` / `ac=index`。仓库中的配置样本与生产不同，`enforce=1` 不能开启已关闭的任务。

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

[LongtailRefresh](../scripts/metadata/LongtailRefresh.php) 在数据库提交后使用 Redis `SCAN` 匹配站点标识并二次检查前缀及键格式，分批删除列表散列、详情数据、PC/WAP 首页和详情页缓存，保留其他站点和采集断点。静态模式请求 `https://www.zglzh.com/api.php/timming/index?name=bb&enforce=1`，校验 HTTP 200、生成链接与非空的本机 `index.html` 修改时间。若另有静态详情、独立 WAP 首页或 CDN，须沿用相应生成和刷新流程。

## 6. 回归、上线验收与回滚

本机测试指定独立的 MySQL 测试库，库名须含 `test`。数据库回归使用随机表前缀，需能创建表和测试触发器。执行后只清理本轮测试对象。

```bash
export MACCMS_DB_HOSTNAME=127.0.0.1 MACCMS_DB_DATABASE=zglzh_test
php scripts/tests/movie-keywords.php
php scripts/tests/movie-longtail.php
php scripts/tests/longtail-frontend.php
php scripts/tests/longtail-refresh.php
```

1. **预览**　站外脚本执行 `--dry-run`，核对库名、`state_dir=null`、片名、词数、拟下线条数及待审行。确认没有新增数据库表、审计、目录和日志。若当前热榜意外为空，先排查上游热榜。
2. **首批**　运行以下命令，记录有变更的实写批号。核对末行 `scanned`、`selected`、`active`、`inserted`、`updated`、`expired`、`elapsed_ms`、`errors` 和 `exit_code`。外部词失败会统计错误并继续，正常返回 0。失败为 1，回滚冲突为 2。输入不变时重跑应为 `changes=0`。
3. **页面**　用第 2 节 SQL 确认每片 6–12 词、总数不超配置。检查 `index_rebuilt=true`、首页源代码、手机和桌面详情的唯一 keywords、canonical、锚点和播放器可用性。核对首页每部电影仅一条且目标为 HTTP 200。抽查无词影片及 `/rss/index.xml`，确认新增模块和站点地图无搜索或 API 落地链接。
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
