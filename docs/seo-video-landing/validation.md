# 变更与验证记录 · 2026-12-27

[回方案首页](README.md) · [生成与准入规范](02-generation.md) · [DDL 与 PHP 文件清单](03-backend.md) · [全部展示位](05-kw-rollout.md)

## P1 接线复核与修复

复核时，本地与 GitHub 的 `master` 均为 `473019d`，已经包含基于 `83a97cf` 的首次 P1 接线。本轮保留原实现，先在该提交的独立副本复跑，再对下列边界补测和修复。

| 范围 | 复核和处理 |
|---|---|
| 发布及回滚 | 站外标签文件只读取一次，校验摘要、重复键及嵌套转义键。标签主词、别名与长尾词在发布和恢复前双向检查。新批次核对快照摘要，额外检查标签批次行数、历史与当前映射。模拟审计缺失、重复、损坏及词归属变化，冲突时保留整批数据和刷新状态。另在测试副本用 PHP 子进程对两个真实 CLI 做越序撤回预演，两版 PHP 均实测退出码 2。旧格式审计仍可倒序撤回。 |
| 长尾与内链 | 同名作品的判定包含掉榜旧作。变更片名、季号、版本年份、地区或题材后，受影响的模板词从页面、入口与 XML 撤出。跨类延伸保留在同类推荐之后，最多两部。仅有非 P1 根的旧词时隐藏空热搜广场，频道入口遵守游客列表权限。 |
| 路由和缓存 | 用 ThinkPHP 实际分发检查无效后缀、多余路径、保留名及临时旧路由缓存。跨类补查的影片不能补足只剩 5 部的标签首屏。非默认排序的默认目标若已空，停止返回失效 canonical。撤销单集后旧选集缓存不再暴露对应链接。 |
| 三份 XML | 原提交在同时开启列表和整页缓存后仍返回已下架的影片和文章，并固定链接首条线路。新增 [SeoFeed](../../application/common/model/SeoFeed.php) 在查缓存前生成公开清单，按实际线路及原集号输出播放器。控制器与直接渲染模板结果一致。对照测试只更改原影片、文章、游客权限和播放条件，不清缓存。 |

## P1 标签发布与撤回

基于 `83a97cf` 增加[标签发布命令](../../scripts/sync-video-tags.php)、[自定义审核文件与模式校验](../../scripts/metadata/TagCommand.php)、[版本和审计事务](../../scripts/metadata/TagPool.php)、[调度入口](../../scripts/deploy/run-sync-video-tags.sh)及[环境示例](../../scripts/deploy/video-tags.env.example)。[预检与发布](../../scripts/metadata/TagCandidates.php)共用去重、权限、分类和线路检查。实写再按入选主键复查并比较证据摘要。缺少信号表时使用有效周月点击与最近更新时间兜底，不创建信号表。

**“国产在更剧集”退出 P1。** 原样本最近更新日为 2026-12-02，已超出 2026-12-27 预检时的 14 天窗口，合格数为 0。保留 `mainland-ongoing-dramas` 原有的大陆地区与 `ongoing=true` 条件，避免用已完结、总集数不明或过期剧集兑现“在更”承诺。默认两批均排除此词。站外文件即使包含该词也标记 `p1_ongoing_hold`，新词待审，旧在线词下线，移除检索别名。待重新确认至少 6 部可播作品、近期更新与总集数证据齐全后，再单独复审解除限制。

在显式指定的独立 MySQL 5.7.26 测试库执行 `php scripts/tests/tag-pool.php`，PHP 7.4.3 和 8.2.35 均通过。测试使用随机前缀、MyISAM 影片表与 InnoDB 标签表，结束后移除测试表。缓存和静态首页仅用内存回调。

