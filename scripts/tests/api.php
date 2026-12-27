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

foreach (['TMDB_BASE_URL','TMDB_IMAGE_BASE_URL','TMDB_PROXY','TMDB_IP_VERSION','TMDB_API_KEY'] as $name) {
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

foreach ([0,401,403,429,500] as $status) {
    $attempts = 0;
    $fail = new Api(2, function () use (&$attempts,$status) {
        ++$attempts;
        return [$status, 'sample-tmdb', 0, $status ? 0 : 28];
    });
    try {
        $fail->request('/movie/123');
        throw new \RuntimeException('HTTP 失败应中止');
    } catch (\RuntimeException $e) {
        verifyApi(strpos($e->getMessage(), "HTTP $status") !== false && strpos($e->getMessage(), 'sample-tmdb') === false
            && $attempts === (in_array($status, [401,403]) ? 1 : 4), '错误处理异常');
    }
}
putenv('DOUBAN_BASE_URL');

// 本地片名只命中原名。搜索和详情均缺译名，坏候选不得进入比对或请求详情。
foreach (['movie'=>['title','release_date','电影','测试影片'], 'tv'=>['name','first_air_date','欧美剧','暗线谜影']]
    as $kind => [$title, $date, $type, $name]) {
    $local = ['vod_name'=>$name, 'vod_year'=>'2025', 'type_name'=>$type, 'vod_douban_id'=>0,
        'vod_actor'=>'Clara Dessau,玛丽亚·科尔森,阿富辛·菲劳齐'];
    $valid = ['id'=>12, $title=>'<i>&nbsp;</i>', "original_$title"=>$name, $date=>'2025-01-01'];
    $results = [
        ['id'=>0, $title=>$name], ['id'=>-1, $title=>$name], ['id'=>'12bad', $title=>$name],
        ['id'=>13, $title=>' ', "original_$title"=>'<br>'], $valid, [$title=>$name], null,
    ];
    $requests = [];
    $search = new Catalog(new Api(2, function ($options) use (&$requests, $kind, $results, $valid) {
        $path = parse_url($options[CURLOPT_URL], PHP_URL_PATH);
        $requests[] = $path;
        $data = $path === "/3/search/$kind" ? ['results'=>$results]
            : $valid + ['credits'=>['cast'=>[['name'=>'Clara Dessau']]]];
        return [200, Store::json($data), 0, 0];
    }));
    [$match] = $search->lookup($local);
    verifyApi($requests === ["/3/search/$kind", "/3/$kind/12"] && count($match['alternatives']) === 1
        && $match['candidate']['id'] === 12 && $match['candidate']['title'] === $name
        && $match['candidate']['original_title'] === $name, "$kind 残缺候选过滤或原名回退失败");
}

// 允许空搜索和明确的详情 404。指定季缺演职员时不能沿用整剧资料。
$series = ['id'=>12, 'name'=>'春天的故事', 'first_air_date'=>'2001-05-06', 'credits'=>['cast'=>[]]];
foreach ([
    [[], 200, 'no_candidates'],
    [[$series], 404, 'missing_details'],
    [[$series], 200, 'incomplete_upstream'],
] as [$results, $status, $reason]) {
    $search = new Catalog(new Api(2, function ($options) use ($results, $status, $series) {
        switch (parse_url($options[CURLOPT_URL], PHP_URL_PATH)) {
            case '/3/search/tv': return [200, Store::json(['results'=>$results]), 0, 0];
            case '/3/tv/12': return [$status, Store::json($series), 0, 0];
            case '/3/tv/12/season/2': return [200, '{"season_number":2,"air_date":"2005-01-01"}', 0, 0];
            default: throw new \RuntimeException('意外的剧集请求');
        }
    }));
    [$match] = $search->lookup($vod);
    verifyApi(!$match['candidate'] && $match['reason'] === $reason, "剧集待审原因错误 $reason");
}

$details = [];
$catalog = new Catalog(new Api(2, function ($options) use (&$details) {
    $path = parse_url($options[CURLOPT_URL], PHP_URL_PATH);
    $movie = ['id'=>12,'title'=>'测试影片','release_date'=>'2026-01-01'];
    if ($path === '/3/movie/12') {
        $data = $movie + ['credits'=>['cast'=>[]]] + $details;
    } elseif ($path === '/3/trending/movie/week') {
        $data = ['results'=>[$movie + ['vote_average'=>7.84,'vote_count'=>20,'backdrop_path'=>'/film-12.jpg']]];
    } elseif ($path === '/3/movie/popular') {
        $data = ['results'=>[$movie + ['backdrop_path'=>null]]];
    } else {
        $data = ['results'=>[['id'=>12,'name'=>'测试剧集','backdrop_path'=>['/invalid.jpg']]]];
    }
    return [200, Store::json($data), 0, 0];
}));
$charts = $catalog->charts(1);
$movie = $charts['movie:12']['item'];
$item = $catalog->detail($movie);
verifyApi($item['backdrop_path'] === '/film-12.jpg' && Catalog::score($item) === 7.8
    && $charts['tv:12']['item']['backdrop_path'] === '', '榜单横图或评分丢失、混用不同作品');
$details = ['vote_average'=>9.5];
verifyApi(Catalog::score($catalog->detail($movie)) === 7.8, '不得将详情分数与榜单票数拼接');
$details = ['vote_count'=>19];
verifyApi(!Catalog::score($catalog->detail($movie)), '不得用榜单覆盖详情低票结果');
$details = ['vote_count'=>'100bad','vote_average'=>9.9];
verifyApi(!Catalog::score($catalog->detail($movie)), '不得采信非整数票数');
$details = ['vote_count'=>120,'vote_average'=>6.5,'backdrop_path'=>'/new.jpg'];
$item = $catalog->detail($movie);
verifyApi(Catalog::score($item) === 6.5 && $item['backdrop_path'] === '/new.jpg', '应优先使用详情数据');

putenv('TMDB_PROXY=socks5h://127.0.0.1:1080');
putenv('TMDB_IP_VERSION=6');
putenv('TMDB_API_KEY=sample-key');
$urls = [];
$response = [200, "binary\x00data", 0, 0, 'image/jpeg'];
$images = new Catalog(new Api(2, function ($options) use (&$urls,&$response) {
    $urls[] = $options[CURLOPT_URL];
    verifyApi($options[CURLOPT_PROXY] === 'socks5h://127.0.0.1:1080' && $options[CURLOPT_NOPROXY] === ''
        && $options[CURLOPT_IPRESOLVE] === CURL_IPRESOLVE_V6 && !$options[CURLOPT_FOLLOWLOCATION]
        && $options[CURLOPT_SSL_VERIFYHOST] === 2 && $options[CURLOPT_SSL_VERIFYPEER]
        && $options[CURLOPT_MAXFILESIZE] === 3145728 && count($options[CURLOPT_HTTPHEADER]) === 1
        && strpos($options[CURLOPT_HTTPHEADER][0], 'Accept: image/') === 0, '图片连接参数或鉴权隔离错误');
    return $response;
}));
$now = microtime(true);
verifyApi($images->backdrop('/film-12.jpg') === $response[1], '图片二进制响应错误');
putenv('TMDB_IMAGE_BASE_URL=https://cdn.example/images/');
$images->backdrop('/new.jpg');
verifyApi($urls === ['https://image.tmdb.org/t/p/w1280/film-12.jpg','https://cdn.example/images/w1280/new.jpg']
    && microtime(true) - $now >= 0.5, '图片地址或限速异常');
$reject = function ($path) use ($images) {
    try {
        $images->backdrop($path);
    } catch (\RuntimeException $e) {
        verifyApi(strpos($e->getMessage(), 'sample-') === false, '图片异常泄露请求或响应内容');
        return;
    }
    throw new \RuntimeException('误接受异常图片请求或响应');
};
foreach (['/../abc.jpg','//host/abc.jpg','/abc.php','/abc.png?sample-key','/abc%2fxyz.jpg','https://host/a.jpg'] as $path) {
    $reject($path);
}
foreach (['http://cdn.example','https://sample-key@cdn.example','https://cdn.example?q=sample-key','https://cdn.example/#x'] as $base) {
    putenv("TMDB_IMAGE_BASE_URL=$base");
    $reject('/a.jpg');
}
verifyApi(count($urls) === 2, '非法路径或图片基址触发了实际请求');
putenv('TMDB_IMAGE_BASE_URL');
foreach ([[302,'redirect',0,0,'image/jpeg'], [200,'sample-error',0,0,'text/html'],
    [200,str_repeat('x', Cover::MAX_BYTES + 1),0,0,'image/jpeg'], [0,false,0,28,'']] as $response) {
    $reject('/a.jpg');
}
echo "PASS  TMDB v3, TV season, Douban, rate limits, retry, credentials, chart scores and backdrops\n";
