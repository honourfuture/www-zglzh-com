<?php
// 用 PHP 对全部可见行独立排序，再逐页对照真实的模板列表入口。只写当前连接的随机前缀临时表。
use think\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/fixtures/video-web.php';

$now = time();
$week = strtotime('last sunday', strtotime('tomorrow'));
$month = strtotime(date('Y-m-01'));
$signal = $vod . '_signal';
Db::execute("CREATE TEMPORARY TABLE $signal (signal_vod_id INT PRIMARY KEY, tmdb_score DECIMAL(3,1),
    rank_week INT, rank_popular INT, KEY week_order(rank_week), KEY popular_order(rank_popular),
    KEY score_order(tmdb_score)) ENGINE=InnoDB");

// 小范围的热度、点击和评分故意制造跨页并列，穿插缺失信号、未上榜、下架和分类不符的影片。
Db::execute("UPDATE $vod SET vod_status=MOD(vod_id,11)<>0, type_id=IF(MOD(vod_id,7),20,21),
    vod_lang=IF(MOD(vod_id,3),'粤语','英语'), vod_hits=10+MOD(vod_id,13),
    vod_hits_week=MOD(vod_id,17), vod_hits_month=MOD(vod_id,19),
    vod_time_hits=ELT(1+MOD(vod_id,9), ?, ?, ?, ?, ?, ?, ?, ?, ?),
    vod_douban_score=ELT(1+MOD(vod_id,8),0,8.5,12,8.5,9.9,0,0,7.2)",
    [$now, $now, $now, $week, $week-1, $month, $month-1, $now+86400, 0]);
Db::execute("INSERT INTO $signal SELECT vod_id, ELT(1+MOD(vod_id,6),0,8.5,7.2,9.9,15,0),
    MOD(vod_id,4), MOD(vod_id,3) FROM $vod WHERE MOD(vod_id,5)<>0");
$signals = Db::name('VodSignal')->column('signal_vod_id,tmdb_score,rank_week,rank_popular', 'signal_vod_id');
$rows = Db::name('Vod')->field('vod_id,type_id,vod_lang,vod_hits,vod_hits_week,vod_hits_month,vod_time_hits,vod_douban_score')
    ->where('vod_status', 1)->select();
$films = [];
foreach ($rows as $v) {
    $id = (int)$v['vod_id'];
    $s = $signals[$id] ?? [];
    $douban = (float)$v['vod_douban_score'];
    $tmdb = (float)($s['tmdb_score'] ?? 0);
    $source = $douban > 0 && $douban <= 10 ? '豆瓣' : ($tmdb > 0 && $tmdb <= 10 ? 'TMDB' : '');
    $films[$id] = [
        'type'=>(int)$v['type_id'], 'lang'=>$v['vod_lang'], 'hits'=>(int)$v['vod_hits'],
        'rank_week'=>(int)($s['rank_week'] ?? 0), 'rank_popular'=>(int)($s['rank_popular'] ?? 0),
        'source'=>$source, 'score'=>$source === '豆瓣' ? $douban : ($source ? $tmdb : 0),
    ];
    foreach (['hits_week'=>$week, 'hits_month'=>$month] as $by=>$cutoff) {
        $hits = (int)$v['vod_' . $by];
        $films[$id][$by] = $v['vod_time_hits'] >= $cutoff && $v['vod_time_hits'] <= $now
            && $hits > 0 && $hits <= $v['vod_hits'] ? $hits : 0;
    }
}

$reference = static function (array $pool, string $by, string $order, bool $rank): array {
    $direction = $order === 'asc' ? 1 : -1;
    $keys = [];
    foreach ($pool as $id=>$v) {
        if ($by === 'score') {
            // 两个方向均把无评分排到最后，跨来源同分按影片 ID 降序。
            $keys[$id] = [$v['score'] ? 0 : 1, $direction * $v['score'], -$id];
        } elseif ($rank && $by === 'hits_week') {
            if ($v['rank_week']) {
                $keys[$id] = [$direction * $v['rank_week'], $id];
            }
        } elseif (!$rank || $by !== 'hits_month' || $v[$by]) {
            $heat = $rank || $by === 'hits_month' ? 0 : $v[$by === 'hits' ? 'rank_popular' : 'rank_week'];
            $keys[$id] = [$heat ? 0 : 1, $direction * $heat, $direction * $v[$by], -$id];
        }
    }
    asort($keys);
    return array_keys($keys);
};

mt_srand(20261230);
$picked = range(10, 362);
shuffle($picked);
$GLOBALS['type_id'] = 1;
$cases = [
    'all'=>[['pageurl'=>'label/rank'], $films],
    'show'=>[['pageurl'=>'vod/show', 'lang'=>'粤语', 'year'=>'2025', 'area'=>'中国香港'],
        array_filter($films, static function ($v) { return $v['type'] === 20 && $v['lang'] === '粤语'; })],
    'ids'=>[['pageurl'=>'label/rank', 'ids'=>implode(',', array_merge($picked, [11,12,12,99999]))],
        array_intersect_key($films, array_flip($picked))],
    'rank'=>[['fields'=>'rank'], $films],
];
$checks = 0;
foreach ($cases as $case=>[$options,$pool]) {
    $rank = $case === 'rank';
    foreach (['hits', 'hits_week', 'hits_month', 'score'] as $by) {
        if ($rank && $by === 'score') {
            continue;
        }
        foreach (['asc','desc'] as $order) {
            $ids = $reference($pool, $by, $order, $rank);
            // 逐页检查所有分段边界，并再取一个越界空页。
            $size = 31;
            for ($pageNo = 1; $pageNo <= ceil(count($ids) / $size) + 1; ++$pageNo) {
                $offset = ($pageNo - 1) * $size;
                $_REQUEST = ['page'=>$pageNo];
                $params = $rank ? ['start'=>$offset ? $offset + 1 : 0] : ['paging'=>'yes'];
                $result = model('Vod')->listCacheData($options + $params + ['by'=>$by, 'order'=>$order, 'num'=>$size]);
                $label = "$case $by $order page $pageNo";
                $expected = array_slice($ids, $offset, $size);
                $actual = array_map('intval', array_column($result['list'], 'vod_id'));
                webCheck($actual === $expected, "$label 预期 " . implode(',', $expected) . ' 实际 ' . implode(',', $actual));
                webCheck($rank || (int)$result['total'] === count($ids), "$label 总数错误");
                foreach ($result['list'] as $row) {
                    $v = $films[$row['vod_id']];
                    webCheck($row['score_source'] === $v['source'] && (float)$row['display_score'] == $v['score']
                        && !array_intersect_key($row, array_flip(['vod_content','vod_play_url','vod_down_url','vod_plot_detail'])),
                        "$label 评分来源或字段错误");
                }
                ++$checks;
            }
        }
    }
}
echo "PASS  $checks pages of hits, week, month and score against PHP order, both directions and batched IDs\n";
