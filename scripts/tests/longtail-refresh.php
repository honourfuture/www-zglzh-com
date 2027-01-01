<?php
namespace Zglzh\Metadata;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/metadata/LongtailRefresh.php';

function verifyRefresh($ok, $message)
{
    if (!$ok) {
        throw new \RuntimeException($message);
    }
}

function rejectRefresh(callable $action, string $match)
{
    try {
        $action();
    } catch (\RuntimeException $e) {
        verifyRefresh(strpos($e->getMessage(), $match) !== false, '错误类型不符');
        return $e->getMessage();
    }
    throw new \RuntimeException("应被拒绝的请求 $match");
}

// 默认不访问站点配置、Redis 或接口，也不改动站点文件。
putenv('VOD_INDEX_HOST');
$redis = new class {
    public $pages = [];
    public $deleted = [];
    public $fail = false;
    public function rawCommand($name, ...$args)
    {
        if ($name === 'SCAN') {
            verifyRefresh(array_slice($args, 1) === ['MATCH', '*flag_*', 'COUNT', '500'], 'SCAN 参数错误');
            return $this->pages[$args[0]] ?? false;
        }
        verifyRefresh($name === 'DEL' && count($args) <= 100, '删除命令或批量大小异常');
        $this->deleted = array_merge($this->deleted, $args);
        return $this->fail ? false : count($args);
    }
};
$moviePages = ['p:www.zglzh.com_0_flag_index/index_20261226_scores_',
    'p:www.zglzh.com:443_0_flag_kw/index_20261226_scores_kw/' . sha1('watch') . '.html',
    'p:www.zgglzh.com:443_0_flag_index/index_20261226_scores_', 'p:m.zgglzh.com_1_flag_tag/index_1',
    'p:zgglzh.com_0_flag_kw/hub_1',
    'p:m.zglzh.com_1_flag_vod/detail_20261226_scores_page=1&id=12'];
$moviePages[] = 'p:flag_seo_links_1_' . md5('film');
foreach (['kw/index', 'kw/hub', 'tag/index', 'tag/detail', 'vod/type', 'vod/show', 'vod/play', 'vod/search',
    'rss/index', 'rss/baidu', 'rss/google'] as $page) {
    $moviePages[] = "p:www.zglzh.com_0_flag_{$page}_20261226_scores_page=1";
    $moviePages[] = "p:m.zglzh.com_1_flag_{$page}_20261226_scores_page=2";
}
$movieSelector = [LongtailRefresh::class, 'movieKeys'];
$vodData = ['p:flag_' . md5('list'), 'p:flag_vod_detail__my_film'];
foreach (range(1, 110) as $id) {
    $vodData[] = "p:flag_vod_detail_{$id}_";
}
$expected = array_merge($moviePages, $vodData);
$keep = ['flag_vod_detail_12_', 'p:flag_collect_break_vod', 'p:flag2_vod_detail_12_',
    'p:xflag_vod_detail_12_', 'p:m.zglzh.com_1_other_vod/detail_key=flag_', 'p:flag_type_list',
    'p:flag_seo_links_1_' . md5('film') . '_other', 'p:flag_vod_detail_backup',
    'p:www.zglzh.com_0_flag_tag/detail2_key', 'p:m.zglzh.com_0_flag_kw/hub2_key',
    'p:m.zglzh.com_1_flag_rss/bing_key', 'p:www.zglzh.com_0_flag_kw/index2_key',
    'p:www.other.com_0_xflag_rss/google_key', 'p:www.other.com_0_other_kw/index_flag_',
    'p:www.other.com_0_flag_kw/index_key', 'p:www.zglzh.com.example.org_0_flag_rss/index_key',
    'p:admin.zgglzh.com_0_flag_index/index_1', 'p:www.zgglzh.com.example.org_0_flag_rss/index_key',
    'x:www.zglzh.com_0_flag_rss/index_key', 'p:www.zglzh.com_0_flag_rss/baidux_key'];
