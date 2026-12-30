<?php
// 仅由 vod-list-benchmark.php --fixture 载入。MyISAM 临时表会写入 tmpdir，建议至少预留 3 GiB。
use think\Db;

if (PHP_SAPI !== 'cli' || !isset($run, $db) || !preg_match('/^benchmark_[a-f0-9]{12}$/D', $run)
    || $db['prefix'] !== $run . '_') {
    exit(1);
}
$vod = $db['prefix'] . 'vod';
$signal = $vod . '_signal';
$nums = $vod . '_nums';
$sql = file_get_contents(APP_PATH . 'install/sql/install.sql');
checkVodBench(preg_match('/CREATE TABLE .mac_vod. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $sql, $match), '影片建表语句已变化');
Db::execute("CREATE TEMPORARY TABLE $vod " . $match[1]);
Db::execute("CREATE TEMPORARY TABLE $signal (
    signal_vod_id INT UNSIGNED PRIMARY KEY, tmdb_score DECIMAL(3,1) NOT NULL DEFAULT 0,
    rank_week INT UNSIGNED NOT NULL DEFAULT 0, rank_popular INT UNSIGNED NOT NULL DEFAULT 0,
    KEY week_order(rank_week), KEY popular_order(rank_popular)) ENGINE=InnoDB");
if (!in_array('--baseline', $argv, true)) {
    Db::execute("ALTER TABLE $signal ADD INDEX score_order(tmdb_score)");
    Db::execute("ALTER TABLE $vod
    ADD INDEX v_status_score(vod_status,vod_douban_score,vod_id,type_id),
    ADD INDEX v_status_hits(vod_status,vod_hits,vod_id,type_id),
    ADD INDEX v_status_week(vod_status,vod_hits_week,vod_id,type_id,vod_time_hits,vod_hits),
    ADD INDEX v_status_month(vod_status,vod_hits_month,vod_id,type_id,vod_time_hits,vod_hits),
    ADD INDEX v_status_type(vod_status,type_id,type_id_1),
    ADD INDEX v_status_filter(vod_status,type_id,vod_year,vod_area,vod_lang,vod_letter,vod_id)");
}
Db::execute("CREATE TEMPORARY TABLE $nums (n INT PRIMARY KEY)");
Db::execute("INSERT INTO $nums VALUES (" . implode('),(', range(1, 1000)) . ')');
Db::execute("ALTER TABLE $vod DISABLE KEYS");
$digits = 'SELECT 0 AS n UNION ALL SELECT ' . implode(' UNION ALL SELECT ', range(1, 9));
for ($i = 0; $i < 392404; $i += 10000) {
    Db::execute("INSERT INTO $vod
        (vod_id,vod_status,type_id,type_id_1,vod_name,vod_actor,vod_time,vod_year,vod_area,vod_lang,vod_class,vod_letter,
         vod_hits,vod_hits_week,vod_hits_month,vod_time_hits,vod_douban_score,
         vod_content,vod_play_url,vod_down_url,vod_plot_name,vod_plot_detail)
        SELECT id,id%29<>0,10+id%32,1+FLOOR(id%32/8),CONCAT('影片',id),IF(id%1517=0,'演员甲,演员乙','其他'),
            UNIX_TIMESTAMP()-id*7,2000+FLOOR(id/32)%27,ELT(1+FLOOR(id/864)%4,'大陆','美国','英国','日本'),
            ELT(1+FLOOR(id/3456)%3,'国语','英语','日语'),'动作',CHAR(65+FLOOR(id/61)%26),
            CRC32(id)%100000,CRC32(id+1)%1000,CRC32(id+2)%2000,UNIX_TIMESTAMP()-id%19*86400,
            IF(id%5=0,1+CRC32(id+3)%91/10,0),REPEAT('c',600),REPEAT('u',1024),REPEAT('d',256),'',''
        FROM (SELECT $i+a.n+b.n*1000 id FROM $nums a CROSS JOIN ($digits) b) z WHERE id<=392404");
}
Db::execute("ALTER TABLE $vod ENABLE KEYS");
Db::execute("INSERT INTO $signal
    SELECT vod_id,1+CRC32(vod_id+4)%91/10,IF(vod_id<1000,CRC32(vod_id)%4000,0),
        IF(vod_id<2000,CRC32(vod_id+5)%6000,0) FROM $vod WHERE vod_id%7=0");
