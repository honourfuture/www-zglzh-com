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
        return;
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
    'p:m.zglzh.com_1_flag_vod/detail_20261226_scores_page=1&id=12'];
foreach (range(1, 110) as $id) {
    $expected[] = "p:flag_vod_detail_{$id}_";
}
$keep = ['flag_vod_detail_12_', 'p:flag_collect_break_vod', 'p:flag2_vod_detail_12_',
    'p:xflag_vod_detail_12_', 'p:m.zglzh.com_1_other_vod/detail_key=flag_', 'p:flag_type_list'];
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
            && !$opts[CURLOPT_FOLLOWLOCATION] && $opts[CURLOPT_SSL_VERIFYHOST] === 2 && $opts[CURLOPT_SSL_VERIFYPEER]
            && $opts[CURLOPT_USERAGENT] && $opts[CURLOPT_TIMEOUT] > 0, '静态化请求参数错误');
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
} finally {
    unlink($file);
}
echo "PASS  Longtail Redis SCAN, key isolation, failures and bb static build\n";
