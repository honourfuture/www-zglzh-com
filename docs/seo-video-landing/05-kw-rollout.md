# 5　四类长尾词扩容、展示位与上线验收

本章是对[电影长尾词现行流程](../movie-longtail.md)的改造设计。批次预检已复用公开的 `canPublish()`、`filterPublicTypes()`、`MovieKeywords::blocked()`，原 `publicTypes()` 保留游客组读取逻辑。文中配额、开关、接口和监控阈值均为建议值。模板文件需要接线，线上任务仍按原参数运行。不要把 70 个候选标签直接当作已审核页面，也不要对当前 CLI 传入大于 100 的 `--top`。

## 5.1　先改读写边界，再加词

**最容易误下线旧词的操作是按四个频道各跑一轮同步。** [LongtailPool::publish](../../scripts/metadata/LongtailPool.php) 读取全站启用行和本轮可能复用的旧行，将缺席词改为 `status=0`。即使 `source=manual`，也只有重新入选才会保留该来源。四个频道应共用一次锁、一次全量目标集合、一次事务和一个可回滚批号。

| 现有位置 | 现状及建议修改 |
|---|---|
| [LongtailCommand.php](../../scripts/metadata/LongtailCommand.php)、[CurrentMovies.php](../../scripts/metadata/CurrentMovies.php) | 老模式保留 `--top=96`（范围 6–100）、`--per-movie=8`（范围 6–12）、每片至少 6 词。新增站外 `LONGTAIL_PROFILE`，未配置走原模式，命名阶段仅允许下表的硬编码配额。启用新模式时拒绝与旧总数参数混用，更新帮助。已启用非电影词时，旧模式实写应立即中止，避免配置丢失导致整池回退。 |
| `scripts/metadata/CurrentVideos.php`、`MovieKeywords.php`（前者拟增） | 提取共用遍历和打分逻辑，保留 `CurrentMovies::movieTypeIds()` 的电影语义，[采集程序](../../scripts/sources/VodImporter.php) 也在调用它。新选择器按 `mac_type.type_pid` 从 1、2、3、4 分别下钻，验证根名称、`type_mid=1`、启用状态，防循环、缺根、跨根及预告解说混入。影片真实 `type_id` 常为子分类，不能直接用 `v.type_id IN (1,2,3,4)` 或依赖可能缺失的 `type_id_1`。 |
| [VodLongtail.php](../../application/common/model/VodLongtail.php) | `active()` 全站只取前 100 行，`popularLinks()` 达 6 条即停。保留旧 `home()/detail()/relatedLinks()/sitemap()/resolve()` 入口。抽出批量校验函数，公开按分类、影片 ID、游标取词的方法。首页参数化限额，详情继续按片查，相关词不再截取全站前 100 后找本片。Sitemap 独立遍历，不受展示限额影响。 |
| [LongtailRecommendations.php](../../application/common/model/LongtailRecommendations.php)、[Kw.php](../../application/index/controller/Kw.php)、[kw/index.html](../../template/conch/html/kw/index.html) | 推荐器的 `movieTypes()` 和推荐理由、标题中的“相关电影”“上映”“主演”等都有电影假设。按当前片根分类召回，保留每组至多 48 个候选、前 32 部批量验源、最多展示 12 张卡片。名称换成“同类剧集”“相关节目”“相近动漫”等，演员、嘉宾、配音身份分别核验。 |

### 新词怎样选

