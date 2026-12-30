<?php
// 使用海螺完整模板。文章、影片、片单和词均来自同一隔离库。
use app\index\controller\Art;
use app\index\controller\Rss;
use app\index\controller\Vod;
use think\Cache;
use think\Db;
use think\Request;
use think\Response;
use think\Route;
use think\Template;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/fixtures/video-web.php';

foreach (['index','baidu','google'] as $name) {
    copy($base . "rss/$name.html", RUNTIME_PATH . "rss/$name.html");
}
// 保留实际路由、控制器、权限和文章/影片查询。详情及播放页只显示 ID 与标题，不执行模板安装器或拉流。
foreach (['vod','art'] as $kind) {
    mkdir(RUNTIME_PATH . $kind, 0700);
    $template = '<h1 data-id="{$obj.' . $kind . '_id}">{$obj.' . $kind . '_name|htmlspecialchars}</h1>';
    file_put_contents(RUNTIME_PATH . $kind . '/detail.html', $template);
}
file_put_contents(RUNTIME_PATH . 'vod/play.html', '<h1 data-id="{$obj.vod_id}">{$obj.vod_name|htmlspecialchars}</h1>');
$GLOBALS['config']['app']['cache_page'] = 0;
$GLOBALS['config']['app']['cache_core'] = 0;
$GLOBALS['config']['rewrite']['art_id'] = 0;
$GLOBALS['config']['view']['art_detail'] = 0;
$types[30] = ['type_id'=>30,'type_pid'=>0,'type_mid'=>2,'type_en'=>'news','type_name'=>'资讯','type_status'=>1];
$types[31] = ['type_id'=>31,'type_pid'=>30,'type_mid'=>2,'type_en'=>'story','type_name'=>'故事','type_status'=>1];
$guest[1]['group_id'] = 1;
$guest[1]['group_type'] = ',1,2,20,21,30,31,';
$guest[1]['group_popedom'][31] = [2=>1];
Cache::set('test_type_list', $types);
Cache::set('test_group_list', $guest);
$special = '甲 & 乙 ]]> 第三期';
Db::name('Art')->insert(['art_id'=>42,'type_id'=>31,'art_status'=>1,'art_name'=>'文章' . $special,
    'art_time'=>time(),'art_content'=>'<p>正文' . $special . '</p>','art_note'=>'','art_title'=>'标题']);
Db::execute("UPDATE $vod SET vod_status=0 WHERE vod_id BETWEEN 7 AND 481");
Db::execute("UPDATE $vod SET vod_pic=CONCAT('upload/',vod_id,'.jpg') WHERE vod_id<>6");
Db::execute("UPDATE $vod SET vod_content=? WHERE vod_id=3", ["简介\x01" . str_repeat('长', 2100)]);
Db::execute("UPDATE $vod SET vod_time=?,vod_name=?,vod_content=? WHERE vod_id=1",
    [time(), '电影' . $special, '<p>简介' . $special . '</p>']);
Db::execute("UPDATE $vod SET vod_play_from=?,vod_play_url=?,vod_pic=? WHERE vod_id=2",
    ['off$$$ok', 'bad$$$bad#第2集$https://private.example/2', 'upload/pic a.jpg']);

