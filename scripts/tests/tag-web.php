<?php
use app\index\controller\Rss;
use think\App;
use think\Cache;
use think\Config;
use think\Db;
use think\Loader;
use think\Request;
use think\Route;

require __DIR__ . '/fixtures/video-web.php';

// 真实经过 ThinkPHP 路由和动作分发，避免手动调用 index 掩盖框架提前返回的错误。
$dispatchLanding = static function (string $path, int $code) {
    $request = Request::create('https://www.zglzh.com' . $path);
    $dispatch = App::routeCheck($request, Config::get());
    $response = App::module($dispatch['module'], Config::get(), $dispatch['convert'] ?? null);
    Loader::clearInstance();
    webCheck($response && $response->getCode() === $code, "真实分发状态错误 $path");
    if ($code === 404) {
        webCheck($response->getHeader('X-Robots-Tag') === 'noindex' && $response->getHeader('Cache-Control') === 'no-store',
            "错误路径缺少 noindex 或 no-store $path");
    }
};
foreach (['/tag/index','/tag/action-movies.xml','/tag/action-movies.html/more','/kw/index','/kw/abc.html','/kw/hub'] as $bad) {
    $dispatchLanding($bad, 404);
}
// 独立临时目录模拟上线前已有的 runtime/route.php，验证 _empty 兼容路径。
$currentRoutes = $legacyRoutes = Route::rules(true);
foreach ($legacyRoutes as $method=>$rules) {
    if ($method !== 'pattern') {
        foreach (preg_grep('~^(?:tag|kw)(?:/|$)~', array_keys($rules)) as $rule) {
            unset($legacyRoutes[$method][$rule]);
        }
    }
}
file_put_contents(RUNTIME_PATH . 'route.php', '<?php return ' . var_export($legacyRoutes, true) . ';');
$GLOBALS['config']['app']['cache_page'] = 0;
try {
    foreach (['/tag/', '/kw/', $tag, '/tag/action-movies-2.html?sort=score', $kw] as $path) {
        $dispatchLanding($path, 200);
    }
    $dispatchLanding('/tag/retired.html', 301);
    $dispatchLanding('/tag/action-movies-21.html', 404);
    $dispatchLanding('/kw/absent.html', 404);
} finally {
    unlink(RUNTIME_PATH . 'route.php');
    Route::rules($currentRoutes);
    $GLOBALS['config']['app']['cache_page'] = 1;
}

foreach (['/tag','/kw'] as $hub) {
    webCheck($visit($hub, 301)->getHeader('Location') === $hub . '/', '广场未规范化');
    $html = $visit($hub . '/')->getContent();
    $writes = Cache::$writeTimes;
    webCheck(strpos($html, 'CollectionPage') !== false && strpos($html, 'ItemList') !== false
        && $visit($hub . '/?utm_source=test')->getContent() === $html && $writes === Cache::$writeTimes, '广场缓存或 JSON-LD 异常');
}
webCheck($visit('/tag/action-movies-1.html?sort=score', 301)->getHeader('Location') === "$tag?sort=score", '首屏规范化');
webCheck($visit("$tag?sort=hot", 301)->getHeader('Location') === $tag, '默认排序规范化');
foreach (['old-action','retired'] as $slug) {
    webCheck($visit("/tag/$slug.html", 301)->getHeader('Location') === $tag, '跳转未指向有效主词');
}
foreach (['/tag/gone-forever.html','/tag/chain-jump.html','/tag/draft-test.html','/tag/index.html?slug=action-movies',
    '/tag/action-movies-0.html','/tag/action-movies-02.html','/tag/action-movies-21.html','/tag/six-movies-2.html',
    '/tag/action-movies.xml',"$tag?sort=unknown","$tag?sort[]=new",'/kw/abc.html','/kw/?sort=new'] as $bad) {
    $visit($bad, 404);
}
$first = $visit($tag, 200, true)->getContent();
webCheck(preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $first, $match), '缺少结构化数据');
$graph = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR)['@graph'];
webCheck(array_column($graph, '@type') === ['CollectionPage','ItemList','BreadcrumbList','FAQPage']
    && count($graph[1]['itemListElement']) === 24 && $graph[1]['itemListElement'][0]['name'] === '影片1'
    && strpos($first, '/tag/action-movies-2.html') !== false, '首页片单、问答或分页错误');
