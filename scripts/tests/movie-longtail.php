<?php
// 使用本地专用测试库的随机前缀。HTTP、Redis 与 bb 均替换为内存回调。
use Zglzh\Metadata\CurrentMovies;
use Zglzh\Metadata\LongtailCommand;
use Zglzh\Metadata\Store;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

date_default_timezone_set('Asia/Shanghai');
$root = dirname(__DIR__, 2);
require "$root/scripts/metadata/LongtailCommand.php";
function verifyLongtail($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$cfg = require "$root/application/database.php";
verifyLongtail($cfg['hostname'] === '127.0.0.1' && !$cfg['dsn'] && preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/iD', $cfg['database'])
    && $cfg['database'] === getenv('MACCMS_DB_DATABASE'), '请显式设置 MACCMS_DB_DATABASE 为本机测试库，库名须含 test');
$prefix = 'test_lt_' . bin2hex(random_bytes(5)) . '_';
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix;
putenv("MACCMS_DB_PREFIX=$prefix");
putenv("VOD_STATE_DIR=$dir");
putenv('LONGTAIL_MOVIE_TYPE_ID');
putenv('LONGTAIL_BLOCK_WORDS');
putenv('LONGTAIL_SUGGEST_ENABLED=0');
putenv('LONGTAIL_SUGGEST_URL=https://gateway.example/suggest');
$pdo = new PDO("mysql:host=127.0.0.1;port={$cfg['hostport']};dbname={$cfg['database']};charset=utf8mb4",
    $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$vod = $prefix . 'vod';
$signal = $vod . '_signal';
$audit = $vod . '_audit';
$table = $vod . '_longtail';
$year = (int)date('Y');
$now = time();
$testTime = strtotime('2026-12-26 12:00');
$sample = [
    'vod_year'=>'2025', 'vod_time'=>strtotime('2026-11-26'), 'vod_pubdate'=>'', 'vod_time_hits'=>$testTime,
    'vod_hits'=>100, 'vod_hits_week'=>15, 'vod_hits_month'=>30, 'vod_douban_score'=>0,
    'tmdb_score'=>7.8, 'rank_week'=>0, 'rank_popular'=>0,
];
$score = static function (array $overrides = []) use ($sample, $testTime) {
    return CurrentMovies::score($overrides + $sample, $testTime);
};
verifyLongtail($score() > 0 && $score(['vod_time'=>$sample['vod_time']-1]) === 0, '30 天边界错误');
verifyLongtail($score(['vod_time'=>1, 'vod_pubdate'=>'2026年12月25日']) > $score()
    && $score(['vod_pubdate'=>'2026-12-27', 'rank_week'=>1000]) === 0, '上映日期的时效或未来上映排除错误');
verifyLongtail($score(['vod_year'=>'2024']) === 0 && $score(['vod_time_hits'=>strtotime('2026-11-30')]) === 0,
    '旧片或跨期点击未排除');
verifyLongtail($score(['rank_week'=>1000]) > $score(['rank_popular'=>1000])
    && $score(['rank_popular'=>1000]) > $score(['rank_popular'=>1]) && $score(['rank_popular'=>1]) > $score(),
    '热度分方向或分层错误');
$refreshes = $requests = 0;
$fail = $concurrent = false;
$run = function (array $args = [], int $exit = 0) use (&$refreshes, &$requests, &$fail, &$concurrent, $pdo, $vod) {
    ob_start();
    try {
        $summary = LongtailCommand::run(array_merge(['sync-movie-longtail.php'], $args),
            function () use (&$requests, &$concurrent, $pdo, $vod) {
                ++$requests;
                if ($concurrent) {
                    $pdo->exec("UPDATE $vod SET vod_lock=1 WHERE vod_id=1");
                }
                return [503, ''];
            }, function () use (&$refreshes, &$fail) {
                ++$refreshes;
                if ($fail) {
                    throw new RuntimeException('模拟首页重建失败');
                }
                return ['redis_deleted'=>1, 'index_rebuilt'=>true];
            });
        $output = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    verifyLongtail($summary['exit_code'] === $exit, '退出码不符 ' . Store::json($args) . ' ' . Store::json($summary));
    if (in_array('--dry-run', $args, true) && $exit === 0) {
        verifyLongtail(strpos($output, '"state_dir":null') !== false && !$summary['committed'], '预览写入状态');
    }
    return $summary;
};
$rows = function () use ($pdo, $table) {
    return $pdo->query("SELECT * FROM $table ORDER BY id")->fetchAll();
};
try {
    $schema = file_get_contents("$root/application/install/sql/install.sql");
    foreach (['type','vod'] as $name) {
        verifyLongtail(preg_match('/CREATE TABLE .mac_' . $name . '. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $schema, $m), '安装 SQL 结构变化');
        $pdo->exec("CREATE TABLE $prefix$name " . $m[1]);
    }
    $pdo->exec("INSERT INTO {$prefix}type(type_id,type_name,type_pid,type_extend) VALUES
        (4,'电影',0,''),(5,'喜剧片',4,''),(6,'电视剧',0,''),(7,'悬疑片',5,''),(8,'预告片',4,'')");
    $stmt = $pdo->prepare("INSERT INTO $vod(vod_id,type_id,vod_name,vod_year,vod_pubdate,vod_time,vod_time_hits,
        vod_hits,vod_hits_week,vod_status,vod_actor,vod_content,vod_play_from,vod_play_url,vod_down_url,vod_plot_name,vod_plot_detail)
        VALUES (?,?,?,?,?,?,?,500,300,1,'演员甲,演员乙','剧情简介','lzm3u8',?,'','','')");
    $today = date('Y-m-d');
    foreach (range(1, 16) as $id) {
        $type = [1=>4,2=>7,3=>6,4=>8][$id] ?? 5;
        $stmt->execute([$id, $type, "测试影片$id", $id === 1 ? 2002 : ($id === 2 ? $year-1 : $year),
            $id === 2 ? $today . '(中国大陆)' : '', in_array($id, [1,2,9]) ? 1 : $now, $id === 11 ? 0 : $now,
            $id === 7 ? '正片$bad' : '正片$https://example.test/movie.m3u8']);
    }
    foreach ([5=>'vod_status=0', 6=>'vod_lock=1', 8=>'vod_copyright=1', 10=>"vod_pwd_play='123'",
        12=>"vod_remarks='预告片'", 13=>'vod_hits_week=501', 14=>"vod_play_from='disabled'",
        15=>"vod_pubdate='" . ($year+1) . "-01-01'", 16=>"vod_jumpurl='https://example.test'"] as $id=>$set) {
        $pdo->exec("UPDATE $vod SET $set WHERE vod_id=$id");
    }
    foreach ([['--top=101'],['--top=5'],['--per-movie=13'],['--dry-run','--refresh-only'],['--rollback=bad'],['--dry-run=0']] as $args) {
        $run($args, 1);
    }
    $dry = $run(['--dry-run']);
    verifyLongtail($dry['inserted'] === 8 && !file_exists($dir) && !$refreshes
        && !$pdo->query("SHOW TABLES LIKE '{$prefix}vod_%'")->fetchAll(), '无信号预览、有效近期新片或零写入错误');
    putenv('LONGTAIL_MOVIE_TYPE_ID=5');
    $run(['--dry-run'], 1);
    putenv('LONGTAIL_MOVIE_TYPE_ID=4');
    verifyLongtail($run(['--dry-run'])['inserted'] === 8, '显式电影主分类或孙分类错误');
    $store = new Store(require "$root/application/database.php", false, 'test-lock');
    verifyLongtail(strpos($run(['--dry-run'], 1)['error'], '任务运行中') !== false, '未复用互斥锁');
    unset($store);
    $pdo->exec("INSERT INTO $signal(signal_vod_id,rank_week,rank_popular,tmdb_score) VALUES (1,8000,0,7.6),(3,9000,0,8.0),(7,0,9000,0)");
    $dry = $run(['--top=13','--dry-run']);
    verifyLongtail($dry['inserted'] === 8 && $dry['selected'] === 1, '剩余名额不足六词时应停止');
    putenv('LONGTAIL_SUGGEST_ENABLED=1');
    $concurrent = true;
    verifyLongtail(strpos($run(['--dry-run'], 1)['error'], '影片已变动') !== false, '选片期间锁片未保护');
    $pdo->exec("UPDATE $vod SET vod_lock=0 WHERE vod_id=1");
    $concurrent = false;
    $first = $run();
    $start = $rows();
    verifyLongtail($first['inserted'] === 16 && $first['errors'] === 1 && $first['reviews'] === 1 && $refreshes === 1
        && $requests === 2 && (int)$start[0]['vod_id'] === 1 && (int)$start[8]['vod_id'] === 2, '优先级、有效影片或 Suggest 降级错误');
    putenv('LONGTAIL_SUGGEST_ENABLED=0');
    verifyLongtail(!$run()['changes'] && $rows() === $start && $refreshes === 1, '重复执行未幂等');
    $pdo->exec("UPDATE $signal SET rank_week=0 WHERE signal_vod_id=1");
    $pdo->exec("INSERT INTO $signal(signal_vod_id,rank_popular) VALUES (9,5000)");
    $pdo->exec("UPDATE $vod SET vod_hits_week=400 WHERE vod_id=2");
    $fail = true;
    $second = $run([], 1);
    $after = $rows();
    verifyLongtail($second['committed'] && $second['refresh_pending'] && $second['expired'] === 8
        && $second['inserted'] === 8 && $second['updated'] === 8, '淘汰、增量或提交后失败处理错误');
    $fail = false;
    verifyLongtail(!$run()['changes'] && $refreshes === 3 && $rows() === $after, '刷新失败未在零变更时重试');
    $run(['--refresh-only']);
    verifyLongtail($refreshes === 4, '单独刷新失败');
    $undo1 = '--rollback=' . $first['batch_id'];
    $undo2 = '--rollback=' . $second['batch_id'];
    $run([$undo1, '--dry-run'], 2);
    $preview = $run([$undo2, '--dry-run']);
    verifyLongtail($preview['deleted'] === 8 && $rows() === $after && $refreshes === 4, '预览回滚改变数据');
    $pdo->exec("UPDATE $table SET score=score+1 WHERE id=1");
    $run([$undo2], 2);
    $pdo->exec("UPDATE $table SET score=score-1 WHERE id=1");
    verifyLongtail($rows() === $after && $refreshes === 4, '冲突后发生部分回滚');
    $run([$undo2]);
    verifyLongtail($rows() === $start && $run([$undo2])['already_undone'] && $refreshes === 5, '逐字段还原或重复回滚失败');
    // 强制让最后的审计写入报错，前面的过期、更新和新增必须全部撤销。
    $pdo->exec("CREATE TRIGGER {$prefix}fail BEFORE INSERT ON $audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test'");
    $run([], 1);
    verifyLongtail($rows() === $start && $refreshes === 5, '审计失败后留下部分变更');
    $pdo->exec("DROP TRIGGER {$prefix}fail");
    $run([$undo1]);
    verifyLongtail(!$rows() && $refreshes === 6, '首次创建批次回滚未恢复空表');
    $pdo->exec("UPDATE $signal SET rank_popular=0");
    $pdo->exec("UPDATE $vod SET vod_status=0");
    foreach (range(17, 40) as $id) {
        $stmt->execute([$id,5,"新片$id",$year,'',$now,$now,'正片$https://example.test/movie.m3u8']);
    }
    $full = $run();
    verifyLongtail($full['active'] === 96 && $full['selected'] === 12, '默认词池上限错误');
    $pdo->exec("UPDATE $vod SET vod_status=0");
    verifyLongtail($run()['expired'] === 96 && !$run()['changes'], '全部下线或重复下线失败');
    $pdo->exec("UPDATE $vod SET vod_status=1 WHERE vod_id>=17");
    $again = $run(['--top=100','--per-movie=12']);
    verifyLongtail($again['updated'] > 0 && $again['active'] <= 100 && $again['active'] >= 90, '过期复用失败');
    $counts = $pdo->query("SELECT COUNT(*) FROM $table WHERE status=1 GROUP BY vod_id")->fetchAll(PDO::FETCH_COLUMN);
    verifyLongtail(min($counts) >= 6 && max($counts) <= 12, '每部词量超限');
    echo "PASS  movie selection, dry-run, full pool, conflicts, refresh retry, rollback and transaction\n";
} finally {
    foreach (['vod_longtail','vod_audit','vod_signal','vod','type'] as $name) {
        $pdo->exec("DROP TABLE IF EXISTS $prefix$name");
    }
    foreach (glob("$dir/*", GLOB_ONLYDIR) as $state) {
        foreach (glob("$state/*.review.jsonl") as $file) {
            unlink($file);
        }
        rmdir($state);
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}
