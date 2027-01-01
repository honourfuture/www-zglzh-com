<?php
use Zglzh\Sources\SourceRefresh;
use Zglzh\Metadata\LongtailRefresh;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/sources/SourceRefresh.php';
putenv('VOD_INDEX_HOST=video.example.org');

$prefix = 'p.[]:';
$flag = 't' . bin2hex(random_bytes(6));
$data = $prefix . $flag . '_';
$host = $prefix . "www.zglzh.com:443_0_{$flag}_";
$mobile = $prefix . "m.zglzh.com_1_{$flag}_";
$affected = [$data . 'vod_detail_12_', $data . 'vod_detail__my_film', $data . 'vod_detail_12_my_film',
    $prefix . "www.zgglzh.com:443_0_{$flag}_vod/detail_page=1&id=12",
    $prefix . "video.example.org_0_{$flag}_vod/play_page=1&id=12",
    $host . 'vod/detail_20261226_scores_page=1&sid=1&id=12&ids=',
    $mobile . 'vod/down_id=12&nid=2', $host . 'vod/player_page=1&id=12',
    $host . 'vod/play_20261227_scores_page=1&sid=3&nid=2&id=12'];
foreach (range(1, 1200) as $i) {
    $affected[] = $mobile . 'vod/play_20261226_scores_page=1&sid=1&nid=' . $i . '&id=12';
}
$lists = [$data . md5('list'), $data . 'data_count', $host . 'index/index_20261226_scores_',
    $prefix . "m.zgglzh.com_1_{$flag}_index/index_20261226_scores_",
    $data . 'seo_links_5_' . md5('list'), $host . 'tag/detail_hot_2', $mobile . 'kw/hub_1',
    $host . 'tag/index_1', $host . 'vod/search_key', $mobile . 'rss/baidu_key', $mobile . 'rss/google_key',
    $host . 'vod/type_page=1&id=5', $mobile . 'kw/index_20261226_scores_kw/test.html'];
$keep = [$data . 'collect_break_vod', $data . 'collect_break_art', $data . 'type_list',
    $host . 'vod/detail_page=1&sid=12&id=123', $host . 'vod/play_page=1&nid=12&id=2',
    $host . 'vod/play_page=1&wd=x_id=12', $host . 'vod/play_20261226_scores_page=1&id=120',
    $data . 'vod_detail_120_', $data . 'vod_detail__my_film_2', $data . 'vod_detail_32_my_film',
    'x' . $data . 'vod_detail_12_', $prefix . "other_{$flag}_vod_detail_12_",
    $prefix . "www.zglzh.com.evil_0_{$flag}_vod/play_page=1&id=12",
    $prefix . "www.zgglzh.com.evil_0_{$flag}_vod/play_page=1&id=12",
    $prefix . "admin.example.org_0_{$flag}_vod/play_page=1&id=12",
    $prefix . "www.other.com_0_{$flag}_index/index_20261226_scores_",
    $prefix . "m.zglzh.com_1_other_vod/play_{$flag}_id=12"];
$keys = array_merge($affected, $lists, $keep);
$select = SourceRefresh::selector([12=>true], ['my_film'=>true], [12=>true], false);
$collect = SourceRefresh::selector([12=>true], ['my_film'=>true], [12=>true], true);
if ($select($keys, $flag, $prefix) !== $affected || $collect($keys, $flag, $prefix) !== array_merge($affected, $lists)) {
    throw new RuntimeException('域名或采集任务跨站、跨影片、越界删除或漏清缓存');
}
$slug = SourceRefresh::selector([12=>true], ['甲_片'=>true], ['甲_片'=>true], false);
$target = $host . 'vod/downer_20261226_scores_page=1&id=' . urlencode('甲_片');
if ($slug([$target, $host . 'vod/downer_id=12'], $flag, $prefix) !== [$target]) {
    throw new RuntimeException('别名页面缓存匹配错误');
}

// 可选本机隔离 Redis，使用随机站点标识，只清理本次创建的键。
if ($port = getenv('SOURCE_TEST_REDIS_PORT')) {
    $redis = new Redis();
    if (!$redis->connect('127.0.0.1', (int)$port, 2)) {
        throw new RuntimeException('测试 Redis 无法连接');
    }
    try {
        foreach ($keys as $key) {
            $redis->rawCommand('SET', $key, 'test', 'EX', '60');
        }
        if (LongtailRefresh::purge($redis, $flag, $prefix, $select) !== count($affected)
            || LongtailRefresh::purge($redis, $flag, $prefix, $select) !== 0
            || LongtailRefresh::purge($redis, $flag, $prefix, $collect) !== count($lists)) {
            throw new RuntimeException('Redis 实际删除数量异常');
        }
        foreach ($keep as $key) {
            if ($redis->rawCommand('GET', $key) !== 'test') {
                throw new RuntimeException('误删非目标 Redis 键');
            }
        }
    } finally {
        foreach (array_chunk($keys, 100) as $chunk) {
            $redis->rawCommand('DEL', ...$chunk);
        }
    }
}
echo "影片定向缓存与采集断点隔离验证通过\n";
