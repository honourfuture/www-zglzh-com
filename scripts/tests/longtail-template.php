<?php
// 离线编译完整海螺模板，再隔离公共导航、广告和主题安装逻辑进行渲染。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function checkKwTemplate($ok, $error)
{
    if (!$ok) {
        throw new RuntimeException($error);
    }
}

define('APP_PATH', dirname(__DIR__, 2) . '/application/');
define('MAC_PATH', '/');
define('ENTRANCE', 'index');
define('RUNTIME_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kw_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR);
define('TEMP_PATH', RUNTIME_PATH);
checkKwTemplate(mkdir(TEMP_PATH, 0700), '无法创建独立模板目录');
register_shutdown_function(function () {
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
$GLOBALS['config']['upload'] = ['mode' => 'local'];
$path = ROOT_PATH . 'template/conch/html/';
$template = new think\Template(['view_path' => $path, 'taglib_pre_load' => 'app\common\taglib\Maccms']);
$html = $compiled = file_get_contents($path . 'kw/index.html');
$template->parse($compiled);
foreach (token_get_all($compiled, TOKEN_PARSE) as $token) {
    if (is_array($token) && $token[0] === T_STRING) {
        checkKwTemplate(!preg_match('/^(?:[a-h]|all)$/D', $token[1]), '公共模板包含未加引号的字符串 ' . $token[1]);
    }
}
checkKwTemplate(substr_count($compiled, 'rel="canonical"') === 1 && substr_count($compiled, '<h1') === 1,
    '完整模板主标题或 canonical 重复');
$canonical = file($path . 'public/include.html')[0];
$html = str_replace('{include file="public/include"}', $canonical, $html);
$html = preg_replace('~\{include file="public/(meta|head|foot)"\}~', '', $html);
$renderKw = function ($vars) use ($template, $html) {
    ob_start();
    $template->display($html, $vars);
    return ob_get_clean();
};
$vars = [
    'maccms' => ['site_name' => '猪锅锅影视', 'path' => '/'],
    'term' => ['keyword' => '远海在线观看', 'intent' => 'watch'],
    'canonicalUrl' => 'https://www.zglzh.com/kw/example.html',
    'keywords' => '电影,远海', 'description' => '远海"<x>&', 'guide' => '影片资料 & 相关看点',
    'categoryUrl' => '/movie.html', 'categoryName' => '电影',
    'detailUrl' => '/show/1.html', 'playUrl' => '/play/1.html',
    'sources' => ['线路甲 1集', '线路乙 1集'], 'conditions' => ['2026年', '中国大陆', '剧情片'],
    'obj' => ['vod_name' => '远海', 'vod_year' => '2026', 'vod_area' => '中国大陆', 'vod_class' => '剧情',
        'vod_director' => '丁原', 'vod_actor' => '甲,乙,丙', 'vod_pic' => 'upload/hero.jpg', 'vod_pubdate' => '2026-08-16',
        'vod_content' => '一封来自海上的信。', 'display_score' => '8.2', 'score_source' => '豆瓣'],
    'related' => [], 'sameLinks' => ['远海剧情介绍' => '/kw/plot.html'], 'hotLinks' => ['另一部电影' => '/kw/other.html'],
];
foreach (range(2, 11) as $id) {
    $vars['related'][] = ['vod_name' => '影片' . $id, 'vod_pic' => 'upload/pic.jpg', 'vod_year' => 2025,
        'score_source' => 'TMDB', 'display_score' => '7.3', 'reason' => '同导演作品', 'url' => '/show/' . $id . '.html'];
}
foreach (['watch' => '播放线路', 'info' => '剧情与演职员', 'combo' => '选片条件'] as $intent => $heading) {
    $vars['term']['intent'] = $intent;
    $page = $renderKw($vars);
    checkKwTemplate(strpos($page, '<h3>' . $heading . '</h3>') !== false && strpos($page, '甲、乙、丙') !== false
        && (strpos($page, '线路甲') !== false) === ($intent === 'watch')
        && (strpos($page, '2026-08-16') !== false) === ($intent === 'info')
        && (strpos($page, '剧情片') !== false) === ($intent === 'combo'), '意图区块错误');
    checkKwTemplate(strpos($page, '远海&quot;&lt;x&gt;&amp;') !== false && strpos($page, $vars['canonicalUrl']) !== false
        && strpos($page, '<h1>远海在线观看</h1>') !== false && strpos($page, '豆瓣评分') !== false
        && strpos($page, 'src="/upload/hero.jpg"') !== false, '标题、评分、图片或转义异常');
    checkKwTemplate(substr_count($page, '同导演作品') === 10 && substr_count($page, 'href="/show/') === 11
        && substr_count($page, 'href="/kw/') === 2 && strpos($page, 'href="/play/1.html"') !== false
        && !preg_match('~/(vodsearch|api\.php)/~', $page), '关联推荐或内链错误');
}
$empty = $vars;
$empty['term']['intent'] = 'watch';
$empty['playUrl'] = '';
$empty['sources'] = $empty['related'] = $empty['hotLinks'] = $empty['sameLinks'] = [];
$empty['obj']['display_score'] = 0;
$empty['obj']['vod_content'] = $empty['obj']['vod_pic'] = $empty['obj']['vod_actor'] = '';
$page = $renderKw($empty);
checkKwTemplate(strpos($page, '暂无海报') !== false && strpos($page, '暂无评分') !== false
    && strpos($page, '暂无剧情简介') !== false && strpos($page, '暂无可用播放线路') !== false
    && !preg_match('~立即播放|hl-kw-picks|hl-movie-searches|<img ~', $page), '空值降级错误');
echo "Longtail aggregate template OK\n";
