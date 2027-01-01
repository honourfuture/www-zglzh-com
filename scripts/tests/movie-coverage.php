<?php
// 隔离库、随机表前缀。测试中不请求播放地址、建议词网关、Redis 或静态首页。
use Zglzh\Metadata\LongtailCommand;
use Zglzh\Metadata\MovieKeywords;
use Zglzh\Metadata\Store;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function checkCoverage($ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

date_default_timezone_set('Asia/Shanghai');
$root = dirname(__DIR__, 2);
require "$root/scripts/metadata/LongtailCommand.php";
$prefix = 'test_cov_' . bin2hex(random_bytes(5)) . '_';
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix;
putenv("MACCMS_DB_PREFIX=$prefix");
putenv("VOD_STATE_DIR=$dir");
putenv('LONGTAIL_PROFILE=P1');
putenv('LONGTAIL_WEEKLY_LIMIT=0');
putenv('LONGTAIL_PER_MOVIE');
putenv('LONGTAIL_BLOCK_WORDS=自测禁词');
putenv('LONGTAIL_SUGGEST_ENABLED=0');
$cfg = require "$root/application/database.php";
checkCoverage($cfg['hostname'] === '127.0.0.1' && !$cfg['dsn'] && ctype_digit((string)$cfg['hostport'])
    && $cfg['database'] === getenv('MACCMS_DB_DATABASE') && $cfg['prefix'] === $prefix
    && preg_match('/^\w*test\w*$/iD', $cfg['database']), '请显式指定本机隔离 MySQL 测试库，库名须含 test');
$db = new PDO("mysql:host=127.0.0.1;port={$cfg['hostport']};dbname={$cfg['database']};charset=utf8mb4",
    $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$vod = $prefix . 'vod';
$table = $vod . '_longtail';
$state = $table . '_movie';
$audit = $vod . '_audit';
$alias = $vod . '_tag_alias';
$scalar = static function (string $sql) use ($db) {
    return $db->query($sql)->fetchColumn();
};
$refreshes = 0;
$fail = false;
$run = static function (array $args = [], int $exit = 0) use (&$refreshes, &$fail) {
    // 不在测试进程累计整次大规模回填的日志。
    ob_start(static function () { return ''; }, 16384);
    try {
        $result = LongtailCommand::run(array_merge(['sync-movie-longtail.php'], $args), static function () {
            throw new RuntimeException('不得外发电影资料');
        }, static function () use (&$refreshes, &$fail) {
            ++$refreshes;
            if ($fail) {
                throw new RuntimeException('模拟重建失败');
            }
            return ['redis_deleted'=>1, 'index_rebuilt'=>true];
        });
    } finally {
        ob_end_clean();
    }
    checkCoverage($result['exit_code'] === $exit, Store::json($args) . ' ' . Store::json($result));
    return $result;
};
$movies = static function (int $first, int $count) use ($db, $vod) {
    $fields = 'vod_id,type_id,type_id_1,vod_name,vod_status,vod_year,vod_area,vod_class,vod_time,vod_actor,
        vod_content,vod_play_from,vod_play_url,vod_down_url,vod_plot_name,vod_plot_detail';
    $row = "(?,21,1,?,1,'2001','香港','动作',1,'演员甲','有据可查的剧情','lzm3u8','正片\$https://example.test/main.m3u8','','','')";
    for ($start = $first; $start < $first + $count; $start += 500) {
        $size = min(500, $first + $count - $start);
        $args = [];
        for ($id = $start; $id < $start + $size; ++$id) {
            array_push($args, $id, "旧藏$id");
        }
        $db->prepare("INSERT INTO $vod ($fields) VALUES " . implode(',', array_fill(0, $size, $row)))->execute($args);
    }
};
try {
    $schema = file_get_contents("$root/application/install/sql/install.sql");
    foreach (['type','group','vod'] as $name) {
        checkCoverage(preg_match('/CREATE TABLE .mac_' . $name . '. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $schema, $m), '安装 SQL 结构变化');
        $db->exec("CREATE TABLE $prefix$name " . $m[1]);
    }
    // 不依赖综艺、动漫根分类、热度信号或最近更新时间。
    $db->exec("INSERT INTO {$prefix}type (type_id,type_name,type_pid,type_extend) VALUES
        (1,'电影',0,''),(2,'电视剧',0,''),(21,'动作片',1,''),(22,'预告片',1,'')");
    $db->prepare("INSERT INTO {$prefix}group (group_id,group_type,group_popedom) VALUES (1,',1,2,21,22,',?)")
        ->execute([Store::json(array_fill_keys([1,2,21,22], [2=>1,3=>1]))]);
    $movies(1, 525);
    $db->exec("UPDATE $vod SET vod_name='同名同年电影' WHERE vod_id IN (256,257)");
    $movies(601, 9);
    foreach ([601=>'vod_status=0',602=>'vod_lock=1',603=>"vod_play_url='无效地址'",604=>"vod_name='自测禁词电影'",
        605=>'type_id=22',606=>'vod_copyright=1',607=>"vod_pwd_play='xxx'",608=>'vod_points_play=5',
        609=>"vod_pubdate='2099-01-01'"] as $id=>$set) {
        $db->exec("UPDATE $vod SET $set WHERE vod_id=$id");
    }
    $movies(701, 2);
    $db->exec("UPDATE $vod SET type_id=2,type_id_1=2 WHERE vod_id IN (701,702)");
    foreach (['--sync-movies','--batch-size=0','--batch-size=1001','--per-movie=4','--after-id=-1'] as $extra) {
        $run(['--backfill-movies', $extra, '--dry-run'], 1);
    }
    putenv('LONGTAIL_PER_MOVIE=2');
    $args = ['--backfill-movies','--dry-run','--max-movies=3','--after-id=10','--batch-size=2'];
    $dry = $run($args);
    checkCoverage($dry['scanned'] === 3 && $dry['inserted'] === 6 && $dry['last_vod_id'] === 13 && $dry['batches'] === 2
        && $run(array_merge($args, ['--per-movie=3']))['inserted'] === 9, '游标、分批、每片目标或 CLI 覆盖环境配置失败');
    putenv('LONGTAIL_PER_MOVIE');
    checkCoverage(!$dry['committed'] && !is_dir($dir) && !$refreshes && !$scalar("SHOW TABLES LIKE '{$prefix}vod_%'"),
        '预览创建了目录、表或刷新任务');

    // 模拟升级前的长尾表，先预览，再手动增加允许空值的规范词索引。
    $db->exec(str_replace('mac_vod_longtail', $table, file_get_contents("$root/docs/sql/2026-12-26-movie-longtail.sql")));
    $db->exec("ALTER TABLE $table DROP INDEX normal_word, DROP COLUMN word_key");
    $db->exec("CREATE TABLE $alias (word_key VARCHAR(96) PRIMARY KEY)");
    $db->exec("INSERT INTO $alias VALUES ('旧藏3播放线路')");
    $db->exec("INSERT INTO $table(vod_id,keyword,slug,intent,source,score,status,batch_id,created_at,updated_at) VALUES
        (1,'旧藏1在线观看',SHA1('1/旧藏1在线观看'),'watch','template',80,1,'old',NOW(),NOW()),
        (1,'旧藏1演员表',SHA1('1/旧藏1演员表'),'info','template',79,1,'old',NOW(),NOW()),
        (2,'旧藏2资料',SHA1('manual'),'info','manual',50,1,'edited',NOW(),NOW()),
        (5,'旧藏5播放线路',SHA1('manual-off'),'watch','manual',55,0,'disabled',NOW(),NOW()),
        (701,'旧藏701剧情介绍',SHA1('series'),'info','template',50,1,'other',NOW(),NOW())");
    $initial = $db->query("SELECT * FROM $table ORDER BY id")->fetchAll();
    $dry = $run(['--backfill-movies','--dry-run','--max-movies=10']);
    checkCoverage($dry['inserted'] >= 8 && !$scalar("SHOW COLUMNS FROM $table LIKE 'word_key'")
        && !$scalar("SHOW TABLES LIKE '$state'") && !$refreshes && !is_dir($dir), '旧表预演不可写入或更改 DDL');
    $run(['--backfill-movies','--max-movies=10'], 1);
    $db->exec("ALTER TABLE $table ADD word_key VARCHAR(96) COLLATE utf8mb4_bin DEFAULT NULL,
        ADD UNIQUE KEY normal_word (word_key)");
    $first = $run(['--backfill-movies','--batch-size=128','--max-movies=256']);
    checkCoverage($first['committed'] && $first['last_vod_id'] === 256 && $first['batches'] === 2 && $refreshes === 1
        && !$scalar("SELECT COUNT(*) FROM $table WHERE vod_id BETWEEN 257 AND 525"), '首轮超出上限或每批重复刷新');
    // 确认最后一批可以独立撤回，审计少一段时不允许部分恢复。
    $undoFirst = '--rollback=' . $first['batch_id'];
    $run([$undoFirst, '--dry-run']);
    $part = $scalar("SELECT MAX(entry_id) FROM $audit WHERE batch_id='{$first['batch_id']}'");
    $db->exec("UPDATE $audit SET target='test_hidden' WHERE entry_id=$part");
    $run([$undoFirst], 2);
    $db->exec("UPDATE $audit SET target='longtail' WHERE entry_id=$part");
    checkCoverage($scalar("SELECT COUNT(DISTINCT vod_id) FROM $table WHERE vod_id<=256 AND status=1") == 256
        && $refreshes === 1, '部分审计缺失后仍修改或刷新了已提交批次');
    $rest = $run(['--backfill-movies','--batch-size=128','--after-id=' . $first['last_vod_id']]);
    $missing = "SELECT COUNT(*) FROM $vod v LEFT JOIN $table t ON t.vod_id=v.vod_id AND t.status=1
        WHERE v.vod_id BETWEEN 1 AND 525 AND t.id IS NULL";
    $verifySql = str_replace('mac_vod', $vod, file_get_contents("$root/docs/sql/2027-01-01-verify-movie-coverage.sql"));
    $report = $db->query($verifySql)->fetch();
    checkCoverage($report['eligible'] == 525 && $report['excluded'] == 8 && !$report['unchecked']
        && !$report['missing'] && !$report['changed'] && !$report['count_mismatch'], '验收 SQL 统计与样本不符');
    checkCoverage($rest['committed'] && $refreshes === 2 && !$scalar($missing)
        && $scalar("SELECT COUNT(*) FROM $state WHERE vod_id<=525 AND eligible=1 AND covered>0") == 525,
        '冷门电影、同名电影、跨批续跑或覆盖状态不完整');
    checkCoverage(!$scalar("SELECT COUNT(*) FROM $table WHERE vod_id BETWEEN 601 AND 609 OR vod_id=702")
        && $scalar("SELECT COUNT(*) FROM $table WHERE vod_id=525 AND status=1") == 1, '无效片误入或默认每片目标错误');
    checkCoverage($scalar("SELECT reason FROM $state WHERE vod_id=603") === 'no_source'
        && $scalar("SELECT reason FROM $state WHERE vod_id=604") === 'filtered_title'
        && $scalar("SELECT reason FROM $state WHERE vod_id=605") === 'category', '无效原因记录错误');
    $old = $db->query("SELECT * FROM $table WHERE id<=5 ORDER BY id")->fetchAll();
    foreach ($old as $i=>$row) {
        checkCoverage($row['word_key'] === null && $row === $initial[$i] + ['word_key'=>null], '修改了存量、人工或其他频道的词');
    }
    checkCoverage(count($old) === 5, '旧词被删除');
    $seen = ['旧藏3播放线路'=>true, '旧藏5播放线路'=>true];
    foreach ($db->query("SELECT * FROM $table WHERE status=1 ORDER BY id") as $row) {
        $key = MovieKeywords::key($row['keyword']);
        checkCoverage(!isset($seen[$key]) && !MovieKeywords::blocked($key), '规范词重复、命中屏蔽词或抢占保留词');
        $seen[$key] = true;
        if ($row['id'] > 5) {
            checkCoverage($row['word_key'] === $key && $row['slug'] === sha1($row['vod_id'] . '/' . $key), '模板词规范化或地址错误');
        }
    }
    checkCoverage($scalar("SELECT COUNT(DISTINCT batch_id) FROM $audit WHERE target='longtail'") >= 4
        && $scalar("SELECT MAX(JSON_LENGTH(after_json)) FROM $audit WHERE target='longtail'") <= 50,
        '审计未按变更批次分开记录');
    $run(['--dry-run'], 1); // 不允许误回 P1 整池替换。
    $idle = $run(['--sync-movies']);
    checkCoverage(!$idle['changes'] && $idle['scanned'] < 10 && $refreshes === 2, '无变化时重复处理全库或刷新');
    putenv('LONGTAIL_PROFILE=MOVIES');
    $db->exec("DELETE FROM $table WHERE vod_id=520");
    checkCoverage($db->query($verifySql)->fetch()['missing'] == 1, '验收 SQL 未发现缺词电影');
    checkCoverage($run()['inserted'] === 1 && !$scalar($missing), '增量遗漏已审核但缺词的旧电影');
    $db->exec("UPDATE $vod SET vod_name='修订片名',vod_time=UNIX_TIMESTAMP() WHERE vod_id=521");
    $renamed = $run();
    checkCoverage($renamed['expired'] === 1 && $renamed['inserted'] === 1
        && $scalar("SELECT COUNT(*) FROM $table WHERE vod_id=521 AND status=1 AND keyword LIKE '%修订片名%'") == 1,
        '片名修订后仍沿用旧词');
    $slug = $scalar("SELECT slug FROM $table WHERE vod_id=522 AND status=1");
    $db->exec("UPDATE $vod SET vod_status=0 WHERE vod_id=522");
    checkCoverage($run()['expired'] === 1 && !$scalar("SELECT status FROM $table WHERE slug='$slug'"), '下架未撤词');
    $db->exec("UPDATE $vod SET vod_status=1 WHERE vod_id=522");
    checkCoverage($run()['updated'] === 1 && $scalar("SELECT status FROM $table WHERE slug='$slug'") == 1
        && !$run()['changes'], '重上架未复用原地址或重跑不幂等');
    // 模拟此前规范词全部被占用，清除占用后影片指纹和策略均未改变。
    $db->exec("DELETE FROM $table WHERE vod_id=523");
    $db->exec("UPDATE $state SET eligible=1,covered=0,active_count=0,checked_at=NOW()-INTERVAL 2 DAY WHERE vod_id=523");
    checkCoverage($run()['inserted'] === 1 && !$scalar($missing), '增量遗漏上次检查确认可播但缺词的电影');
    $db->exec("DELETE FROM $vod WHERE vod_id=523");
    $db->exec("UPDATE $vod SET type_id=2,type_id_1=2 WHERE vod_id=524");
    checkCoverage($run(['--batch-size=1'])['expired'] === 2
        && !$scalar("SELECT COUNT(*) FROM $table WHERE vod_id IN (523,524) AND status=1")
        && $scalar("SELECT status FROM $table WHERE vod_id=701") == 1, '删除或转类后未下线托管词，或影响其他频道的词');
    $movies(523, 1);
    $db->exec("UPDATE $vod SET type_id=21,type_id_1=1 WHERE vod_id=524");
    checkCoverage($run()['updated'] === 2 && !$scalar($missing), '删除或转类的影片恢复后未补回长尾词');

    // 同一批 65 个词跨两条审计，先撤重上，再撤下架，逐列核对两次恢复。
    $snapshot = static function () use ($db, $table) {
        return $db->query("SELECT * FROM $table WHERE vod_id BETWEEN 300 AND 364 ORDER BY id")->fetchAll();
    };
    $live = $snapshot();
    $db->exec("UPDATE $vod SET vod_status=0 WHERE vod_id BETWEEN 300 AND 364");
    $down = $run();
    $paused = $snapshot();
    $db->exec("UPDATE $vod SET vod_status=1 WHERE vod_id BETWEEN 300 AND 364");
    $up = $run();
    checkCoverage($down['expired'] === 65 && $up['updated'] === 65 && count($paused) === 65
        && $scalar("SELECT COUNT(*) FROM $audit WHERE batch_id='{$down['batch_id']}'") == 2
        && $scalar("SELECT COUNT(*) FROM $audit WHERE batch_id='{$up['batch_id']}'") == 2,
        '整批下线或重上没有正确记录两段审计');
    $run(['--rollback=' . $up['batch_id']]);
    checkCoverage($snapshot() === $paused, '多段重上批次未完整恢复到下架状态');
    $run(['--rollback=' . $down['batch_id']]);
    checkCoverage($snapshot() === $live && !$run()['changes'], '多段下架批次未完整还原或恢复后重跑不幂等');

    // 第二批最后一部写入失败，只撤销第二批，保留第一批数据、审计与续跑游标。
    $movies(801, 4);
    $db->exec("CREATE TRIGGER {$prefix}fail BEFORE INSERT ON $table FOR EACH ROW
        BEGIN IF NEW.vod_id=804 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test batch failure'; END IF; END");
    $failed = $run(['--backfill-movies','--after-id=800','--batch-size=2'], 1);
    $db->exec("DROP TRIGGER {$prefix}fail");
    checkCoverage($failed['committed'] && $failed['last_vod_id'] === 802 && $failed['inserted'] === 2
        && $scalar("SELECT COUNT(*) FROM $table WHERE vod_id IN (801,802) AND status=1") == 2
        && !$scalar("SELECT COUNT(*) FROM $table WHERE vod_id IN (803,804)")
        && !$scalar("SELECT COUNT(*) FROM $state WHERE vod_id IN (803,804)")
        && $scalar("SELECT COUNT(*) FROM $audit WHERE target='longtail' AND batch_id='{$failed['batch_id']}'"),
        '单批失败未保留已提交批次或留下半个失败批次');
    $fail = true;
    $resumed = $run(['--backfill-movies','--after-id=' . $failed['last_vod_id'],'--batch-size=2'], 1);
    $fail = false;
    $batch = $resumed['batch_id'];
    checkCoverage($resumed['inserted'] === 2 && $resumed['committed'] && $resumed['refresh_pending']
        && $scalar("SELECT COUNT(*) FROM $audit WHERE batch_id='$batch' AND state='pending'"), '刷新失败丢失待办');
    $calls = $refreshes;
    checkCoverage(!$run()['changes'] && $refreshes === $calls + 1
        && !$scalar("SELECT COUNT(*) FROM $audit WHERE target='longtail' AND state='pending'"),
        '零变更时未重试已提交批次的刷新');
    $undo = "--rollback=$batch";
    $run(['--rollback=' . $failed['batch_id'], '--dry-run'], 2);
    $run([$undo, '--dry-run']);
    $db->exec("UPDATE $table SET score=score+1 WHERE vod_id=804");
    $run([$undo], 2);
    checkCoverage($scalar("SELECT COUNT(*) FROM $table WHERE vod_id BETWEEN 801 AND 804 AND status=1") == 4
        && $refreshes === $calls + 1, '撤回预览、越序或冲突时写入了数据');
    $db->exec("UPDATE $table SET score=score-1 WHERE vod_id=804");
    $run([$undo]);
    checkCoverage(!$scalar("SELECT COUNT(*) FROM $table WHERE vod_id IN (803,804)")
        && $scalar("SELECT COUNT(*) FROM $table WHERE vod_id IN (801,802) AND status=1") == 2
        && $run()['inserted'] === 2, '撤回范围错误或增量未重新补齐撤回的词');

    // 可选压力样本。只向随机前缀的测试表追加电影，默认不跑。
    if (getenv('LONGTAIL_SCALE_TEST') === '67348') {
        $movies(10001, 67348);
        $preview = $run(['--backfill-movies','--after-id=10000','--batch-size=500','--per-movie=3','--dry-run']);
        checkCoverage($preview['inserted'] === 202044 && !$preview['missing']
            && !$scalar("SELECT COUNT(*) FROM $table WHERE vod_id>10000"), '规模预览写入数据或漏片');
        $large = $run(['--backfill-movies','--after-id=10000','--batch-size=500','--per-movie=3']);
        $idle = $run(['--sync-movies','--after-id=10000','--per-movie=3']);
        $report = $db->query($verifySql)->fetch();
        checkCoverage($large['inserted'] === 202044 && $large['batches'] === 135
            && $scalar("SELECT COUNT(*) FROM $state WHERE vod_id>10000 AND eligible=1 AND covered=3") == 67348
            && $scalar("SELECT COUNT(*) FROM $table WHERE vod_id>10000 AND status=1") == 202044
            && !$report['unchecked'] && !$report['missing'] && !$report['changed'] && !$report['count_mismatch']
            && !$idle['changes'] && !$idle['scanned'], '规模样本覆盖或增量统计不符');
        $bytes = $scalar("SELECT MAX(LENGTH(before_json)+LENGTH(after_json)+LENGTH(evidence_json))
            FROM $audit WHERE target='longtail'");
        echo Store::json(['movies'=>67348,'terms'=>$large['inserted'],'batches'=>$large['batches'],
            'preview_ms'=>$preview['elapsed_ms'],'backfill_ms'=>$large['elapsed_ms'],'sync_ms'=>$idle['elapsed_ms'],
            'peak_bytes'=>memory_get_peak_usage(true),
            'max_audit_json_bytes'=>(int)$bytes]) . PHP_EOL;
    }
    echo "PASS movie coverage, migration, exclusions, incremental sync, partial failure, cursor, refresh and rollback\n";
} finally {
    foreach (['vod_longtail_movie','vod_longtail','vod_audit','vod_signal','vod_tag_alias','vod','type','group'] as $name) {
        $db->exec("DROP TABLE IF EXISTS $prefix$name");
    }
    foreach (glob("$dir/*", GLOB_ONLYDIR) as $stateDir) {
        foreach (glob("$stateDir/*.review.jsonl") as $file) {
            unlink($file);
        }
        rmdir($stateDir);
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}