| 检查 | 结果 |
|---|---|
| 预览与补刷 | 默认预览首批 4 页，`--limit=8` 预览两批。无表时预览不建表、不建状态目录、不刷新。单独补刷也不建表。同步锁冲突立即停止。 |
| 发布 | 56 条合成影片按作品键去重，8 张片单共 48 项映射。热度、评分、最新三种第一名符合预期。零变化时不切版。站外改稿校验摘要、已用别名和片单重合度。 |
| 审计与回滚 | 每个受影响的标签写入一条 `target='tag_page', vod_id=0` 快照。模拟审计写入失败，页面、别名和新映射均未提交。刷新故障保留待办，补刷不改长尾审计。倒序恢复两批，新增页保留墓碑，重发不复用历史版本。越序、页面冲突、别名冲突及旧映射不可播均退出 2，保留现场。 |
| 降级 | 已发布页面仅余 5 部可播作品时撤下并移除别名。恢复资格后可经对应批号撤回。 |

## P1 端到端回归

从待提交的 Git 树导出站点副本，使用临时目录中新建、仅绑定本机的 MySQL 5.7.26 和 Redis 3.0.504。全量测试使用仅有隔离库权限的 MySQL 账号。PHP 7.4.3、PHP 8.2.35 **各 33 项通过、0 失败**。每轮包括 27 个 PHP 测试脚本、3 个额外参数组合、Node 播放器测试（25 个用例）、Bash 部署模拟和 70 条候选离线校验。另对相对 `83a97cf` 有变化的 39 个 PHP 文件逐一用两版 PHP 做语法检查，两个部署脚本通过 `bash -n`。结束时四个隔离库合计 0 张表，隔离 Redis 剩余 0 个键。线上验收见[星河 P1 清单](P1-operations.md)。

| 验证入口 | 通过范围 |
|---|---|
| [video-keywords.php](../../scripts/tests/video-keywords.php) | 原电影任务生成 96 词，P1 保持旧行与地址，补至 96/18/12/18。按周限额、缺根、重名、季号、人工词、标签占词、承诺失效、前 100 条全部失效后读取第 101 条及以后、跨类推荐、两批倒序回滚、冲突停止和旧模式防误覆盖。 |
| [tag-web.php](../../scripts/tests/tag-web.php)、[longtail-page.php](../../scripts/tests/longtail-page.php) | 482 条合成影片、真实控制器、文件缓存、两广场和单片页。首屏、第二页、第 20 页与越界，三排序、301/404、canonical、noindex、JSON-LD、切版、旧路由兼容、禁播与撤回权限后旧缓存失效。 |
| [seo-links.php](../../scripts/tests/seo-links.php) | 编译海螺挂载模板，实测首页新旧分支、四类配额、频道父链、深页筛选结果 ID、详情与播放、标签和单片双向推荐、别名精确匹配、搜索兜底、同日稳定与空池隐藏。 |
| [seo-feeds.php](../../scripts/tests/seo-feeds.php) | 三份完整 XML 与真实 RSS、详情及播放控制器。RSS 11 项，百度、Google 各 13 个页面链接，另查 Google 6 个播放器地址。逐条核对 200、可索引、无重定向及重复，验证 XML 特殊字符、控制字符、长描述、缺图降级与 GUID。旧详情和播放用最小正文模板，海报只验证 URL，未访问外站或请求视频源。 |
| [longtail-refresh.php](../../scripts/tests/longtail-refresh.php)、[source-refresh.php](../../scripts/tests/source-refresh.php) | 隔离 Redis 3.0.504 实测站点前缀、分页/排序、广场、播放和 XML 清理，重复清理返回 0，保留其他站、近似键、采集断点。另用模拟 SCAN 验证空页、分批与失败。bb 以模拟 HTTP 和临时文件检查证书选项、状态、写入、首页标识和缺失入口，未触发真实静态化。 |

