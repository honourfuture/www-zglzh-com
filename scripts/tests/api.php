<?php
namespace Zglzh\Metadata;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/metadata/Command.php';

// 只替换本进程内的时钟和 HTTP 传输，检查真实请求参数、限速与重试。
$clock = 100.0;
function microtime($asFloat) { return $GLOBALS['clock']; }
function sleep($seconds) { $GLOBALS['clock'] += $seconds; }
function usleep($micros) { $GLOBALS['clock'] += $micros / 1e6; }
function verifyApi($condition, $msg)
{
    if (!$condition) {
        throw new \RuntimeException($msg);
    }
}

foreach (['TMDB_BASE_URL','TMDB_PROXY','TMDB_IP_VERSION','TMDB_API_KEY'] as $name) {
    putenv($name);
}
putenv('TMDB_READ_ACCESS_TOKEN=sample-tmdb');
putenv('DOUBAN_BASE_URL=https://douban-gateway.example/v1');
putenv('DOUBAN_ACCESS_TOKEN=sample-douban');
$probe = Command::run(['sync-hot-rankings.php', '--check-api'], true, function ($options) {
    verifyApi($options[CURLOPT_URL] === 'https://api.themoviedb.org/3/trending/movie/week?language=zh-CN', '连通性检查地址错误');
    return [200, '{"results":[{"id":12,"title":"测试影片"}]}', 0, 0];
});
verifyApi($probe['tmdb'] === 'ok', '连通性检查失败');
$calls = [];
$client = new Api(2, function ($options) use (&$calls) {
    $url = $options[CURLOPT_URL];
    $calls[] = [$url, microtime(true)];
    $db = strpos($url, 'https://douban-gateway.example/v1/') === 0;
    verifyApi(in_array('Authorization: Bearer sample-' . ($db ? 'douban' : 'tmdb'), $options[CURLOPT_HTTPHEADER], true)
        && !$options[CURLOPT_FOLLOWLOCATION], '来源凭据混用或允许重定向');
    if (!$db) {
        verifyApi(strpos($url, 'https://api.themoviedb.org/3/') === 0 && $options[CURLOPT_IPRESOLVE] === CURL_IPRESOLVE_V4,
            '默认基址或默认 IPv4 不符');
    }
    if (count($calls) === 1) {
        return [429, '', 7, 0];
    }
    if (count($calls) === 2) {
        return [503, '', 0, 0];
    }
    $show = ['id'=>12, 'name'=>'春天的故事', 'first_air_date'=>'2001-05-06',
        'credits'=>['cast'=>[['name'=>'前季演员']]], 'vote_average'=>4, 'vote_count'=>500];
    switch (parse_url($url, PHP_URL_PATH)) {
        case '/v1/subject/88388':
            $data = ['id'=>88388, 'title'=>'春天的故事', 'season'=>2, 'year'=>2005, 'media_type'=>'tv', 'score'=>8.6];
            break;
        case '/3/search/tv':
            parse_str(parse_url($url, PHP_URL_QUERY), $params);
            verifyApi($params['query'] === $show['name'], '未清洗检索词');
            $data = ['results'=>[$show]];
            break;
        case '/3/tv/12':
            $data = $show;
            break;
        case '/3/tv/12/season/2':
            $data = ['season_number'=>2, 'id'=>777, 'air_date'=>'2005-12-06', 'overview'=>'第二季介绍',
                'credits'=>['cast'=>[['name'=>'本季演员']]], 'vote_count'=>60, 'vote_average'=>7.7];
            break;
        default:
            throw new \RuntimeException('请求路径错误');
    }
    return [200, Store::json($data), 0, 0];
});
$vod = ['vod_douban_id'=>88388,'vod_douban_score'=>0,'vod_name'=>'春天的故事第二季国语','vod_year'=>2005,
    'type_name'=>'电视剧','vod_actor'=>'本季演员','vod_director'=>'','vod_blurb'=>'','vod_content'=>'','vod_area'=>'','vod_lang'=>''];
[$match,$db] = (new Catalog($client))->lookup($vod);
$item = $match['candidate'];
verifyApi($item && $item['id'] === 12 && $item['year'] === 2005 && $item['season'] === 2
    && $item['score'] === 7.7 && $item['cast'] === ['本季演员'], '跨季资料混用');
$fields = Catalog::fields($vod, $item, $db);
verifyApi($fields['vod_score'] === '8.6' && $fields['vod_douban_score'] === '8.6'
    && $fields['vod_content'] === '第二季介绍', '豆瓣补充或剧季资料错误');
verifyApi($calls[1][1] - $calls[0][1] >= 7 && $calls[2][1] - $calls[1][1] >= 8 &&
    $calls[4][1] - $calls[3][1] >= 0.5, 'Retry-After、退避或速率限制异常');
$now = microtime(true);
$client->request('/subject/88388', [], 'douban');
verifyApi(microtime(true) - $now >= 1, '豆瓣两次请求应至少相隔两秒');

foreach ([401,403,429,500] as $status) {
    $attempts = 0;
    $fail = new Api(2, function () use (&$attempts,$status) {
        ++$attempts;
        return [$status, 'sample-tmdb', 0, 0];
    });
    try {
        $fail->request('/movie/123');
        throw new \RuntimeException('HTTP 失败应中止');
    } catch (\RuntimeException $e) {
        verifyApi(strpos($e->getMessage(), "HTTP $status") !== false && strpos($e->getMessage(), 'sample-tmdb') === false
            && $attempts === (in_array($status, [401,403]) ? 1 : 4), '错误处理异常');
    }
}
echo "PASS  TMDB v3, TV season, Douban, rate limits, retry and credentials\n";
