<?php
namespace app\common\util;

use InvalidArgumentException;

/** 无数据库依赖的路由解析与海螺视图数据构造。调用方负责查验状态、影片、区块和最终页数。 */
final class VideoLanding
{
    public const PAGE_SIZE = 24;
    public const MAX_PAGES = 20;
    public const SORTS = ['hot'=>'热度', 'score'=>'评分', 'new'=>'最新更新'];
    private const SLUG = '[a-z][a-z0-9]*(?:-[a-z][a-z0-9]*)*';

    /** 仅供 Init 前台分支接线。保留现有 kw 目标，TP 去扩展名后匹配，控制器再核验原路径。 */
    public static function routes(string $path): array
    {
        if ($path === 'rss/longtail.xml') {
            return ['rss/longtail$'=>['rss/longtail', ['ext'=>'xml'], []]];
        }
        // 错误后缀、保留名和多余路径也必须进入控制器，避免框架把第二段当作操作名。
        $fallback = ['merge_extra_vars'=>true];
        if ($path === 'kw' || strpos($path, 'kw/') === 0) {
            return [
                'kw$'=>['kw/index', [], []],
                'kw/<slug>$'=>['kw/index', ['ext'=>'html'], ['slug'=>'[0-9a-f]{40}']],
                'kw/<invalid>$'=>['kw/index', $fallback, ['invalid'=>'[\s\S]*']],
            ];
        }
        if ($path === 'tag' || strpos($path, 'tag/') === 0) {
            return [
                'tag$'=>['tag/index', [], []],
                'tag/<token>$'=>['tag/index', ['ext'=>'html'], ['token'=>'[a-z][a-z0-9-]{2,66}']],
                'tag/<invalid>$'=>['tag/index', $fallback, ['invalid'=>'[\s\S]*']],
            ];
        }
        return [];
    }

    public static function tagPath(string $slug, int $page = 1): string
    {
        if (strlen($slug) < 3 || strlen($slug) > 64 || !preg_match('~^' . self::SLUG . '$~D', $slug)
            || in_array($slug, ['index','detail','hub','page','rss'], true) || $page < 1 || $page > self::MAX_PAGES) {
            return '';
        }
        return MAC_PATH . 'tag/' . $slug . ($page > 1 ? '-' . $page : '') . '.html';
    }

    public static function parse(string $path, $sort = 'hot'): array
    {
        if (!is_string($sort) || !isset(self::SORTS[$sort])) {
            return [];
        }
        if (in_array($path, ['tag','tag/','kw','kw/'], true)) {
            if ($sort !== 'hot') {
                return [];
            }
            $hub = rtrim($path, '/');
            return ['hub'=>$hub, 'path'=>MAC_PATH . $hub . '/', 'normalize'=>$path === $hub];
        }
        if (strlen($path) > 76 || !preg_match('~^tag/(' . self::SLUG . ')(?:-([1-9][0-9]?))?\.html$~D', $path, $m)) {
            return [];
        }
        $page = (int)($m[2] ?? 1);
        $url = self::tagPath($m[1], $page);
        return $url === '' ? [] : ['slug'=>$m[1], 'page'=>$page, 'path'=>$url, 'sort'=>$sort,
            'normalize'=>isset($m[2]) && $page === 1];
    }