$paths = [$tag,'/tag/six-movies.html',$kw];
$checkPage = static function (string $url) use ($visit, $special): string {
    $path = parse_url($url, PHP_URL_PATH);
    webCheck($path && $url === 'https://www.zglzh.com' . $path, "非规范链接 $url");
    $request = Request::create($url);
    $dispatch = Route::check($request, $request->path());
    webCheck($dispatch && $dispatch['type'] === 'module', "缺少路由 $url");
    [, $controller, $action] = $dispatch['module'];
    if (in_array($controller, ['kw','tag'], true)) {
        $response = $visit($path);
    } else {
        webCheck(in_array("$controller/$action", ['vod/detail','art/detail','vod/play'], true), "意外的目标 $url");
        $id = (int)$request->route('id');
        $request->module('index')->controller(ucfirst($controller))->action($action);
        $page = $controller === 'vod' ? new Vod() : new Art();
        $result = $page->$action();
        $response = $result instanceof Response ? $result : Response::create($result, 'html', http_response_code() ?: 200);
        $body = $response->getContent();
        webCheck($id > 0 && strpos($body, 'data-id="' . $id . '"') !== false, "详情或播放页 ID 不符 $url");
        if ($id === 1 || $id === 42) {
            webCheck(strpos($body, htmlspecialchars($special)) !== false, "详情缺少实际查询内容 $url");
        }
    }
    webCheck($response->getCode() === 200 && !$response->getHeader('Location') && !$response->getHeader('X-Robots-Tag')
        && strpos($response->getContent(), 'noindex') === false, "链接不可索引 $url");
    return $path;
};
$renderFeed = static function (string $name): string {
    Request::create("https://www.zglzh.com/rss/$name.xml")->module('index')->controller('Rss')->action($name);
    ob_start();
    (new Rss())->$name();
    return ob_get_clean();
};
$template = new Template(['view_path'=>RUNTIME_PATH, 'taglib_pre_load'=>'app\common\taglib\Maccms']);
foreach (['index','baidu','google'] as $name) {
    $xml = $renderFeed($name);
    $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
    webCheck($doc !== false, "$name XML 无法解析");
    // 后台 Make::rss() 直接渲染模板，没有前台控制器传入的 feedItems。
    ob_start();
    $template->display(file_get_contents($base . "rss/$name.html"), ['maccms'=>$config['site']]);
    $direct = ob_get_clean();
    $withoutClock = static function ($body) {
        return preg_replace('~<pubDate>[^<]+</pubDate>~', '', $body, 1);
    };
    webCheck($withoutClock($direct) === $withoutClock($xml), "$name 直接渲染与控制器清单不同");
    $rss = $name === 'index';
    $urls = $doc->xpath($rss ? '/rss/channel/item/link' : '/*[local-name()="urlset"]/*[local-name()="url"]/*[local-name()="loc"]');
    $seen = [];
    foreach ($urls as $child) {
        $path = $checkPage((string)$child);
        webCheck(!isset($seen[$path]), "$name 重复链接 $path");
        $seen[$path] = true;
    }
    $expected = array_merge($paths, ['/show/1.html','/show/2.html','/show/3.html','/show/4.html','/show/5.html',
        '/show/6.html','/show/482.html','/artdetail-42.html'], $rss ? [] : ['/kw/','/tag/']);
    webCheck(!array_diff($expected, array_keys($seen)) && count($seen) === count($expected), "$name 链接范围错误 " . implode(',', array_keys($seen)));
    $moviePaths = array_values(preg_grep('~^/show/~', array_keys($seen)));
    webCheck($moviePaths === ['/show/1.html','/show/482.html','/show/6.html','/show/5.html','/show/4.html','/show/3.html','/show/2.html'],
        "$name 回表未保留更新时间降序、相同时间主键降序");
    if ($rss) {
        $titles = $descriptions = [];
        foreach ($doc->channel->item as $item) {
            $titles[] = trim($item->title);
            $descriptions[] = trim($item->description);
            webCheck((string)$item->link === (string)$item->guid, 'RSS GUID 与链接不一致');
        }
        foreach (['电影'=>'简介','文章'=>'正文'] as $title=>$description) {
            webCheck(in_array($title . $special, $titles, true)
                && in_array($description . $special, $descriptions, true), 'RSS 实体编码或原文丢失');
        }
    } elseif ($name === 'google') {
        $videos = $doc->xpath('//*[local-name()="player_loc"]');
        webCheck(count($videos) === 6 && !$doc->xpath('//*[local-name()="content_loc"]')
            && count($doc->xpath('//*[local-name()="thumbnail_loc"]')) === 6, 'Google 播放器或缩略图字段错误');
        foreach ($doc->xpath('//*[local-name()="description"]') as $text) {
            webCheck(mb_strlen((string)$text, 'UTF-8') <= 2048, '视频描述截断失败');
        }
        foreach ($videos as $item) {
            $path = $checkPage((string)$item);
            webCheck(!isset($seen[$path]), "Google 播放地址重复 $path");
            $seen[$path] = true;
        }
        webCheck(isset($seen['/player/2/index_2_2.html']), 'Google 未选择实际可用的原线路及集号');
        $images = array_map('strval', $doc->xpath('//*[local-name()="image"]/*[local-name()="loc"]'));
        webCheck(count($images) === 6 && in_array('https://www.zglzh.com/upload/pic%20a.jpg', $images, true)
            && !isset($seen['/player/6/index_1_1.html']), '本地海报应为绝对 URL，缺图保留详情但不报视频');
        $titles = array_map('trim', $doc->xpath('//*[local-name()="title"]'));
        webCheck(in_array('电影' . $special, $titles, true), 'Google 视频标题实体编码丢失');
    }
}
// 同时启用列表和整页缓存，保持长尾、标签 URL 不变，只改变原始文章、影片与播放权限。
$GLOBALS['config']['app']['cache_page'] = 1;
$GLOBALS['config']['app']['cache_core'] = 1;
Db::execute("UPDATE $vod SET vod_status=1,vod_time=? WHERE vod_id=55", [time()]);
foreach (['index','baidu','google'] as $name) {
    $xml = $renderFeed($name);
    $writes = Cache::$writeTimes;
    webCheck($xml === $renderFeed($name) && $writes === Cache::$writeTimes
        && strpos($xml, '/show/55.html') !== false && strpos($xml, '/artdetail-42.html') !== false, "$name 缓存未命中");
}
Db::execute("UPDATE $article SET art_status=0 WHERE art_id=42");
Db::execute("UPDATE $vod SET vod_status=0 WHERE vod_id=55");
Db::execute("UPDATE $vod SET vod_play_url='' WHERE vod_id=2");
foreach (['index','baidu','google'] as $name) {
    $xml = $renderFeed($name);
    webCheck(simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET)
        && strpos($xml, '/show/55.html') === false && strpos($xml, '/artdetail-42.html') === false
        && strpos($xml, '/player/2/') === false && strpos($xml, '/show/2.html') !== false
        && strpos($xml, 'private.example') === false, "$name 仍含已下架、不可播或私有地址");
}
$guest[1]['group_popedom'][20][3] = 0;
Cache::set('test_group_list', $guest);
$xml = $renderFeed('google');
webCheck(strpos($xml, '/player/1/') === false && strpos($xml, '/show/1.html') !== false
    && strpos($xml, '/player/482/') !== false, '仅撤销一类播放权时站点地图范围错误');
$guest[1]['group_popedom'][20][2] = 0;
Cache::set('test_group_list', $guest);
Db::execute("UPDATE $vod SET vod_status=1,vod_time=? WHERE vod_id BETWEEN 100 AND 210", [time()]);
foreach (['index','baidu','google'] as $name) {
    $xml = $renderFeed($name);
    webCheck(strpos($xml, '/show/1.html') === false && strpos($xml, '/show/482.html') !== false,
        "$name 未复核详情权限");
}
echo "PASS  full Conch XML feeds, public catalog, valid playback, unique 200 URLs and cached revocations\n";
