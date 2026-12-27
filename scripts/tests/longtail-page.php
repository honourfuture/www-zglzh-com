<?php
// 用正式的路由、控制器、缓存和海螺模板测试生命周期。MySQL 对象限于当前连接的临时表。
use app\index\controller\Kw;
use think\App;
use think\Cache;
use think\Config;
use think\Db;
use think\Request;
use think\Route;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function checkKwPage($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

define('APP_PATH', dirname(__DIR__, 2) . '/application/');
putenv('SEO_VIDEO_LANDING=1');
define('ENTRANCE', 'index');
define('IN_FILE', '/index.php');
$db = require APP_PATH . 'database.php';
checkKwPage($db['hostname'] === '127.0.0.1' && !$db['dsn'] && stripos($db['database'], 'test') !== false
    && $db['database'] === getenv('MACCMS_DB_DATABASE'), '请显式指定本机 MySQL 测试库');
$db['prefix'] = 'kw_' . bin2hex(random_bytes(5)) . '_';
define('RUNTIME_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . $db['prefix'] . DIRECTORY_SEPARATOR);
define('TEMP_PATH', RUNTIME_PATH);
checkKwPage(mkdir(RUNTIME_PATH . 'kw', 0700, true), '无法建立独立缓存目录');
register_shutdown_function(static function () {
    foreach (glob(RUNTIME_PATH . '*.php') as $file) {
        unlink($file);
    }
    unlink(RUNTIME_PATH . 'kw/index.html');
    rmdir(RUNTIME_PATH . 'kw');
    rmdir(RUNTIME_PATH);
});
require dirname(__DIR__, 2) . '/thinkphp/base.php';
require THINK_PATH . 'helper.php';
require APP_PATH . 'common.php';
restore_exception_handler();
think\Loader::addNamespace('app', APP_PATH);
$_SERVER += ['HTTP_USER_AGENT'=>'test', 'HTTP_HOST'=>'www.zglzh.com', 'SERVER_PORT'=>443,
    'SERVER_NAME'=>'www.zglzh.com', 'REQUEST_URI'=>'/', 'HTTPS'=>'on'];
$base = ROOT_PATH . 'template/conch/html/';
// 主体保留实际模板。隔离公共导航的其他数据表和 public/meta 的主题安装逻辑。
$html = file_get_contents($base . 'kw/index.html');
$html = str_replace('{include file="module/seo-links"}', file_get_contents($base . 'module/seo-links.html'), $html);
$html = str_replace('{include file="public/include"}', file($base . 'public/include.html')[0], $html);
file_put_contents(RUNTIME_PATH . 'kw/index.html', preg_replace('~\{include file="public/(meta|head|foot)"\}~', '', $html));
Config::set(require APP_PATH . 'config.php');
Config::set('database', $db);
$config = require APP_PATH . 'extra/maccms.php';
$config['site'] = ['site_status'=>1, 'install_dir'=>'/', 'template_dir'=>'conch','html_dir'=>'html'] + $config['site'];
$config['app'] = ['cache_type'=>'file', 'cache_flag'=>'test', 'cache_page'=>1, 'cache_time_page'=>60,
    'compress'=>0, 'browser_junmp'=>0] + $config['app'];
$config['view'] = ['vod_detail'=>0, 'vod_type'=>0, 'vod_play'=>0] + $config['view'];
$config['rewrite'] = ['status'=>1, 'route_status'=>0, 'vod_id'=>0,'type_id'=>1,'suffix_hide'=>0] + $config['rewrite'];
Config::set('maccms', $config);
Config::set('vodplayer', ['enabled'=>['status'=>1, 'show'=>'可用线路'], 'bad'=>['status'=>0]]);
$slug = sha1('watch');
$path = "/kw/$slug.html";
Request::create('https://www.zglzh.com' . $path);
$args = [];
(new \app\common\behavior\Init())->run($args);
Config::set('template.view_path', RUNTIME_PATH);
Cache::init(['type'=>'File','path'=>RUNTIME_PATH, 'cache_subdir'=>false]);
Route::bind('index');
$dispatch = App::routeCheck(request(), Config::get());
checkKwPage($dispatch['type'] === 'module' && array_slice($dispatch['module'], 1) === ['kw','index']
    && request()->route('slug') === $slug, '未注册独立路由');
foreach (['show/12.html'=>'vod/detail','player/12/index_1_1.html'=>'vod/play','rss/index.xml'=>'rss/index'] as $uri=>$target) {
    $route = Route::check(Request::create('/' . $uri), request()->path());
    checkKwPage(implode('/', array_slice($route['module'], 1)) === $target, "干扰原路由 $uri");
}
$types = [
    1=>['type_id'=>1,'type_mid'=>1,'type_pid'=>0,'type_en'=>'movie','type_name'=>'电影'],
    2=>['type_id'=>2,'type_mid'=>1,'type_pid'=>1,'type_en'=>'comedy','type_name'=>'喜剧片'],
];
Cache::set('test_type_list', $types);
Cache::set('test_group_list', [1=>['group_name'=>'游客', 'group_type'=>',1,2,', 'group_popedom'=>[2=>[2=>1,3=>1]]]]);
$visit = static function ($url) {
    Request::create('https://www.zglzh.com' . $url)->module('index')->controller('Kw')->action('index');
    return (new Kw())->index();
};
$feed = static function ($name) use ($base) {
    $template = new think\Template(['view_path'=>$base]);
    $xml = file_get_contents($base . "rss/$name.html");
    $xml = preg_replace('~\{maccms:(vod|art)\s.*?\{/maccms:\1\}~s', '', $xml);
    ob_start();
    $template->display($xml, ['maccms'=>$GLOBALS['config']['site'] + ['http_type'=>'https://']]);
    $text = ob_get_clean();
    checkKwPage(simplexml_load_string($text) !== false, "XML 解析失败 $name");
    return $text;
};
checkKwPage($visit($path)->getCode() === 404 && strpos($feed('index'), '/kw/') === false, '缺表降级失败');
$vod = $db['prefix'] . 'vod';
$terms = $vod . '_longtail';
$schema = file_get_contents(APP_PATH . 'install/sql/install.sql');
checkKwPage(preg_match('/CREATE TABLE .mac_vod. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $schema, $m), '影片表结构变化');
Db::execute("CREATE TEMPORARY TABLE $vod " . $m[1]);
$sql = file_get_contents(ROOT_PATH . 'docs/sql/2026-12-26-movie-longtail.sql');
Db::execute(str_replace(['CREATE TABLE','mac_vod_longtail'], ['CREATE TEMPORARY TABLE',$terms], $sql));
foreach ([1,2,3] as $id) {
    Db::name('Vod')->insert(['vod_id'=>$id,'type_id'=>2,'vod_name'=>"影片$id",'vod_year'=>'2025','vod_class'=>'喜剧',
        'vod_area'=>'中国大陆','vod_actor'=>'演员甲,乙','vod_director'=>'导演乙','vod_status'=>1,'vod_douban_score'=>8.5,
        'vod_play_from'=>'bad$$$enabled','vod_play_url'=>'正片$bad$$$预告$bad#正片$https://example.test/secret',
        'vod_content'=>'<p>剧情 &amp; 简介</p>','vod_down_url'=>'','vod_plot_name'=>'','vod_plot_detail'=>'']);
}
foreach (['watch'=>[1,'影片1在线观看'], 'info'=>[1,'影片1剧情介绍'], 'combo'=>[2,'甲&乙的电影'], 'deleted'=>[3,'已删除电影'],
    'expired'=>[1,'过期词'], 'unsupported'=>[1,'影片1未删减版在线看']] as $key=>[$id,$word]) {
    Db::execute("INSERT INTO $terms (vod_id,keyword,slug,intent,source,score,status,batch_id,created_at,updated_at)
        VALUES (?,?,?,?,'template',90,?,'batch',NOW(),NOW())", [$id,$word,sha1($key),
        in_array($key, ['combo','info']) ? $key : 'watch', (int)($key !== 'expired')]);
}
Db::execute("DELETE FROM $vod WHERE vod_id=3");
foreach (['/kw/abc.html','/kw/index.html?slug=' . $slug, $path . '/extra', '/kw/' . sha1('missing') . '.html',
    '/kw/' . sha1('deleted') . '.html'] as $missing) {
    checkKwPage($visit($missing)->getCode() === 404, "无效网址未返回 404 $missing");
}
foreach (['expired','unsupported'] as $key) {
    $redirect = $visit('/kw/' . sha1($key) . '.html');
    checkKwPage($redirect->getCode() === 301 && $redirect->getHeader('Location') === '/show/1.html', '过期词重定向失败');
}
foreach (['index','baidu','google'] as $name) {
    $xml = $feed($name);
    checkKwPage(substr_count($xml, 'https://www.zglzh.com/kw/') === ($name === 'index' ? 6 : 4)
        && substr_count($xml, 'https://www.zglzh.com/kw/</loc>') === ($name === 'index' ? 0 : 1)
        && strpos($xml, 'https://www.zglzh.com' . $path) !== false && strpos($xml, sha1('expired')) === false
        && strpos($xml, sha1('deleted')) === false && strpos($xml, 'vodsearch') === false, "站点地图收录错误 $name");
}
foreach (['watch','info','combo'] as $key) {
    $url = '/kw/' . sha1($key) . '.html';
    $response = $visit($url . '?slug=' . sha1('other') . '&utm_source=test');
    $body = $response->getContent();
    checkKwPage(preg_match('~<script type="application/ld\+json">(.+?)</script>~s', $body, $match)
        && json_decode($match[1], true, 32, JSON_THROW_ON_ERROR)['@graph'][0]['url'] === mac_canonical_url($url),
        '电影词 JSON-LD 与规范地址不一致');
    checkKwPage($response->getCode() === 200 && strpos($body, 'href="https://www.zglzh.com' . $url . '"') !== false
        && strpos($body, 'utm_source') === false && strpos($body, 'example.test') === false
        && strpos($body, '/vodtype/movie.html') !== false && strpos($body, '豆瓣评分') !== false, '独立页内容或 canonical 错误');
    checkKwPage(strpos($body, 'href="' . $url . '"') === false && strpos($body, '/kw/') !== false
        && strpos($body, '/player/' . ($key === 'combo' ? 2 : 1) . '/index_2_2.html') !== false, '自链或播放线路编号错误');
    $cacheKey = 'www.zglzh.com_0_test_kw/index_20261226_scores_' . ltrim($url, '/');
    checkKwPage(Cache::get($cacheKey) === $body, '独立页面未按 slug 写缓存');
}
// 保持上述整页缓存不动，验证状态校验在缓存读取前执行。
Db::execute("UPDATE $terms SET status=0 WHERE slug=?", [$slug]);
checkKwPage($visit($path)->getCode() === 301, '过期时命中旧缓存');
Db::execute("UPDATE $vod SET vod_status=0 WHERE vod_id=1");
checkKwPage($visit($path)->getCode() === 404 && $visit('/kw/' . sha1('info') . '.html')->getCode() === 404
    && strpos($feed('google'), sha1('info')) === false, '下架影片命中缓存、重定向或出现在 Sitemap');
Cache::set('test_group_list', [1=>['group_name'=>'游客', 'group_type'=>',1,', 'group_popedom'=>[]]]);
checkKwPage($visit('/kw/' . sha1('combo') . '.html')->getCode() === 301
    && strpos($feed('index'), '/kw/') === false, '非公开分类仍被聚合或收录');
echo "PASS  keyword route, real controller, cache isolation, 200/301/404, RSS, Google and Baidu XML\n";
