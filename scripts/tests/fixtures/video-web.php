<?php
// 前台真实控制器、路由、海螺模板及文件缓存。MySQL 连接只使用随机前缀临时表。
use app\common\util\VideoLanding;
use app\index\controller\Kw;
use app\index\controller\Tag;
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

function webCheck($ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

define('APP_PATH', dirname(__DIR__, 3) . '/application/');
define('ENTRANCE', 'index');
define('IN_FILE', '/index.php');
putenv('SEO_VIDEO_LANDING=1');
$db = [
    'type'=>'mysql','hostname'=>getenv('MACCMS_DB_HOSTNAME'),'hostport'=>getenv('MACCMS_DB_HOSTPORT'),
    'database'=>getenv('MACCMS_DB_DATABASE'),'username'=>getenv('MACCMS_DB_USERNAME'),'password'=>getenv('MACCMS_DB_PASSWORD'),
    'prefix'=>'tw_' . bin2hex(random_bytes(7)) . '_','charset'=>'utf8mb4','params'=>[PDO::ATTR_PERSISTENT=>false],
];
webCheck($db['hostname'] === '127.0.0.1' && ctype_digit($db['hostport']) && (int)$db['hostport'] > 0
    && (int)$db['hostport'] <= 65535 && preg_match('/^[A-Za-z0-9_-]+$/D', $db['database'])
    && stripos($db['database'], 'test') !== false && $db['username'], '请显式指定本机 MySQL 测试库和端口');
define('RUNTIME_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . $db['prefix'] . DIRECTORY_SEPARATOR);
define('TEMP_PATH', RUNTIME_PATH);
webCheck(mkdir(RUNTIME_PATH, 0700), '无法建立隔离运行目录');
register_shutdown_function(static function () {
    foreach (['kw','tag','module','public','rss','vod','art'] as $dir) {
        if (is_dir(RUNTIME_PATH . $dir)) {
            foreach (glob(RUNTIME_PATH . $dir . '/*.html') as $path) {
                unlink($path);
            }
            rmdir(RUNTIME_PATH . $dir);
        }
    }
    foreach (glob(RUNTIME_PATH . '*.php') as $path) {
        unlink($path);
    }
    rmdir(RUNTIME_PATH);
});
require dirname(__DIR__, 3) . '/thinkphp/base.php';
require THINK_PATH . 'helper.php';
require APP_PATH . 'common.php';
restore_exception_handler();
think\Loader::addNamespace('app', APP_PATH);
$_SERVER += ['HTTP_USER_AGENT'=>'test', 'HTTP_HOST'=>'www.zglzh.com','HTTP_REFERER'=>'','SERVER_PORT'=>443,
    'SERVER_NAME'=>'www.zglzh.com', 'REQUEST_URI'=>'/', 'HTTPS'=>'on'];
$base = ROOT_PATH . 'template/conch/html/';
// 原公共头部含安装逻辑，保留唯一 canonical、落地页、SEO 和链接组件。
foreach (['kw','tag','module','public','rss'] as $dir) {
    mkdir(RUNTIME_PATH . $dir, 0700);
}
foreach (['tag/index','tag/detail','kw/hub','kw/index','module/seo-meta','module/seo-crumbs','module/seo-links'] as $tpl) {
    $html = file_get_contents($base . $tpl . '.html');
    file_put_contents(RUNTIME_PATH . $tpl . '.html', preg_replace('~\{include file="public/(meta|head|foot)"\}~', '', $html));
}
file_put_contents(RUNTIME_PATH . 'public/include.html', file($base . 'public/include.html')[0]);
// tag-web 只断言 P1 URL 集合。seo-feeds 另用原始模板覆盖影片和文章循环。
foreach (['index','baidu','google','tag','longtail'] as $feed) {
    $xml = file_get_contents($base . 'rss/' . $feed . '.html');
    $xml = preg_replace('~\{foreach name="feedItems\.catalog".*?\{/foreach\}~s', '', $xml);
    file_put_contents(RUNTIME_PATH . 'rss/' . $feed . '.html', $xml);
}
Config::set(require APP_PATH . 'config.php');
Config::set('database', $db);
$config = [
    'site'=>['site_status'=>1,'install_dir'=>'/','template_dir'=>'conch','html_dir'=>'html','ads_dir'=>'ads',
        'site_name'=>'测试 & 影视','site_url'=>'www.zglzh.com','site_description'=>'隔离测试'],
    'app'=>['cache_type'=>'file','cache_flag'=>'test','cache_page'=>1,'cache_time_page'=>60,'cache_time'=>60,
        'compress'=>0,'browser_junmp'=>0,'cache_host'=>'','cache_port'=>0,'cache_username'=>'','cache_password'=>'',
        'player_sort'=>0,'search_hot'=>'','art_extend_class'=>'','vod_extend_class'=>'','vod_extend_state'=>'',
        'vod_extend_version'=>'','vod_extend_area'=>'','vod_extend_lang'=>'','vod_extend_year'=>'','vod_extend_weekday'=>'',
        'actor_extend_area'=>''],
    'view'=>['vod_detail'=>0,'vod_type'=>0,'vod_play'=>0],
    'rewrite'=>['status'=>1,'route_status'=>0,'vod_id'=>0,'type_id'=>1,'suffix_hide'=>0],
    'user'=>['status'=>1],'upload'=>['mode'=>'local'],'path'=>['page_sp'=>'_'],'seo'=>[],
];
Config::set('maccms', $config);
Config::set('vodplayer', ['ok'=>['status'=>1,'show'=>'线路一']]);
Request::create('https://www.zglzh.com/tag/action-movies-2.html');
$args = [];
(new \app\common\behavior\Init())->run($args);
Config::set('template.view_path', RUNTIME_PATH);
Cache::init(['type'=>'File','path'=>RUNTIME_PATH,'cache_subdir'=>false]);
Route::bind('index');
$dispatch = App::routeCheck(request(), Config::get());
webCheck($dispatch['type'] === 'module' && array_slice($dispatch['module'], 1) === ['tag','index']
    && request()->route('token') === 'action-movies-2', '前台未注册独立标签路由');
Route::import(VideoLanding::routes('kw/'));
foreach (['tag/'=>'tag/index','kw/'=>'kw/index','show/12.html'=>'vod/detail','player/12/index_1_1.html'=>'vod/play',
    'kw/' . sha1('legacy') . '.html'=>'kw/index','rss/index.xml'=>'rss/index'] as $uri=>$target) {
    $request = Request::create('/' . $uri);
    $route = Route::check($request, $request->path());
    webCheck(implode('/', array_slice($route['module'], 1)) === $target, "路由错误 $uri");
}
$types = [];
foreach ([1=>[0,'电影'],2=>[0,'电视剧'],20=>[1,'动作片'],21=>[2,'国产剧']] as $id=>[$pid,$name]) {
    $types[$id] = ['type_id'=>$id,'type_pid'=>$pid,'type_mid'=>1,'type_en'=>"c$id",'type_name'=>$name,'type_status'=>1];
}
$guest = [1=>['group_name'=>'游客','group_type'=>',1,2,20,21,','group_popedom'=>[20=>[2=>1,3=>1],21=>[2=>1,3=>1]]]];
Cache::set('test_type_list', $types);
Cache::set('test_group_list', $guest);
$visit = static function (string $path, int $expected = 200, bool $legacy = false) {
    $kw = strpos($path, '/kw') === 0;
    Request::create('https://www.zglzh.com' . $path)->module('index')->controller($kw ? 'Kw' : 'Tag')->action('index');
    $controller = $kw ? new Kw() : new Tag();
    $response = $legacy ? $controller->_empty() : $controller->index();
    webCheck($response->getCode() === $expected, "$path 预期 $expected，实际 " . $response->getCode());
    if ($expected === 404) {
        webCheck($response->getHeader('X-Robots-Tag') === 'noindex' && $response->getHeader('Cache-Control') === 'no-store',
            "$path 无效页面被缓存或可索引");
    }
    if ($expected === 200) {
        $html = $response->getContent();
        webCheck(substr_count($html, 'rel="canonical"') === 1 && strpos($html,
            'rel="canonical" href="https://www.zglzh.com' . parse_url($path, PHP_URL_PATH) . '"') !== false
            && strpos($html, 'private.example') === false, "$path 规范 URL 或播放串泄漏");
    }
    return $response;
};
$tag = '/tag/action-movies.html';
$visit('/tag/', 404);
$visit('/kw/', 404);
$visit($tag, 404);
$vod = $db['prefix'] . 'vod';
$page = $vod . '_tag_page';
$map = $vod . '_tag_map';
$terms = $vod . '_longtail';
$alias = $vod . '_tag_alias';
$sql = file_get_contents(APP_PATH . 'install/sql/install.sql');
webCheck(preg_match('/CREATE TABLE .mac_vod. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $sql, $m), '影片结构变更');
Db::execute("CREATE TEMPORARY TABLE $vod " . $m[1]);
$article = $db['prefix'] . 'art';
webCheck(preg_match('/CREATE TABLE .mac_art. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $sql, $m), '文章表结构变化');
Db::execute("CREATE TEMPORARY TABLE $article " . $m[1]);
$sql = file_get_contents(ROOT_PATH . 'docs/sql/2026-12-26-movie-longtail.sql');
Db::execute(str_replace(['CREATE TABLE','mac_vod_longtail'], ['CREATE TEMPORARY TABLE',$terms], $sql));
$sql = file_get_contents(ROOT_PATH . 'docs/sql/2026-12-27-video-tags.sql');
foreach (explode(';', preg_replace('/^\s*--[^\r\n]*/m', '', $sql)) as $ddl) {
    if (trim($ddl)) {
        webCheck(strpos(trim($ddl), 'CREATE TABLE IF NOT EXISTS mac_vod_tag_') === 0, '意外的标签 DDL');
        Db::execute(str_replace('CREATE TABLE IF NOT EXISTS mac_vod_tag_', 'CREATE TEMPORARY TABLE ' . $vod . '_tag_', $ddl));
    }
}
foreach ([1=>['action-movies',1,null,481],2=>['old-action',2,1,0],3=>['retired',3,1,0],
    4=>['gone-forever',3,null,0],5=>['chain-jump',2,2,0],6=>['draft-test',0,null,0],7=>['six-movies',1,null,6]] as $id=>$row) {
    Db::execute("INSERT INTO $page (tag_id,slug,tag_name,category_id,aliases,match_rules,seo_title,seo_keywords,
        seo_description,intro,faq,priority,status,redirect_tag_id,active_version,valid_count,batch_id,content_hash,created_at,updated_at,checked_at)
        VALUES (?,?,?,1,'[]',?,'动作精选','[]','测试说明','测试导语',?,50,?,?,1,?,'fixture',REPEAT('a',64),NOW(),NOW(),NOW())",
        [$id,$row[0],"动作 & 电影$id",'{"genre_any":["动作"]}','[{"question":"怎样选？","answer":"按需选片。"}]',
            $row[1],$row[2],$row[3]]);
}
Db::execute("INSERT INTO $alias(word_key,label,tag_id) VALUES ('动作片','动作片',1)");
$movies = $maps = [];
for ($id = 1; $id <= 482; ++$id) {
    $movies[] = ['vod_id'=>$id,'type_id'=>$id === 482 ? 21 : 20,'vod_name'=>"影片$id",'vod_year'=>'2025',
        'vod_class'=>'动作','vod_status'=>1,'vod_area'=>'中国香港','vod_douban_score'=>8,'vod_pic'=>'',
        'vod_play_from'=>'ok','vod_play_url'=>'第1集$https://private.example/1#第2集$https://private.example/2',
        'vod_content'=>'剧情简介','vod_down_url'=>'','vod_plot_name'=>'','vod_plot_detail'=>''];
    if ($id <= 481) {
        $maps[] = "(1,1,$id,1,20,$id," . (482 - $id) . ',' . (($id + 1) % 481 + 1) . ')';
    }
    if ($id <= 6) {
        $maps[] = "(7,1,$id,1,20,$id,$id,$id)";
    }
}
foreach (array_chunk($movies, 100) as $chunk) {
    Db::name('Vod')->insertAll($chunk);
}
Db::execute("INSERT INTO $map VALUES " . implode(',', $maps) . ',(1,2,482,2,21,1,1,1)');
$term = sha1('watch');
$kw = "/kw/$term.html";
Db::execute("INSERT INTO $terms (vod_id,keyword,slug,intent,source,score,status,batch_id,created_at,updated_at)
    VALUES (482,'影片482选集',?,'watch','template',90,1,'fixture',NOW(),NOW())", [$term]);