旧 `source-jobs.php` 的合成记录显式填入两列必填剧情字段以适配严格 SQL 模式。旧电影模板回归显式关闭展示开关。初次复跑新版 XML 时，`longtail-page.php` 在影片表初始化前触发真实清单查询。测试已改为先建临时影片表，再验证标签表与长尾表缺失时的降级，保留原有断言。PHP 7.4 使用显式加载的扩展实测隔离 Redis，PHP 8.2 无 Redis 扩展，运行模拟刷新路径。两版均用回调和临时文件验证 bb。生产数据库、Redis、首页、私有配置、定时任务、站外缓存、收录和线上性能不在本轮执行范围内。

### 在独立测试环境复跑

在仓库根目录运行。通过进程环境设置本机隔离实例的 `MACCMS_DB_HOSTNAME=127.0.0.1`、`MACCMS_DB_HOSTPORT`、`MACCMS_DB_DATABASE`、`MACCMS_DB_USERNAME`、`MACCMS_DB_PASSWORD`。不要使用业务库账号或自定义 DSN。部分测试会创建随机前缀的持久测试表，退出时清理。只有单独启动测试 Redis 后才设置 `SOURCE_TEST_REDIS_PORT`，未设置则仅跑模拟缓存路径。

```bash
set -euo pipefail
unset LONGTAIL_PROFILE LONGTAIL_WEEKLY_LIMIT
export SEO_VIDEO_LANDING=1 MACCMS_DB_DSN=''
php scripts/preview-video-tags.php --validate docs/seo-video-landing/examples-20.json docs/seo-video-landing/extra-50.json
for test in scripts/tests/*.php; do
    if [[ $test == scripts/tests/video-tag-ddl.php ]]; then
        php "$test" --local-temp
    else
        php "$test"
    fi
done
php scripts/tests/longtail-recommendations.php --without-signals
php scripts/tests/public-scores.php --without-signals
php scripts/tests/public-scores.php --empty-rank
node scripts/tests/movie-player.js
bash scripts/tests/source-deploy.sh
```

## 原设计阶段范围

基于 `0656346`，新增离线候选 20＋50 条、JSON Schema、三张表 DDL、只读 PHP 脚本、规则与视图工具、7 份海螺模板、两个回归测试和设计文档。把 `VodLongtail::canPublish` 和 `MovieKeywords::blocked` 的可见性改为 public，并将 `publicTypes` 内已有的游客条件提取为可传入游客组的纯过滤方法。没有接管路由、改写 SEO 配置、创建持久表、修改视频、同步生产词池或上线入口。

## 实际预检

北京时间 `2026-12-27T03:27:28+08:00`，本机 MySQL 5.7.26-log 只读扫描已发布 123,727 行。电影 64,927、剧集 35,918、综艺 9,222、动漫 13,660。扫描按 500 条取资料，在全部规则间共用 39,132 次入围记录的线路检查。不同标签可命中同一作品，不能累加各行当成总站片量。

- 70 个候选中，**69 个达到至少 6 部去重作品的数量门槛**。首批 19/20，额外 50/50，额外一组每个主题 20–3,652 部。没有一对触发同批同分类 0.70 的集合复核线。“国产在更剧集”缺少近期有效更新证据，保留待审。镜像的最晚 `vod_time` 为 2026-12-02，不能由此推断生产站没有在更剧。
- 跨类“宫崎骏执导作品”去重 14 部，其中电影 1、动漫 13。限定电影会落到阈值以下。“周星驰出演作品”从 151 条可见记录归并到 73 部，其中电影 61、剧集 12。“高分悬疑影视”电影 226、剧集 832。以上只代表本次数据匹配。
- 本机缺少 `vod_signal`、`vod_longtail`。评分只走有效豆瓣分和无分分支，另用离线样例检查 TMDB 回退。未读取生产榜单、生产长尾词状态、实际拉流与支付结果。既有 `vod_search` 的检索缓存命中只有少数主词或别名可精确对应，且会定期清理，无法证明全网搜索量或排名。
- “候选”表明通过现场规则，正式发布前还需核验题材准确性、影片身份、系列归属、剧集新鲜度、合规及同站竞争。数据优先级仅供选题。公开前在目标库重跑，建议每类先选 2 页，并分别与原频道和专题比对。

