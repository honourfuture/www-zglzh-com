# 3　数据库、发布流程与 ThinkPHP 5 路由

[回总览](README.md) · [完整 MySQL DDL](../sql/2026-12-27-video-tags.sql) · [临时表回归](../../scripts/tests/video-tag-ddl.php)

## 3.1　新增与修改文件

| 本次已提供 | 用途 |
|---|---|
| `docs/seo-video-landing/*.md`、`*.json`、`docs/sql/2026-12-27-video-tags.sql` | 方案、审核契约、20＋50 条原始批次、DDL、验证记录 |
| [VodLongtail.php](../../application/common/model/VodLongtail.php) | 提供 `canPublish` 和 `filterPublicTypes`，供 CLI 与前台共用权限判定 |
| [MovieKeywords.php](../../scripts/metadata/MovieKeywords.php) | 公开既有 `blocked` 方法，复用原站点、采集和扩展屏蔽词 |
| [preview-video-tags.php](../../scripts/preview-video-tags.php)、[TagCandidates.php](../../scripts/metadata/TagCandidates.php) | 仅限 CLI，输入验证、只读片库预检、作品计数、批内相似度 |
| [VideoTagRules.php](../../application/common/util/VideoTagRules.php) | 分类树、发布约束、分词及规则匹配，可在批处理和访问时调用 |
| [VideoLanding.php](../../application/common/util/VideoLanding.php) | 路由数组、路径校验、状态决策、分页、视图数据与 JSON-LD |
| `template/conch/html/{tag,kw,module,rss}/` | [第 4 章完整模板清单](04-conch.md) |
| [video-tags.php](../../scripts/tests/video-tags.php)、[video-tag-ddl.php](../../scripts/tests/video-tag-ddl.php) | 纯离线模板与规则回归、本机临时表回归 |

| P1 代码接线，未在生产部署 | 责任边界 |
|---|---|
| 新增 [sync-video-tags.php](../../scripts/sync-video-tags.php)、[TagCommand.php](../../scripts/metadata/TagCommand.php)、[TagPool.php](../../scripts/metadata/TagPool.php)、[run-sync-video-tags.sh](../../scripts/deploy/run-sync-video-tags.sh) | 审核输入、版本发布、下线和回滚，沿用站外环境和互斥锁 |
| 新增 `application/common/model/VodTagPage.php`、`SeoLinks.php` | 活动版本分页、反查、实时验证、批量区块与 XML 清单 |
| 新增 `application/index/controller/Tag.php`，修改 `application/index/controller/Kw.php` | 仅前台响应，两个广场和标签页，旧 40 位 slug 原流程保留 |
| 修改 `application/common/behavior/Init.php`、`application/common/controller/All.php` | 前缀路由与缓存键。不要把规则写到后台会重建的 `application/route.php` |
| 修改 `scripts/metadata/LongtailCommand.php`、`CurrentMovies.php`、`MovieKeywords.php`、`LongtailPool.php`，新增同目录 `CurrentVideos.php` | 统一四类配额，保留旧电影生成器与同步入口 |
| 修改 `application/common/model/VodLongtail.php`、`LongtailRecommendations.php` | 解除固定条数、按类别选词、资料承诺复查与推荐 |
| 修改 `scripts/metadata/LongtailRefresh.php`、`scripts/sources/SourceRefresh.php`、`template/conch/html/` 现有页面和三份 XML、`robots.txt` | 详见[第 5 章](05-kw-rollout.md)。生产配置、凭据、采集断点与静态首页不纳入代码提交 |

## 3.2　读写模型

DDL 按本机 MySQL 5.7.26 验证。三张表均为 InnoDB，页面使用原生 JSON 字段。生产部署前核对精确版本、权限、实际前缀和已有结构，先备份。`CREATE TABLE IF NOT EXISTS` 不会修复旧表结构，DDL 与发布事务分开执行。