1. 各根的名额按 **50% 热播、30% 常青、20% 近期更新** 分配，余数归热播。同一影片只归一组，先按组内成绩排序，再按影片 ID 打破平局。热播使用 `rank_week/rank_popular` 与有效周月点击，常青优先过去 28 天有真实搜索曝光、点击或站内有效需求的旧片，近期按有效上线时间和真实更新记录。无搜索数据时用跨周有效点击替代并另记依据。按频道内热度分位排序，保留 `score=影片分×100+词权重`。热榜表没有独立更新时间，检查上游最近成功批次。动漫等信号稀少的类用本地数据，避免所有类别与电影争抢一个榜单。资料不够就空缺。
2. 复用 [MovieKeywords](../../scripts/metadata/MovieKeywords.php) 的片名清理、`key()`、`blocked()` 和 `sha1($vodId . '/' . $key)`，不重算旧 slug。现有 [Matcher::cleanTitle](../../scripts/metadata/Matcher.php) 会移除末尾季号。剧、综、漫另取 `Matcher::season($raw)`，正数补回“第 N 季”，歧义值 `-1` 待审。同名重拍按可靠年份、地区或季号区分，仍有歧义则保留已验证的旧归属。全池按规范词去重，标签主词及同义词占用的泛需求不再开单片词页。
3. 新模式保留仍合格的旧电影词和经审核的人工词，计入配额。**新增影片每部 1–3 条，每个意图最多 1 条**，先提供独立答案，再生成标题。没有独立信息的问法留给详情页。已有 6–8 词的电影先保留原地址，依据实际查询、内容和近重复情况逐片整理。下表用《片名》表示已核验的主体。

| 类别 | watch | info | combo |
|---|---|---|---|
| 电影 | 《片名》播放线路 | 《片名》演员表或剧情介绍 | 年份＋地区＋题材＋《片名》 |
| 电视剧 | 《片名》第 N 季选集 | 《片名》多少集，仅有准确总集数且有对应内容才用 | 年份＋地区＋剧种＋《片名》 |
| 综艺 | 《节目》第 N 季往期节目 | 《节目》嘉宾名单，仅在经过核实的节目资料里有名单时用 | 地区＋节目类型＋《节目》第 N 季 |
| 动漫 | 《作品》第 N 季选集 | 《作品》故事简介 | 地区＋题材＋《作品》第 N 季 |

4. 选集页用实际线路、集号和站内播放地址。多源能重复收录同一集，禁止把线路选项相加当总集数。总集数、更新进度、完结状态须与 `vod_total/vod_serial/vod_isend`、实际正片及编辑资料一致，冲突时去掉该词。日期用“首播”“播出”前核验资料，不能把 `vod_time` 当首播时间。普通演职员字段不能自动推出主持或配音身份。新证据字段要补进候选、发布复核、`resolve()` 和入口批量复核的投影，避免只在生成时检查一次。
5. 创建及读取都要检查 `VodLongtail::canPublish()`、游客公开分类及 `MoviePlayback::sources()`。游客详情权限 `[2]` 与播放权限 `[3]`、试看 `[5]`、积分不同，见 [Base::check_user_popedom](../../application/index/controller/Base.php)。开启用户系统时，对承诺游客可直接播放的词再核对游客组、播放权限及积分，跳过仅试看内容。验源只验证播放器与 URL 格式，保留站内播放页的权限检查。前台不输出源地址。
6. `supported()` 目前为私有方法，检查豆瓣分及部分价格、版本条件。让批量校验与 `resolve()` 在模型内部共同调用，再补齐通用评分、剧情、演职员、选集等条件。评分统一通过 `Vod::withPublicScores()`，只接受有效豆瓣或 TMDB 分并标来源，缺失显示“暂无评分”并移除评分承诺词。禁止按 HD、积分为零或标题猜测“免费、未删减、完整版”。新增词默认排除这些承诺。旧词还要逐项复核明确备注、权益与版本依据。站点、采集、内置及 `LONGTAIL_BLOCK_WORDS` 过滤同时用于候选和人工词。Suggest 保持默认关闭，开启后只替换已验证的同义问法。

### 写入顺序

沿用 [Store](../../scripts/metadata/Store.php) 库级锁、站外状态目录与 `--dry-run`。新模式以旧启用池为基础，先剔除确实失效的作品和承诺，再加入新词。合格词掉榜只调低展示权重，连续两周无需求才评估退场。根分类异常、异常空池、权限快照读失败、选片期间资料变化或非预期淘汰超过旧池 10% 时停止提交并报警。已知版权、权限或下架失效必须由实时校验立即屏蔽，不能被留存期或熔断保护。

以下为 `LongtailCommand::run()` 非回滚分支的拟议伪代码。集合键与现有存储层保持一致，写入前重新核对所有保留影片。