    /** 只接收实时复核后的有效数。暂时性数据库故障由调用方处理为 503。 */
    public static function decision(array $route, ?array $tag, ?array $replacement = null): array
    {
        $missing = ['status'=>404, 'headers'=>['Cache-Control'=>'no-store', 'X-Robots-Tag'=>'noindex']];
        if (!$tag || !isset($route['slug']) || $tag['slug'] !== $route['slug']) {
            return $missing;
        }
        $redirect = static function ($url) use ($missing) {
            return $url ? ['status'=>301, 'headers'=>['Cache-Control'=>'no-store','Location'=>$url]] : $missing;
        };
        if (in_array((int)$tag['status'], [2, 3], true) && $replacement
            && (int)$replacement['tag_id'] === (int)$tag['redirect_tag_id']
            && (int)$replacement['tag_id'] !== (int)$tag['tag_id'] && $replacement['slug'] !== $tag['slug']
            && (int)$replacement['status'] === 1 && empty($replacement['redirect_tag_id'])
            && (int)$replacement['valid_count'] >= 6) {
            return $redirect(self::tagPath($replacement['slug']));
        }
        if ((int)$tag['status'] !== 1 || (int)$tag['valid_count'] < 6
            || $route['page'] > ceil($tag['valid_count'] / self::PAGE_SIZE)) {
            return $missing;
        }
        if ($route['normalize']) {
            return $redirect($route['path'] . ($route['sort'] === 'hot' ? '' : '?sort=' . $route['sort']));
        }
        return ['status'=>200, 'headers'=>$route['sort'] === 'hot' ? [] : ['X-Robots-Tag'=>'noindex, follow']];
    }

    public static function hub(string $kind, array $blocks): array
    {
        if (!in_array($kind, ['kw','tag'], true) || !$blocks) {
            throw new InvalidArgumentException('广场必须有可展示的区块');
        }
        $isTag = $kind === 'tag';
        $heading = $isTag ? '全部影视标签' : '热搜广场';
        $description = $isTag ? '按电影、电视剧、综艺和动漫浏览片单，从喜欢的题材、年代、演员或导演开始选片。'
            : '从电影、电视剧、综艺和动漫的热门搜索找到影片资料、选集入口和同类作品。';
        $items = [];
        foreach ($blocks as $block) {
            foreach ($block['links'] as $link) {
                $items[$link['url']] = $link;
            }
        }
        if (!$items) {
            throw new InvalidArgumentException('广场没有链接');
        }
        $meta = self::meta($heading, $heading . '｜电影、电视剧、综艺与动漫', $description,
            $heading . ',电影,电视剧,综艺,动漫', MAC_PATH . $kind . '/', array_values($items), [], false);
        return $meta + ['seoBlocks'=>$blocks, 'noindex'=>false];
    }

    public static function detail(array $tag, array $films, int $page, int $total, string $sort, array $blocks): array
    {
        $url = self::tagPath($tag['slug'], $page);
        $pages = min(self::MAX_PAGES, (int)ceil($total / self::PAGE_SIZE));
        if (!$url || $page > $pages || $total < 6 || !$films || count($films) > self::PAGE_SIZE
            || !isset(self::SORTS[$sort])) {
            throw new InvalidArgumentException('标签不可展示或页码无效');
        }
        $tail = $page === 1 ? '' : ' · 第' . $page . '页';
        $default = $sort === 'hot';
        $first = $default && $page === 1;
        $items = $pager = $sorts = [];
        foreach ($films as $film) {
            $items[] = ['label'=>$film['vod_name'], 'url'=>$film['url']];
        }
        foreach (self::SORTS as $key=>$label) {
            $sorts[] = ['label'=>$label, 'active'=>$sort === $key,
                'url'=>self::tagPath($tag['slug']) . ($key === 'hot' ? '' : '?sort=' . $key)];
        }
        $suffix = $default ? '' : '?sort=' . $sort;
        foreach ([-1=>'上一页', 1=>'下一页'] as $delta=>$label) {
            $to = $page + $delta;
            if ($to >= 1 && $to <= $pages) {
                $pager[] = ['label'=>$label, 'url'=>self::tagPath($tag['slug'], $to) . $suffix];
            }
        }
        $faq = $first ? $tag['faq'] : [];
        $description = $first ? $tag['seo_description'] : $tag['tag_name'] . '，第' . $page . '页，按'
            . self::SORTS[$sort] . '排序。本页有' . implode('、', array_slice(array_column($films, 'vod_name'), 0, 3)) . '等作品。';
        $meta = self::meta($tag['tag_name'] . $tail, $tag['seo_title'] . $tail, $description,
            implode(',', $tag['seo_keywords']), $url, $items, $faq, true);
        return $meta + ['seoBlocks'=>$blocks, 'intro'=>$first ? $tag['intro'] : '', 'faq'=>$faq,
            'films'=>$films, 'sorts'=>$sorts, 'pager'=>$pager, 'pageNo'=>$page, 'pages'=>$pages, 'noindex'=>!$default];
    }

