# 修改记录

## 2027-01-01 · 全库电影长尾词、首页重建与标签扩量

- 新增 MOVIES 分批回填、增量复核、待刷新重试和独立批次撤回。上线前迁移规范词唯一索引。旧整池模式受保护，避免误覆盖。
- 首页重建默认直连本机的 www.zgglzh.com 虚拟主机。标签内置支持 8 页，站外审核稿可指定 1–100 页。前台推荐查询限量，新增按词主键分段的全量 Sitemap。
- [上线、回滚、验收 SQL 和本地验证记录](movie-coverage.md)。PHP 7.4 隔离库实测 67,348 部合成影片、135 批、202,044 条词，验收无缺口。生产环境未变更。

## 2026-12-30 · 影视列表慢查询与筛选页并发保护

- 热榜按信号索引取候选，评分分来源合并，列表按主键分页后回表。筛选页只取一次列表，最多开放 100 页，增加短缓存和并发上限。分类统计、演员查询、推荐、XML、后台及批处理同步减负。
- [排查报告、测试结果和部署步骤](2026-12-30-vod-mysql.md)记录了 392,404 行隔离库对照。候选索引下 22 个场景均低于 100 ms。仅安装索引时，21 个含计数场景仍超标。业务代码不自动建索引，MyISAM 建索引会影响写入，须单独安排维护。

## 2026-12-27 · 修复 TMDB 残缺条目导致元数据校对反复卡在同一断点

- 校对搜索和详情在译名清洗后为空时回退到电影原名 `original_title` 或剧集原名 `original_name`，同时保留原名字段。仅搜索跳过无有效正整数 ID 或两种片名都为空的候选，同页其他作品继续匹配。热榜仍严格校验列表和详情，避免跳项改变名次，长尾词筛选规则未改。
- 详情 ID 核对通过后仍缺片名或 `credits.cast`，以及对应分季缺演员列表时，校对写入 `incomplete_upstream` 待审，写入成功后才推进断点。该条不更新影片或评分，不改选同名版本。空演员数组仍有效，作品详情 404 沿用 `missing_details`。
- 网络、鉴权、限流或服务端请求最终失败，列表结构错误、HTTP 200 空详情、详情 ID 或季号不符、演职员格式异常及数据库错误均中止，保留当前断点。显式声明 API 和命令入口的可空传输回调，避免 PHP 8.4 弃用提示混入输出。

### 本地验证与续跑

- PHP 7.4.3、8.0.2、8.2.35、8.4.25 均通过 5 个变更脚本的语法检查及 `scripts/tests/` 下的 `api.php`、`metadata.php`、`matcher.php`、`cover.php`。新增回归验证电影和剧集原名回退、混合候选过滤、残缺详情待审、异常榜单保留旧排名及推荐。模拟超时、HTTP 401/429/503 和响应格式错误时，断点与待审文件内容均未变化。
- PHP 7.4.3 和 8.2.35 在 MySQL 5.7.26 独立测试库用模拟 TMDB 响应和 124,226 条合成队列复测。将 `vod_id=115757`《暗线谜影》放在位置 19,647，数据库错误及 cURL 超时均未推进。详情缺演员字段时写入一条待审并推进至 19,648，再次续跑处理下一部，达到 19,649。只处理断点附近的测试记录。
- 这两个版本还通过了电影与四类长尾词、长尾页面与模板、缓存刷新、有无信号表的推荐、前台评分三种榜单状态及采集回归。本机 PHP 7.4 启动时已有 Redis 扩展重复加载提示。
- 未部署星河，未连接生产数据库或修改生产断点。发布后沿用原批号和 `run-proofread-resume.sh` 定时任务，无需重建队列或手动调整位置。核对续跑日志中的 `position` 和该批次的 `.review.jsonl`。

## 2026-12-27 · 全站影视标签与长尾词扩容设计、只读片库预检

- [方案与拓扑](seo-video-landing/README.md)列出四类配额、展示位、路由、发布与撤回步骤，附 [20 条示例](seo-video-landing/examples-20.json)、[另 50 条完整候选](seo-video-landing/extra-50.json)、Schema、三表 DDL 和海螺模板。既有游客条件和屏蔽词判定开放给只读脚本共用，未修改现有词池、路由、模板入口和调度。
- [逐词预检与验证](seo-video-landing/validation.md)在本机 123,727 条已发布记录上完成。69 个候选达到 6 部作品门槛，“国产在更剧集”待审。数字表示片库覆盖，外部搜索量未核实。未接入正式写库流程或部署星河。
- PHP 7.4 和 8.2 均通过新规则与模板、临时表、电影关键词、长尾刷新、原模板及采集刷新测试。MySQL 5.7 只在独立连接创建临时表验证排序、正反查、切版与回滚。PHP 7.4 本地已有 Redis 模块重复加载提示。

## 2026-12-27 · 处理 PHPUnit 开发依赖告警、升级 hls.js 和自动切换备用线路

### 依赖与运行范围