```php
$pool = $selector->retainEligible($previous, $profile);
$seen = array_fill_keys(array_map([MovieKeywords::class, 'key'], array_column($pool, 'keyword')), true);
foreach ($quotas as $rootId => $cap) {
    foreach ($selector->candidatesForRoot($rootId) as $row) {
        if ($selector->full($rootId, $cap, $pool)) {
            break;
        }
        $key = MovieKeywords::key($row['keyword']);
        if ($key === '' || isset($seen[$key]) || MovieKeywords::blocked($key)
            || !$selector->accepts($row, $pool)) {
            continue;
        }
        $slug = sha1($row['vod_id'] . '/' . $key);
        $pool[$slug] = $selector->asPoolRow($row, $slug);
        $seen[$key] = true;
    }
}
$selector->checkMoviesAndQuotas($pool, $previous);
$summary = $table->change($pool, $now, null) + $summary;
```

`asPoolRow()` 只返回原表字段 `vod_id,keyword,slug,intent,source,score,status`，沿用 PDO 的字符串形式，批号和时间由存储层补齐。无需改旧表枚举或唯一索引。新鲜度、保留期及近七天新增数从成功批次的站外历史和审计快照统计，不能用随打分变化的 `updated_at` 代替首次入选时间。

## 5.2　展示位和相关性

表内均为**每页上限**。服务端通过 `model('SeoLinks')->blocks($slot, $context)` 构造 `$seoBlocks`，用 `module/seo-links.html` 输出可直接访问的链接。每块含 `title`、`links`（每条含 `label,url`）和可空的 `more`。不符合条件时整块隐藏。旧模块与新模块按开关二选一。

| 模板（相对 `template/conch/html/`） | 标签 | 长尾 | 位置、相关性和去重 |
|---|---:|---:|---|
| `index/index.html` | 8 | 12 | `module/hots` 后替换原 6 词块，四类各约 2 标签、3 词，跨类占用已有位置。分别放“全部标签”“热搜广场”。首页由模板取数，兼容静态生成。 |
| `vod/type.html` | 8 | 8 | 四个 `typechild/typearea/typeclass/typeother` 分支汇合后、页脚前统一挂一次。根页取其树内影片，子类先约束真实子树，再按命中影片数选择标签。 |
| `vod/show.html` | 6 | 6 | 筛选结果和翻页后，取已解析的类别及地区、年份、题材、语言等白名单条件。按实际作品交集取词，交集不足则缩减。禁用采集 `vod_tag` 做标签依据。 |
| `vod/detail.html` | 4 命中＋2 延伸 | 3 | 原 `module/movie-longtail` 处，保留头部 `$movieTerms` 及 `public/seos.html` 的 keywords 回退，正文复用 `$movieTerms['links']`。延伸标签从同类近邻影片找，标明“相似题材”，避免误作本片标签。 |
| `vod/play.html` | 3 命中＋1 延伸 | 2 | 放在 `module/related` 后、评论前。优先选集和剧情，排除当前播放 URL。各线路及集数复用同一影片的候选，保留播放器本身的 sid/nid 缓存维度。 |
| `vod/search.html` | 6 或 4 | 6 或 4 | `$results['total']==0` 时在空结果提示下展示 6＋6，替换下方 20 个再次搜索的链接。命中时用 `$results['list']` 的影片 ID 在底部给 4＋4。零结果先查审核过的别名和规范词，无关联时只给广场入口。用户输入不自动建页或进入锚文本。 |
| `kw/index.html` | 4 | 本片其他 2＋同类 6 | 原卡片及演职员信息后，替换原 `sameLinks/hotLinks` 两块。排除当前 slug，热词排除当前影片，先同标签、再同子类。 |
| `kw/hub.html` | 每类 3 | 每类 12 | `/kw/` 分四区，按类混合观看、资料、组合意图。每片一词，保留回频道及标签广场入口。 |
| `tag/index.html`、`tag/detail.html` | 广场分区，详情相关 6 | 详情 8 | 广场列已审核的可见标签并链接热搜广场。详情仅选当前生效映射里的影片词，第一页优先当前片单，深页优先本页作品，不足再补同标签其他作品。相关标签需排除自身、已合并页与近重复页。 |
| `public/menus.html`、`public/foot.html` | 1 | 1 | 菜单在 `hl-menus` 放“全部标签”，页脚放“热搜广场”，全站只两条固定入口。页脚原 `hl-map-nav` 带 `hl-hidden-xs`，新入口放在其外保证手机可见。已有同目标导航时复用，空广场隐藏。 |

