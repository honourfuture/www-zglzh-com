<?php
// 与控制器回归共用随机前缀临时表。不会调用模板安装器、线上首页或外部 HTTP。
use think\Cache;
use think\Db;
use think\Template;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/fixtures/video-web.php';

$links = model('SeoLinks');
$template = new Template(['view_path'=>$base, 'taglib_pre_load'=>'app\common\taglib\Maccms']);
foreach (['index/index','vod/type','vod/show','vod/detail','vod/play','vod/search','kw/index',
    'public/menus','public/foot','rss/baidu','rss/google','rss/index'] as $name) {
    $source = $compiled = file_get_contents($base . $name . '.html');
    $template->parse($compiled);
    token_get_all($compiled, TOKEN_PARSE);
    if (strpos($name, 'public/') === 0) {
        webCheck(substr_count($source, "model('SeoLinks')->menu(") === 1, "$name 公共入口重复或缺失");
    } elseif (strpos($name, 'rss/') !== 0) {
        webCheck(substr_count($source, '{include file="module/seo-links"}') === 1, "$name 组件重复或缺失");
    }
}
foreach ([3=>'综艺',4=>'动漫'] as $root=>$title) {
    $types[$root] = ['type_id'=>$root,'type_pid'=>0,'type_mid'=>1,'type_en'=>"c$root",'type_name'=>$title,'type_status'=>1];
    $guest[1]['group_popedom'][$root] = [2=>1,3=>1];
}
$guest[1]['group_type'] = ',1,2,3,4,20,21,';
Cache::set('test_type_list', $types);
Cache::set('test_group_list', $guest);
Db::execute("UPDATE $vod SET type_id=3 WHERE vod_id BETWEEN 100 AND 120");
Db::execute("UPDATE $vod SET type_id=4 WHERE vod_id BETWEEN 121 AND 140");
Db::execute("UPDATE $vod SET vod_lang='粤语' WHERE vod_id BETWEEN 1 AND 5");
foreach (array_merge(range(1, 22), [99,100,101,102,121,122,123]) as $id) {
    foreach (['watch'=>'播放线路', 'info'=>'剧情介绍','combo'=>'选片指南'] as $intent=>$suffix) {
        Db::execute("INSERT INTO $terms (vod_id,keyword,slug,intent,source,score,status,batch_id,created_at,updated_at)
            VALUES (?,?,?,?,'template',?,1,'fixture',NOW(),NOW())",
            [$id,"影片$id$suffix",sha1("$id/$intent"),$intent,1000-$id]);
    }
}
function labels(array $blocks, string $name): array
{
    $block = array_column($blocks, null, 'title')[$name] ?? [];
    return array_column($block['links'] ?? [], 'label');
}
$home = $links->blocks('home');
webCheck($home === $links->blocks('home') && count(labels($home, '精选片单')) === 2
    && count(labels($home, '热门搜索')) === 10, '首页配额、资料不足时留空、稳定轮换');
webCheck($links->menu('tag') && $links->menu('kw'), '公共入口');
$hub = $links->hub('kw');
webCheck(!array_filter(array_column($hub, 'more')), '不能向游客推荐未开放的根频道');
$guest[1]['group_popedom'][1][1] = 1;
Cache::set('test_group_list', $guest);
$more = array_column($links->hub('kw'), 'more', 'title');
webCheck(count(array_filter($more)) === 1 && $more['电影热搜']['label'] === '电影频道', '频道入口未按游客列表权限开放');
foreach (['电影热搜'=>12,'电视剧热搜'=>1,'综艺热搜'=>3,'动漫热搜'=>3] as $title=>$limit) {
    $labels = labels($hub, $title);
    webCheck(count($labels) === $limit && count(array_unique(preg_replace('/[^\d]+/u', '', $labels))) === $limit,
        "$title 额度或同片去重");
}
$channel = $links->blocks('type', ['type_id'=>1]);
webCheck(count(labels($channel, '相关热搜')) === 8 && count(labels($channel, '相关片单')) === 2, '频道未按子树召回');
$filters = ['area'=>'中国香港','year'=>'2025','class'=>'动作','lang'=>'粤语','page'=>1,'tag'=>'虚假标签'];
$show = $links->blocks('show', ['type_id'=>20,'filters'=>$filters]);
webCheck(count(labels($show, '相关热搜')) === 5 && count(labels($show, '相关片单')) === 2, '筛选交集错误');
$filters['area'] = '美国';
webCheck(!$links->blocks('show', ['type_id'=>20,'filters'=>$filters]), '不应回退到全站推荐');
$deep = $links->blocks('show', ['type_id'=>20, 'ids'=>[99], 'filters'=>['page'=>3]]);
webCheck(labels($deep, '相关热搜') === ['影片99播放线路'] && count(labels($deep, '相关片单')) === 1
    && !$links->blocks('show', ['type_id'=>20,'ids'=>[]]), '筛选页应以此页真实影片进行反查');