- GitHub API 确认 [Dependabot #1](https://github.com/honourfuture/www-zglzh-com/security/dependabot/1) 指向 `thinkphp/composer.json` 的开发依赖 `phpunit/phpunit 4.8.*`。[CVE-2026-24765](https://github.com/advisories/GHSA-vvj3-c3rp-c85p) 涉及 PHPT 测试处理覆盖率数据时的不安全反序列化。本站没有根 Composer 清单或锁文件，未包含 ThinkPHP 上游测试套件。移除该框架清单中已不用的 `require-dev` 测试工具组，保留运行依赖及自动加载配置。
- 核对两份 `installed.json`、安装目录及实际自动加载，主站 7 个包和又拍云 4 个包中均未安装 PHPUnit。部分上游 vendor 清单和安装元数据仍记录其自己的旧测试依赖。生产发布沿用随仓库交付的运行库，不要在这些子目录安装开发依赖。若需维护上游测试，在站外隔离环境使用已修补且兼容目标 PHP 的 PHPUnit。未手工忽略告警。
- 本地播放器使用官方 [hls.js 1.5.20](https://github.com/video-dev/hls.js/releases/tag/v1.5.20)。校验 [npm 包](https://registry.npmjs.org/hls.js/-/hls.js-1.5.20.tgz) 的 SHA-512 完整性后取 `dist/hls.min.js`，文件 SHA-256 为 `d016c1230496ee59f3f5b01c16cce4cc01b5a1d3d357adec200c908b131ebe49`，许可证随库保存。`movie.js` 与旧版 `dplayer.html` 均引用 `dplayer/hls.min.js?v=1.5.20`，播放器脚本和样式更新至 `?v=20261227-2`。CSP 与 `24dec9d` 完全一致。

### 切线规则

- 海螺播放页按 CMS 顺序提供同一集的站内链接和线路名，不输出备用媒体地址。备选限于接入 `movie.html` 的六个直连适配器，排除禁用、需要解析、空地址、缺集和集号不符的线路。保留原有手动播放列表。只有默认 `vod/play` 整页缓存键更新，采集脚本仍能定向清理新旧缓存。
- 当前线路恢复及原生兜底均失败后，按列表顺序寻找下一条未试过的 `sid`，到末尾后从头查找。目标须与当前页面同源，且精确匹配本站 `/player/<id>/index_<sid>_<nid>.html`。新页显示切换提示。尝试记录随当前标签页的自动跳转传递，目标页读取后即移除，未领取的记录两分钟失效。
- 全部失败后停止跳转，可重新加载当前线路或手动选线。无法读写会话存储时仅提供手动操作，避免循环。手动选线或重新打开播放页开始新一轮尝试。

### 验证与发布

- Node.js 22 下 `node --test scripts/tests/movie-player.js` 25 项通过。PHP 7.4.3、8.2.35 的语法、自动加载及 `movie-lines`、`source-refresh`、`longtail-template`、`longtail-refresh`、`source-client`、`domain-rules` 六组回归通过。PHP 7.4 本机已有 Redis 扩展重复加载警告。
- Chrome 159 用实际模板输出的候选列表模拟三条 404 线路，依次尝试 1、3、4 后停止。重新加载仅重试 4，手动选择 1 后自动切到 3，出现提示并播放真实光速片源。
- Chrome、Edge 159 通过原 CSP 播放 `https://v.gsuus.com/play/dJ6ErYJd/index.m3u8`，密钥和 `gs.gszyi.com:999` 分片请求成功，均解码出 1792×1080 画面，无 CSP 违规。初测遇分片节点连接超时，使用公开 DNS 返回的可用节点复测通过。系统 DNS 更新后，Chrome 访问[光速播放页](https://www.zglzh.com/player/125197/index_1_1.html)，仅在测试浏览器内替换四份本地播放器资源，不指定节点，首片约 33 秒下载完成，播放约 4 秒解码 101 帧。代码未固定 IP，实际起播时间仍受片源节点影响。
- 星河从 `24dec9d` 按[快进发布流程](xinghe-vod-sources.md#1-备份拉取安装)升级，清理海螺编译模板并刷新播放页及 `/static/player/` 对应静态缓存。若 OPcache 不检查时间戳，按原流程平滑重载 PHP-FPM。无需执行 SQL、Composer 或重装定时任务。未部署星河。

## 2026-12-27 · 修复光速等 AES-128 HLS 直连线路无法起播

### 播放与恢复

- `static/player/movie.js` 对普通视频文件沿用原生播放。HLS 和无后缀签名地址优先检查本地 hls.js 的 MSE 支持，避免浏览器返回 `maybe` 就跳过 hls.js。库不可用或恢复失败时，仅在支持原生 HLS 的浏览器上尝试一次原生播放。若此前未能启动 hls.js，原生失败后可再尝试一次加载库。
- 每次播放的致命媒体错误和网络错误各自动恢复一次。清单请求或解析失败时重新请求清单。切换播放方式、手动重试及离页时清理旧实例，忽略过期的错误回调和播放请求。自动尝试耗尽后显示“重新加载”。
- `movie.html` 引用 `movie.js?v=20261227-1`。原有 `dplayer/hls.min.js` 版本为 0.9.1，与线上文件的 SHA-256 一致，实测可播放该片源。保留本地库和原 CSP，不引入外部脚本。

### 验证与星河部署

- Node.js 22 下 `node --check static/player/movie.js`、`node --check scripts/tests/movie-player.js` 和 `node --test scripts/tests/movie-player.js` 通过。15 项回归覆盖播放优先级、无 MSE 降级、文件直连、双向回退、重试上限、重复事件和旧实例隔离。无 MSE 场景使用模拟测试，未在 iOS 真机验证。
- Windows Chrome 159 在基线 `138c8b3` 上播放 `https://v.gsuus.com/play/dJ6ErYJd/index.m3u8`，原生路径取得清单、密钥及首片后报错 4，解码 0 帧。修复后通过本地播放器和真实跨源 AES-128 流播放，Chrome 跨过首片，约 12 秒解码 291 帧，Edge 159 约 2.5 秒解码 63 帧。两者均为 1792×1080，丢帧 0，无 CSP 违规。
- Chrome 模拟首次清单 404、脚本首次加载失败及播放中致命媒体错误，均能恢复。清单连续 404 时，hls.js 请求两次、原生请求一次后停止。在[《编个丈夫》光速线路](https://www.zglzh.com/player/125197/index_1_1.html)仅用浏览器本地替换上述两份播放器文件，直连验证约 4 秒解码 99 帧。未部署星河。
- 从 `138c8b3` 按[星河手册第一节](xinghe-vod-sources.md#1-备份拉取安装)的快进脚本发布即可，无需执行 SQL 或重装任务。若有静态缓存，刷新 `/static/player/movie.html` 和 `/static/player/movie.js`。用 Chrome 复测光速线路，核对新版脚本、本地 hls.js、`enc.key` 和 `gs.gszyi.com:999` 分片请求，确认画面与进度持续前进。

## 2026-12-26 · 老片域名批次修复与四站独立采集

### 发布与使用

- 从 `a338298` 升级按[星河操作手册](xinghe-vod-sources.md)执行。优先预演并修复老片，再探测、补采和启用 Crontab。保留生产 `timming.php`、`bind.php`、`maccms.php` 和播放器配置。拉取本身不会写库或接管定时任务。
- `scripts/replace-source-domains.php` 合并暴风、量子 macrep，非凡播放和图片 TXT，42 条内置历史及本地扩展。逐字段收敛链式迁移，仅替换 URL 完整主机。预演输出每条规则的行数、地址次数和脱敏样本。支持锁定预演指纹、离线运行、只读巡检、原值比对审计、逐条回滚和 Redis 定向刷新。
- `scripts/sync-vod-collect.php` 直接分站拉取分页 API，支持代理、备用、IP 版本、退避、24 小时探测和指定窗口补采。复用 MacCMS 查重、补线、分类与 `f006f0a` 评分及人气保护。CLI 限时本地化白名单海报，关闭外部自动打标签。入库回传变更 ID，部分站点失败也会刷新已写数据。静态首页复用本机 HTTPS 的 `bb`。刷新中断可用 `--refresh-only` 补偿。
- 站外脚本共享文件锁，复用校对、热榜、长尾词的数据库锁。`install-collect.sh --enable-cron` 备份并安装当前用户任务，写入接管标记。未指定任务名称的访客轮询仅跳过四站视频采集，`--disable-cron` 可撤销。采集写入按常规数据库备份恢复，域名批次回滚只处理域名变更。

### 本地验证

- Windows，PHP 7.4.3 和 8.2.35 各完成 49 个文件语法检查、22 组回归。隔离 MySQL 5.7.26 验证预演无 DDL、无状态目录、无缓存操作，104 行跨页扫描，多字段审计、重复执行、人工冲突、回滚、刷新中断补偿、单站超时后其余站继续、光速单线路补为四路及假分防护。7.4 本机 ini 存在 Redis 扩展重复加载警告。
- PHP 7.4 连接隔离 Redis 3.0.504，实测域名模式删除 1,206 个目标键，复跑删除 0 个，采集模式再清 5 个聚合键，保留 15 个非目标键。PHP 8.2 使用模拟缓存验证。首页 `bb` 沿用模拟响应与真实临时文件检查。Git Bash 验证安装、保留配置、锁竞争、失败报警、重复接管及撤销，使用临时目录和模拟 crontab、flock、install、PHP。
- 真实联网验证四份公告合计 42 条，与内置规则一致。四站 24 小时首屏探测通过，暴风、非凡、量子在本机主接口超时后走备用，光速直连。隔离库先跑 1 小时，再跑 6 小时，后一次共 9 页 147 条，49 个影片 ID 变更。使用测试分类并关闭真实海报下载，数量仅代表当次窗口。未连接星河数据库、部署生产任务或验证线上媒体分片。

## 2026-12-26 · 电影长尾词独立页、三种 XML 收录和星河首页回源修复

### 功能及升级

- 新增 `/kw/<slug>.html`。前台初始化时单独注册 ThinkPHP 路由，沿用已有 40 位 slug 和 Nginx 非文件转发。保留后台维护的 `application/route.php`、线上专用 `maccms.php` 和 `robots.txt`。启用词及公开可播影片返回 200，过期词且影片仍发布时 301 到影片详情，下架、删除、缺表或无词时 404。状态判断先于整页缓存。
- 海螺首页和详情入口改为独立页。按观看、信息及组合意图区分 TDK、引导与正文，包含自指 canonical、影片资料、来源明确的评分、有效播放入口、最多 12 部附推荐理由的电影及相关词。热榜与前台共用播放源检查，站点地图和推荐遵守游客权限。RSS、百度和 Google XML 只新增有效词。修复 PHP 8 渲染公共导航、首页和详情时的未定义常量。
- 长尾页缓存按路径、站点和终端区分。Redis 按配置前缀、站点标识、域名及键类型匹配首页、详情、长尾页和三类 XML。`bb` 经 `CURLOPT_RESOLVE` 直连 `127.0.0.1:443`，保留原域名、SNI 和 TLS 双重校验，失败时记录简短 cURL 原因。
- [升级与验收手册](movie-longtail.md) 第 5、6 节包含部署和核验命令。从 `ec68e80` 升级无需 SQL 变更、重装定时任务或重写现有 96 条词。清理编译模板后使用原站外任务执行一次 `--refresh-only`，核对待刷新批次与首页时间。若已有静态 XML 或边缘缓存，另行重新生成或刷新。

### 本地验证

- PHP 7.4.3、8.2.35 各完成 39 个文件语法检查和 16 组回归。覆盖路由开关、原详情和播放规则、控制器、带缓存的 200/301/404、无表降级、游客限制、播放序号、三种意图、XML 解析、无热榜推荐、Redis 隔离及 cURL 参数、HTTP 0 和错误脱敏。回归还包含校对、热榜、词池、回滚、评分和采集。中途有一次原热榜测试在回滚预览时遇到 MySQL 互斥锁占用，完整重跑两版均通过。
- 在隔离 MySQL 数据与完整海螺模板下，以两版 PHP-CGI 验证首页、详情、三种意图页及三份 XML。另用离线浏览器检查 320–1366 像素布局。隔离 Redis 实测删除 1,211 个目标键，保留全部 11 个非目标键，含同标识其他域名和采集断点。再次运行删除 0 个。
- 本机 Nginx 配置检查通过，环境限制了启动本地服务，响应头和渲染结果通过 PHP-CGI 验证。首页重建测试使用真实 cURL 参数及模拟响应和本地临时文件。未请求生产 `bb`、部署星河或修改生产数据。

## 2026-12-26 · 当前热门电影长尾词、海螺详情内链与定时刷新

### 功能和上线影响

- [六步实施及验收手册](movie-longtail.md) 包含数据流图、[建表 SQL](sql/2026-12-26-movie-longtail.sql)、词池策略、模板片段、星河站外脚本、Crontab、试跑和回滚命令。新增 `scripts/sync-movie-longtail.php`，沿用元数据工具的数据库配置、互斥锁、待审报告及热榜播放源检查。优先选取周榜或综合热榜命中的已发布可播电影，再按有效点击补充当年及上年、近 30 天内上映或更新的影片。未改动影片表结构或原有热度、评分数据。
- 启用词池默认 96 词、每片 6–8 词，可将单片上限调至 12。过滤风险词，按资料证据选用版本、价格与评分词。外部 Suggest 默认关闭，启用后有超时、限速和失败回退。增量写入独立 InnoDB 表，未入选词下线。与现有审计表一起提交，回滚校验整批快照。预览不建表、不落盘、不写入、不刷新。
- 海螺首页最多展示 6 部电影，详情 keywords 最多 4 项，片内导航最多 3 条。按主题设置链接实际内容区域，空表或缺表时沿用原有展示。沿用电影详情路由、canonical、robots 和 RSS，未增加搜索结果或 API 内链。
- 安装站外脚本后建议 `35 */6 * * *` 调度。数据库提交后按站点标识扫描 Redis，保留采集断点。静态模式触发 `bb` 并检查返回及首页文件，失败保留待刷新状态。上线前核对生产 `cache_type`、`cache_flag`、`view.index` 及 `bb` 的开关与参数，首次先执行 `--dry-run`。

### 验证结果

- Windows，PHP 7.4.3 和 8.2.35 均通过 30 个 PHP 文件语法检查。新增 `movie-keywords.php`（60 项）、`movie-longtail.php`、`longtail-frontend.php`、`longtail-refresh.php` 通过。旧版 API、封面、匹配、元数据与热榜测试通过。PHP 7.4 另通过采集和有榜、空榜、无信号表三组前台评分回归。本机 7.4 启动时已有 Redis 扩展重复加载警告。
- MySQL 5.7.26 隔离测试库使用 MyISAM 影片表，验证首次预览无 DDL 或文件、30 天边界、父子分类、无效源、外部失败回退、并发锁片、96 词上限、掉榜下线和重新激活。强制审计失败时整批撤销，提交后刷新失败可在零变更重跑时补偿。模拟人工改动会阻止整批回滚，倒序撤回可逐字段恢复到空表。
- 完整首页与详情页模板编译通过。局部渲染验证转义、没有表、空表、禁用模块、静态与伪静态链接。Chrome 离线检查 320–1366 像素宽度下的浅深色长尾模块，长词换行无横向溢出。模拟 100,011 条影片和 20,009 条长尾词，97 条启用，查询计划命中 `home_order` 和 `detail_order`，各 100 次本机热查询平均约为 2.36 ms 和 0.86 ms，仅作本机参考。
- 隔离 Redis 3.0.504 实测删除 1,203 个目标键，保留 4 个非目标键，复跑删除 0 个。调度脚本通过 Bash 语法检查。外部 Suggest、首页重建和脚本锁冲突用模拟验证，未实测 Linux 并发。未连接星河生产库、执行线上静态化或安装生产任务。

## 2026-12-26 · 热榜补齐 TMDB 横图、保护空轮播并同步可信评分

星河反馈 `f006f0a` 在有效热榜命中 29 部、推荐 16 部时仍为 `slides: 0`。抽查的 `vod_pic_slide` 为空，184×229 至 439×552 的竖版海报未达原尺寸门槛。本次保留门槛，补充横图来源，并改变空结果时的下架行为。

### 选片、补图与回滚

- 热榜原本已用本轮 TMDB 分参与筛选。本次将唯一高置信匹配且 `vote_count >= 20` 的有效 `vote_average` 四舍五入至一位小数，独立审计并写入 `mac_vod_signal.tmdb_score`，无需等待元数据校对。门槛依次采用有效的库内豆瓣分、已核验的豆瓣热门分、本轮可信 TMDB 分。详情缺项可回退同类型、同 ID 的完整榜单评分和票数，详情明确低票时不回退。低票、缺分或掉榜不会清除旧可信分，旧分不代替本轮门槛。热榜不改 `vod_score` 和豆瓣字段。
- 仅为符合年份、热度和评分条件且仍有轮播名额的影片补图。优先复用合格横版 `vod_pic_slide`，否则按已匹配的 TMDB 详情或同一作品榜单的 `backdrop_path` 请求 [w1280 图片](https://developer.themoviedb.org/docs/image-basics)。仅接受单个图片文件名，沿用 `TMDB_PROXY`、`TMDB_IP_VERSION` 和 `--rate`，校验 HTTPS 证书、禁止跳转，不发送 API 密钥、令牌或查询参数。单张图连接超时 4 秒、总超时 10 秒，失败记入待审并继续选片。只有轮播字段为空时，才按海螺规则回退到合格海报。
- 下载时限制 3 MiB，并校验响应类型、实际格式、完整性、横向尺寸和像素上限。文件扩展名取自图片内容。实写在现有 `upload/vod/` 内用临时文件原子发布，按内容散列命名。Linux 新图沿用目录属主和组，权限为 `0644`。目录须可写且不能是符号链接，建议使用站点用户执行。使用远程附件模式时，确认 CDN 能回源到该目录。
- `vod_pic_slide` 写入本地相对路径，和 `vod_level` 的变动同条更新、同条审计，不改 `vod_pic`。按下文热榜批号回滚可恢复原图路径、推荐级别、热度和评分。遇人工改图时记录冲突。回滚不删除可能被其他影片引用的图片，写库前中断也可能留下可复用文件。
- **有效热榜的合格轮播为 0 时，默认保留原 9 级。** 掉榜的旧轮播不清退，仍在榜的旧轮播不降到 1 级，也不占 25 个推荐名额。摘要含 `warning`，待审记录为 `no_eligible_slides`。只有显式使用 `--allow-empty-slides` 才允许此时下架全部未锁定的旧轮播。该开关不能绕过外部空榜、榜单接口异常或周榜无有效命中的保护。

### 星河部署预览

在站点根目录加载下文环境配置后执行。默认图片域名独立于 API 域名，`--check-api` 只测电影周榜。自建图片反代可按需调整 `TMDB_IMAGE_BASE_URL`，基址不含尺寸，无需把专用图片域名加入 `RANK_IMAGE_HOSTS`。

```bash
"$PHP" scripts/sync-hot-rankings.php --check-api
"$PHP" scripts/sync-hot-rankings.php --pages=2 --dry-run
```

热榜预览会实际请求需要补齐的图片，在内存校验并显示拟写路径。待审以 `review` 行输出，`state_dir` 为 `null`，不写文件、不建表、不写库。实写时待审仍写入站外的 `批号.review.jsonl`。核对 `slides`（本轮合格数）、`backdrops`（补图条数）、`preserved_slides`（受保护的未锁定旧轮播数）与 `recommended`。遇 `backdrop_failed` 查看具体下载、图片或权限错误，`no_usable_slide` 表示现有图片不合格且无匹配横图路径。预览通过后按下文命令实写，重建首页并核对图片实际可访问。

### 本地回归

- Windows、PHP 7.4.3 / 8.2.35、MySQL 5.7.26 隔离测试库。两版 PHP 均通过 16 个脚本语法检查及 `scripts/tests/` 下的 `api.php`、`cover.php`（37 项）、`matcher.php`（107 项）、`metadata.php`。PHP 7.4 另通过采集及外部信号、空榜、无信号表三种前台回归。清理、回滚、连通性检查与清空开关混用均被拒绝。
- 固定接口样本在未校对、无信号表时验证 19/20 票边界、豆瓣优先、空图与非空坏图替换。首次实写 `slides=2`、`backdrops=2`，再次执行无下载、`changes=0`。模拟图片 404 和尺寸不足时 `slides=0`、`preserved_slides=2`、`recommended=1`，显式开关才允许清退或降级。验证预览不落盘、人工改图冲突、按批回滚和不误删缓存。
- 本次未连接星河生产库、未测试线上图床或执行部署。Windows 本地测试未覆盖 Linux 实际属主切换。

## 2026-12-26 · 影片元数据校对、可信评分与外部热榜

### 上线影响

- 本次提交代码和本地验证结果。124,225 条是站方提供的线上基线。本次未连接生产库，未执行线上清洗、静态化或宝塔计划任务。
- 视频定时任务、后台采集和接收共用 `Collect::vod_data`。原配置为随机点击与顶踩 1–1000、随机评分开启，随机评分代码实际产生 1–10 的整数，仅凭这段代码不能解释全部小数异常。新片忽略采集端的点击、时间、顶踩、评分、投票统计和推荐位，保留格式合法的豆瓣 ID 作线索。旧开关即使仍为 1 也不会执行。二次采集停用 `uprule` 的 e/f/g/h/i/k/r，保留导演、主演、年份、地区、语言、正文、短简介和评分。播放、集数等仍按原采集配置更新。默认按片名及主演或导演查重，校对导致译名变化时只允许同名、同分类、相同豆瓣 ID 且版本、年份、语言不冲突的唯一记录回退匹配。
- 部署脚本保护站点的 `application/extra/maccms.php`，本次未改该文件。部署后后台保存一次“采集参数”会将视频随机开关及范围写为 0，移除已停用的更新项。不要使用单片编辑页和批量管理中的手动随机生成功能。文章、演员等模块的采集未变。
- 海螺列表、详情、播放、排行、专题、静态生成及评分接口优先采用有效的 `vod_douban_score`，其次采用本工具核验的 TMDB 分。没有可信分时卡片隐藏分数，详情显示“暂无评分”。旧 `vod_score`、投票人数和总分不作为公开评分依据。站内投票只累计票数和总分。原有豆瓣分仍是站方已有数据，未逐条经过在线复核。
- 上线前备份数据库、站点配置和静态页。沿用下文宝塔部署流程，继续禁止 HTTP 访问 `scripts/`、`docs/` 和私有配置。先清理模板编译缓存，重新生成首页、WAP、详情/播放页、专题及静态榜单，刷新反代和 CDN。同步或回滚后也要重建受影响的静态页。动态页和列表缓存按站点 TTL 过期。不需要清空整个 Redis。

### CLI 配置

使用 PHP CLI 7.4 或兼容版本，启用 pdo_mysql、mbstring、curl、json 和有效 CA 证书。建议启用 GD 复核封面。数据库沿用 `application/database.php`、`application/database.local.php` 与 `MACCMS_DB_*`，先确认目标库、端口和前缀。若填写 DSN，实际选库必须与 `MACCMS_DB_DATABASE` 一致。首次写入需要在目标库建两张 InnoDB 表，默认名为 `mac_vod_audit` 和 `mac_vod_signal`，不更改 `mac_vod` 的表结构或引擎。站点的数据库用户须可读信号表。

宝塔 Shell 任务使用同一系统用户和站点 PHP CLI。将变量放入 Web 根目录之外、仅任务用户可读的文件，例如 `/www/private/zglzh/metadata.env`，权限 600。不要把凭据写进 Git、命令参数或运行日志。下列占位符需按实际环境替换。

```bash
export TMDB_READ_ACCESS_TOKEN='替换为只读令牌'
# 没有令牌时删除上一行，使用下面一行
# export TMDB_API_KEY='替换为 v3 密钥'
export TMDB_BASE_URL='https://api.themoviedb.org/3'
# export TMDB_BASE_URL='https://自有可信域名/3'
# export TMDB_IMAGE_BASE_URL='https://image.tmdb.org/t/p'
# export TMDB_PROXY='socks5://127.0.0.1:1080'
export TMDB_IP_VERSION=4
export VOD_STATE_DIR='/www/private/zglzh/metadata'
# export RANK_IMAGE_HOSTS='img.example.com,cdn.example.com'
# export DOUBAN_BASE_URL='https://授权网关域名/v1'
# export DOUBAN_ACCESS_TOKEN='替换为网关令牌'
```

- [TMDB v3 鉴权](https://developer.themoviedb.org/docs/authentication-application)优先使用 Bearer，只在令牌为空时发送 `api_key`。数据接口返回 401/403 立即中止。TMDB 数据接口请求带 `language=zh-CN`。`TMDB_BASE_URL` 应填到 v3 根路径，Worker 需透传路径、查询参数、Authorization 和状态码。只允许可信 HTTPS 地址，禁用重定向。支持 `http://`、`https://`、`socks5://`、`socks5h://` 代理。默认直连并强制 IPv4，`TMDB_IP_VERSION` 也接受 `6` 或 `auto`。代理远程解析目标时，目标 IP 版本由代理决定。密钥模式注意在自建反代屏蔽 URL 查询日志。上线前核对 [TMDB 的使用与署名要求](https://developer.themoviedb.org/docs/faq)。
- `--rate` 默认每秒 2 次，支持整数 1–10 或 0.1–0.9。网络错误、[429](https://developer.themoviedb.org/docs/rate-limiting) 和 5xx 最多重试三次，指数退避并遵守 Retry-After，超过 120 秒停止留待下次续跑。接口异常不会推进失败影片的断点。
- 未配置豆瓣网关时不请求豆瓣。可选的 `DOUBAN_BASE_URL` 是站方授权数据适配器，需支持 `GET /subject/{现有vod_douban_id}` 和 `GET /hot`。前者返回一条记录，404 表示缺失，后者按热度降序返回 `{"results":[... ]}`。单条结构示例为 `{"id":1234567,"media_type":"tv","title":"示例剧","year":2026,"season":2,"actors":["演员甲"],"directors":["导演乙"],"genres":[16],"score":8.2,"overview":"简介","chinese":true}`。电影用 `movie`，无季号可省略，类型用 TMDB 数字编号。两个来源的凭据和代理隔离。豆瓣两次请求至少相隔 2 秒，重试退避 4、8、16 秒。仅按原豆瓣 ID 核对资料，绝不把 TMDB ID 或分数填进豆瓣字段。

### 首次全量、断点和回滚

```bash
cd /www/wwwroot/www.zglzh.com
. /www/private/zglzh/metadata.env
PHP=/www/server/php/74/bin/php
# 仅请求 TMDB 电影周榜，验证凭据、反代与网络，不连接数据库
"$PHP" scripts/sync-hot-rankings.php --check-api
"$PHP" scripts/proofread-metadata.php --scope=hot --limit=20 --rate=2 --dry-run
"$PHP" scripts/proofread-metadata.php --scope=recent --limit=20 --dry-run
"$PHP" scripts/sync-hot-rankings.php --cleanup-only --dry-run
"$PHP" scripts/sync-hot-rankings.php --pages=2 --dry-run

# 核对预览后首次全量。all 已含 hot 和 recent，按优先级去重
"$PHP" scripts/proofread-metadata.php --scope=all --limit=500 --rate=2
# 抄录首次实写输出首行 batch_id，每次用同一个批号续跑，直到 position 等于 total
BATCH='替换为首次实写批号'
"$PHP" scripts/proofread-metadata.php --resume="$BATCH" --limit=500 --rate=2

# 可先独立清理异常周月计数，无需 API 凭据。正常热榜同步也包含清理
"$PHP" scripts/sync-hot-rankings.php --cleanup-only
"$PHP" scripts/sync-hot-rankings.php --pages=2 --rate=2
```

- `hot` 从已发布推荐位、最新 100 条、首页四大分类各 25 条、已同步的外部热榜及站内总/周/月榜各前 2,000 条取并集。`recent` 为已发布的 2024–2026 年影片。`all` 在上述两层之后遍历全部剩余 ID，优先异常年份、0/1 分、缺主演或简介，组内按 `vod_id` 升序。一次冻结 ID 队列，每次读取 50 条以内，逐片保存进度。默认范围 hot、上限 100，`--limit` 计处理行数，`changes` 计实际变动的审计条目数。锁片和消失的记录跳过并记录。
- 校对断点保存在输出的 `state_dir`（默认用户目录下 `.zglzh`，按库和前缀隔离），包含 `批号.queue.json`、`批号.state.json`，有待审项时另有 `批号.review.jsonl`。校对预览不建表、不写数据库，会输出字段差异并单独保存断点。预览续跑须仍带 `--dry-run`。实写请新建批次。批次完成后新采集的 ID 要新开批次才会纳入。报告和日志需留在站外。
- [电影搜索](https://developer.themoviedb.org/reference/search-movie)和[剧集搜索](https://developer.themoviedb.org/reference/search-tv)清洗语言、清晰度、全集等后缀，保留续集数字，分季作品另取[当季资料](https://developer.themoviedb.org/reference/tv-season-details)。片名一致 50 分，类型 15 分，同年 25 分或相邻年 10 分，主演交集 1 人 15 分、至少 2 人 25 分，同豆瓣 ID 30 分。门槛 90，超过 ±1 年、演员冲突、类型/季号冲突、同名近年多版本、未排除的多页结果、来源矛盾都转人工。动漫和综艺还检查类型编号。
- 高置信命中才对齐年份和评分，优先有效豆瓣分，否则采用至少 20 票的 TMDB 分。地区、语言、导演、主演、简介与正文只补空缺和明确占位值。保留现有英文别名、豆瓣 ID 和封面。播放源、播放/下载 URL、主键、投票统计、添加及更新时间均不在 CLI 可写字段内。
- 同库同前缀使用 MySQL 命名锁，避免全量、热榜及回滚重叠。安装表为 MyISAM，无法依靠一次事务撤销整批。每项先在独立审计表写入 `prepared` 前后快照与来源，再按原值条件更新并确认 `applied`。异常中断需检查该批状态，已落库的 `prepared` 也可回滚。冲突不强制覆盖，记录待审。正常退出码 0，异常为 1，有并发冲突为 2。

```bash
# 用对应实写批号，多个批次按从新到旧的顺序操作，回滚无需 API 凭据
"$PHP" scripts/proofread-metadata.php --rollback="$BATCH" --dry-run
"$PHP" scripts/proofread-metadata.php --rollback="$BATCH"
RANK_BATCH='替换为热榜实写批号'
"$PHP" scripts/sync-hot-rankings.php --rollback="$RANK_BATCH" --dry-run
"$PHP" scripts/sync-hot-rankings.php --rollback="$RANK_BATCH"
```

回滚按审计倒序执行，当前值须与批次写入值一致，遇后续人工修改或新增点击会跳过相应冲突条目。回滚本身也有新批号和快照，成功还原的原条目标记为 `undone`，重复回滚不碰后续同值更新。已回滚的校对批次不能继续跑，须新建。保留审计表及独立数据库备份。

### 热度规则与宝塔任务

- 站内总访问、日访问和最后访问时间保持原样。仅将大于总访问的周/月计数，或从未记录访问时间且在 1–1000 内的周/月计数归零。不能仅凭 900–999 就认定为假。月榜按本月有效访问，周榜无外部信号时按本周有效访问，沿用 CMS 周日零点起算。站内累计仍含无法从现有数据可靠区分的历史基数。
- 拉取 [电影周趋势](https://developer.themoviedb.org/reference/trending-movies)、[剧集周趋势](https://developer.themoviedb.org/reference/trending-tv)和 [电影](https://developer.themoviedb.org/reference/movie-popular-list)、[剧集](https://developer.themoviedb.org/reference/tv-series-popular-list) Popular。趋势取首屏，`--pages` 为 Popular 各自页数，默认 2，最多 10。只接受库内已发布、未锁、无版权限制、启用播放器有对应 HTTP(S) 有效路径、唯一高置信命中的影片。播放地址做结构校验，不发起实际播放请求。外部空榜、数据请求失败或周榜无可用匹配时中止，保留旧榜。
- 周热度以 10000 除以名次平方根，华语加权 1.25，豆瓣热门再乘 0.8 后叠加。最热综合分为周热度 65% 加 Popular 35%。独立信号表的 `rank_week`、`rank_popular` 分别供周榜和按最热排序使用，热度独立展示，不累加到访问次数。未上榜作品仍可通过分页筛选。掉榜权重清零。
- 只接管未锁定的 1、9 级，保留人工 2–8 级。仅当年和上年影片参与推荐，轮播最多 9 条，要求周热度至少 2000、评分至少 7。已有图片只读 `upload/` 本地图和 `RANK_IMAGE_HOSTS` 中逐个列明的 HTTPS 公网图床，禁止重定向。JPEG/PNG/WebP 需 12 KiB–3 MiB，短边至少 360、长边至少 600、长宽比不超过 2.5、最多 800 万像素。1 级最多 25 条，要求评分至少 6 且有海报地址。TMDB 横图补齐和空结果保护见上文，默认保留旧轮播直至有合格替换。
- 宝塔建议每 6 小时同步热榜一次。首次全量按每 15–30 分钟续跑 500 条起步，根据实测耗时调整，避开热榜、采集和静态化。全量完成后每天低峰新开 hot、每周新开 recent，分别按批号续跑至结束，避免每次只处理队首。每月或季度评估是否重跑 all。每次任务先执行上方 `cd`、加载环境和指定 PHP 路径。检查退出码、最近成功时间、命中数和待审报告，定期归档过期断点。任务未自动安装。

### 本地验证

- Windows，PHP 7.4.3 / 8.2.35，MySQL 5.7.26。用安装 SQL 创建隔离的 MyISAM 影片表，审计和信号为 InnoDB。固定接口样本实测预览无 DDL/写库，分批校对新增 10 个变更，热榜新增 7 个变更，两个脚本原样重跑均为 0。验证 401 停止与断点恢复、异名冲突、无效播放地址、空榜保留、字段白名单、人工并发保护、中断后 prepared、回滚逐字段一致、旧回滚不影响新批次。另从 CLI 直接验证独立清理、幂等和回滚。
- 另用 124,225 条本地合成数据，在 128 MB PHP 内存限制下建立全量预览队列，先处理 3 条再续跑至 7 条。该规模测试验证选片与断点，未执行 12 万次外部请求。当前环境无 TMDB 凭据，本机 PHP 无凭据直连电影周榜的 IPv4 探测在 5 秒后超时（cURL 28）。鉴权、Worker 路径、代理、分季资料、豆瓣、退避和远程封面使用固定样本测试，生产环境需先运行 `--check-api`。
- 复测命令如下。指定仅供测试的本机库，名称含 `test`。采集和前台使用 PHP 7.4，工具测试还覆盖 PHP 8.2。

```bash
export MACCMS_DB_HOSTNAME=127.0.0.1 MACCMS_DB_DATABASE=zglzh_test
php scripts/tests/collect.php
php scripts/tests/public-scores.php
php scripts/tests/public-scores.php --empty-rank
php scripts/tests/public-scores.php --without-signals
php scripts/tests/matcher.php
php scripts/tests/cover.php
php scripts/tests/api.php
php scripts/tests/metadata.php
```

## 2026-12-26 · 收紧后台入口，修复搜索并发、海螺公共模板和排行榜

### 代码改动与排查结论

- **后台入口**　删除根目录 `admin.php`，保留 `zglzh-backend.php`。安装完成跳转使用新入口，海螺快捷菜单改用相对后台路由 `conch/theme`。部署脚本拒绝仍含默认入口的发布版本，更新后检查是否有残留文件。原 `说明文档/` 归入 `docs/说明文档/`，移除旧 Nginx 示例，统一维护根目录 [nginx.htaccess](../nginx.htaccess)。文档仍在站点目录内，必须同步启用下方访问限制。
- **搜索并发**　当 `vod_search_optimise` 包含 `frontend` 时，同一关键词、同一字段的请求可能同时查不到缓存，再分别插入同一 `search_key`。测试库复现 MySQL 1062，错误页按 LF 计正好 7,240 B。改为原子插入或累加命中数，保留采集追加的影片。海螺搜索页的分页和结果列表共用一次查询。并发冷编译还复现过残缺的 200 页面，ThinkPHP 现在先写同目录临时文件，再原子替换编译模板。Windows 文件占用时只复用通过依赖和时效检查的缓存。
- **响应码**　原 `search_timespan` 按会话检查首页搜索，无法解释多个独立会话同时报错。现在超频返回 429 和剩余 `Retry-After`，拒绝请求不重置等待时间，翻页仍放行。关闭搜索返回 403。视频搜索及其 AJAX 请求在控制器初始化或查询、渲染时发生未处理的服务异常，返回 503 和 `Retry-After: 30`。错误响应不缓存，普通请求显示独立提示页，AJAX 返回 JSON。新增 PHP 日志 `[vodsearch]` 记录异常类型、错误码、文件和行号。
- **关键词**　原初始化逻辑将空配置强制设为 10 个字符，`Maria Rosaria Russo` 因此变成 `Maria Rosa`。现在 `search_len` 留空或非正数时，`wd/name/actor/director` 默认 64 个 UTF-8 字符，其余原受限字段维持 10 个。后台设置的正整数仍优先，简繁体说明已同步。
- **规范网址与资源**　公共头部统一输出 `https://www.zglzh.com` 下的[绝对规范网址](https://developers.google.com/search/docs/crawling-indexing/consolidate-duplicate-urls)，保留路径中的分类、页码、集数和榜单有效 `tid`，去掉跟踪参数。生成静态页使用公开输出路径，桌面与 WAP 首页均指向 `/`。原主题缺少 `info.ini`，改以五个核心 CSS/JS 中最新的文件修改时间作为版本号。根目录 `favicon.ico` 从现有 PNG 转换，含 16、32、48、64、128 像素五档。`robots.txt` 对通用爬虫禁止抓取 `/vodsearch/` 和 `/api.php/`，保留原单独禁抓规则和站点地图。[抓取规则](https://developers.google.com/search/docs/crawling-indexing/robots/intro)仅约束遵守规则的爬虫，访问控制仍由服务器执行。
- **排行榜**　总榜、月榜、周榜共用模板，分类切换改为链接请求。每次只渲染当前榜单，保留主题配置的条数和降序排名。精简至 18 个查询字段，列表缓存按字段集合隔离，整页缓存沿用含 `tid` 的键。公共模板更新后统一更换页面缓存版本。
- **封面与页脚**　核对时《枪神国语》图片返回 200，可解码为 270×345 JPEG。旧懒加载连续遇到横向离屏卡片后可能跳过可见项，也缺少失败处理。现用 `IntersectionObserver` 按可见性加载，旧浏览器直接加载，空地址、站点根地址、加载失败及 1×1 图使用主题 `load.gif`。修正详情背景、动态文章和历史记录的加载。两处版权文字均改为 `All rights reserved.`，隐藏未配置的自定义链接和空邮箱，保留统计代码。使用 `IE=edge` 并解除视口缩放限制。

### 上线步骤（宝塔 / Nginx）

1. **先备份并封闭旧入口。** 备份站点、私有配置、宝塔站点配置与伪静态文件到 Web 根目录外。编辑 `/www/server/panel/vhost/rewrite/www.zglzh.com.conf`，删除 `rewrite ^/admin.php(.*)$ /zglzh-backend.php?s=$1 last;`。将 [nginx.htaccess](../nginx.htaccess) 合并到该站点，保留现有 PHP 处理配置，不要重复定义 `location /`。在 `server` 级其他重写前添加下方规则，确保 PHP、静态扩展名和中文路径都被覆盖。Nginx 会先执行 [server 级重写指令](https://nginx.org/en/docs/http/ngx_http_rewrite_module.html)。执行 `nginx -t` 通过再重载，先确认新入口登录和子路径可用。

   ```nginx
   if ($uri ~* ^/(admin\.php|AGENTS\.md|nginx\.htaccess|docs|scripts|说明文档)(/|$)) {
       return 404;
   }
   ```

2. **从站点根目录更新。** 执行下列命令。Git 移除受跟踪的默认入口。若线上 `admin.php` 有本地修改、未跟踪或由其他工具恢复，先核对并将需要保留的副本移出 Web 根目录，**删除线上 `admin.php`**，再重跑部署。若快捷菜单有本地定制，合并时将旧链接改为 `conch/theme`。确认宝塔规则已实际生效，仓库文件本身不会自动改写宝塔配置。

   ```bash
   (
     set -eo pipefail
     git fetch origin refs/heads/master:refs/remotes/origin/master
     git show origin/master:scripts/adopt-production-master.sh | bash
     test ! -e admin.php
     test ! -L admin.php
     test -f zglzh-backend.php
     if [ -d runtime/temp ]; then
       find runtime/temp -xdev -type f -name '*.php' -delete
     fi
   )
   ```

3. **核实搜索现场。** 仓库和 `1caa8b4` 快照均未开启前台搜索优化。须核对线上 `vod_search_optimise`、同秒请求的关键词和字段，并关联 Nginx、PHP-FPM 与 MySQL 日志里的 `SQLSTATE[23000]`、1062 及 `vod_search` 表。仅凭响应体大小不能锁定线上原因。若线上未开启该选项，继续查连接数、慢查询、锁等待及 `[vodsearch]` 日志。无需为本次修复启用此选项或执行 SQL。后台“搜索参数长度”若显式填了 10，请清空以采用分字段默认值。检查反向代理未将 429/503 缓存或替换为 500，遵守 `Retry-After`。
4. **域名与分类。** 若确认 `mob_status=0` 且不再单独维护 M 站，从主站解绑移动域名，在有对应证书的 `m.zglzh.com` 独立 HTTP/HTTPS 站点设置 `return 301 https://www.zglzh.com$request_uri;`，验证路径和参数保留、无循环。苹果 CMS 后台将“爱情片”的英文别名改成 `aiqingpian`，刷新分类缓存，检查 `/vodtype/aiqingpian.html`。为已收录的旧中文分类地址及分页设置对应 301。
5. **刷新页面。** 在后台重新生成首页、WAP 首页、地图和已静态化的内容页及标签页，刷新对应 CDN 缓存。榜单的 CDN / 反代缓存键要区分 `tid`，如使用静态标签页，需支持 `/index.php/label/rank.html?tid=1` 这类动态分类链接。若希望优先命中静态首页，先确认移动端无需 PHP 分流、采集后会重新生成首页并刷新缓存，再设置 `index index.html index.php index.htm;`。所有站点配置改动均须检查配置并重载。无需清空整个 Redis。
6. **定时采集。** 对照宝塔 WAF 命中记录、访问日志和任务执行时间，核实空 User-Agent 请求 `/api.php/timming/index` 的 444 原因。给原定时请求加上可识别的 UA，例如 `curl -fsS -A 'Zglzh-Scheduler/1.0' 'https://www.zglzh.com/api.php/timming/index'`，保留现有任务参数。也可改用已验证的本机 CLI 调用，或仅对该路径和固定任务来源 IP 放行。检查任务实际运行时间及采集结果，避免重复触发。
7. **验收。** 确认旧入口及子路径、内部文件、文档和脚本均返回 404，后台可登录，`/favicon.ico` 返回 200。抽查带跟踪参数的首页、分类第 2 页、播放页及榜单分类的唯一 canonical，测试长人名、限流和翻页，检查“荧幕热星”切换及失效图片占位。对比线上同条件下的未压缩响应字节数和耗时，观察搜索 5xx、429 与数据库负载。

### 验证结果

- 本地 PHP 7.0、7.4 语法检查及 `php scripts/check-search.php`、`php scripts/check-search.php --mysql` 通过。后者通过 `MACCMS_DB_*` 指定本地 MySQL 测试库，使用连接级临时表。离线测试有意触发一次 `[vodsearch] RuntimeException` 验证降级。
- PHP 7.4 CGI 与独立 MySQL 5.7 测试库模拟插入重叠。旧版 4 个不同 IP 同词冷查有 3 个 500。修复后 5 轮各 6 次冷查、6 次热查，60 次均为完整 200，每轮缓存仅 1 行，命中数从 6 累加到 12。关闭优化时 4 个并发请求正常。另验同会话和 AJAX 超频 429、翻页 200、关闭搜索 403、数据库断开和表不存在 503，降级正文无 SQL 或凭据。
- 在有影片数据的本地动态站点运行 `php scripts/check-rank.php http://127.0.0.1:端口`。PHP 7.4、MySQL 5.7 站点副本关闭页面和数据缓存，预热两次后新旧交替各测 7 次，总榜从 250 条降到每次 50 条，未压缩 HTML 从 688,254 B 降至 149,332 B（约 78%），总耗时中位数从 268 ms 降至 131 ms。三榜 15 组共 750 个影片链接、人气值和顺序一致。验证了分类回退、缓存开关、字段隔离及静态模式分类链接。这些数据仅代表本地对照。
- 实际渲染移动域名下的首页、详情、分类分页、中文路径、播放和榜单页，检查版本号、空链接、版权及 canonical。隔离生成桌面首页、WAP 首页、地图和榜单，分别验证空白邮箱、有联系方式和统计脚本。Chrome 复现旧版连续 22 个横向离屏项后漏加载，验证新版切换、轮播、历史记录、动态文章、空地址、404、非图片和 1×1 图。`node --check` 通过。
- 隔离 Nginx 配置通过 `nginx -t`，HTTP 验证拦截、首页优先级、入口与 API 的重写目标、M 站 301 和图标字节，五档图标均可解码。两个独立 Git 仓库验证了生产快照首切、既有 master 快进、重复部署和残留入口报错，原私有配置、生成首页及统计脚本保留。未修改生产宝塔、后台数据或线上定时任务。

## 2026-12-02 · 数据库凭据改为站点私有配置

应用和安装器通过 `application/database.php` 读取数据库配置。仓库只提供加载器及空凭据样例。已有安装可把原有完整配置保存在 `application/database.local.php`，该文件受 Git 忽略。新站也可以复制 [database.example.php](../application/database.example.php) 为同目录下的 `database.local.php` 并填写连接信息。请按 PHP 工作进程的身份限制文件读取权限。

服务进程的环境变量按字段覆盖私有文件，未设置的字段依次使用私有文件和加载器默认值。支持 `MACCMS_DB_HOSTNAME`、`MACCMS_DB_HOSTPORT`、`MACCMS_DB_DATABASE`、`MACCMS_DB_USERNAME`、`MACCMS_DB_PASSWORD`、`MACCMS_DB_PREFIX`、`MACCMS_DB_CHARSET`、`MACCMS_DB_DSN`。显式空值同样会覆盖文件值。使用 PHP-FPM 时应将所需变量传入运行站点的进程。使用安装向导时，带库名的 DSN 应指向已经存在且与安装设置一致的数据库。

### 已有站点升级

先备份当前站点配置，再使用下面的命令从站点根目录运行新版本的部署脚本。脚本为旧站保留当时实际使用的数据库配置，把它作为私有文件供新加载器读取。私有文件已存在且与旧配置不一致时，脚本会停止并保留两份文件，供站长核对。

```bash
git fetch origin refs/heads/master:refs/remotes/origin/master &&
  (set -o pipefail; git show origin/master:scripts/adopt-production-master.sh | bash)
```

通过其他方式更新代码时，请在覆盖旧版 `application/database.php` **之前**把它保存在站点的 `application/database.local.php`。更新后用实际运行站点的 PHP 环境测试数据库连接。此前提交的口令仍存在于 Git 历史中。若旧口令仍有效，请协调使用该账号的应用后在数据库中轮换，并更新各自的私有配置。

### 验证

- 本地同步后核对了私有配置与同步前原件的完整字节，并通过 ThinkPHP 使用原连接执行只读查询、读取已有分类。
- PHP 7.0 和 7.4 使用合成数据验证了默认值、完整旧配置、自定义表前缀和连接参数、环境变量覆盖、空值及特殊字符，并通过 ThinkPHP 配置读取。
- 安装器测试覆盖首次写入、保护加载器、环境变量口令未写入站点文件、有效连接发生变化时要求重新测试，以及临时文件清理。
- 在独立 MySQL 5.7 实例和站点副本上使用 PHP 7.4 完成 HTTP 安装，验证了环境变量冲突提示、26 张自定义前缀数据表和安装锁。
- 在隔离 Git 仓库中分别模拟线上快照首切和已有主线升级，核对了旧配置的完整字节、重复执行、配置冲突及引用更新失败后的回退和重试。

## 2026-12-02 · 修复线上明星作品、分类年份和播放器

- “荧幕热星”的标签和作品面板复用同一份演员列表。首页和演员详情按完整主演姓名查询，兼容中英文逗号、顿号、斜杠和竖线分隔的旧数据。没有匹配作品时显示空状态。
- 海螺主题的分类筛选页先读取当前分类或父分类的有效年份，再为已启用的非空列表补上缺失的 2026。原有年份、子分类继承和主题显示开关继续生效。本次前台更新无需执行 SQL。
- 六条直连线路（bfzym3u8、feifan、ffm3u8、gsm3u8、lzm3u8、wjm3u8）使用站内播放器，支持播放、进度、倍速、静音和下一集。显式开启解析的线路沿用站点配置。站点域名、线上线路配置和统计脚本均由站点维护。
- 首页、演员详情、视频筛选及播放相关的五个默认页面使用新版页面缓存键。其他页面沿用已有缓存。

### 线上更新

在站点根目录运行以下命令。脚本支持从线上快照或之前已部署的 master 快进，并会检查会被覆盖的本地改动。

```bash
(
  set -eo pipefail
  git fetch origin refs/heads/master:refs/remotes/origin/master
  git show origin/master:scripts/adopt-production-master.sh | bash
  if [ -d runtime/temp ]; then
    find runtime/temp -xdev -type f -name '*.php' -delete
  fi
)
```

随后登录苹果 CMS 后台，依次点击 **生成 → 生成首页** 和 **生成 → 生成WAP首页**，更新 `index.html` 与 `wap_index.html`。线上使用 CDN 缓存首页时，同步刷新对应地址。清除编译模板和重新生成首页都需要完成；全面清空 Redis 不属于此次更新步骤。

### 验证

- 从生产快照 `1caa8b4` 的静态 HTML 提取影片编号和名称后，与本地影片库逐条核对。桌面 110 条、移动 103 条均未找到对应标签演员的完整署名，复现了错配。更新后通过临时站点的 PHP-CGI 入口渲染两个首页，桌面 91/91 条、移动请求 143/143 条全部匹配。演员详情同时验证了仅一部作品和没有作品的情况。
- 电影、电视剧、综艺和科幻子分类的 2026 筛选链接均能选中；每页显示的 36 个影片编号在测试库中全部为 2026 年。在 PHP 7.0、7.4 上另外验证了旧名单补年、继承、已有 2026、空名单及主题开关。
- 离线 Chrome 使用实际媒体帧验证 MP4 及 HLS 播放、倍速和静音，另测试六条线路入口、下一集、错误重试以及既有解析线路。第三方片源的实时可用性需在实际线路上确认。
- 独立 Git 仓库验证了从比对分支和已有 master 更新、重复执行和冲突中止。上传文件、11 份线上配置、`static/js/tj.js` 以及原有静态首页均保留；后台生成操作才会替换静态首页。

## 2026-12-02 · 合并生产站点快照

本次合并以 `7e48eb1` 为主线，将线上快照 `1caa8b4` 纳入历史。保留站点 404 页面、百度验证文件、线上爬虫规则和站点地图地址，去除了重复的 MJ12bot 规则。保留主线的 2026 年分类数据、迁移 SQL、维护文档、安装入口、后台豆瓣接口和演员详情布局。线上配置差异见[快照记录](online-compare-20261202.md)。

后台保存站点设置时会重建 `static/js/tj.js`。现使用 JSON 编码写入多行 HTML，保留原有的 `document.write` 配置及线上统计标识。PHP 7.0、7.4 的离线测试覆盖了多行 HTML、引号、反斜线、空配置和已有脚本。生成结果通过 Node 语法检查，模拟浏览器写入时还原了原始统计片段。

根目录的 `index.html`、`wap_index.html` 和 `map.html` 由后台生成，现已从 Git 索引移除。忽略规则覆盖这些页面、上传内容、运行缓存、环境文件、数据库备份和根目录整站压缩包。Git 原已跟踪的配置文件及目录占位页仍受版本管理。

### 线上首次切换

从 `online-compare-20261202` 的 `1caa8b4` 首次切换时，在站点根目录执行以下命令。脚本将本站的本地分支切到 `master` 并设置上游。原快照分支可用于比对。

```bash
(
  set -eo pipefail
  git fetch origin refs/heads/master:refs/remotes/origin/master
  git show origin/master:scripts/adopt-production-master.sh | bash
)
```

脚本保留三份已生成的 HTML、上传文件、缺失的安装入口以及快照中记录的 11 个生产配置文件。

首次切换现在也跳过线上统计文件 `static/js/tj.js`。旧部署脚本为保留权限会创建硬链接，在 Linux 上此操作会改变原文件的 ctime，可能触发 Git 的 `not uptodate` 检查。新脚本将该路径排除在工作区更新之外，保留已有文件的内容和权限，文件缺失时也保持缺失。此前遇到该错误时，可以从站点根目录重跑上述命令，获取最新脚本。

模拟部署使用独立 Git 仓库。自定义且只读的统计脚本在首次切换及重复执行后保持内容、权限和文件标识；统计文件缺失时也能成功切换。向待更新的 `index.php` 写入本地改动时，部署在原快照分支上停止，并保留改动。另已核对受保护文件的内容、新分支的上游、同名文件及暂存区已有修改等情况。

部署完成后，`git status --short` 仍可列出线上配置差异和 `D install.php`。后续提交请按路径暂存。更新生产分类年份需要单独核对实际数据库，步骤见下节。

## 2026-12-02 · 视频分类年份增加 2026

电影、电视剧、综艺和动漫的分类年份列表已加入 2026。子分类继续继承父分类的年份。动漫沿用主题设置，默认隐藏年份栏。新安装站点的分类初始数据和后台默认视频年份也已加入 2026。

### 已安装站点

在站点数据库执行 [分类年份更新脚本](sql/2026-12-02-category-year.sql)，然后刷新分类数据缓存和分类筛选页缓存。脚本适用于 MySQL 5.7.8 及以上版本，表前缀默认为 `mac_`。使用其他前缀时，先将脚本中的 `mac_type` 改为实际分类表名。

### 本地验证

- 更新了 4 个主分类，26 个子分类继续继承。再次执行脚本时更新行数为 0。
- 在电影、电视剧、综艺和科幻片页面点击 2026，均正确选中。逐条核对了各页的 36 条结果，影片年份均为 2026。
- 用临时表导入安装数据，确认 4 个初始主分类以 2026 开头，11 个初始子分类保留继承设置。