$next = $visit('/tag/action-movies-2.html')->getContent();
webCheck(strpos($next, '影片25</h3>') !== false && strpos($next, 'FAQPage') === false, '第二页错位');
$last = $visit('/tag/action-movies-20.html')->getContent();
webCheck(strpos($last, '影片480</h3>') !== false && strpos($last, '-21.html') === false, '未封顶 20 页');
foreach (['score'=>481,'new'=>480] as $sort=>$number) {
    $response = $visit("$tag?sort=$sort");
    $sorted = $response->getContent();
    webCheck($response->getHeader('X-Robots-Tag') === 'noindex, follow'
        && strpos($sorted, 'name="robots" content="noindex,follow"') !== false && strpos($sorted, 'ld+json') === false
        && preg_match('~<h3 [^>]*>影片(\d+)</h3>~', $sorted, $match) && (int)$match[1] === $number
        && strpos($sorted, "-2.html?sort=$sort") !== false && $sorted !== $first, '排序、分页或索引异常');
    $writes = Cache::$writeTimes;
    $hit = $visit("$tag?sort=$sort&tracking=1");
    webCheck($hit->getHeader('X-Robots-Tag') === 'noindex, follow' && $hit->getContent() === $sorted
        && $writes === Cache::$writeTimes, '缓存后排序页失去 noindex');
}
$model = model('VodTagPage');
webCheck($model->byWord('《动作 片》')['slug'] === 'action-movies' && !$model->byWord('动作')
    && count($model->forVod(1)) === 2 && !$model->forVod(482) && $model->forVod(481)[1]['ids'] === [481], '别名、反查或历史版本泄漏');

// 同一页码的默认序列完全失效后，评分序列不能继续返回 canonical 指向 404 的缓存。
$scorePage = '/tag/action-movies-2.html?sort=score';
$visit($scorePage);
Db::execute("UPDATE $vod SET vod_status=0 WHERE vod_id BETWEEN 25 AND 48");
$visit('/tag/action-movies-2.html', 404);
$visit($scorePage, 404);
Db::execute("UPDATE $vod SET vod_status=1 WHERE vod_id BETWEEN 25 AND 48");

// 第 25 位的电视剧可证明跨类覆盖，不能补足只剩 5 部的电影首屏。
Db::execute("UPDATE $page SET category_id=0,match_rules=?,valid_count=25 WHERE tag_id=7",
    ['{"roots":[1,2],"genre_any":["动作"]}']);
$proof = ['(7,1,482,2,21,25,25,25)'];
for ($rank = 7; $rank <= 24; ++$rank) {
    $proof[] = "(7,1,$rank,1,20,$rank,$rank,$rank)";
}
Db::execute("INSERT INTO $map VALUES " . implode(',', $proof));
$visit('/tag/six-movies.html');
$visit('/tag/six-movies-2.html');
Db::execute("UPDATE $vod SET vod_status=0 WHERE vod_id BETWEEN 6 AND 24");
$visit('/tag/six-movies.html', 404);
$visit('/tag/six-movies-2.html', 404);
webCheck(!$model->forVod(482) && !isset($model->active()[7]), '根分类举证作品计入首屏可见数量');
Db::execute("UPDATE $vod SET vod_status=1 WHERE vod_id BETWEEN 6 AND 24");
Db::execute("DELETE FROM $map WHERE tag_id=7 AND hot_rank>6");
Db::execute("UPDATE $page SET category_id=1,match_rules=?,valid_count=6 WHERE tag_id=7", ['{"genre_any":["动作"]}']);
$body = $visit($kw, 200, true)->getContent();
webCheck(preg_match('~<script type="application/ld\+json">(.+?)</script>~s', $body, $json), '单片词缺 JSON-LD');
$graph = json_decode($json[1], true, 32, JSON_THROW_ON_ERROR)['@graph'];
webCheck($graph[0]['@type'] === 'WebPage' && $graph[0]['url'] === mac_canonical_url($kw)
    && $graph[0]['about']['url'] === mac_canonical_url('/show/482.html')
    && $graph[1]['itemListElement'][2]['name'] === '影片482选集', '单片词 JSON-LD 与可见内容不符');
webCheck(strpos($body, '/player/482/index_1_2.html') !== false && strpos($body, '第2集') !== false, '选集承诺无真实入口');
$writes = Cache::$writeTimes;
webCheck($visit($kw . '?utm_source=test')->getContent() === $body && $writes === Cache::$writeTimes, '选集页缓存未命中');
Db::execute("UPDATE $vod SET vod_play_url=? WHERE vod_id=482", ['第1集$https://private.example/1']);
$updated = $visit($kw)->getContent();
webCheck(strpos($updated, '/player/482/index_1_2.html') === false && strpos($updated, '第2集') === false
    && strpos($updated, '第1集') !== false, '部分剧集撤销后仍命中旧选集缓存');
