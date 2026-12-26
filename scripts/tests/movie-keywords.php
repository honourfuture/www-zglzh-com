<?php
namespace Zglzh\Metadata;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/metadata/MovieSuggest.php';

$checked = 0;
function verifyKeyword($ok, string $message): void
{
    if (!$ok) {
        throw new \RuntimeException($message);
    }
    ++$GLOBALS['checked'];
}

putenv('LONGTAIL_BLOCK_WORDS');
putenv('LONGTAIL_SUGGEST_ENABLED');
putenv('LONGTAIL_SUGGEST_URL');
$movie = [
    'vod_name'=>'《海　岸２》 国语HD', 'vod_sub'=>'蓝色港湾/第二别名', 'vod_year'=>'2025', 'vod_area'=>'中国大陆,中国香港',
    'vod_class'=>'动作片,悬疑', 'vod_actor'=>'演员甲，演员乙', 'vod_director'=>'导演丙', 'vod_remarks'=>'HD',
    'vod_points'=>'0', 'vod_points_play'=>'0', 'vod_douban_score'=>'7.9', 'has_content'=>'1',
];
$keywords = static function (array $overrides = [], array $suggestions = []) use ($movie) {
    return array_column(MovieKeywords::generate($overrides + $movie, $suggestions), 'keyword');
};
$words = MovieKeywords::generate($movie);
$list = $keywords();
verifyKeyword(count($list) === 12 && count(array_unique(array_map([MovieKeywords::class, 'key'], $list))) === 12, '词量及去重');
verifyKeyword(array_slice($list, 0, 6) === ['海岸2在线观看','海岸2剧情介绍','2025中国大陆动作电影海岸2',
    '类似海岸2的电影','海岸2演员表','海岸2豆瓣评分'], '意图排序、播出版本、类型与地区');
verifyKeyword(in_array('海岸2又名蓝色港湾', $list, true) && in_array('演员甲主演的《海岸2》', $list, true), '别名和主演');
verifyKeyword(!preg_match('/高清|完整|未删减|免费/u', implode('', $list)), '不能从 HD 和零积分推断完整或免费');
$last = 100;
foreach ($words as $word) {
    verifyKeyword($word['weight'] > 0 && $word['weight'] <= $last && $word['source'] === 'template'
        && in_array($word['intent'], ['watch','combo','info'], true), '行格式或排序错误');
    $last = $word['weight'];
}
verifyKeyword(MovieKeywords::key('《ＡBＣ：２》・海 岸') === MovieKeywords::key('abc-2·海岸'), '全半角与标点');
verifyKeyword(MovieKeywords::title('你好，世界') === '你好世界', '片名不能在逗号处截断');
$english = $keywords(['vod_name'=>"  The　Fight  Before\tChristmas ＨＤ", 'vod_actor'=>"Landon  Brittain,John Smith",
    'vod_director'=>'Ａ.　B. Miller']);
verifyKeyword(in_array('Landon Brittain主演的《The Fight Before Christmas》', $english, true)
    && in_array('A. B. Miller执导的《The Fight Before Christmas》', $english, true), '英文姓名、缩写和片名的空格');
verifyKeyword(MovieKeywords::title('Blade   Runner  2049') === 'Blade Runner 2049'
    && MovieKeywords::key('Blade Runner 2049') === MovieKeywords::key('bladerunner2049'), '英文与数字词界不影响去重');
verifyKeyword(count(MovieKeywords::generate(['vod_name'=>'海岸','vod_year'=>'2025'])) === 6, '仅有年份时的保底词');
verifyKeyword(!preg_match('/剧情|演员|主演|评分|上映|未知|内详/u', implode('', $keywords([
    'has_content'=>0,'vod_actor'=>'未知','vod_douban_score'=>0,'vod_score'=>9,'vod_year'=>'内详',
]))), '缺少资料时禁止编造');
verifyKeyword(in_array('海岸2评分', $keywords(['vod_douban_score'=>11, 'tmdb_score'=>7.8]), true), 'TMDB 分不是豆瓣分');
foreach (['高清完整版'=>'海岸2高清完整版', '未删减版'=>'海岸2未删减版在线看', '免费观看'=>'海岸2免费观看'] as $remark=>$wanted) {
    verifyKeyword(in_array($wanted, $keywords(['vod_remarks'=>$remark]), true), '缺少明确版本 ' . $remark);
}
verifyKeyword(!in_array('海岸2免费观看', $keywords(['vod_remarks'=>'免费','vod_points_play'=>1]), true), '收费影片不得承诺免费');
verifyKeyword(!in_array('海岸2未删减版在线看', $keywords(['vod_remarks'=>'非未删减版']), true), '不能子串匹配版本承诺');
foreach (['', '未知', 'ＡＢＣ磁－力', '海岸Ｗｗｗ', '海岸免-费', '海岸&lt;script&gt;', str_repeat('长', 81)] as $bad) {
    verifyKeyword(!$keywords(['vod_name'=>$bad]), '应拒绝异常片名 ' . $bad);
}
putenv('LONGTAIL_BLOCK_WORDS=测试词，海岸2,演员表');
verifyKeyword(!$keywords(), '自定义拦截词需在规范化后生效');
putenv('LONGTAIL_BLOCK_WORDS=演员表');
verifyKeyword(!in_array('海岸2演员表', $keywords(), true), '生成后的完整词也需过滤');
putenv('LONGTAIL_BLOCK_WORDS=在哪里看');
verifyKeyword($keywords([], ['海岸2在哪里看']) === $list, '被过滤的外部词应回退同意图模板');
putenv('LONGTAIL_BLOCK_WORDS');
$suggestions = ['另一部剧情简介','海岸２ 剧情 简介','海岸2剧情简介','海岸2免费观看','海岸2未删减版在线看',
    '海岸2磁力下载','海岸2<img src=x>','海岸2在哪里看','海岸2在哪里看加微信', 45, ['keyword'=>'海岸2主演是谁']];
