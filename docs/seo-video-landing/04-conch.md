# 4　海螺模板、页面 SEO 与组件接线

[回总览](README.md) · [后端契约](03-backend.md) · [全部展示位额度](05-kw-rollout.md)

下表列出实际挂载的服务器端模板。主题使用 [SeoLinks](../../application/common/model/SeoLinks.php) 读取展示数据。默认启用 P1，PHP-FPM 设置 `SEO_VIDEO_LANDING=0` 后切回旧模块并撤下新增公共入口，详见[上线清单](P1-operations.md)。

| 相对 `template/conch/html/` 的文件 | 服务端赋值和页面内容 |
|---|---|
| [tag/index.html](../../template/conch/html/tag/index.html) | `VideoLanding::hub('tag',$blocks) + ['hasKw'=>$hasKw]`。一个 H1，简介，电影、电视剧、综艺、动漫、跨类分区和有效热搜入口。70 条规模可列出全部准入主词 |
| [tag/detail.html](../../template/conch/html/tag/detail.html) | `VideoLanding::detail($tag,$films,$page,$total,$sort,$blocks)`。面包屑、独立 H1、导语、排序、作品海报与评分、分页、可见 FAQ、相关片单和单片词 |
| [kw/hub.html](../../template/conch/html/kw/hub.html) | `VideoLanding::hub('kw',$blocks) + ['hasTag'=>$hasTag]`。每类至多 12 个不同作品词、3 个相关标签，`more` 可回相应频道。其他有效词靠影片、片单和清单发现 |
| [module/seo-meta.html](../../template/conch/html/module/seo-meta.html) | `title,keywords,description,canonicalUrl,jsonLd,noindex`。含 OG、X、样式、结构化数据和公共头资源。复用 [public/include.html](../../template/conch/html/public/include.html) 首行输出唯一 canonical |
| [module/seo-crumbs.html](../../template/conch/html/module/seo-crumbs.html) | `crumbs` 数组，前项为站内锚点，末项用 `aria-current=page` |
| [module/seo-links.html](../../template/conch/html/module/seo-links.html) | 所有位置共用 `seoBlocks`。沿用 `hl-row-box / hl-rb-head / hl-movie-searches`，无内容不输出空标题 |
| [rss/tag.html](../../template/conch/html/rss/tag.html) | `tagItems` 为已核验的绝对规范网址与标题，`tagFeedMode` 决定输出 url 或 item |

## 4.1　页面规则