| 表 | 关键设计 |
|---|---|
| `mac_vod_tag_page` | 一个 slug 一行。`status` 取 0 待审、1 启用、2 合并、3 下线。`redirect_tag_id` 只允许指向同意图启用页。`active_version` 选择唯一在用片单。`valid_count` 是最后一次复核值。`checked_at` 为检查时间，`updated_at` 为有实质变化的时间 |
| `mac_vod_tag_map` | 主键 `(tag_id,version,vod_id)`。三套 `(tag_id,version,rank)` 唯一索引存 1 至 N 的顺序，第 1 名为最优。反查索引 `(vod_id,tag_id,version)`。分类索引支持频道召回。保存全部有效映射供反查和集合去重，前台仅开放前 20 页 |
| `mac_vod_tag_alias` | 规范词 `word_key` 唯一，存所有主词和已审核别名。`is_primary` 标记展示主词。搜索查该表，别名不生成新 URL。页表 JSON 记录编辑稿，别名表记录已发布检索归属，切版在同一事务完成 |
| 既有 `mac_vod_audit` | `target='tag_page'`、`vod_id=0`，每个受影响的标签一条前后快照。包含文案、状态、别名、版本号与重定向。映射用不可变版本引用，避免把数万 ID 重复塞进审计 JSON。不得复用仅支持固定列的通用回滚 |

**三种排序口径。** 热度用最近一次成功任务的 `0.6 × rank_week + 0.4 × rank_popular`，无可靠榜单用有效周月点击；两者都缺时以更新时间和 ID 稳定兜底，不展示热度数字。评分按 `Vod::withPublicScores()` 的有效分降序，未知放最后。最新按不晚于当前时刻的 `vod_time` 降序，页面标“最新更新”。同分按 `vod_id` 升序，三种都先全量排序再分页。落库与重算不要依赖 MySQL 8 窗口函数。

```sql
-- slug 的状态与版本必须先查，不能先从整页缓存返回
SELECT tag_id, slug, status, active_version, valid_count, redirect_tag_id
FROM mac_vod_tag_page WHERE slug = ?;

-- 第 N 页，绑定起始名次 (N-1)*24+1，截止名次 N*24
SELECT vod_id, type_id, hot_rank
FROM mac_vod_tag_map
WHERE tag_id = ? AND version = ? AND hot_rank BETWEEN ? AND ?
ORDER BY hot_rank;

-- 同一作品命中的主标签。全量反查可去掉展示位的 LIMIT
SELECT p.tag_id, p.slug, p.tag_name, p.priority, m.hot_rank
FROM mac_vod_tag_map m
JOIN mac_vod_tag_page p ON p.tag_id=m.tag_id AND p.active_version=m.version
WHERE m.vod_id=? AND p.status=1 AND p.valid_count>=6
ORDER BY p.priority DESC, m.hot_rank, p.tag_id LIMIT 16;

-- 规范词或别名精确召回
SELECT p.tag_id, p.slug, p.tag_name
FROM mac_vod_tag_alias a JOIN mac_vod_tag_page p ON p.tag_id=a.tag_id
WHERE a.word_key=? AND p.status=1 AND p.valid_count>=6;

-- 同频道标签，priority 相同也有稳定顺序
SELECT tag_id, slug, tag_name FROM mac_vod_tag_page
WHERE status=1 AND category_id=? AND valid_count>=6
ORDER BY priority DESC, tag_id DESC LIMIT 16;
```

排序列只从 `['hot'=>'hot_rank','score'=>'score_rank','new'=>'new_rank']` 映射，所有值参数绑定。表前缀来自 `Store` 校验后的站点配置。对三种排序、反查和启用标签查询用生产规模的只读副本跑 `EXPLAIN`，关注选用索引、扫描行数与慢查询。三套顺序索引增加写入成本，保留实际回滚窗口所需的版本，按批回收孤立草稿。

## 3.3　P1 标签发布、审计与回滚

[TagCommand](../../scripts/metadata/TagCommand.php) 解析参数与审核文件，[TagPool](../../scripts/metadata/TagPool.php) 管理映射、事务和待刷新标记。生产步骤见[灰度和撤回](05-kw-rollout.md)。以下为操作示例，写命令须在完成目标环境审批、备份和准入核验后执行。

