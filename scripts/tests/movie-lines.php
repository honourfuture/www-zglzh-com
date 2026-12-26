<?php
// 离线编译海螺播放页，使用实际 CMS 线路解析与路由生成器，不连接数据库。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function checkMovieLines($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

define('APP_PATH', dirname(__DIR__, 2) . '/application/');
define('MAC_PATH', '/');
define('MAC_PLAYER_SORT', '1');
define('ENTRANCE', 'index');
define('RUNTIME_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'movie_lines_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR);
define('TEMP_PATH', RUNTIME_PATH);
checkMovieLines(mkdir(TEMP_PATH, 0700), '无法创建模板缓存目录');
register_shutdown_function(static function () {
    foreach (glob(TEMP_PATH . '*.php') as $file) {
        unlink($file);
    }
    rmdir(TEMP_PATH);
});
require dirname(__DIR__, 2) . '/thinkphp/base.php';
require THINK_PATH . 'helper.php';
require APP_PATH . 'common.php';
restore_exception_handler();
think\Loader::addNamespace('app', APP_PATH);
think\Request::instance()->module('index');
think\Route::import(require APP_PATH . 'route.php');
think\Config::set('pathinfo_depr', '/');
think\Config::set('url_html_suffix', 'html');
think\Cache::init(['type'=>'File', 'path'=>RUNTIME_PATH, 'cache_subdir'=>false]);
$GLOBALS['config'] = [
    'view'=>['vod_play'=>0], 'path'=>['page_sp'=>'_'],
    'rewrite'=>['vod_id'=>0, 'status'=>1, 'suffix_hide'=>0],
    'app'=>['copyright_status'=>0], 'gbook'=>['status'=>0],
];
$players = require APP_PATH . 'extra/vodplayer.php';
$quoted = '线路"<x> & \'测试\'';
$players['gsm3u8']['show'] = $quoted;
$players['gsm3u8']['sort'] = 2;
$players['bfzym3u8']['sort'] = 3;
$players['lzm3u8']['sort'] = 1;
$players['feifan']['status'] = 0;
$players['wjm3u8']['ps'] = 1;
think\Config::set('vodplayer', $players);
$vod = [
    'vod_id'=>125, 'vod_name'=>'测试', 'vod_time'=>1, 'vod_en'=>'sample', 'type_id'=>1,
    'type'=>['type_en'=>'movie'], 'type_1'=>['type_id'=>1, 'type_en'=>'movie'],
    'vod_copyright'=>0, 'vod_lock'=>0, 'player_info'=>['link_pre'=>'', 'link_next'=>''],
];
$media = 'https://media.example.org:999/secret?token=private';
$vod['vod_play_list'] = mac_play_list(
    'gsm3u8$$$feifan$$$lzm3u8$$$bfzym3u8$$$wjm3u8$$$iframe$$$ffm3u8',
    implode('$$$', [
        '第01集$' . $media . '#第02集$' . $media, '#2$' . $media,
        '#2$' . $media, '#第2集$' . $media, '#2$' . $media, '#2$' . $media, '#第03集$' . $media,
    ]), '', ''
);
$param = ['sid'=>'1', 'nid'=>'2'];
$lines = mac_movie_lines($vod, $param);
checkMovieLines(array_column($lines, 'sid') === [4, 1, 3], '排序、禁用、解析、非直连或错集过滤有误');
checkMovieLines($lines[1] === ['sid'=>1, 'nid'=>2, 'href'=>'/player/125/index_1_2.html', 'name'=>$quoted]
    && $lines[0]['href'] === '/player/125/index_4_2.html', '播放页路由或当前线路有误');

$path = ROOT_PATH . 'template/conch/html/';
$template = new think\Template(['view_path'=>$path, 'taglib_pre_load'=>'app\common\taglib\Maccms']);
$html = $compiled = file_get_contents($path . 'vod/play.html');
$template->parse($compiled);
token_get_all($compiled, TOKEN_PARSE);
// 仅隔离公共导航、站点配置、评论和推荐等依赖，仍渲染播放区与权限判断。
$html = preg_replace('~\{include file="[^"]+"\}~', '', $html);
$render = static function ($obj) use ($template, $html, $param) {
    ob_start();
    $template->display($html, [
        'obj'=>$obj, 'param'=>$param, 'conch'=>['theme'=>['svideo'=>['id'=>'']], 'play'=>['player'=>['tips'=>0]]],
        'player_data'=>'PLAYER_DATA', 'player_js'=>'PLAYER_JS',
    ]);
    return mac_compress_html(ob_get_clean());
};
$page = $render($vod);
checkMovieLines(preg_match('~<div id="movie-lines" hidden data-lines="([^"]+)"></div>\s*PLAYER_DATAPLAYER_JS~', $page, $match)
    && json_decode(htmlspecialchars_decode($match[1], ENT_QUOTES), true) === $lines
    && strpos($page, '<x>') === false && strpos($page, 'media.example.org') === false,
    '线路元数据位置、属性转义或媒体地址隔离失败');
checkMovieLines(strpos($render(['vod_lock'=>1] + $vod), 'movie-lines') === false, '锁定的影片暴露了备用线路');

$vod['vod_play_list'][1]['urls'][2]['url'] = '';
$vod['vod_play_list'][3]['urls'][2]['url'] = ' ';
unset($vod['vod_play_list'][4]['urls'][2]);
checkMovieLines(array_column(mac_movie_lines($vod, $param), 'sid') === [1], '空地址或缺集时不应误跳或丢掉当前 sid');
$vod['vod_play_list'] = mac_play_list('gsm3u8$$$bfzym3u8$$$lzm3u8', implode('$$$', [
    '正片$' . $media, 'HD$' . $media, '1080P$' . $media . '$iframe',
]), '', '');
checkMovieLines(array_column(mac_movie_lines($vod, ['sid'=>1, 'nid'=>1]), 'sid') === [2, 1],
    '单集电影的不同画质名应兼容，并尊重单集播放器覆盖');
echo "Movie playback lines and template OK\n";