$extended = MovieKeywords::generate($movie, $suggestions);
verifyKeyword(array_column(array_filter($extended, static function ($word) { return $word['source'] === 'suggest'; }), 'keyword')
    === ['海岸2在哪里看','海岸2剧情简介'], '只接受与影片和资料匹配的问法');
verifyKeyword(count($extended) === 12 && !in_array('海岸2剧情介绍', array_column($extended,'keyword'), true), '近义词占同一位置');

// 只替换测试进程里的时钟与传输，禁止访问真实 Suggest 服务。
$clock = 100;
function microtime($asFloat) { return $GLOBALS['clock']; }
function usleep($microseconds) { $GLOBALS['clock'] += $microseconds / 1e6; }
$times = [];
$response = [200, '{"suggestions":["海岸2剧情简介"]}'];
$request = static function ($options) use (&$times, &$response) {
    $times[] = microtime(true);
    verifyKeyword($options[CURLOPT_URL] === 'https://gateway.example/suggest?q=' . rawurlencode('海岸2')
        && $options[CURLOPT_FOLLOWLOCATION] === false && $options[CURLOPT_SSL_VERIFYHOST] === 2
        && $options[CURLOPT_SSL_VERIFYPEER] === true && $options[CURLOPT_CONNECTTIMEOUT] === 1
        && $options[CURLOPT_TIMEOUT] === 3 && $options[CURLOPT_MAXFILESIZE] === 32768, '请求或超时限制不符');
    return $response;
};
$client = new MovieSuggest($request);
putenv('LONGTAIL_SUGGEST_URL=https://gateway.example/suggest');
verifyKeyword($client->fetch('海岸2') === [] && !$times, '默认应禁用外部请求');
putenv('LONGTAIL_SUGGEST_ENABLED=1');
verifyKeyword($client->fetch('磁力下载') === [] && !$times, '违禁标题不可发往外部');
verifyKeyword($client->fetch($movie['vod_name']) === ['海岸2剧情简介'], '网关解析');
$client->fetch('海岸2');
verifyKeyword($times[1] - $times[0] >= 1, '请求频率过高');
$requests = 0;
$limited = new MovieSuggest(function () use (&$requests) {
    ++$requests;
    return [200, '{"suggestions":[]}'];
});
for ($i = 0; $i < 25; ++$i) {
    $limited->fetch('海岸2');
}
verifyKeyword($requests === 20, '未遵守每批网关调用上限');
foreach ([[503, ''], [200, str_repeat(' ', 32769)], [200, '{"suggestions":{}}'], [200, '{"suggestions":[{}]}'], [200, 'invalid']] as $response) {
    $client = new MovieSuggest($request);
    $before = count($times);
    $failed = false;
    try {
        $client->fetch('海岸2');
    } catch (\RuntimeException $e) {
        $failed = true;
    }
    verifyKeyword($failed && $client->fetch('海岸2') === [] && count($times) === $before + 1, '异常后须停止本轮请求');
}
foreach (['http://gateway.example','https://token@gateway.example','https://gateway.example/?token=secret'] as $url) {
    putenv('LONGTAIL_SUGGEST_URL=' . $url);
    $before = count($times);
    $failed = false;
    try {
        (new MovieSuggest($request))->fetch('海岸2');
    } catch (\RuntimeException $e) {
        $failed = strpos($e->getMessage(), 'token') === false;
    }
    verifyKeyword($failed && count($times) === $before, '不安全网关必须拒绝且不得泄露参数');
}
echo "MovieKeywords OK ($checked)\n";
