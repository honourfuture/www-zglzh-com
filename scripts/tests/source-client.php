<?php
namespace Zglzh\Sources;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/sources/Collector.php';

// 无外部网络、数据库和真实等待。逐页检查生产代码交给 cURL 的参数。
$waits = [];
function sleep($seconds) { $GLOBALS['waits'][] = $seconds; }
function checkClient($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function responsePage(string $source, int $page = 1, int $pages = 1, int $id = 10): array
{
    return ['code'=>1, 'page'=>(string)$page, 'pagecount'=>$pages, 'total'=>$pages, 'limit'=>'1',
        'list'=>$pages ? [['vod_id'=>$id, 'type_id'=>6, 'vod_name'=>'示例',
            'vod_play_from'=>Collector::PLAYERS[$source], 'vod_play_url'=>'正片$https://media.example/a.m3u8']] : []];
}

foreach (array_keys(getenv()) as $name) {
    if (strpos($name, 'COLLECT_') === 0) {
        putenv($name);
    }
}
$bindings = static function () { return [6=>20]; };
putenv('COLLECT_PROXY=http://proxy.example:3128');
putenv('COLLECT_GUANGSUZY_PROXY=');
putenv('COLLECT_LZIZY_PROXY=socks5h://test:secret@proxy.example:1080');
putenv('COLLECT_LZIZY_IP_VERSION=6');
putenv('COLLECT_LZIZY_CONNECT_TIMEOUT=6');
putenv('COLLECT_LZIZY_TIMEOUT=20');
putenv('COLLECT_LZIZY_FALLBACKS=backup.example');
$calls = $imports = [];
$client = new SourceClient(function ($options) use (&$calls) {
    $calls[] = $options;
    switch (count($calls)) {
        case 1: return [0, '', 28];
        case 2: return [200, json_encode(responsePage('lzizy', 1, 2))];
        case 3: return [200, '<html>WAF</html>'];
        case 4: return [200, json_encode(responsePage('lzizy', 1, 2))]; // 错页
        default: return [200, json_encode(responsePage('lzizy', 2, 2, 11))];
    }
});
$summary = (new Collector($client))->run(['lzizy'], 168, false, $bindings, function ($source, $rows) use (&$imports) {
    $imports[] = [$source, $rows[0]['vod_id']];
    return ['updated'=>count($rows)];
});
$result = $summary['sources']['lzizy'];
checkClient($summary['errors'] === 0 && $result['attempts'] === 5 && $result['stats']['updated'] === 2
    && $result['network_failures']['cj.lziapi.com HTTP 0 cURL 28'] === 1
    && $waits === [1,1,2] && $imports === [['lzizy',10],['lzizy',11]], '超时、坏响应、分页退避或入库次数不符');
checkClient($calls[0][CURLOPT_URL] === 'https://cj.lziapi.com/api.php/provide/vod/from/lzm3u8/at/json/?ac=videolist&pg=1&h=168'
    && $calls[2][CURLOPT_URL] === 'https://backup.example/api.php/provide/vod/from/lzm3u8/at/json/?ac=videolist&pg=2&h=168'
    && $result['host'] === 'backup.example', '备用未保留路径、小时、页码或重复等待主站');
checkClient($calls[0][CURLOPT_PROXY] === getenv('COLLECT_LZIZY_PROXY') && $calls[0][CURLOPT_NOPROXY] === ''
    && $calls[0][CURLOPT_IPRESOLVE] === CURL_IPRESOLVE_V6 && $calls[0][CURLOPT_CONNECTTIMEOUT] === 6
    && $calls[0][CURLOPT_TIMEOUT] === 20 && $calls[0][CURLOPT_USERAGENT] && !$calls[0][CURLOPT_FOLLOWLOCATION]
    && $calls[0][CURLOPT_SSL_VERIFYHOST] === 2 && $calls[0][CURLOPT_SSL_VERIFYPEER], '代理、超时、UA 或 TLS 选项错误');

$calls = $waits = [];
$client = new SourceClient(function ($options) use (&$calls) {
    $calls[] = $options;
    $host = parse_url($options[CURLOPT_URL], PHP_URL_HOST);
    if ($host === 'pbs.bfzyapi.com') {
        return [0, 'secret', 28];
    }
    $source = ['cj.ffzyapi.com'=>'feifanzy','cj.lziapi.com'=>'lzizy','api.guangsuapi.com'=>'guangsuzy'][$host];
    return [200, json_encode(responsePage($source, 1, $source === 'feifanzy' ? 0 : 13))];
});
$summary = (new Collector($client))->run(Collector::SOURCES, 168, true, $bindings, function () {
    throw new RuntimeException('健康检查不得入库');
});
$results = $summary['sources'];
checkClient($summary['errors'] === 1 && !$results['baofengzy']['ok'] && $waits === [1,2]
    && strpos($results['baofengzy']['error'], 'cURL 28') !== false && strpos(json_encode($summary), 'secret') === false
    && $results['feifanzy']['total'] === 0 && $results['feifanzy']['ok'] && $results['lzizy']['pages'] === 1
    && $results['guangsuzy']['total'] === 13 && $results['guangsuzy']['movie_bindings'] === [6=>20]
    && count($calls) === 6 && strpos($calls[5][CURLOPT_URL], '&h=24') !== false, '探测未按站隔离、错误泄密或窗口不符');
checkClient($calls[0][CURLOPT_PROXY] === getenv('COLLECT_PROXY') && $calls[5][CURLOPT_PROXY] === ''
    && $calls[5][CURLOPT_IPRESOLVE] === CURL_IPRESOLVE_V4 && $calls[5][CURLOPT_NOPROXY] === '*', '全局代理与光速直连配置混用');

putenv('COLLECT_RETRIES=0');
putenv('COLLECT_LZIZY_FALLBACKS');
$client = new SourceClient(function ($options) {
    $host = parse_url($options[CURLOPT_URL], PHP_URL_HOST);
    $source = ['cj.ffzyapi.com'=>'feifanzy','cj.lziapi.com'=>'lzizy','api.guangsuapi.com'=>'guangsuzy'][$host];
    return [200, json_encode(responsePage($source))];
});
$summary = (new Collector($client))->run(Collector::SOURCES, 24, false, function ($source) {
    return $source === 'baofengzy' ? [] : [6=>20];
}, function ($source) {
    if ($source === 'feifanzy') {
        throw new RuntimeException('secret');
    }
    return ['inserted'=>1];
});
checkClient($summary['errors'] === 2 && $summary['sources']['baofengzy']['attempts'] === 0
    && $summary['sources']['feifanzy']['attempts'] === 1 && $summary['sources']['guangsuzy']['ok']
    && strpos(json_encode($summary), 'secret') === false, '配置或写入失败影响了其他站，或异常原文外泄');

foreach ([['code'=>0], ['page'=>3], ['list'=>[]], ['pagecount'=>1e9], ['list'=>[['vod_id'=>1]]],
    responsePage('feifanzy'), responsePage('lzizy', 2, 2)] as $bad) {
    $client = new SourceClient(function ($options) use ($bad) {
        $page = responsePage('lzizy', 1, 2);
        return [200, json_encode(strpos($options[CURLOPT_URL], 'pg=1') !== false ? $page : $bad + ['page'=>2] + $page)];
    });
    $summary = (new Collector($client))->run(['lzizy'], 24, false, $bindings, function () { return ['updated'=>1]; });
    $result = $summary['sources']['lzizy'];
    checkClient(!$result['ok'] && $result['failed_page'] === 2 && $result['stats']['updated'] === 1, '无效页或重复页被入库');
}

foreach (['FALLBACKS=http://backup.example','FALLBACKS=backup.example/path','FALLBACKS=secret@host.example',
    'TIMEOUT=2','PROXY=file:///secret','IP_VERSION=5','RETRIES=-1'] as $setting) {
    putenv('COLLECT_LZIZY_' . $setting);
    $summary = (new Collector($client))->run(['lzizy'], 24, true, $bindings);
    checkClient($summary['errors'] === 1 && $summary['sources']['lzizy']['attempts'] === 0
        && strpos(json_encode($summary), 'secret') === false, '非法网络参数被采用或泄密');
    putenv('COLLECT_LZIZY_' . explode('=', $setting, 2)[0]);
}

$calls = [];
$client = new SourceClient(function ($options) use (&$calls) {
    $calls[] = $options;
    return count($calls) === 1 ? [302, '', 0, 'https://liuyan.ffzy3.tv/same-site'] : [200, 'rules'];
});
$decode = static function ($body) { return $body === 'rules'; };
checkClient($client->fetch('feifanzy', 'https://liuyan.ffzy3.tv/tihuan.txt', $decode)
    && count($calls) === 2 && $calls[0][CURLOPT_COOKIEFILE] === '' && !isset($calls[1][CURLOPT_COOKIEJAR]),
    '公告同站跳转或临时 cookie 处理异常');
foreach (['https://liuyan.ffzy3.tv.other.example/path'=>1, 'https://liuyan.ffzy3.tv@other.example/'=>1,
    'http://liuyan.ffzy3.tv/path'=>1, 'https://liuyan.ffzy3.tv/loop'=>3] as $next=>$expected) {
    $count = 0;
    $client = new SourceClient(function () use (&$count, $next) {
        ++$count;
        return [302, '', 0, $next];
    });
    try {
        $client->fetch('feifanzy', 'https://liuyan.ffzy3.tv/pic1.txt', $decode);
        throw new \LogicException('公告非法跳转未拦截');
    } catch (RuntimeException $e) {
        checkClient($count === $expected && strpos($e->getMessage(), 'HTTP 302') !== false, '公告跳转越界');
    }
}
$url = 'https://cdn.example/a.m3u8?x=y%20z';
checkClient(Collector::playUrl(['dl'=>['gsm3u8'=>"正片\t$" . $url]], 'gsm3u8') === '正片$' . $url
    && Collector::playUrl(['vod_play_from'=>'gsm3u8$$$other','vod_play_url'=>$url], 'gsm3u8') === ''
    && Collector::playUrl(['dl'=>['gsm3u8'=>$url . '#bad$javascript:bad']], 'gsm3u8') === '', '线路清理或分组保护失效');
echo "四站代理、退避、备用、分页、故障隔离与公告跳转测试通过\n";
