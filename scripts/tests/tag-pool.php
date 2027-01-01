<?php
// 仅本机显式指定的 MySQL 测试库，随机表前缀。所有刷新均经内存回调。
use Zglzh\Metadata\Store;
use Zglzh\Metadata\TagCommand;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
function checkPool($ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}
date_default_timezone_set('Asia/Shanghai');
$root = dirname(__DIR__, 2);
require "$root/scripts/metadata/TagCommand.php";
$prefix = 'test_tags_' . bin2hex(random_bytes(6)) . '_';
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix;
putenv("MACCMS_DB_PREFIX=$prefix");
putenv("VOD_STATE_DIR=$dir");
putenv('LONGTAIL_BLOCK_WORDS');
$cfg = require "$root/application/database.php";
checkPool($cfg['hostname'] === '127.0.0.1' && !$cfg['dsn'] && ctype_digit((string)$cfg['hostport'])
    && $cfg['database'] === getenv('MACCMS_DB_DATABASE') && $cfg['prefix'] === $prefix
    && preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/iD', $cfg['database']), '须显式指定本机隔离测试库，库名含 test');
$db = new PDO("mysql:host=127.0.0.1;port={$cfg['hostport']};dbname={$cfg['database']};charset=utf8mb4",
    $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$vod = $prefix . 'vod';
$audit = $vod . '_audit';
$page = $vod . '_tag_page';
$map = $vod . '_tag_map';
$alias = $vod . '_tag_alias';
$longtail = $vod . '_longtail';
$signal = $vod . '_signal';
$custom = "$dir.json";
$refreshes = 0;
$fail = false;
$run = static function (array $args, int $exit = 0) use (&$refreshes, &$fail) {
    ob_start();
    try {
        $result = TagCommand::run(array_merge(['sync-video-tags.php'], $args), static function () use (&$refreshes, &$fail) {
            ++$refreshes;
            if ($fail) {
                throw new RuntimeException('模拟刷新失败');
            }
            return ['redis_deleted'=>4, 'index_rebuilt'=>true];
        });
    } finally {
        ob_end_clean();
    }
    checkPool($result['exit_code'] === $exit, Store::json($args) . ' ' . Store::json($result));
    return $result;
};
$scalar = static function ($sql) use ($db) {
    return $db->query($sql)->fetchColumn();
};
$snapshot = static function () use ($db, $page, $map, $alias, $audit) {
    $rows = [];
    foreach ([$page=>'tag_id', $map=>'tag_id,version,vod_id', $alias=>'word_key', $audit=>'entry_id'] as $table=>$order) {
        $rows[] = $db->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $rows;
};
try {
    $schema = file_get_contents("$root/application/install/sql/install.sql");
    foreach (['type','group','vod'] as $name) {
        checkPool(preg_match('/CREATE TABLE .mac_' . $name . '. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $schema, $m), '安装 SQL 结构变化');
        $db->exec("CREATE TABLE $prefix$name " . $m[1]);
    }
    $db->exec("INSERT INTO {$prefix}type (type_id,type_name,type_pid,type_extend) VALUES
        (1,'电影',0,''),(2,'电视剧',0,''),(3,'综艺',0,''),(4,'动漫',0,''),(17,'动作片',1,'')");
    $guest = array_fill_keys([1,2,3,4,17], [2=>1,3=>1]);
    $db->prepare("INSERT INTO {$prefix}group (group_id,group_type,group_popedom) VALUES (1,',1,2,3,4,17,',?)")
        ->execute([Store::json($guest)]);
    $insert = $db->prepare("INSERT INTO $vod (vod_id,type_id,vod_name,vod_year,vod_area,vod_class,vod_time,
        vod_status,vod_douban_id,vod_douban_score,vod_content,vod_play_from,vod_play_url,vod_down_url,vod_plot_name,vod_plot_detail)
        VALUES (?,?,?,'2024',?,?,?,1,?,?,'测试剧情','lzm3u8',?,'','','')");
    $groups = [[17,'香港','动作'],[2,'中国大陆','悬疑'],[3,'','音乐'],[4,'大陆','奇幻'],
        [1,'韩国','犯罪'],[2,'英国','犯罪'],[3,'','综艺'],[4,'日本','运动'],[1,'美国','科幻']];
    foreach ($groups as $index=>[$type,$area,$genre]) {
        foreach (range(1, 7) as $n) {
            $id = $index * 10 + $n;
            $insert->execute([$id, $type, ($index === 6 ? '奔跑吧' : '样本影片') . $id, $area, $genre,
                time() - 1000 + ($n === 5 ? 90 : $n), $n === 7 ? $id - 1 : $id, $n, '正片$https://video.example/test.m3u8']);
        }
    }
    $publish = ['--publish','--limit=8'];
    foreach ([['--limit=9'],['--limit=0'],['--rollback=x'],['--publish','--dry-run'],['--refresh-only','--dry-run']] as $args) {
        $run($args, 1);
    }
    $preview = $run([]);
    checkPool($preview['dry_run'] && $preview['active'] === 4 && $run(['--dry-run','--limit=8'])['active'] === 8
        && !is_dir($dir) && !$refreshes && !$scalar("SHOW TABLES LIKE '{$prefix}vod_%'"), '预览写库、建目录、刷新或默认配额错误');
    $run(['--refresh-only']);
    checkPool($refreshes === 1 && !is_dir($dir) && !$scalar("SHOW TABLES LIKE '{$prefix}vod_%'"), '补刷不应建表或创建目录');
    $refreshes = 0;
    $lock = new Store($cfg, true, 'test-lock', true, 'tags');
    checkPool(strpos($run([], 1)['error'], '任务运行中') !== false, '未使用同步锁');
    unset($lock);
    $db->exec(str_replace('mac_vod_longtail', $longtail, file_get_contents("$root/docs/sql/2026-12-26-movie-longtail.sql")));
    // 规范化后冲突的主词、历史别名均放在第二页，确保游标跨过整页无命中词。
    $db->exec("INSERT INTO $longtail (vod_id,keyword,slug,intent,source,score,batch_id,created_at,updated_at)
        SELECT a.vod_id,CONCAT('占位词',b.vod_id),SHA1(CONCAT(a.vod_id,'/',b.vod_id)),
            'watch','template',1,'filler',NOW(),NOW() FROM $vod a CROSS JOIN $vod b LIMIT 1000");
    $db->exec("INSERT INTO $longtail (vod_id,keyword,slug,intent,source,score,batch_id,created_at,updated_at)
        VALUES (1,'香港 动作电影',SHA1('manual'),'watch','manual',10,'manual',NOW(),NOW())");
    $preview = $run(['--dry-run','--limit=8']);
    checkPool($preview['active'] === 7 && $preview['tags']['hongkong-action-movies']['decision'] === 'longtail_conflict',
        '标签主词占用已启用的人工长尾词');
    $db->exec("UPDATE $longtail SET word_key='香港动作电影' WHERE source='manual'");
    checkPool($run(['--dry-run','--limit=8'])['active'] === 7, '规范词索引未阻止标签冲突');
    $db->exec("UPDATE $longtail SET word_key=NULL WHERE source='manual'");
    $db->exec("UPDATE $longtail SET status=0 WHERE source='manual'");
    $db->exec("CREATE TABLE $signal (signal_vod_id INT PRIMARY KEY,tmdb_score DECIMAL(3,1),rank_week INT,rank_popular INT)");
    $db->exec("INSERT INTO $signal VALUES (1,0,100,0),(2,0,0,200),(3,0,0,100)");
    $first = $run($publish);
    checkPool($first['active'] === 8 && $first['changes'] === 8 && $first['committed'] && $refreshes === 1
        && $scalar("SELECT COUNT(*) FROM $map") == 48 && $scalar("SELECT COUNT(*) FROM $alias WHERE is_primary=1") == 8
        && $scalar("SELECT COUNT(*) FROM $audit WHERE target='tag_page' AND vod_id=0 AND state='applied'") == 8, '发布与审计错误');
    foreach (['hot_rank'=>2,'score_rank'=>6,'new_rank'=>5] as $rank=>$id) {
        checkPool($scalar("SELECT vod_id FROM $map WHERE tag_id=1 AND version=1 AND $rank=1") == $id, "$rank 排序不符");
    }
    $initial = $snapshot();
    checkPool(!$run($publish)['changes'] && $snapshot() === $initial && $refreshes === 1, '重复发布不幂等');
    $db->exec("UPDATE $signal SET rank_week=500 WHERE signal_vod_id=3");
    $db->exec("UPDATE $vod SET vod_douban_score=9 WHERE vod_id=11");
    // 在最后一步故意阻断审计写入，确保页面、别名和两个新版本不会提前提交。
    $db->exec("ALTER TABLE $audit ADD COLUMN test_required INT NOT NULL");
    $rejected = $run($publish, 1);
    $db->exec("ALTER TABLE $audit DROP COLUMN test_required");
    checkPool(!$rejected['committed'] && !$rejected['refresh_pending'] && $snapshot() === $initial && $refreshes === 1,
        '审计写入失败后发生了部分提交');
    $fail = true;
    $second = $run($publish, 1);
    $fail = false;
    checkPool($second['changes'] === 2 && $second['committed'] && $second['refresh_pending']
        && $scalar("SELECT COUNT(*) FROM $audit WHERE state='pending'") == 2, '刷新失败未保留待办');
    $db->exec("INSERT INTO $audit (batch_id,vod_id,target,before_json,after_json,evidence_json,state)
        VALUES ('other',0,'longtail','[]','[]','{}','pending')");
    $run(['--refresh-only']);
    checkPool($refreshes === 3 && $scalar("SELECT COUNT(*) FROM $audit WHERE state='pending'") == 1
        && $scalar("SELECT COUNT(*) FROM $map WHERE tag_id=1") == 12, '刷新确认了其他任务或覆盖历史版本');
    $r1 = '--rollback=' . $first['batch_id'];
    $r2 = '--rollback=' . $second['batch_id'];
    $latest = $snapshot();
    $run([$r1], 2);
    $run([$r2,'--dry-run']);
    checkPool($snapshot() === $latest && $refreshes === 3, '越序撤回或预览写库');
    $entry = $db->query("SELECT entry_id,before_json FROM $audit WHERE target='tag_page' ORDER BY entry_id DESC LIMIT 1")
        ->fetch(PDO::FETCH_ASSOC);
    $db->exec("UPDATE $audit SET target='other' WHERE entry_id={$entry['entry_id']}");
    $changed = $snapshot();
    checkPool($run([$r2], 2)['reason'] === 'rollback_incomplete' && $snapshot() === $changed && $refreshes === 3,
        '缺失一条审计时仍撤回了批内的其他页');
    $db->exec("UPDATE $audit SET target='tag_page',before_json='null' WHERE entry_id={$entry['entry_id']}");
    $changed = $snapshot();
    checkPool($run([$r2], 2)['reason'] === 'rollback_audit' && $snapshot() === $changed && $refreshes === 3,
        '前快照被改写时误将已有页面撤为墓碑');
    $db->prepare("UPDATE $audit SET before_json=? WHERE entry_id=?")->execute([$entry['before_json'], $entry['entry_id']]);
    foreach ([1, 2] as $version) {
        $db->exec("UPDATE $map SET hot_rank=99 WHERE tag_id=1 AND version=$version AND hot_rank=1");
        $changed = $snapshot();
        $run([$r2], 2);
        checkPool($snapshot() === $changed && $refreshes === 3, '活动或历史映射损坏时未保留现场');
        $db->exec("UPDATE $map SET hot_rank=1 WHERE tag_id=1 AND version=$version AND hot_rank=99");
    }
    $db->exec("UPDATE $page SET priority=priority-1 WHERE tag_id=1");
    $changed = $snapshot();
    $run([$r2], 2);
    checkPool($snapshot() === $changed && $refreshes === 3, '快照冲突未原子中止');
    $db->exec("UPDATE $page SET priority=priority+1 WHERE tag_id=1");
    $db->exec("UPDATE $alias SET is_primary=0 WHERE tag_id=1 AND is_primary=1");
    $changed = $snapshot();
    $run([$r2], 2);
    checkPool($snapshot() === $changed && $refreshes === 3, '别名冲突应保留全部现场');
    $db->exec("UPDATE $alias SET is_primary=1 WHERE tag_id=1 AND label='香港动作电影'");
    $db->exec("UPDATE $vod SET vod_lock=1 WHERE vod_id=11");
    $run([$r2], 2);
    checkPool($snapshot() === $latest && $refreshes === 3, '无效旧片单不应恢复');
    $db->exec("UPDATE $vod SET vod_lock=0 WHERE vod_id=11");
    $run([$r2]);
    checkPool($snapshot()[0] === $initial[0] && $snapshot()[2] === $initial[2], '第二批未恢复版本和别名');
    // 兼容已有不含批次大小与快照摘要的审计。
    $db->exec("UPDATE $audit SET evidence_json=JSON_REMOVE(evidence_json,'$.batch_size','$.snapshot_sha256')
        WHERE target='tag_page' AND state='applied'");
    $run([$r1]);
    checkPool($scalar("SELECT COUNT(*) FROM $page WHERE status=3 AND active_version=0") == 8
        && !$scalar("SELECT COUNT(*) FROM $alias") && $scalar("SELECT COUNT(*) FROM $audit WHERE state='undone'") == 10,
        '第一批回滚未保留墓碑');
    checkPool($run([$r1])['already_undone'] && $refreshes === 5, '重复回滚未幂等');
    $run(['--publish','--limit=1']);
    checkPool($scalar("SELECT active_version FROM $page WHERE tag_id=1") == 3, '回滚后复用了不可变版本');
    $source = json_decode(file_get_contents("$root/docs/seo-video-landing/examples-20.json"), true);
    $quoted = ['seo_title'=>'精选:"香港动作片"：功夫对拆与街头追逐'] + $source[0];
    file_put_contents($custom, Store::json([$quoted]));
    $run(["--input=$custom",'--dry-run']);
    file_put_contents($custom, str_replace('"area_any":', '"\u0061rea_any":["香港"],"area_any":', Store::json([$quoted])));
    checkPool(strpos($run(["--input=$custom"], 1)['error'], '重复对象键') !== false, '嵌套规则重复键未拒绝');
    $ongoing = array_column($source, null, 'slug')['mainland-ongoing-dramas'];
    file_put_contents($custom, Store::json([$ongoing]));
    $preview = $run(["--input=$custom"]);
    checkPool($preview['tags']['mainland-ongoing-dramas']['decision'] === 'p1_ongoing_hold', '在更待审规则未生效');
    checkPool($preview['input_sha256'] === hash_file('sha256', $custom), '审核摘要未使用实际文件字节');
    file_put_contents($custom, "\n", FILE_APPEND);
    $run(["--input=$custom",'--publish','--sha256=' . $preview['input_sha256']], 1);
    file_put_contents($custom, Store::json([$ongoing]));
    $run(["--input=$custom",'--publish'], 1);
    $run(["--input=$custom",'--publish','--sha256=' . str_repeat('0', 64)], 1);
    $run(["--input=$custom",'--publish','--sha256=' . $preview['input_sha256']]);
    checkPool($scalar("SELECT COUNT(*) FROM $page WHERE status=1") == 1 && $scalar("SELECT COUNT(*) FROM $page WHERE status=0") == 1,
        '局部审核导入误下线或待审标签违规开放');
    $overlap = $source[0];
    $overlap['tag_name'] = '待审香港动作影片';
    $overlap['slug'] = 'test-hong-kong';
    file_put_contents($custom, Store::json([$overlap]));
    checkPool($run(["--input=$custom"])['tags']['test-hong-kong']['decision'] === 'alias_conflict', '既有词归属未保护');
    $overlap['aliases'] = ['待审动作影单','待审动作港片','待审香港功夫片'];
    file_put_contents($custom, Store::json([$overlap]));
    checkPool($run(["--input=$custom"])['tags']['test-hong-kong']['decision'] === 'merge', '与既有集合重叠的片单应待审合并');
    $db->exec("UPDATE $longtail SET keyword='香港 动作片',status=1 WHERE source='manual'");
    $db->exec("UPDATE $vod SET vod_pwd_play='hidden' WHERE vod_id=1");
    $thin = $run(['--publish','--limit=1']);
    checkPool($thin['active'] === 0 && $scalar("SELECT status FROM $page WHERE tag_id=1") == 3
        && !$scalar("SELECT COUNT(*) FROM $alias"), '已发布作品不足六部应撤下并清除别名');
    $run(['--rollback=' . $thin['batch_id']], 2);
    $db->exec("UPDATE $vod SET vod_pwd_play='' WHERE vod_id=1");
    $changed = $snapshot();
    $calls = $refreshes;
    checkPool($run(['--rollback=' . $thin['batch_id']], 2)['reason'] === 'rollback_longtail'
        && $snapshot() === $changed && $refreshes === $calls, '恢复历史别名时占用已启用的长尾词');
    $review = $run(['--publish','--limit=1']);
    checkPool($review['active'] === 0 && $review['changes'] === 1 && $review['tags']['hongkong-action-movies']['decision'] === 'longtail_conflict'
        && $scalar("SELECT keyword FROM $longtail WHERE status=1 AND source='manual'") === '香港 动作片' && !$scalar("SELECT COUNT(*) FROM $alias"),
        '标签重新发布时覆盖已启用长尾词');
    $run(['--rollback=' . $review['batch_id']]);
    $db->exec("UPDATE $longtail SET status=0");
    $db->prepare("UPDATE $audit SET target='other' WHERE batch_id=?")->execute([$thin['batch_id']]);
    checkPool($run(['--rollback=' . $thin['batch_id']], 2)['reason'] === 'rollback_incomplete', '整批审计缺失未按冲突处理');
    $db->prepare("UPDATE $audit SET target='tag_page' WHERE batch_id=?")->execute([$thin['batch_id']]);
    $run(['--rollback=' . $thin['batch_id']]);

    checkPool($run($publish)['active'] === 8, '重新开放 P1 失败');
    $ninth = 'american-sci-fi-movies';
    file_put_contents($custom, Store::json([array_column($source, null, 'slug')[$ninth]]));
    $input = "--input=$custom";
    $run([$input, '--limit=101'], 1);
    checkPool($run([$input, '--limit=8'])['tags'][$ninth]['decision'] === 'limit', '站外稿绕过了全站总量限制');
    $preview = $run([$input, '--limit=9', '--dry-run']);
    checkPool($preview['active'] === 9 && $run([$input, '--limit=100'])['active'] === 9, '站外稿扩容预览失败');
    $run([$input, '--publish', '--limit=9'], 1);
    $run([$input, '--publish', '--limit=9', '--sha256=' . str_repeat('0', 64)], 1);
    checkPool($scalar("SELECT COUNT(*) FROM $page WHERE status=1") == 8, '预览或缺少有效摘要时已扩容');
    $extra = $run([$input, '--publish', '--limit=9', '--sha256=' . $preview['input_sha256']]);
    checkPool($extra['committed'] && $extra['changes'] === 1 && $scalar("SELECT COUNT(*) FROM $page WHERE status=1") == 9
        && !$run($publish)['changes'], '站外稿未能单独发布第九页或内置任务误撤已发布页');
    $run(['--rollback=' . $extra['batch_id']]);
    checkPool($scalar("SELECT COUNT(*) FROM $page WHERE status=1") == 8, '站外稿扩容回滚影响其他标签');
    echo "PASS TagPool dry-run, P1 and custom caps, paged longtail conflicts, lock, rank versions, snapshots, rollback and refresh retry\n";
} finally {
    foreach (['vod_tag_page','vod_tag_map','vod_tag_alias','vod_longtail','vod_audit','vod_signal','vod','group','type'] as $name) {
        $db->exec("DROP TABLE IF EXISTS $prefix$name");
    }
    if (is_file($custom)) {
        unlink($custom);
    }
    foreach (glob("$dir/*", GLOB_ONLYDIR) as $state) {
        rmdir($state);
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}