### 预览与发布

```sh
job=/www/private/zglzh/run-sync-video-tags.sh
"$job" --dry-run --limit=4
"$job" --publish --limit=4
"$job" --dry-run --limit=8
"$job" --publish --limit=8
```

- 运行 PHP 入口或调度脚本均默认只读，第一周默认选[建议清单](README.md)的前四个主题。第二批通过审核后将上限改为 8。两批分开执行，人工控制新增节奏。只有显式传入 `--publish` 才发布。下调上限不会撤回已上线的页，必须走批次回滚。
- 默认只从两份候选文件中挑选指定主题，`--limit` 取 1 至 8，同时限制全站开放总数。默认输入也可用 `--sha256` 固定预览返回的 `input_sha256`。未达标的主题留空，不自动从 70 条中找替补。
- 外部编辑稿使用 `--input=/站外绝对路径.json`，文件不超过 2 MiB。先按[第 2 章](02-generation.md)完成重复键、Schema、编辑、承诺与站内竞争检查，再预览。实写必须同时传 `--sha256=预览返回的input_sha256`，核对文件字节。局部输入按文件顺序分配剩余名额，不据此下线其他标签。摘要只固定了输入，实际选片按执行时的片库、权限和可播性确定。
- `--dry-run` 不建表、不写库、不创建状态目录、不刷新。部署脚本也不写预览日志。实写使用 [Store](../../scripts/metadata/Store.php) 的数据库与前缀互斥锁，站外目录按 [video-tags.env.example](../../scripts/deploy/video-tags.env.example) 配置。发布时按前缀执行独立的建表 SQL，检查三张标签表及审计表均为 InnoDB。回滚和补刷不会建表。

### 准入与事务

1. 直接复用 [TagCandidates::scan](../../scripts/metadata/TagCandidates.php)，按主键扫描，分批检查真实线路。按豆瓣编号或根分类、规范片名、年份与季号的组合键去重，同一作品保留最先通过全部检查的记录。预检统计 JSON 不能充当映射输入。
2. 用当前输入及未参与本次导入的活动映射计算集合重合度。不到 6 部、缺根或主词归属冲突的新增页留在待审状态。相似候选返回 `merge` 或 `overlap_review` 及关联 slug，须编辑确认意图。P1 不依据相似度自动建立 301。已有重定向保持不变。原在线页若复核不足 6 部或跨类缺根则下线并撤去别名。“国产在更剧集”按[验证记录](validation.md)留待复审。
3. 全量排序后对文案、规则、状态、原因、代表影片及三套名次计算摘要。结果不变时不生成新版本或审计行。发生变化时，提交前按入选主键再查影片、游客权限和播放器并核对证据摘要。检测到变化即中止。由于影片表可能是 MyISAM，访问时仍需独立复查。
4. 一个 InnoDB 事务按 `tag_id` 和 `word_key` 锁定当前快照，核对基线后更新页面、主词与别名，按 `MAX(version)+1` 创建不可变映射，每次至多写 250 行。切换指针后读回完整映射，比对影片和三种连续排名，为每个变更的标签插入一条 `target='tag_page', vod_id=0` 的 `pending` 审计行。异常时全部撤销。
5. 提交后才调用 [LongtailRefresh](../../scripts/metadata/LongtailRefresh.php)。只确认本次读取到的标签待办，不改长尾审计。成功后执行 `pending → applied` 或 `undo_pending → undone`。失败时保留待办，检查输出的 `committed`、`refresh_pending` 和 `batch_id`，下一次零变更发布或 `--refresh-only` 可补刷。

### 撤回

```sh
"$job" --rollback="$batch" --dry-run
"$job" --rollback="$batch"
"$job" --refresh-only
```