先按分类、当前片或当前筛选做硬约束，再按关联强度、频道内热度和资料完整度排序。每块前约 70% 固定，余位在下一组相关候选中按 `crc32(位置 + 规范上下文 + 北京日期 + 候选ID)` 排序，ID 再打破平局。上下文仅取规范类别、影片 ID、标签 ID、启用筛选和必要页号，搜索词使用规范摘要。相同日期、同 URL、同候选集下结果一致。按 URL、规范词和影片去重，本片不同意图模块允许同片。不要在每次请求中重新随机抽样。首页只在静态重建后切换，其他页面在缓存过期或受控刷新后切换。

**反查和双向链接示例**。下列 SQL 使用示例表前缀，应用中应取已校验的配置前缀，参数绑定为整数。先取少量候选，再整批复核，不能在模板循环内逐条调用 `resolve()`。

```sql
-- 本片的已启用标签
SELECT p.tag_id, p.slug, p.priority, m.hot_rank
FROM mac_vod_tag_map m
JOIN mac_vod_tag_page p ON p.tag_id = m.tag_id AND p.active_version = m.version
WHERE m.vod_id = ? AND p.status = 1
ORDER BY p.priority DESC, m.hot_rank ASC, p.tag_id ASC LIMIT 16;

-- 当前标签下的热搜词。一个影片可能有多个意图，取回后按片折叠
SELECT t.id, t.vod_id, t.slug, t.keyword, t.intent, t.score, m.hot_rank
FROM mac_vod_tag_page p
JOIN mac_vod_tag_map m ON m.tag_id = p.tag_id AND m.version = p.active_version
JOIN mac_vod_longtail t ON t.vod_id = m.vod_id AND t.status = 1
WHERE p.tag_id = ? AND p.status = 1
ORDER BY t.score DESC, m.hot_rank ASC, t.id DESC LIMIT 96;
```

按唯一 `vod_id` 批量查询必要字段，只为入围影片取播放串。排除已失效作品及不再符合规则的映射，标签实时不足 6 部不链接。确认 `detail_order(vod_id,status,score,id)`、`home_order(status,score,id)` 与映射反查索引的执行计划。频道候选可按活动词 ID 每批 100 条关联 `mac_vod.type_id` 生成只含 ID 的站点缓存，按分类取前几组，再实时复核。若热度排序下入围候选被单片占满，顺序补下一批并设置扫描上限。

## 5.3　Sitemap 和缓存