    /** 单片词页回答一个具体问题，面包屑与页面实际导航一致，不推断未经核验的角色或评分。 */
    public static function keywordJson(array $page): string
    {
        $url = $page['canonicalUrl'];
        $name = $page['term']['keyword'];
        $crumbs = [
            ['@type'=>'ListItem','position'=>1,'name'=>'首页','item'=>mac_canonical_url(MAC_PATH)],
            ['@type'=>'ListItem','position'=>2,'name'=>$page['categoryName'],'item'=>mac_canonical_url($page['categoryUrl'])],
            ['@type'=>'ListItem','position'=>3,'name'=>$name,'item'=>$url],
        ];
        return self::graph([
            ['@type'=>'WebPage','@id'=>$url . '#page','url'=>$url,'name'=>$name,'description'=>$page['description'],
                'about'=>['@type'=>'CreativeWork','name'=>$page['obj']['vod_name'],'url'=>mac_canonical_url($page['detailUrl'])],
                'breadcrumb'=>['@id'=>$url . '#crumbs']],
            ['@type'=>'BreadcrumbList','@id'=>$url . '#crumbs','itemListElement'=>$crumbs],
        ]);
    }

    private static function graph(array $nodes): string
    {
        return json_encode(['@context'=>'https://schema.org', '@graph'=>$nodes],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    private static function meta(string $heading, string $title, string $description, string $keywords,
                                 string $path, array $items, array $faq, bool $detail): array
    {
        $canonicalUrl = mac_canonical_url($path);
        $crumbs = [['label'=>'首页', 'url'=>MAC_PATH]];
        if ($detail) {
            $crumbs[] = ['label'=>'全部影视标签', 'url'=>MAC_PATH . 'tag/'];
        }
        $crumbs[] = ['label'=>$heading, 'url'=>$path];
        $list = static function (array $rows): array {
            $out = [];
            foreach ($rows as $item) {
                $out[] = ['@type'=>'ListItem', 'position'=>count($out) + 1, 'name'=>$item['label'],
                    'item'=>mac_canonical_url($item['url'])];
            }
            return $out;
        };
        $graph = [
            ['@type'=>'CollectionPage', '@id'=>$canonicalUrl . '#page', 'url'=>$canonicalUrl, 'name'=>$heading,
                'description'=>$description, 'mainEntity'=>['@id'=>$canonicalUrl . '#list'],
                'breadcrumb'=>['@id'=>$canonicalUrl . '#crumbs']],
            ['@type'=>'ItemList', '@id'=>$canonicalUrl . '#list', 'numberOfItems'=>count($items),
                'itemListElement'=>$list($items)],
            ['@type'=>'BreadcrumbList', '@id'=>$canonicalUrl . '#crumbs', 'itemListElement'=>$list($crumbs)],
        ];
        if ($faq) {
            $questions = [];
            foreach ($faq as $qa) {
                $questions[] = ['@type'=>'Question','name'=>$qa['question'],
                    'acceptedAnswer'=>['@type'=>'Answer','text'=>$qa['answer']]];
            }
            $graph[] = ['@type'=>'FAQPage', '@id'=>$canonicalUrl . '#faq', 'isPartOf'=>['@id'=>$canonicalUrl . '#page'],
                'mainEntity'=>$questions];
        }
        $jsonLd = self::graph($graph);
        return compact('title','heading','description','keywords','canonicalUrl','jsonLd','crumbs');
    }
}
