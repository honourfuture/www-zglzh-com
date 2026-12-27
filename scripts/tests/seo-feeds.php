<?php
// 保留海螺原始 maccms:vod / maccms:art 循环。文章、影片、片单和词均来自同一隔离库。
use app\index\controller\Art;
use app\index\controller\Rss;
use app\index\controller\Vod;
use think\Cache;
use think\Db;
use think\Request;
use think\Response;
use think\Route;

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
$article = $db['prefix'] . 'art';
$sql = file_get_contents(APP_PATH . 'install/sql/install.sql');
webCheck(preg_match('/CREATE TABLE .mac_art. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $sql, $matches), '文章表结构变化');
Db::execute("CREATE TEMPORARY TABLE $article " . $matches[1]);
$special = '甲 & 乙 ]]> 第三期';
Db::name('Art')->insert(['art_id'=>42,'type_id'=>31,'art_status'=>1,'art_name'=>'文章' . $special,
    'art_time'=>time(),'art_content'=>'<p>正文' . $special . '</p>','art_note'=>'','art_title'=>'标题']);
Db::execute("UPDATE $vod SET vod_status=0 WHERE vod_id BETWEEN 7 AND 481");
Db::execute("UPDATE $vod SET vod_time=?,vod_name=?,vod_content=? WHERE vod_id=1",
    [time(), '电影' . $special, '<p>简介' . $special . '</p>']);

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
foreach (['index','baidu','google'] as $name) {
    Request::create("https://www.zglzh.com/rss/$name.xml")->module('index')->controller('Rss')->action($name);
    ob_start();
    (new Rss())->$name();
    $doc = simplexml_load_string(ob_get_clean(), 'SimpleXMLElement', LIBXML_NONET);
    webCheck($doc !== false, "$name XML 无法解析");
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
        $videos = $doc->xpath('//*[local-name()="content_loc"]');
        webCheck(count($videos) === 7, 'Google 影片链接缺失');
        foreach ($videos as $item) {
            $path = $checkPage((string)$item);
            webCheck(!isset($seen[$path]), "Google 播放地址重复 $path");
            $seen[$path] = true;
        }
        $titles = array_map('trim', $doc->xpath('//*[local-name()="title"]'));
        webCheck(in_array('电影' . $special, $titles, true), 'Google 视频标题实体编码丢失');
    }
}
echo "PASS  full Conch XML feeds, original VOD/article loops and playback, unique 200 URLs, XML entities\n";