`batch` 取标签审计中真实的原发布批号。先检查预览，再按最新批到最旧批逐批执行。最后一行仅供补刷。比对当前页面、别名、活动版本及映射摘要后，还要检查旧片单是否达到门槛且全部映射可用。新建页撤回后保留 slug 墓碑及历史版本，停止对外展示。重复撤回已处理的批次不会覆盖后续发布。审计仍引用的版本禁止清理。

退出码 0 表示执行完成，1 表示异常，2 表示冲突。遇到越序、快照不符或旧映射失效时保留现场，不刷新，不回滚同批中的其他页。隔离库示例见 [tag-pool.php](../../scripts/tests/tag-pool.php)。

**批次完整性与词归属。** 标签审计的 `evidence_json` 记录 `batch_size` 与 `snapshot_sha256`，长尾整池审计记录 `snapshot_sha256`。摘要用于检测快照损坏。旧批次没有摘要时，标签按页面批号逐一核对审计，长尾按原插入数和新旧行身份校验。实写撤回同时锁定当前与待恢复的映射。审计缺行、重复、名次被改动，或待恢复的词已归另一池时整批中止。发布标签前检查现有启用长尾词，提交事务中再次核验。电影旧入口与四类入口都避开标签主词、别名和人工停用词。

## 3.4　前缀路由与控制器

[Init.php](../../application/common/behavior/Init.php) 仅在前台按请求路径导入 [VideoLanding::routes](../../application/common/util/VideoLanding.php) 返回的规则。后台仍可重建 `application/route.php`。ThinkPHP 去扩展名后执行路由匹配，控制器再校验原始路径。保留两个控制器的 `_empty()`，兼容已有的 `runtime/route.php`。站点根目录不要建立实体 `tag/` 和 `kw/`。

- [Tag.php](../../application/index/controller/Tag.php) 处理广场和片单。仅在目标有效时规范化 `/tag`、`-1.html` 和显式 `?sort=hot`。支持 `score` 和 `new`，排序页禁止索引，规范地址指向同页默认排序。其他排序、错误后缀、前导零、越界或空页返回 404、`no-store`、`X-Robots-Tag: noindex`。合并和下线仅跳转一次，目标自身必须已启用、可展示且无重定向。
- [VodTagPage.php](../../application/common/model/VodTagPage.php) 通过 `active_version` 取当页固定名次，每页 24 部，上限 20 页。广场和反查批量取首屏映射，按游客详情和播放权、当前分类、资料、审核规则与播放器复核。须有至少 6 部且跨类各根有证据，不能借第二页或其他排序的作品让首屏通过。访问时移除失效卡片，不从下一页补位。重新发布时统一重排名次。缺表按未开放处理，连接或映射异常返回 503、`Retry-After` 和 `no-store`。
- [Kw.php](../../application/index/controller/Kw.php) 只为 `kw`、`kw/` 新增广场分支。其余路径仍严格匹配 40 位小写十六进制词，查询串不能覆盖 slug。非电影按分类调整描述，选集和往期节目用真实线路和原集序号生成站内链接。
- [SeoLinks.php](../../application/common/model/SeoLinks.php) 通过 `hub('tag')`、`hub('kw')` 和 `blocks($slot, $context)` 分别返回广场和场景区块。两个广场各自在没有有效内容时返回 404。菜单与页脚只在对应广场有效时显示。
- [All.php](../../application/common/controller/All.php) 的 `landingPage()` 在复核后用规范路径、活动版本、页码、排序及数据摘要隔离缓存。保留域名、端口、设备、站点标识及旧电影词缓存键。剧集、综艺和动漫词将实际可选集数和线路计入摘要。非默认排序还要检查同页号的默认排序目标，避免 canonical 指向空页。
- [Rss.php](../../application/index/controller/Rss.php) 在读取 XML 缓存之前用 [SeoFeed.php](../../application/common/model/SeoFeed.php) 复核影片、文章、播放链接、标签与长尾。后台直接渲染海螺模板时调用同一模型。

[海螺展示位](04-conch.md) · [星河 P1 操作清单](P1-operations.md)