1. [baidu.html](../../template/conch/html/rss/baidu.html) 与 [google.html](../../template/conch/html/rss/google.html) 均为 `urlset`，在现有 `rss/longtail` 后加入 `rss/tag`，输出 `url/loc`。[index.html](../../template/conch/html/rss/index.html) 是 RSS 2.0，必须在 `channel` 内以 RSS 模式加入 `item/title/link/guid`。三个入口保留原影片及文章。统一用 `mac_canonical_url()` 及 XML 实体转义。只提交有内容的广场、可索引标签首屏和有效长尾详情，排除排序、搜索、别名、历史版本、非 200 及 noindex。分页靠真实上一页、下一页链接发现。
2. `VodLongtail::sitemap()` 需要单独按 `id > 上次最大ID ORDER BY id LIMIT 100` 迭代，游标按读取行推进，整批都不合格仍继续。放量后从一致发布快照离线生成清单，避免每个 XML 请求扫描并校验全池。RSS 只保留近期变化，完整清单走 Sitemap。以真实页面重要变化写 `lastmod`，无法确定就省略。
3. [robots.txt](../../robots.txt) 目前仅列 `/rss/index.xml`。建议额外声明根目录 `https://www.zglzh.com/sitemap-seo.xml`。按标签、长尾拆为同域根目录下带批号的 `sitemap-tag-批号-001.xml`、`sitemap-kw-批号-001.xml` 等。每片按 10,000 URL 或未压缩 40 MB 先到为准，低于协议的 50,000 URL 和 50 MB 上限。新分片先写临时文件、解析、抽测，再替换索引，保留上版以便撤回。索引直接指向分片，不能嵌套索引。见 [Google 站点地图规范](https://developers.google.com/search/docs/crawling-indexing/sitemaps/build-sitemap?hl=zh-cn)及[索引文件说明](https://developers.google.com/search/docs/crawling-indexing/sitemaps/large-sitemaps?hl=zh-cn)。
4. [All::pageCacheKey](../../application/common/controller/All.php) 仅对 `kw/index` 使用路径。扩展到两个广场和 `tag/detail`，保留 Host、PC/WAP、站点 `cache_flag`、模板版本，并使用校验后的路径、激活版本、页号和允许的排序。忽略追踪参数。先核验状态再读缓存。`load_page_cache()` 命中会直接输出退出，`label_fetch($tpl,0)` 仍会写缓存。建议排序页走独立 `fetch()` 并在响应中设置 `noindex,follow`，避免与热度默认页共用缓存。临时数据异常返回 503 并告警，避免误判为永久下线。
5. [LongtailRefresh::purge](../../scripts/metadata/LongtailRefresh.php) 的整页白名单建议改为下列片段，保留原 Redis 前缀、域名、端口、站点标识及 PC/WAP 边界。新增数据键用独立的 `{flag}_seo_links_{版本}_{摘要}`，也要限定前缀及完整格式。灰度期可按白名单清理，放量前按变动影片、受影响标签、分类和版本收窄范围，避免每轮刷新所有播放页。

   ```text
   _(index/index|vod/(type|show|detail|play|search)|kw/(index|hub)|tag/(index|detail)|rss/(index|baidu|google))_
   ```

6. [SourceRefresh::selector](../../scripts/sources/SourceRefresh.php) 会覆盖默认选择器。采集、删除、权限变化及线路变化需按受影响 ID 反查标签与长尾，重算新旧分类映射，更新审核状态并失效对应缓存。匹配已部署的 `mac_tpl_fetch()` 自定义模板名。保留采集断点、其他站点、同前缀近似键。使用现有 `SCAN` 游标及分批删除，禁止清空整个 Redis。
7. `LongtailPool::refresh()` 只消费 `target='longtail'`。标签发布器也须保存待刷新状态，提交后共用刷新服务。持锁读取待办批次，重建清单、清缓存，`view.index=2` 时沿用本机 HTTPS、`CURLOPT_RESOLVE`、证书检查及 `bb` 任务，验证 HTTP 200、生成链接、文件非空、修改时间与入口内容。只有全部成功才标记已刷新。失败保留待办，零变更时重试。站外静态 XML、独立 WAP 或 CDN 需分别失效。现有 `--refresh-only` 不会自行确认新增标签批次。

## 5.4　灰度节奏、观测与回滚

按公开 URL 批次灰度，同一 URL 对访客和爬虫保持一致。下表是上限，观察期从每批公开之日计算，不按日期自动提额。更新频率沿用现有每六小时任务，控制新增网址时按过去七天累计计数，包含重新激活的词。

| 阶段 | 电影 / 电视剧 / 综艺 / 动漫 | 启用词合计 | 标签页上限 | 七天最多新增长尾 / 标签 | 上线范围 |
|---|---|---:|---:|---:|---|
| 基线 | 96 / 0 / 0 / 0 | 96 | 0 | 0 / 0 | 记录近 28 天数据，隔离库对照预览，保留旧页 |
| P1 | 96 / 18 / 12 / 18 | 144 | 8 | 24 / 4 | 两个广场、详情及标签与长尾互链，开放少量首页入口 |
| P2 | 108 / 66 / 24 / 42 | 240 | 16 | 32 / 4 | 首页双区、频道、筛选、导航页脚 |
| P3 | 192 / 144 / 48 / 96 | 480 | 32 | 60 / 4 | 增加播放、搜索，复核各子类和无结果页 |
| P4 | 384 / 288 / 96 / 192 | 960 | 70 | 80 / 6 | 仅扩充已验证的意图和有独立内容的标签 |

**每阶段至少观察 14 天，满 28 天复核效果。** 分类别、意图和首发批次对照未改动的同类详情页，避免把节假日热度当作方案收益。校验站点日志、百度搜索资源平台和 Google Search Console。平台无完整分母时记录抽样范围和样本量，不把抓取成功算作收录。

| 维度 | 记录方法和初始决策线 |
|---|---|
| 技术 | 主入口、两种设备、旧 40 位 slug、下架及合并样本分别核验 200/301/404 与 canonical。XML 内非 200、错误 noindex、权限泄漏、虚假承诺、重复主 URL 应为零，发现即停止放量并撤下问题链接。 |
| 性能 | 对比相同缓存命中状态的响应 P95、慢查询、Redis 命中率、任务耗时和刷新积压。若 5xx 超 0.5% 或 P95 较基线增加 20% 持续 30 分钟，先关闭新增展示位，再按模板排查。 |
| 收录与曝光 | 统计首次抓取延迟、已提交且可索引 URL 抽样收录率、重复页及引擎另选规范页占比、非品牌查询数、展现、点击、CTR、到详情和播放的点击率。第 28 天抽样收录率低于同龄对照的 80%，或重复及错选规范页超过 10%，暂停新增并排查。缺样本时延长观察。 |
| 内部竞争 | 同一规范查询连续两周由多个标签或同片多个词轮流进入主要结果，且总点击下滑时，检查意图和片单重合。相同意图保留内容更完整、表现更稳定的页面，调整内链并移除重复 URL。不同意图补齐独立答案。 |

### 撤回顺序

1. 暂停自动扩量及相关同步，保存当前批号、快照和发布清单。展示问题优先切回 `module/movie-longtail` 与旧导航，保留合法 URL，清理编译模板并重建首页。
2. 长尾数据使用现有专用入口，从最新变更批次倒序撤回。在站外任务环境先执行 `"$job" --rollback="$batch" --dry-run`，检查冲突与差异后执行 `"$job" --rollback="$batch"`。`job` 为 `/www/private/zglzh/run-sync-longtail.sh`，`batch` 取 `vod_audit` 中 `target='longtail' AND vod_id=0` 的真实批号。退出码 2 表示冲突，保留现场。退出码 1 需检查提交和刷新状态。刷新故障用 `"$job" --refresh-only` 恢复，避免重复发布。不要用通用元数据回滚处理长尾或标签。
3. 标签按专用审计恢复上一版内容、状态、重定向目标和 `active_version`，恢复前重新检查权限、片库门槛和重定向目标。新建且确无替代的标签撤下入口并返回 404 加 noindex。只有确定等价的永久替代页才 301。重建清单、缓存和静态首页，抽查源站与公网再恢复调度。

### 本次核查和后续验收

本章的 20 个本地链接、5 行分项配额合计及 PHP 示例语法检查通过。示例引用的选择器方法属于设计接口，需要实现后才能执行。本机 PHP 7.4.3 执行旧 CLI 的 `--help`，确认参数边界。现有离线测试 `scripts/tests/movie-keywords.php`（60 项）、`longtail-refresh.php`、`longtail-template.php`、`source-refresh.php` 全部退出 0。CLI 提示 Redis 模块重复加载。这组测试使用模拟传输和缓存，未访问生产 Redis、重建生产首页或改写词池。

正式接线后补充隔离库回归，覆盖第 101 条及之后的词、整批失效仍翻游标、四类缺根保护、季号和重名、旧人工词保护、游客权限变化、空片单与合并、缓存命中后的实时下架、静态首页、三份 XML、两批倒序回滚及冲突中止。上述验收尚待实施，收录和流量效果需上线后测量。