Db::execute("UPDATE $vod SET vod_lang='日语' WHERE vod_id=180");
$late = $links->blocks('show', ['type_id'=>20, 'ids'=>range(1,180), 'filters'=>['lang'=>'日语']]);
webCheck(labels($late, '相关片单') === ['动作 & 电影1'], '分批读取影片后应保留第二批独有的匹配');

$film = ['vod_id'=>1, 'type_id'=>20];
$play = $links->blocks('play', $film);
// 两个位置只固定首位，末位在本片的另两个意图间按北京时间日期轮换。
$other = labels($play, '本片其他看点');
webCheck(count($other) === 2 && $other[0] === '影片1播放线路'
    && in_array($other[1], ['影片1剧情介绍','影片1选片指南'], true)
    && $play === $links->blocks('play', $film) && count(labels($play, '本片标签')) === 2, '播放入口');
$own = ['影片1播放线路'=>'/kw/' . sha1('1/watch') . '.html', '外站'=>'https://example.org/'];
$detail = $links->blocks('detail', $film + ['own'=>$own]);
webCheck(labels($detail, '本片其他看点') === ['影片1播放线路'], '未复用本片词或接受非站内地址');
$related = $links->blocks('kw', $film + ['exclude_slug'=>sha1('1/watch')]);
webCheck(count(labels($related, '本片其他看点')) === 2 && count(labels($related, '同类热搜')) === 6
    && strpos(json_encode($related), sha1('1/watch')) === false, '单片词自链或延伸错误');
$playlist = $links->blocks('tag', ['tag'=>['tag_id'=>1], 'ids'=>[99], 'page'=>5]);
$words = labels($playlist, '片单热搜');
webCheck(count($words) === 8 && strpos($words[0], '影片99') === 0 && strpos(implode(',', $words), '482') === false
    && strpos(json_encode($playlist), 'action-movies') === false, '深页未优先本页、引用历史版本或自链');
$results = $links->blocks('search', ['ids'=>[1,2,3,4,5,6,7], 'empty'=>false]);
webCheck(count(labels($results, '相关热搜')) === 4 && count(labels($results, '相关标签')) === 2, '有结果搜索');
$aliasBlocks = $links->blocks('search', ['word'=>'动作 片', 'empty'=>true]);
webCheck(count(labels($aliasBlocks, '相关标签')) === 1 && count(labels($aliasBlocks, '相关热搜')) === 6, '审核别名没有命中');
$exact = $links->blocks('search', ['word'=>'影片1播放线路','empty'=>true]);
webCheck(labels($exact, '相关热搜') === ['影片1播放线路'], '精确规范词未命中');
$unknown = $links->blocks('search', ['word'=>'<script>测试</script>','empty'=>true]);
webCheck(labels($unknown, '换个方式找片') === ['全部标签','热搜广场'] && count($unknown) === 1, '无关检索仅允许广场链接');

$source = file_get_contents($base . 'index/index.html');
$source = preg_replace('~\{include file="(?!module/(?:seo-links|movie-longtail))[^"]+"\}~', '', $source);
$render = static function () use ($source,$template) {
    ob_start();
    $template->display($source, ['maccms'=>['aid'=>1]]);
    return ob_get_clean();
};
$html = $render();
webCheck(strpos($html, '动作 &amp; 电影1') !== false && strpos($html, '热门电影搜索') === false
    && substr_count($html, 'href="/kw/') === 11 && substr_count($html, 'href="/tag/') === 3, '真实首页新版挂载');
putenv('SEO_VIDEO_LANDING=0');
webCheck(!$links->menu('tag') && !$links->menu('kw') && !$links->blocks('play',$film)
    && strpos($render(), '热门电影搜索') !== false, '旧模板软切换');
putenv('SEO_VIDEO_LANDING=1');
Db::execute("UPDATE $vod SET vod_status=0");
webCheck(!$links->menu('kw') && !$links->menu('tag') && !$links->blocks('home')
    && strpos($render(), 'hl-movie-searches') === false, '下架后仍有空模块');
// 旧电影入口可以指定其他根分类。独立页仍有效，但不应把空的四类广场提交给爬虫。
$types[5] = ['type_id'=>5,'type_pid'=>0,'type_mid'=>1,'type_en'=>'archive','type_name'=>'旧电影','type_status'=>1];
$guest[1]['group_popedom'][5] = [1=>1,2=>1,3=>1];
$guest[1]['group_type'] .= '5,';
Cache::set('test_type_list', $types);
Cache::set('test_group_list', $guest);
Db::execute("UPDATE $vod SET vod_status=1,type_id=5 WHERE vod_id=1");
webCheck(model('VodLongtail')->active([5]) && !$links->menu('kw') && !$links->hub('kw')
    && !model('VodTagPage')->sitemapItems(), '旧根单片词错误开放空广场');
echo "PASS  Conch templates, four channels, contextual links, exact search, deduplication, rollback switch\n";
