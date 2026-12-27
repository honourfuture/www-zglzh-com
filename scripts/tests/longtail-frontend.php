<?php
// 在本地测试库内用随机前缀和连接级临时表验证海螺模板。
use think\Cache;
use think\Config;
use think\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function checkMovieView($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

define('APP_PATH', dirname(__DIR__, 2) . '/application/');
define('MAC_PATH', '/');
define('ENTRANCE', 'index');
$db = require APP_PATH . 'database.php';
checkMovieView(in_array($db['hostname'], ['127.0.0.1', 'localhost'], true) && !$db['dsn']
    && $db['database'] === getenv('MACCMS_DB_DATABASE') && stripos($db['database'], 'test') !== false,
    '请设置 MACCMS_DB_DATABASE 为本地测试库');
$db['prefix'] = 'lt_' . bin2hex(random_bytes(5)) . '_';
define('RUNTIME_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . $db['prefix'] . DIRECTORY_SEPARATOR);
define('TEMP_PATH', RUNTIME_PATH);
checkMovieView(mkdir(RUNTIME_PATH, 0700), '无法创建独立模板缓存目录');
register_shutdown_function(function () {
    foreach (glob(RUNTIME_PATH . '*.php') as $file) {
        unlink($file);
    }
    rmdir(RUNTIME_PATH);
});
require dirname(__DIR__, 2) . '/thinkphp/base.php';
require THINK_PATH . 'helper.php';
require APP_PATH . 'common.php';
restore_exception_handler();
think\Loader::addNamespace('app', APP_PATH);
think\Request::instance()->module('index');
think\Route::import(require APP_PATH . 'route.php');
Config::set('database', $db);
Config::set('pathinfo_depr', '/');
Config::set('url_html_suffix', 'html');
Config::set('vodplayer', ['web'=>['status'=>1]]);
Cache::init(['type' => 'File', 'path' => RUNTIME_PATH, 'cache_subdir' => false]);
$GLOBALS['config']['app'] = ['cache_flag' => 'test'];
$GLOBALS['config']['view'] = ['vod_detail' => 0];
$GLOBALS['config']['rewrite'] = ['vod_id' => 0, 'status' => 1, 'suffix_hide' => 0];
$GLOBALS['config']['path'] = ['page_sp' => '_', 'vod_detail' => 'movie/{id}', 'suffix' => 'html'];
$type = ['type_id' => 1, 'type_name' => '电影', 'type_en' => 'movie', 'type_pid' => 0];
Cache::set('test_type_list', [1 => $type]);
$vod = $db['prefix'] . 'vod';
$terms = $db['prefix'] . 'vod_longtail';
Db::execute("CREATE TEMPORARY TABLE $vod (vod_id INT PRIMARY KEY, type_id INT DEFAULT 1,
    vod_name VARCHAR(80) DEFAULT '甲片', vod_year VARCHAR(10) DEFAULT '2025', vod_area VARCHAR(30) DEFAULT '中国大陆',
    vod_class VARCHAR(20) DEFAULT '喜剧', vod_lang VARCHAR(30) DEFAULT '国语', vod_state VARCHAR(20) DEFAULT '',
    vod_actor VARCHAR(40) DEFAULT '演员甲', vod_director VARCHAR(40) DEFAULT '导演乙', vod_pubdate VARCHAR(30) DEFAULT '',
    vod_content VARCHAR(200) DEFAULT '测试剧情', vod_blurb VARCHAR(100) DEFAULT '', vod_isend INT DEFAULT 0,
    vod_total INT DEFAULT 0, vod_serial VARCHAR(16) DEFAULT '',
    vod_en VARCHAR(30) DEFAULT 'example', vod_time INT DEFAULT 1, vod_status INT DEFAULT 1,
    vod_lock INT DEFAULT 0, vod_copyright INT DEFAULT 0, vod_play_from VARCHAR(30) DEFAULT 'web',
    vod_pwd VARCHAR(10) DEFAULT '', vod_pwd_play VARCHAR(10) DEFAULT '', vod_jumpurl VARCHAR(10) DEFAULT '',
    vod_remarks VARCHAR(50) DEFAULT '', vod_points INT DEFAULT 0, vod_points_play INT DEFAULT 0, vod_douban_score FLOAT DEFAULT 0,
    vod_play_url VARCHAR(30) DEFAULT 'https://example.org/play') ENGINE=MyISAM");
Db::execute("INSERT INTO $vod(vod_id) VALUES (1),(2),(3),(4),(5),(6),(7),(8),(9),(10),(11)");
Db::execute("UPDATE $vod SET vod_status=0 WHERE vod_id=8");
Db::execute("UPDATE $vod SET vod_lock=1 WHERE vod_id=9");
Db::execute("UPDATE $vod SET vod_copyright=1 WHERE vod_id=10");
Db::execute("UPDATE $vod SET vod_play_url='' WHERE vod_id=11");

// 此脚本专门回归关闭 P1 后的旧模块。开启时由 seo-links.php 验证。
putenv('SEO_VIDEO_LANDING=0');
$base = ROOT_PATH . 'template/conch/html/';
$template = new think\Template(['view_path' => $base, 'taglib_pre_load' => 'app\common\taglib\Maccms']);
// 保留首页及详情的长尾逻辑、真实 SEO 与模块 include，隔离其他卡片、广告和写入站点配置的头部。
$home = file_get_contents($base . 'index/index.html');
$detail = file_get_contents($base . 'vod/detail.html');
foreach ([$home, $detail] as $compiled) {
    $template->parse($compiled);
    foreach (token_get_all($compiled, TOKEN_PARSE) as $token) {
        // 这些原本意为字符串的裸标识符在 PHP 8 会中断整个页面。
        if (is_array($token) && $token[0] === T_STRING) {
            checkMovieView(!preg_match('/^(?:[a-h]|all|vod_actor|hits_week|hits_month)$/D', $token[1]),
                '模板包含未加引号的字符串 ' . $token[1]);
        }
    }
    checkMovieView(substr_count($compiled, "model('VodLongtail')") === 1
        && substr_count($compiled, 'hl-movie-searches') === 2
        && substr_count($compiled, "model('SeoLinks')->enabled()") === 1, '新旧模块必须各一次且按开关二选一');
}
$detail = preg_replace('~<body.*?\{php\}\$movieLinks~s', '{php}$movieLinks', $detail);
$detail = substr($detail, 0, strpos($detail, '{include file="module/comment"}'));
$strip = '~\{include file="(?!module/movie-longtail|public/seos)[^"]+"\}~';
$home = preg_replace($strip, '', $home);
$detail = preg_replace($strip, '', $detail);
$params = [
    'maccms' => ['site_name' => '猪锅锅影视', 'site_keywords' => '电影', 'site_description' => '示例'],
    'obj' => Db::name('Vod')->where('vod_id', 1)->find() + [
        'type_id_1' => 0, 'type_1' => '', 'type' => $type, 'vod_name' => '甲片',
        'vod_content' => '有剧情', 'vod_blurb' => '简介', 'vod_play_list' => [1], 'display_score' => 8,
    ],
    'conch' => ['detail' => ['play' => ['btn' => 1], 'content' => ['btn' => 1]],
        'theme' => ['rel' => ['btn' => 1], 'svideo' => ['id' => '9']]],
];
$render = function ($aid) use ($template, $home, $detail, &$params) {
    $params['maccms']['aid'] = $aid;
    ob_start();
    $template->display($aid === 1 ? $home : $detail, $params);
    return ob_get_clean();
};
$fallback = function () use ($render) {
    $html = $render(14);
    checkMovieView(strpos($render(1), '热门电影搜索') === false && strpos($html, '影迷常搜') === false
        && strpos($html, '甲片高清完整版') !== false, '空结果未走原模板');
};
$fallback();
$sql = file_get_contents(ROOT_PATH . 'docs/sql/2026-12-26-movie-longtail.sql');
Db::execute(str_replace(['CREATE TABLE', 'mac_vod_longtail'], ['CREATE TEMPORARY TABLE', $terms], $sql));
$fallback();
$add = function ($id, $word, $intent, $score, $status = 1) use ($terms) {
    Db::execute("INSERT INTO $terms (vod_id,keyword,slug,intent,source,score,status,batch_id,created_at,updated_at)
        VALUES (?,?,?,?, 'template',?,?,'test',NOW(),NOW())", [$id, $word, sha1($id . '/' . $word), $intent, $score, $status]);
};
$add(1, '过期词', 'watch', 300, 0);
$fallback();
$add(1, '甲片在线观看', 'watch', 200);
$add(1, '甲片剧情介绍', 'info', 199);
$add(1, '甲片播放线路', 'watch', 198);
$add(1, '类似甲片的电影', 'info', 197);
$add(1, '甲片评分', 'info', 196);
$add(1, '甲片演员表', 'info', 195);
$add(1, '悬疑电影甲片', 'combo', 194);
for ($i = 2; $i <= 11; $i++) {
    $add($i, '电影' . $i . '在线观看', 'watch', $i > 7 ? 500 : 190 - $i);
}
$add(2, '电影2剧情介绍', 'info', 180);
$add(3, '喜剧电影3', 'combo', 179);
$html = $render(1);
checkMovieView(substr_count($html, 'href="/kw/') === 6 && strpos($html, '电影2剧情介绍') !== false
    && strpos($html, '喜剧电影3') !== false && strpos($html, 'vodsearch') === false
    && !preg_match('~电影(?:7|8|9|10|11)在线观看|/show/~', $html), '首页排序、去重、影片状态或路由错误');
$html = $render(14);
checkMovieView(substr_count($html, 'name="keywords"') === 1 && strpos($html, 'content="甲片,甲片在线观看,甲片剧情介绍,猪锅锅影视"') !== false
    && strpos($html, '过期词') === false && strpos($html, '迅雷下载') === false, 'SEO 数量或排序错误');
checkMovieView(substr_count($html, 'href="/kw/') === 3 && strpos($html, '/show/') === false
    && strpos($html, '/vodsearch/') === false, '详情独立路由错误');
foreach (['甲片在线观看','甲片剧情介绍','悬疑电影甲片'] as $keyword) {
    checkMovieView(strpos($html, 'href="/kw/' . sha1('1/' . $keyword) . '.html"') !== false, '未按意图选择独立页');
}
$GLOBALS['config']['view']['vod_detail'] = 2;
$add(1, '甲片"<x>&', 'combo', 400);
checkMovieView(substr_count($render(14), '甲片&quot;&lt;x&gt;&amp;') === 2
    && strpos($render(1), 'href="/kw/' . sha1('1/甲片在线观看') . '.html"') !== false, '转义或静态路径错误');
$params['obj']['vod_lock'] = 1;
checkMovieView(strpos($render(14), '影迷常搜') === false, '锁片未降级');
$params['obj']['vod_lock'] = 0;
$params['obj']['vod_play_url'] = '无效播放地址';
checkMovieView(strpos($render(14), '影迷常搜') === false, '无有效播放地址时详情仍指向长尾页');
echo "Longtail front end OK\n";