Db::execute("UPDATE $vod SET vod_play_url=? WHERE vod_id=482", ['正片$https://private.example/1']);
webCheck($visit($kw, 301)->getHeader('Location') === '/show/482.html', '无集号证据时未撤销选集承诺');
Db::execute("UPDATE $vod SET vod_play_url=? WHERE vod_id=482",
    ['第1集$https://private.example/1#第2集$https://private.example/2']);

$xmlPage = static function (string $name): string {
    Request::create("https://www.zglzh.com/rss/$name.xml")->module('index')->controller('Rss')->action($name);
    ob_start();
    (new Rss())->$name();
    return ob_get_clean();
};
$feed = static function (string $name) use ($xmlPage, $visit): array {
    $before = Cache::$writeTimes;
    $xml = $xmlPage($name);
    $writes = Cache::$writeTimes;
    webCheck($before < $writes && $xmlPage($name) === $xml && Cache::$writeTimes === $writes, "$name 缓存写入或命中失败");
    $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
    webCheck($doc !== false, "$name XML 解析失败");
    $rss = $name === 'index';
    webCheck($doc->getName() === ($rss ? 'rss' : 'urlset'), "$name 根元素错误");
    $nodes = $doc->xpath($rss ? '/rss/channel/item/link' : '/*[local-name()="urlset"]/*[local-name()="url"]/*[local-name()="loc"]');
    $urls = [];
    foreach ($nodes as $node) {
        $url = (string)$node;
        $path = parse_url($url, PHP_URL_PATH);
        webCheck($url === 'https://www.zglzh.com' . $path && !isset($urls[$path]), "$name 重复或非规范链接 $url");
        $response = $visit($path);
        webCheck(!$response->getHeader('X-Robots-Tag') && strpos($response->getContent(), 'noindex') === false, "$url 不可收录");
        $urls[$path] = true;
    }
    return $urls;
};
foreach (['baidu','google','index'] as $name) {
    $urls = $feed($name);
    webCheck(isset($urls[$tag], $urls[$kw], $urls['/tag/six-movies.html']) && count($urls) === ($name === 'index' ? 3 : 5)
        && ($name === 'index' || isset($urls['/tag/'], $urls['/kw/'])), "$name 收录范围错误");
}

// 无需清缓存，禁播、版权和匹配资料变更应立即影响旧页面、反查及 XML。
$thin = '/tag/six-movies.html';
$visit($thin);
$writes = Cache::$writeTimes;
$visit($thin);
webCheck($writes === Cache::$writeTimes, '片单未命中缓存');
// 版本 2 即使输出恰好相同，也不应借用版本 1 的缓存。
$copy = [];
for ($rank = 1; $rank <= 6; ++$rank) {
    $copy[] = "(7,2,$rank,1,20,$rank,$rank,$rank)";
}
Db::execute("INSERT INTO $map VALUES " . implode(',', $copy));
Db::execute("UPDATE $page SET active_version=2 WHERE tag_id=7");
$visit($thin);
webCheck($writes < Cache::$writeTimes, '切换活动版本仍命中旧缓存');
foreach (["vod_play_url=''",'vod_copyright=1',"vod_class='历史'"] as $change) {
    Db::execute("UPDATE $vod SET $change WHERE vod_id=1");
    $visit($thin, 404);
    webCheck(!$model->forVod(1) && strpos($visit($tag)->getContent(), '影片1</h3>') === false, '失效作品仍能反查或命中旧 HTML');
    Db::execute("UPDATE $vod SET vod_play_url='https://private.example/play',vod_copyright=0,vod_class='动作' WHERE vod_id=1");
}
Db::execute("UPDATE $page SET status=3 WHERE tag_id=1");
$visit($tag, 404);
$visit('/tag/old-action.html', 404);
webCheck(strpos($visit('/tag/')->getContent(), $tag) === false, '已下线标签仍在广场缓存中');
Db::execute("UPDATE $terms SET status=0 WHERE vod_id=482");
$visit($kw, 301);
$visit('/kw/', 404);
Db::execute("UPDATE $vod SET vod_status=0 WHERE vod_id=482");
$visit($kw, 404);
$guest[1]['group_popedom'][20][3] = 0;
Cache::set('test_group_list', $guest);
$visit('/tag/', 404);
$visit($thin, 404);
webCheck(!$model->hasVisible() && !$model->forVod(2) && !$model->byWord('动作片'), '权限撤回后仍有标签入口');
foreach (['baidu','google','index'] as $name) {
    webCheck(!$feed($name), "$name 仍收录已失效页面");
}
echo "PASS  tag and kw hubs, actual templates and routes, three rankings, 20-page boundary, canonical, JSON-LD, 200/301/404, cached revocations, three XML feeds\n";