- 默认列表每页 24 部，最多 20 页。首屏优先回答“怎样选”，不堆砌同义词。标题在前台统一追加站名，描述中不虚构影片数量。实际排序和列表均由服务端输出。使用真实 `href`，不依赖点击事件加载主内容。
- `/tag/hongkong-action-movies.html` 是第 1 页。`-1.html` 在标签有效时 301 去掉页码。`-2.html` 至 `-20.html` 在确有作品时 200 并自指规范地址。后续页标题和 H1 带页号，摘要列当页作品，不重复整段导语与 FAQ。页码为零、前导零、越界、空集合、错误扩展名均 404、noindex、no-store。参见 [Google 分页建议](https://developers.google.com/search/docs/specialty/ecommerce/pagination-and-incremental-page-loading)。
- 排序仅认默认 `hot` 和 `?sort=score`、`?sort=new`。切换排序回到首屏，翻页保留 sort。非默认排序 `noindex,follow`，canonical 去查询串指向同页号默认序列，不进入 XML、不输出第二份 JSON-LD。保持可抓取，避免 robots 屏蔽排序页导致看不到 noindex。`mac_canonical_url` 会剥离查询串，因此不能靠它隔离缓存。追踪参数不参与身份判断。
- JSON-LD 用 [VideoLanding](../../application/common/util/VideoLanding.php) 统一构建 `@graph`。`CollectionPage` 通过 `@id` 引用 `ItemList` 和 `BreadcrumbList`。ItemList 只列当前可见作品，位置从 1 开始。广场列实际分区链接。默认详情第一页有可见问答才输出 `FAQPage`，内容逐字一致。Google 已[停止展示 FAQ 富媒体搜索结果](https://developers.google.com/search/updates)，保留问答供用户阅读和机器理解。
- 严禁直接插入模型返回的 HTML 或脚本。普通字段按上下文 HTML/XML 转义，JSON-LD 只允许后端 `json_encode` 配合 `JSON_HEX_*` 生成的结果。链接仅接受站点工具生成的允许路径，检查安装目录、协议、主机和控制字符。封面沿用 `mac_url_img`，只放审核过的站内或可信图片地址。体裁、标题、年份、来源缺失时隐藏相应字段。缺分显示“暂无评分”。
- 卡片复用 `hl-vod-list hl-kw-picks hl-kw-cols-6` 响应式网格、固定比例海报和真实详情链接。前四张不延迟，后续按浏览器懒加载，留出图片空间。排序标记当前态，面包屑和分页有导航名。禁止替换为默认可能引用采集标签或旧随机评分的卡片。

## 4.2　挂载接口示例

`SeoLinks` 已接入，统一执行相关性、实时验证、去重、稳定轮换和限额。接口只返回展示值，模型侧生成站内地址。下面模拟“本片命中标签”及“本片其他看点”，示例假设上游已核验本片、标签和词。

```php
$seoBlocks = [
    [
        'title'=>'本片标签',
        'links'=>[['label'=>$hit['tag_name'], 'url'=>VideoLanding::tagPath($hit['slug'])]],
        'more'=>['label'=>'全部标签','url'=>MAC_PATH . 'tag/'],
    ],
    [
        'title'=>'本片其他看点',
        'links'=>[['label'=>$term['keyword'], 'url'=>VodLongtail::url($term['slug'])]],
        'more'=>['label'=>'热搜广场','url'=>MAC_PATH . 'kw/'],
    ],
];
```

当前用软开关控制展示位，两个广场是否存在分别判断。`more` 无目标传 `[]`。输出后重置变量，避免同一模板后续 include 误用前一块。已有的 `$movieLinks` 为“锚文本 ⇒ URL”关联数组，适配时转为 `[['label'=>…, 'url'=>…]]`，不要重查同片。

### 首页

`index/index.html` 在 `module/hots` 之后替换现有长尾模块，静态生成和普通请求都执行模板。`$seoHomeEnabled` 由 `model('SeoLinks')->enabled()` 在页面内取得，静态任务使用同一逻辑。

```html
{if !empty($seoHomeEnabled)}
    {php}$seoBlocks = model('SeoLinks')->blocks('home', []);{/php}
    {notempty name="seoBlocks"}
    <div class="container">{include file="module/seo-links"}</div>
    {/notempty}
    {php}unset($seoBlocks);{/php}
{else/}
    {php}$movieLinks = model('VodLongtail')->home();{/php}
    {include file="module/movie-longtail"}
{/if}
```

### 频道、筛选和详情

`vod/type.html` 四个分支收口后挂在页脚前。`vod/show.html` 放在原 `widget/page` 外面并避开循环，已知筛选条件只传白名单，不将 `tag` 传入新引擎。`vod/detail.html` 头部继续取 `$movieTerms`，保留 `public/seos` 的原始回退。正文在原位置用开关切换，以下各行分别用于对应的文件。

```php
$seoBlocks = model('SeoLinks')->blocks('type', ['type_id'=>(int)$obj['type_id']]);

$filters = array_intersect_key($param, array_flip(['area','year','class','lang','page']));
$seoBlocks = model('SeoLinks')->blocks('show', [
    'type_id'=>(int)$obj['type_id'], 'filters'=>$filters, 'ids'=>$seoPageIds,
]);

$seoBlocks = model('SeoLinks')->blocks('detail', [
    'vod_id'=>(int)$obj['vod_id'], 'type_id'=>(int)$obj['type_id'], 'own'=>$movieTerms['links'] ?? [],
]);
```

### 播放、搜索和旧长尾页

`vod/play.html` 只在已通过播放页权限检查的正文放模块。`vod/search.html` 在现有 `listCacheData` 之后沿用 `$results`，零结果条件与 `$__PAGING__.record_total` 一致。搜索输入只参与规范化后的精确匹配。`kw/index.html` 用控制器已核验的影片与当前词，原有推荐影片卡片不变，替换原同片词、热门词两块。

```php
$seoBlocks = model('SeoLinks')->blocks('play', [
    'vod_id'=>(int)$obj['vod_id'], 'type_id'=>(int)$obj['type_id'],
]);

$seoBlocks = model('SeoLinks')->blocks('search', [
    'ids'=>array_column($results['list'] ?? [], 'vod_id'),
    'empty'=>empty($__PAGING__['record_total']),
    'word'=>is_string($param['wd'] ?? null) ? mb_substr($param['wd'], 0, 64, 'UTF-8') : '',
]);

$seoBlocks = model('SeoLinks')->blocks('kw', [
    'vod_id'=>(int)$obj['vod_id'], 'type_id'=>(int)$obj['type_id'], 'exclude_slug'=>$term['slug'],
]);
```

筛选页从当前 36 条结果循环收集 `$seoPageIds`，仅反查本页影片，空结果隐藏。单片词的实际模板还包含由控制器生成的 `keywordJson`，按当前词、频道、原详情和面包屑构造 WebPage 图谱。选集和往期节目只输出已核验的站内播放 URL。每个位置只 include 一次。

```html
{include file="module/seo-links"}
{php}unset($seoBlocks);{/php}
```

### 导航、页脚与 XML

菜单与页脚分别通过 `menu('tag')` 和 `menu('kw')` 控制下列入口。数据由两个模型先行复核，禁止在公共模板中无条件执行全表统计。页脚链接放在隐藏手机端的 `hl-map-nav` 之外。

```html
{notempty name="hasTag"}
<li class="hl-menus-item"><a href="{$maccms.path|htmlspecialchars}tag/"><span>全部标签</span></a></li>
{/notempty}

{notempty name="hasKw"}
<a class="hl-text-hover" href="{$maccms.path|htmlspecialchars}kw/">热搜广场</a>
{/notempty}
```

三份模板都通过 [SeoFeed](../../application/common/model/SeoFeed.php) 取得 `catalog`、`keywords`、`tags` 三组数据。动态请求在查整页缓存前由控制器传入 `$feedItems`，后台 `Make::rss()` 直接渲染时由模板取数。影片和文章各取最近 100 条游客可看的详情，去掉跳转和受限记录。标签和长尾独立复核，不受这两个 100 条窗口限制。

下段以 Google 模板为例。`rss/baidu.html` 和 `rss/google.html` 在 `rss/longtail` 后、`</urlset>` 前加入 `rss/tag`。两座广场分别在对应分区有数据时收录。热搜广场只认四个 P1 根分类，其他根的旧词仍保留原详情地址。回频道的链接还需游客有该根的列表权限。

```html
{php}
$feedItems = $feedItems ?? model('SeoFeed')->items('google');
$kwItems = $feedItems['keywords'];
$tagItems = $feedItems['tags'];
$tagFeedMode = 'urlset';
{/php}
{include file="rss/tag"}
```

Google 视频扩展使用实际可播的站内 `video:player_loc` 和绝对地址 `video:thumbnail_loc`。标题、缩略图、描述或播放权限不足时仅保留可访问的详情。描述上限 2,048 字符，不把采集源写入 XML。字段依据见 [Google 视频 Sitemap 规范](https://developers.google.com/search/docs/crawling-indexing/sitemaps/video-sitemaps)。

下段位于 `rss/index.html` 现有长尾循环后、`</channel>` 前。P1 的 RSS 只取七天内更新的标签和单片词。展示开关关闭时保留原单片词清单。

```html
{php}
$tagFeedMode = 'rss';
$tagItems = $feedItems['tags'];
{/php}
{include file="rss/tag"}
```

[继续查看展示位矩阵、分片、刷新与灰度](05-kw-rollout.md)
