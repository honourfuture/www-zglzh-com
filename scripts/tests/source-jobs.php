<?php
// MACCMS_DB_DATABASE=<本机含 test 的库名> php scripts/tests/source-jobs.php
// 两个独立连接，共用随机前缀的 MyISAM 表。外部 HTTP 和缓存刷新均为模拟。
use Zglzh\Metadata\Store;
use Zglzh\Sources\SourceClient;
use Zglzh\Sources\SourceCommand;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function verifyJob($ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$root = dirname(__DIR__, 2);
require $root . '/scripts/sources/SourceCommand.php';
$cfg = require $root . '/application/database.php';
verifyJob($cfg['hostname'] === '127.0.0.1' && !$cfg['dsn'] && !$cfg['deploy']
    && $cfg['database'] === getenv('MACCMS_DB_DATABASE') && preg_match('/^\w*test\w*$/iD', $cfg['database']),
    '请显式指定本机测试库 MACCMS_DB_DATABASE，库名须含 test');
$db = new PDO("mysql:host=127.0.0.1;port={$cfg['hostport']};dbname={$cfg['database']};charset=utf8mb4",
    $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$prefix = 'sj_' . bin2hex(random_bytes(6)) . '_';
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix;
$vod = $prefix . 'vod';
$type = $prefix . 'type';
$audit = $prefix . 'vod_audit';
$signal = $prefix . 'vod_signal';
$file = $dir . '.json';
putenv("MACCMS_DB_PREFIX=$prefix");
putenv("VOD_STATE_DIR=$dir");
putenv('COLLECT_IMAGE_HOSTS=');
putenv('COLLECT_RETRIES=0');
putenv('LONGTAIL_MOVIE_TYPE_ID=1');
foreach (['BAOFENGZY','FEIFANZY','LZIZY','GUANGSUZY'] as $source) {
    putenv("COLLECT_{$source}_FALLBACKS=");
}

$calls = [];
$offline = new SourceClient(static function () {
    throw new LogicException('离线执行不应发出请求');
});
$failRefresh = false;
$refresh = static function ($select, bool $rebuild) use (&$calls, &$failRefresh) {
    $keys = ['s_vod_detail_1_', 's_vod_detail__alpha', 's_vod_detail_2_', 's_vod_detail_11_', 's_collect_break_vod'];
    $calls[] = [$select($keys, 's', ''), $rebuild];
    if ($failRefresh) {
        throw new RuntimeException('模拟刷新中断');
    }
    return ['redis_deleted'=>1, 'index_rebuilt'=>$rebuild];
};
$run = static function (array $args) use ($offline, $refresh) {
    return SourceCommand::run('domains', $args, $offline, $refresh);
};
$tables = static function () use ($db, $prefix) {
    return $db->query("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema=DATABASE() AND LEFT(table_name,LENGTH('$prefix'))='$prefix'")->fetchColumn();
};
$get = static function (int $id) use ($db, $vod) {
    return $db->query("SELECT * FROM $vod WHERE vod_id=$id")->fetch();
};
try {
    $sql = file_get_contents($root . '/application/install/sql/install.sql');
    verifyJob(preg_match('/CREATE TABLE \x60mac_vod\x60 (\(.+?\) ENGINE=MyISAM[^;]+)/s', $sql, $match), '缺少影片表');
    $db->exec("CREATE TABLE $vod " . $match[1]);
    $db->exec("CREATE TABLE $type (type_id INT PRIMARY KEY, type_pid INT,type_name VARCHAR(32),
        type_status INT DEFAULT 1, type_mid INT DEFAULT 1) DEFAULT CHARSET=utf8");
    $db->exec("INSERT INTO $type(type_id,type_pid,type_name) VALUES (1,0,'电影'),(20,1,'动作片')");
    $insert = $db->prepare("INSERT INTO $vod(vod_id,vod_name,vod_en,vod_content,vod_pic,vod_play_url,vod_down_url,
        vod_plot_name,vod_plot_detail) VALUES (?, 'https://fengbao12.com/', ?, 'https://fengbao12.com/', ?, ?, ?, '', '')");
    $insert->execute([1, 'alpha', 'https://pic.feifeixiang.com/a.jpg',
        '1$https://fengbao12.com/a?token=secret#2$http://fengbao12.com/b$$$正片$https://old.test/v', 'http://lzidw.com/1']);
    $insert->execute([2, 'beta', 'upload/vod/1.jpg', 'http://s1.fengbao9.com/1', '']);
    for ($id = 3; $id <= 103; ++$id) {
        $insert->execute([$id, '', '', 'https://fengbao12.com.example/a', '']);
    }
    $insert->execute([104, '', '', 'https://vip.lz-cdn8.com/a', '']);
    $before = $get(1);
    file_put_contents($file, '[{"source":"guangsuzy","field":"vod_play_url","from":"old.test","to":"fengbao12.com"}]');
    $opts = ['--offline', "--rules-file=$file"];
    $preview = $run(array_merge(['--dry-run'], $opts));
    $hits = array_column($preview['rules'], null, 'from');
    verifyJob($preview['exit_code'] === 0 && $preview['changes'] === 3 && $preview['scanned'] === 104
        && $hits['fengbao12.com']['rows'] === 1 && $hits['fengbao12.com']['urls'] === 2
        && $hits['old.test']['sample']['after'] === 'https://baofeng12.com/v'
        && $hits['vip.lz-cdn8.com']['rows'] === 1 && $hits['vip1.lz-cdn8.com']['rows'] === 0
        && strpos(Store::json($preview), 'secret') === false, '预演样本、统计或跨页扫描错误');
    $failedNotice = new SourceClient(static function () { return [0, '', 28]; });
    $check = SourceCommand::run('domains', ['--check-only'], $failedNotice, $refresh);
    verifyJob($check['exit_code'] === 3 && $check['fallbacks'] === 4 && $check['changes'] === 3, '公告不可达未降级告警');
    foreach ([['--dryrun'], ['--dry-run=0'], ['--rollback=bad'], ['--refresh-only','--offline'],
        ['--offline', '--expect-rules=' . $preview['rules_sha256']]] as $bad) {
        verifyJob($run($bad)['exit_code'] === 1, '非法选项或预演指纹漂移未拦截');
    }
    foreach ([['--hours=0'], ['--hours=721'], ['--source=no'], ['--check-sources','--hours=1']] as $bad) {
        verifyJob(SourceCommand::run('collect', $bad, $offline, $refresh)['exit_code'] === 1, '采集参数未校验');
    }
    verifyJob($get(1) === $before && $tables() == 2 && !$calls && !file_exists($dir), '预演发生写入');
    $failRefresh = true;
    $apply = $run(array_merge($opts, ['--expect-rules=' . $preview['rules_sha256']]));
    $batch = $apply['batch_id'];
    $state = $apply['state_dir'];
    $after = $get(1);
    verifyJob($apply['changes'] === 3 && $apply['exit_code'] === 1 && $apply['refresh_pending']
        && $tables() == 3 && is_file($state . "$batch.domains.json")
        && $db->query("SELECT COUNT(*) FROM $audit WHERE target='domains' AND state='applied'")->fetchColumn() == 3,
        '实际修改、批次或待刷新记录错误');
    verifyJob($calls[0] === [['s_vod_detail_1_', 's_vod_detail__alpha', 's_vod_detail_2_'], false]
        && $after['vod_play_url'] === '1$https://baofeng12.com/a?token=secret#2$http://baofeng12.com/b$$$正片$https://baofeng12.com/v'
        && $after['vod_pic'] === 'https://web.feifeiacc.vip/a.jpg' && $after['vod_down_url'] === 'http://lzidw2025.com/1'
        && $get(2)['vod_pic'] === 'upload/vod/1.jpg'
        && array_keys(array_diff_assoc($before, $after)) === ['vod_pic','vod_play_url','vod_down_url'], '越界写入或清错缓存');
    $failRefresh = false;
    verifyJob($run(['--refresh-only'])['refreshed_vods'] === 3 && $run($opts)['changes'] === 0
        && count($calls) === 2, '待刷新未补偿或重跑非幂等');
    $db->exec("UPDATE $vod SET vod_play_url='人工编辑' WHERE vod_id=2");
    $rollback = "--rollback=$batch";
    ob_start();
    $dry = $run([$rollback,'--dry-run']);
    ob_end_clean();
    verifyJob($dry['conflicts'] === 1 && $dry['changes'] === 2 && $get(1) === $after
        && count($calls) === 2, '回滚预演有写入或未报冲突');
    $undo = $run([$rollback]);
    verifyJob($undo['exit_code'] === 2 && $undo['changes'] === 2 && $undo['conflicts'] === 1
        && $get(1) === $before && $get(2)['vod_play_url'] === '人工编辑'
        && $calls[2] === [['s_vod_detail_1_', 's_vod_detail__alpha'], false]
        && is_file($state . $undo['batch_id'] . '.review.jsonl'), '回滚未保护人工修改或清错缓存');
    $db->exec("UPDATE $vod SET vod_play_url='https://baofeng12.com/v' WHERE vod_id=1");
    verifyJob($run([$rollback])['changes'] === 0 && count($calls) === 3, '重复回滚误改已还原行');
    $db->exec("UPDATE $audit SET target='metadata' WHERE vod_id=2");
    verifyJob($run([$rollback])['conflicts'] === 0, '回滚跨越域名审计范围');

    // 真实调度和模型桥接。首站超时，其他三站同一部影片，缓存失败后通过零变更轮次重试。
    $network = new SourceClient(static function (array $options) {
        $url = $options[CURLOPT_URL];
        if (!preg_match('~/from/([a-z0-9]+)/~', $url, $m)) {
            return [0,'',28];
        }
        $feed = ['vod_id'=>123, 'type_id'=>6, 'vod_name'=>'独立测试片', 'vod_year'=>'2026', 'vod_douban_id'=>'1234567',
            'vod_actor'=>'演员', 'vod_director'=>'导演', 'vod_lang'=>'国语', 'vod_score'=>9, 'vod_hits'=>100,
            'vod_play_from'=>$m[1], 'vod_play_url'=>'正片$https://' . $m[1] . '.test/video.m3u8'];
        return [200, Store::json(['code'=>1,'page'=>1,'total'=>1,'pagecount'=>1,'list'=>[$feed]])];
    });
    $health = SourceCommand::run('collect', ['--check-sources'], $network, $refresh);
    verifyJob($health['errors'] === 1 && $health['changes'] === 0 && !$health['state_dir'] && count($calls) === 3
        && $health['sources']['lzizy']['movie_bindings'] === [6=>20]
        && $db->query("SELECT COUNT(*) FROM $vod")->fetchColumn() == 104, '只读探测执行了入库或未检查绑定');
    $failRefresh = true;
    $sync = SourceCommand::run('collect', ['--hours=168'], $network, $refresh);
    $new = $db->query("SELECT * FROM $vod WHERE vod_id>104")->fetchAll();
    verifyJob($sync['exit_code'] === 1 && $sync['errors'] === 2 && $sync['changes'] === 1
        && $sync['refresh_pending'] && $sync['sources']['guangsuzy']['ok'] && $calls[3][1]
        && count($new) === 1 && $new[0]['vod_play_from'] === 'ffm3u8$$$lzm3u8$$$gsm3u8'
        && !$new[0]['vod_hits'] && (float)$new[0]['vod_score'] === 0.0, '单站隔离、合并、评分保护或刷新错误');
    $failRefresh = false;
    $sync = SourceCommand::run('collect', ['--source=guangsuzy'], $network, $refresh);
    verifyJob(!$sync['exit_code'] && !$sync['changes'] && $sync['refreshed_vods'] === 1 && $sync['index_rebuilt']
        && count($calls) === 5 && count($sync['sources']) === 1, '采集零变更未补偿首页');
    echo "四站调度、域名审计与回滚集成通过\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    $failed = true;
} finally {
    $db->exec("DROP TABLE IF EXISTS $vod,$type,$audit,$signal");
    if (is_file($file)) {
        unlink($file);
    }
    foreach (glob($dir . '/*', GLOB_ONLYDIR) as $folder) {
        foreach (glob($folder . '/*') as $path) {
            unlink($path);
        }
        rmdir($folder);
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}
exit(isset($failed) ? 1 : 0);