## 已执行验证

8 个变更 PHP 文件语法检查通过。方案目录内 85 个本地链接均可解析，7 段 PHP 示例语法通过。PHP 7.4 与 8.2 均通过下列两项新增测试和四项原有回归。

| 方法 | 结果 |
|---|---|
| Python 3.12、`jsonschema.Draft202012Validator` 校验 Schema 和两份实例，合并后再验，解析时拒绝重复对象键 | 20＋50 条通过。70 个唯一标题、70 个唯一描述、140 组 FAQ。导语 174–194 字符，逐条至少 150 个汉字 |
| 逐字段去标点、空白后按字符 5-gram 计算两两 Jaccard，FAQ 按每条标签的问答顺序连接 | 导语最大 0.0187，描述 0.0732，FAQ 0.0203。此检查只能发现字面复写 |
| `php74 scripts/preview-video-tags.php --validate docs/seo-video-landing/examples-20.json docs/seo-video-landing/extra-50.json` | 返回 `validated=70`，主词、别名、规则、字数和项目屏蔽词通过 |
| `php74 -d display_errors=stderr scripts/preview-video-tags.php docs/seo-video-landing/examples-20.json docs/seo-video-landing/extra-50.json` | 只读预检通过，明细见下表 |
| `php74 scripts/tests/video-tags.php` | 通过。含违规条件、5 部待审、相似复核、重复合并、权限、时间/分数、路由兼容、200/301/404 决策、分页、排序、转义、JSON-LD 与两种 XML 片段 |
| `php74 scripts/tests/video-tag-ddl.php --local-temp` | 通过。本机连接级临时表，无持久表。验证三种顺序、正反查、别名唯一、历史版本隔离、事务切换和回滚 |
| `php74 scripts/tests/movie-keywords.php`、`longtail-refresh.php`、`longtail-template.php`、`source-refresh.php`（同目录） | 通过。60 个电影关键词检查、整页缓存选择、模拟首页回源、旧模板和采集断点隔离 |

本机 PHP 7.4.3 启动时提示 Redis 扩展重复加载。测试均正常退出，自动读取 JSON 时应将启动警告送到标准错误。框架文档查询服务连接失败，框架路由与模板行为通过仓库中的 ThinkPHP 5.0.24 源码和实际测试核对。

**验证边界。** 前台测试使用实际路由表加拟接入规则，编译全模板，隔离公共主题安装和真实导航后渲染正文。状态码为决策函数测试，XML 为片段解析。未在公网注册 URL，未做生产 HTTP、移动设备实机、真实 Redis 失效、静态首页和全量 Sitemap 回源。上线后逐项按[第 5 章](05-kw-rollout.md)验收，尤其验证两端显示、不同标签缓存隔离、最新权限、列表失效、过期 301 与错误 404、排序 noindex 和页面收录。

## 按原 JSON 顺序的预检清单

### [首批 20 个](examples-20.json)