$redis->pages = ['0'=>['43', []], '43'=>['0', array_merge($expected, $keep)]];
verifyRefresh(LongtailRefresh::purge($redis, 'flag', 'p:', $movieSelector) === count($moviePages)
    && $redis->deleted === $moviePages, '电影词刷新应保留原始列表及详情数据且清理相关整页和内链');
$redis->deleted = [];
verifyRefresh(LongtailRefresh::purge($redis, 'flag', 'p:') === count($expected)
    && $redis->deleted === $expected, 'Redis 跨站误删、误删采集断点或跳过空页后的键');
foreach (['', '*', '?', 'flag[0]'] as $invalid) {
    rejectRefresh(function () use ($redis, $invalid) {
        LongtailRefresh::purge($redis, $invalid, '');
    }, 'cache_flag');
}
$redis->fail = true;
rejectRefresh(function () use ($redis) { LongtailRefresh::purge($redis, 'flag', 'p:'); }, 'DEL');
$redis->pages = [];
rejectRefresh(function () use ($redis) { LongtailRefresh::purge($redis, 'flag', 'p:'); }, 'SCAN');

// 可选的本机临时实例。随机键前缀与站点标识双重隔离，不使用业务配置。
if ($port = getenv('SOURCE_TEST_REDIS_PORT')) {
    $server = new \Redis();
    verifyRefresh(ctype_digit($port) && (int)$port > 0 && (int)$port <= 65535
        && $server->connect('127.0.0.1', (int)$port, 2), '隔离 Redis 不可用');
    $namespace = 'p1_' . bin2hex(random_bytes(10)) . ':';
    $flag = 'site' . bin2hex(random_bytes(6));
    $makeKey = static function ($key) use ($namespace, $flag) {
        return $namespace . str_replace('flag', $flag, $key);
    };
    $testKeys = array_map($makeKey, array_merge($expected, $keep));
    try {
        foreach ($testKeys as $key) {
            $server->rawCommand('SET', $key, 'test', 'EX', '60');
        }
        verifyRefresh(LongtailRefresh::purge($server, $flag, $namespace . 'p:', $movieSelector) === count($moviePages)
            && LongtailRefresh::purge($server, $flag, $namespace . 'p:', $movieSelector) === 0, '实测电影词整页失效或重试错误');
        foreach (array_map($makeKey, $vodData) as $key) {
            verifyRefresh($server->rawCommand('GET', $key) === 'test', '电影词刷新误删影片数据');
        }
        verifyRefresh(LongtailRefresh::purge($server, $flag, $namespace . 'p:') === count($vodData)
            && LongtailRefresh::purge($server, $flag, $namespace . 'p:') === 0, '实测失效数量或重试错误');
        foreach (array_map($makeKey, $keep) as $key) {
            verifyRefresh($server->rawCommand('GET', $key) === 'test', '删除了非目标键');
        }
    } finally {
        foreach (array_chunk($testKeys, 100) as $chunk) {
            $server->rawCommand('DEL', ...$chunk);
        }
    }
}

