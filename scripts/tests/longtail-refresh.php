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

// 本测试既不访问站点配置、Redis 或接口，也不改动站点文件。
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
$expected = ['p:flag_' . md5('list'), 'p:www.zglzh.com_0_flag_index/index_20261226_scores_',
    'p:www.zglzh.com:443_0_flag_kw/index_20261226_scores_kw/' . sha1('watch') . '.html',
    'p:m.zglzh.com_1_flag_vod/detail_20261226_scores_page=1&id=12'];
foreach (['kw/index', 'rss/index', 'rss/baidu', 'rss/google'] as $page) {
    $expected[] = "p:www.zglzh.com_0_flag_{$page}_20261226_scores_page=1";
    $expected[] = "p:m.zglzh.com_1_flag_{$page}_20261226_scores_page=2";
}
foreach (range(1, 110) as $id) {
    $expected[] = "p:flag_vod_detail_{$id}_";
}
$keep = ['flag_vod_detail_12_', 'p:flag_collect_break_vod', 'p:flag2_vod_detail_12_',
    'p:xflag_vod_detail_12_', 'p:m.zglzh.com_1_other_vod/detail_key=flag_', 'p:flag_type_list',
    'p:m.zglzh.com_1_flag_rss/bing_key', 'p:www.zglzh.com_0_flag_kw/index2_key',
    'p:www.other.com_0_xflag_rss/google_key', 'p:www.other.com_0_other_kw/index_flag_',
    'p:www.other.com_0_flag_kw/index_key', 'p:www.zglzh.com.example.org_0_flag_rss/index_key',
    'x:www.zglzh.com_0_flag_rss/index_key', 'p:www.zglzh.com_0_flag_rss/baidux_key'];
$redis->pages = ['0'=>['43', []], '43'=>['0', array_merge($expected, $keep)]];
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

$file = tempnam(sys_get_temp_dir(), 'bb-');
try {
    $link = '<a target="_blank" href="/index.html"><font color=>index.html</font></a>';
    LongtailRefresh::rebuild($file, function ($opts) use ($file, $link) {
        verifyRefresh($opts[CURLOPT_URL] === 'https://www.zglzh.com/api.php/timming/index?name=bb&enforce=1'
            && $opts[CURLOPT_RESOLVE] === ['www.zglzh.com:443:127.0.0.1'] && $opts[CURLOPT_IPRESOLVE] === CURL_IPRESOLVE_V4
            && $opts[CURLOPT_PROXY] === '' && $opts[CURLOPT_NOPROXY] === '*'
            && !$opts[CURLOPT_FOLLOWLOCATION] && $opts[CURLOPT_SSL_VERIFYHOST] === 2 && $opts[CURLOPT_SSL_VERIFYPEER]
            && $opts[CURLOPT_USERAGENT] && $opts[CURLOPT_TIMEOUT] > 0, '静态化请求参数错误');
        $handle = curl_init();
        verifyRefresh(curl_setopt_array($handle, $opts), '当前 cURL 扩展不支持静态化请求参数');
        curl_close($handle);
        file_put_contents($file, 'test');
        return [200, $link];
    });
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
    unlink($file);
}
echo "PASS  Longtail Redis SCAN, key isolation, failures and bb static build\n";