| 类别 | 主词 | slug | 编辑优先级 | 合格记录 | 去重作品 | 预检 |
|---|---|---|---:|---:|---:|---|
| 电影 | 香港动作电影 | `hongkong-action-movies` | 92 | 2069 | 1484 | 候选 |
| 电影 | 美国科幻电影 | `american-sci-fi-movies` | 91 | 1972 | 1591 | 候选 |
| 电影 | 国产喜剧电影 | `mainland-comedy-movies` | 94 | 2835 | 2474 | 候选 |
| 电影 | 九十年代爱情电影 | `nineties-romance-movies` | 76 | 889 | 749 | 候选 |
| 跨类 | 宫崎骏执导作品 | `miyazaki-directed-works` | 83 | 16 | 14 | 候选 |
| 剧集 | 国产悬疑剧 | `mainland-mystery-dramas` | 96 | 1036 | 881 | 候选 |
| 剧集 | 韩国爱情剧 | `korean-romance-dramas` | 91 | 893 | 783 | 候选 |
| 剧集 | 日本推理剧 | `japanese-detective-dramas` | 80 | 23 | 17 | 候选 |
| 剧集 | 古装电视剧 | `costume-dramas` | 95 | 2691 | 2056 | 候选 |
| 剧集 | 国产在更剧集 | `mainland-ongoing-dramas` | 87 | 0 | 0 | 待审 |
| 综艺 | 大陆真人秀 | `mainland-reality-shows` | 86 | 3379 | 2789 | 候选 |
| 综艺 | 音乐综艺 | `music-variety-shows` | 88 | 608 | 507 | 候选 |
| 综艺 | 韩国综艺 | `korean-variety-shows` | 91 | 889 | 693 | 候选 |
| 综艺 | 脱口秀综艺 | `talk-and-standup-shows` | 82 | 666 | 529 | 候选 |
| 动漫 | 国产奇幻动漫 | `mainland-fantasy-animation` | 90 | 688 | 587 | 候选 |
| 动漫 | 日本热血动漫 | `japanese-spirited-anime` | 84 | 26 | 26 | 候选 |
| 动漫 | 冒险动漫 | `adventure-animation` | 85 | 1955 | 1745 | 候选 |
| 动漫 | 校园动漫 | `school-life-animation` | 83 | 53 | 52 | 候选 |
| 跨类 | 高分悬疑影视 | `high-rated-mysteries` | 89 | 1376 | 1058 | 候选 |
| 跨类 | 周星驰出演作品 | `stephen-chow-on-screen` | 90 | 151 | 73 | 候选 |

### [追加 50 个](extra-50.json)