$file = tempnam(sys_get_temp_dir(), 'bb-');
try {
    $link = '<a target="_blank" href="/index.html"><font color=>index.html</font></a>';
    $host = 'www.zgglzh.com';
    $transport = static function ($opts) use ($file, $link, &$host) {
        verifyRefresh($opts[CURLOPT_URL] === "https://{$host}/api.php/timming/index?name=bb&enforce=1"
            && $opts[CURLOPT_RESOLVE] === ["{$host}:443:127.0.0.1"] && $opts[CURLOPT_IPRESOLVE] === CURL_IPRESOLVE_V4
            && $opts[CURLOPT_PROXY] === '' && $opts[CURLOPT_NOPROXY] === '*'
            && !$opts[CURLOPT_FOLLOWLOCATION] && $opts[CURLOPT_SSL_VERIFYHOST] === 2 && $opts[CURLOPT_SSL_VERIFYPEER]
            && $opts[CURLOPT_USERAGENT] && $opts[CURLOPT_TIMEOUT] > 0, '静态化请求参数错误');
        $handle = curl_init();
        verifyRefresh(curl_setopt_array($handle, $opts), '当前 cURL 扩展不支持静态化请求参数');
        curl_close($handle);
        file_put_contents($file, '<html><body data-seo-home="p1"><a href="/tag/">全部标签</a>'
            . '<a href="/tag/action-films.html">动作片</a></body></html>');
        return [200, $link];
    };
    LongtailRefresh::rebuild($file, $transport);
    $host = 'video.example.org';
    putenv('VOD_INDEX_HOST=VIDEO.example.org');
    LongtailRefresh::rebuild($file, $transport);
    $redis->fail = false;
    $redis->deleted = [];
    $page = 'p:video.example.org_0_flag_kw/hub_1';
    $redis->pages = ['0'=>['0', [$page, 'p:m.example.org_0_flag_kw/hub_1', 'p:videoXexample.org_0_flag_kw/hub_1']]];
    verifyRefresh(LongtailRefresh::purge($redis, 'flag', 'p:') === 1 && $redis->deleted === [$page], '自定义主机匹配错误');
    foreach (['https://bad.org', 'a.org:8443', 'a.org/path', 'a.org?name=other', 'x@a.org', '*.org', 'a..org',
        '127.0.0.1', 'localhost', "a.org\n", 'a.org,8.8.8.8'] as $invalid) {
        putenv('VOD_INDEX_HOST=' . $invalid);
        rejectRefresh(function () use ($file) {
            LongtailRefresh::rebuild($file, function () { throw new \RuntimeException('禁止发送请求'); });
        }, 'VOD_INDEX_HOST');
    }
    putenv('VOD_INDEX_HOST');
    rejectRefresh(function () use ($file, $link) {
        LongtailRefresh::rebuild($file, function () use ($link) { return [301, $link]; });
    }, 'HTTP 301');
    foreach (['error', '<html data-seo-home="p1"><a href="/tag/action-films.html">动作片</a></html>'] as $bad) {
        rejectRefresh(function () use ($file, $link, $bad) {
            LongtailRefresh::rebuild($file, function () use ($file, $link, $bad) {
                file_put_contents($file, $bad);
                return [200, $link];
            });
        }, '静态首页');
    }
    // 单独验证 HTTP 状态、响应标记和磁盘写入时间。
    foreach ([[502, $link, 0], [200, '任务关闭', 0], [200, false, 0], [200, $link, 60]] as [$status,$body,$age]) {
        rejectRefresh(function () use ($file, $status, $body, $age) {
            LongtailRefresh::rebuild($file, function () use ($file, $status, $body, $age) {
                touch($file, time() - $age);
                return [$status, $body];
            });
        }, '静态首页重建未确认');
    }
    rejectRefresh(function () use ($file) {
        LongtailRefresh::rebuild($file, function () { return [0, false, 'Empty reply from server']; });
    }, 'HTTP 0，cURL Empty reply from server');
    foreach (["Connection refused\r\nAuthorization: secret", 'Connection refused https://user:secret@host',
        'Connection refused ' . str_repeat('x', 200) . 'secret'] as $reason) {
        $message = rejectRefresh(function () use ($file, $reason) {
            LongtailRefresh::rebuild($file, function () use ($reason) {
                return [0, 'secret response', $reason];
            });
        }, 'HTTP 0，cURL Connection refused');
        verifyRefresh(strlen($message) < 300 && !preg_match('/secret|[\r\n]/', $message), 'cURL 错误日志泄露或未截断');
    }
} finally {
    putenv('VOD_INDEX_HOST');
    unlink($file);
}
echo "PASS  Longtail Redis SCAN, key isolation, failures and bb static build\n";