| 类别 | 主词 | slug | 编辑优先级 | 合格记录 | 去重作品 | 预检 |
|---|---|---|---:|---:|---:|---|
| 电影 | 韩国犯罪电影 | `korean-crime-films` | 93 | 268 | 228 | 候选 |
| 电影 | 日本动画电影 | `japan-animated-films` | 96 | 105 | 93 | 候选 |
| 电影 | 国产战争电影 | `chinese-war-films` | 89 | 632 | 548 | 候选 |
| 电影 | 香港武侠电影 | `hong-kong-wuxia-films` | 84 | 276 | 220 | 候选 |
| 电影 | 美国恐怖电影 | `american-horror-films` | 92 | 4152 | 3652 | 候选 |
| 电影 | 法国爱情电影 | `french-romance-films` | 78 | 460 | 404 | 候选 |
| 电影 | 印度喜剧电影 | `indian-comedy-films` | 81 | 380 | 311 | 候选 |
| 电影 | 英国悬疑电影 | `british-mystery-films` | 83 | 246 | 217 | 候选 |
| 电影 | 八十年代香港电影 | `hong-kong-eighties-films` | 80 | 1056 | 761 | 候选 |
| 电影 | 成龙参演电影 | `jackie-chan-films` | 94 | 175 | 114 | 候选 |
| 电影 | 张艺谋导演电影 | `zhang-yimou-films` | 88 | 36 | 29 | 候选 |
| 电影 | 高分纪录片 | `high-rated-documentaries` | 89 | 107 | 103 | 候选 |
| 电影 | 灾难电影 | `disaster-films` | 90 | 328 | 264 | 候选 |
| 剧集 | 国产都市剧 | `china-urban-series` | 89 | 62 | 54 | 候选 |
| 剧集 | 国产历史剧 | `china-history-series` | 85 | 501 | 462 | 候选 |
| 剧集 | 香港犯罪剧 | `hong-kong-crime-series` | 92 | 354 | 146 | 候选 |
| 剧集 | 韩国惊悚剧 | `korean-thriller-series` | 88 | 139 | 111 | 候选 |
| 剧集 | 日本爱情剧 | `japan-romance-series` | 86 | 766 | 609 | 候选 |
| 剧集 | 美国科幻剧 | `us-scifi-series` | 95 | 818 | 579 | 候选 |
| 剧集 | 英国犯罪剧 | `british-crime-series` | 87 | 654 | 496 | 候选 |
| 剧集 | 泰国爱情剧 | `thai-romance-series` | 86 | 761 | 614 | 候选 |
| 剧集 | 台湾爱情剧 | `taiwan-romance-series` | 81 | 337 | 300 | 候选 |
| 剧集 | 国产家庭剧 | `china-family-series` | 90 | 614 | 579 | 候选 |
| 剧集 | 韩国奇幻剧 | `korean-fantasy-series` | 86 | 199 | 160 | 候选 |
| 剧集 | 武侠电视剧 | `wuxia-series` | 93 | 694 | 456 | 候选 |
| 剧集 | 高分美剧 | `high-rated-us-series` | 95 | 2618 | 1980 | 候选 |
| 综艺 | 旅行综艺 | `travel-variety` | 91 | 173 | 122 | 候选 |
| 综艺 | 恋爱综艺 | `dating-variety` | 97 | 142 | 110 | 候选 |
| 综艺 | 美食综艺 | `food-variety` | 91 | 129 | 96 | 候选 |
| 综艺 | 喜剧综艺 | `comedy-variety` | 92 | 336 | 320 | 候选 |
| 综艺 | 舞蹈综艺 | `dance-variety` | 83 | 42 | 33 | 候选 |
| 综艺 | 体育综艺 | `sports-variety` | 80 | 36 | 32 | 候选 |
| 综艺 | 访谈综艺 | `interview-variety` | 78 | 28 | 20 | 候选 |
| 综艺 | 春节联欢晚会 | `spring-festival-galas` | 85 | 204 | 180 | 候选 |
| 综艺 | 奔跑吧系列综艺 | `keep-running-variety` | 95 | 30 | 25 | 候选 |
| 综艺 | 推理综艺 | `detective-variety` | 94 | 111 | 75 | 候选 |
| 综艺 | 台湾综艺 | `taiwan-variety` | 90 | 304 | 229 | 候选 |
| 综艺 | 日本综艺 | `japanese-variety` | 87 | 86 | 80 | 候选 |
| 动漫 | 日本恋爱动漫 | `japan-romance-anime` | 92 | 583 | 509 | 候选 |
| 动漫 | 日本科幻动漫 | `japan-scifi-anime` | 89 | 751 | 678 | 候选 |
| 动漫 | 日本运动动漫 | `japan-sports-anime` | 90 | 159 | 146 | 候选 |
| 动漫 | 异世界动漫 | `otherworld-anime` | 96 | 118 | 99 | 候选 |
| 动漫 | 日本悬疑动漫 | `japan-mystery-anime` | 88 | 237 | 217 | 候选 |
| 动漫 | 国产武侠动漫 | `chinese-wuxia-animation` | 94 | 118 | 92 | 候选 |
| 动漫 | 国产历史动漫 | `chinese-history-animation` | 84 | 62 | 51 | 候选 |
| 动漫 | 美国喜剧动画 | `american-comedy-animation` | 82 | 724 | 681 | 候选 |
| 动漫 | 高分日本动漫 | `japan-high-rated-anime` | 97 | 2022 | 1752 | 候选 |
| 动漫 | 名侦探柯南系列动漫 | `conan-anime` | 97 | 45 | 42 | 候选 |
| 动漫 | 国产动作动漫 | `chinese-action-animation` | 91 | 422 | 351 | 候选 |
| 动漫 | 日本搞笑动漫 | `japan-comedy-anime` | 95 | 963 | 852 | 候选 |
