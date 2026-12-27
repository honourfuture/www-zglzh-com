<?php
// 仅本机单独指定的测试库。随机表前缀，文件缓存和任务状态位于系统临时目录，刷新仅计数。
use app\common\model\VodLongtail;
use app\common\util\MoviePlayback;
use think\Cache;
use think\Config;
use Zglzh\Metadata\CurrentVideos;
use Zglzh\Metadata\LongtailCommand;
use Zglzh\Metadata\MovieKeywords;
use Zglzh\Metadata\Store;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function checkVideoWords($ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

date_default_timezone_set('Asia/Shanghai');
$root = dirname(__DIR__, 2);
$prefix = 'test_kw_' . bin2hex(random_bytes(5)) . '_';
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix;
putenv("MACCMS_DB_PREFIX=$prefix");
putenv("VOD_STATE_DIR=$dir");
putenv('LONGTAIL_PROFILE=P1');
putenv('LONGTAIL_WEEKLY_LIMIT');
putenv('LONGTAIL_BLOCK_WORDS');
putenv('LONGTAIL_SUGGEST_ENABLED=0');
define('APP_PATH', "$root/application/");
define('MAC_PATH', '/');
define('ENTRANCE', 'index');
define('RUNTIME_PATH', $dir . DIRECTORY_SEPARATOR);
require "$root/scripts/metadata/LongtailCommand.php";
$db = require APP_PATH . 'database.php';
checkVideoWords($db['hostname'] === '127.0.0.1' && !$db['dsn'] && ctype_digit((string)$db['hostport'])
    && $db['database'] === getenv('MACCMS_DB_DATABASE') && $db['prefix'] === $prefix
    && preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/iD', $db['database']), '请显式指定本机 MySQL 测试库');
$pdo = new PDO("mysql:host=127.0.0.1;port={$db['hostport']};dbname={$db['database']};charset=utf8mb4",
    $db['username'], $db['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$type = $prefix . 'type';
$vod = $prefix . 'vod';
$table = $vod . '_longtail';
$alias = $vod . '_tag_alias';
$refreshes = 0;
$run = static function (array $args = [], int $exit = 0) use (&$refreshes) {
    ob_start();
    try {
        $summary = LongtailCommand::run(array_merge(['sync-movie-longtail.php'], $args), static function () {
            throw new RuntimeException('禁止在线请求');
        }, static function () use (&$refreshes) {
            ++$refreshes;
            return ['redis_deleted'=>1,'index_rebuilt'=>true];
        });
    } finally {
        ob_end_clean();
    }
    checkVideoWords($summary['exit_code'] === $exit, Store::json($args) . ' ' . Store::json($summary));
    return $summary;
};
$rows = static function () use ($pdo, $table) {
    return $pdo->query("SELECT * FROM $table ORDER BY id")->fetchAll();
};
try {
    $schema = file_get_contents(APP_PATH . 'install/sql/install.sql');
    foreach (['type','group','vod'] as $name) {
        checkVideoWords(preg_match('/CREATE TABLE .mac_' . $name . '. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $schema, $m), '安装 SQL 结构变化');
        $pdo->exec("CREATE TABLE $prefix$name " . $m[1]);
    }
    $pdo->exec("INSERT INTO $type (type_id,type_name,type_pid,type_extend) VALUES
        (1,'电影',0,''),(2,'电视剧',0,''),(3,'综艺',0,''),(4,'动漫',0,''),
        (21,'动作片',1,''),(22,'国产剧',2,''),(23,'真人秀',3,''),(24,'国漫',4,''),
        (25,'预告片',1,''),(26,'循环',27,''),(27,'循环',26,'')");
    $ids = [1,2,3,4,21,22,23,24,25,26,27];
    $guest = ['group_type'=>',' . implode(',', $ids) . ',', 'group_popedom'=>array_fill_keys($ids, [2=>1,3=>1])];
    $pdo->prepare("INSERT INTO {$prefix}group(group_id,group_type,group_popedom) VALUES (1,?,?)")
        ->execute([$guest['group_type'], Store::json($guest['group_popedom'])]);
    $insert = $pdo->prepare("INSERT INTO $vod(vod_id,type_id,vod_name,vod_year,vod_area,vod_class,vod_time,vod_status,
        vod_remarks,vod_total,vod_serial,vod_isend,vod_actor,vod_content,vod_play_from,vod_play_url,vod_down_url,vod_plot_name,vod_plot_detail)
        VALUES (?,?,?,?,'中国大陆','悬疑',?,1,'全2集',2,'2',1,'演员甲','剧情介绍。嘉宾名单：小明、小刚','lzm3u8',?,'','','')");
    $url = '第1集$https://example.test/1.m3u8#第2集$https://example.test/2.m3u8';
    $now = time();
    foreach ([1=>42,2=>12,3=>10,4=>10,5=>1,6=>1] as $group=>$count) {
        for ($n = 1; $n <= $count; ++$n) {
            $id = $group * 100 + $n;
            $name = [201=>'征途第二季',202=>'征途第三季',203=>'疑问第一季第二季',
                204=>'同名作品',205=>'同名作品',206=>'重拍剧',207=>'重拍剧'][$id] ?? "作品$id";
            $insert->execute([$id, 20 + $group, $name, $id === 207 ? '2022' : '2023', $now, $url]);
        }
    }
    $insert->execute([900, 22, '作品208', '2001', 1, $url]); // 不在热榜、常青或近期候选池内的同名旧作
    $run(['--top=96'], 1);
    $run(['--per-movie=8'], 1);
    putenv('LONGTAIL_PROFILE=unknown');
    $run([], 1);
    putenv('LONGTAIL_PROFILE=P1');
    $dry = $run(['--dry-run']);
    checkVideoWords($dry['counts'] === CurrentVideos::QUOTAS && $dry['inserted'] === 144 && !$refreshes && !is_dir($dir)
        && !$pdo->query("SHOW TABLES LIKE '{$prefix}vod_%'")->fetchAll(), '配额或只读预览错误');
    $run(['--refresh-only']);
    $run(['--rollback=20261227000000-abcdef123456'], 1);
    checkVideoWords($refreshes === 1 && !is_dir($dir) && !$pdo->query("SHOW TABLES LIKE '{$prefix}vod_%'")->fetchAll(),
        '单独刷新或缺表回滚不应初始化任何表或状态目录');
    $refreshes = 0;
    $pdo->exec("CREATE TABLE $alias (word_key VARCHAR(96) PRIMARY KEY)");
    $pdo->exec("INSERT INTO $alias VALUES ('作品101播放线路')");
    $pdo->exec(str_replace('mac_vod_longtail', $table, file_get_contents("$root/docs/sql/2026-12-26-movie-longtail.sql")));
    $manual = sha1('manual');
    $off = sha1('manual-off');
    $pdo->exec("INSERT INTO $table(vod_id,keyword,slug,intent,source,score,status,batch_id,created_at,updated_at) VALUES
        (142,'保留的人工作品资料','$manual','info','manual',50,1,'edited',NOW(),NOW()),
        (101,'作品101演员表','$off','info','manual',55,0,'disabled',NOW(),NOW())");
    $initial = $rows();
    putenv('LONGTAIL_WEEKLY_LIMIT=24');
    $first = $run();
    $before = $rows();
    checkVideoWords($first['inserted'] === 24 && $first['active'] === 25 && !$run()['changes']
        && $refreshes === 1 && $initial === array_slice($before, 0, 2), '七天上限、幂等、人工词保护错误');
    putenv('LONGTAIL_WEEKLY_LIMIT');
    $second = $run();
    $all = $rows();
    $words = array_column($all, 'keyword');
    checkVideoWords($second['counts'] === CurrentVideos::QUOTAS && count($all) === 145 && !$run()['changes']
        && $refreshes === 2 && array_slice($all, 0, 2) === $initial, '第二批配额、保留、幂等错误');
    checkVideoWords(in_array('征途第2季选集', $words, true) && in_array('征途第3季多少集', $words, true)
        && in_array('重拍剧（2023年中国大陆版）选集', $words, true) && in_array('重拍剧（2022年中国大陆版）选集', $words, true)
        && in_array('作品208（2023年中国大陆版）选集', $words, true) && !in_array('作品208选集', $words, true)
        && !in_array('作品101播放线路', $words, true) && !preg_match('/同名作品|疑问|作品[56]01/u', implode(',', $words)),
        '季号、重名、歧义、别名占用或预告/循环排除错误');
    checkVideoWords(count(array_unique(array_map([MovieKeywords::class,'key'], $words))) === count($words), '规范词重复');
    foreach ($all as $term) {
        checkVideoWords($term['source'] === 'manual' || $term['slug'] === sha1($term['vod_id'] . '/' . MovieKeywords::key($term['keyword'])), 'slug 算法变化');
    }
    foreach ([1,2,3,4] as $id) {
        $pdo->exec("UPDATE $type SET type_status=0 WHERE type_id=$id");
        $run([], 1);
        $pdo->exec("UPDATE $type SET type_status=1 WHERE type_id=$id");
    }
    $pdo->exec("UPDATE $type SET type_name='频道' WHERE type_id=4");
    $run(['--dry-run'], 1);
    $pdo->exec("UPDATE $type SET type_name='动漫' WHERE type_id=4");
    putenv('LONGTAIL_PROFILE');
    $run([], 1);
    putenv('LONGTAIL_PROFILE=P1');
    putenv('LONGTAIL_BLOCK_WORDS=保留的人工');
    $run([], 1);
    putenv('LONGTAIL_BLOCK_WORDS');
    checkVideoWords($rows() === $all && $refreshes === 2, '缺根或切回旧模式破坏词池');

    // 到这里才启动前台，确保 P1 CLI 能独立运行，无需借用 HTTP 自动加载。
    require "$root/thinkphp/base.php";
    require THINK_PATH . 'helper.php';
    require APP_PATH . 'common.php';
    restore_exception_handler();
    think\Loader::addNamespace('app', APP_PATH);
    Config::set('database', $db);
    Config::set('vodplayer', ['lzm3u8'=>['status'=>1]]);
    Config::set('url_html_suffix', 'html');
    Cache::init(['type'=>'File','path'=>RUNTIME_PATH,'cache_subdir'=>false]);
    $GLOBALS['config']['app'] = ['cache_flag'=>'test'];
    $GLOBALS['config']['user'] = ['status'=>1];
    $GLOBALS['config']['view'] = ['vod_detail'=>0];
    $GLOBALS['config']['rewrite'] = ['status'=>1,'vod_id'=>0,'suffix_hide'=>0];
    think\Request::instance()->module('index');
    think\Route::import(require APP_PATH . 'route.php');
    Cache::set('test_type_list', array_column($pdo->query("SELECT * FROM $type")->fetchAll(), null, 'type_id'));
    Cache::set('test_group_list', [1=>$guest]);
    $model = model('VodLongtail');
    checkVideoWords(count($model->active()) === 144 && count($model->home(12)) === 12
        && count($model->active([2])) === 18 && !$model->active([2], [101])
        && count($model->active([], [], [23])) === 12, '频道、影片和子树交集错误');
    $pdo->exec("UPDATE $table SET updated_at=NOW()-INTERVAL 10 DAY WHERE id<=101");
    checkVideoWords(count($model->sitemap(true)) === 44 && count($model->sitemap()) === 144, '近期 XML 或第 101 条以后的读取缺失');
    $pdo->exec("UPDATE $vod SET vod_lock=1 WHERE vod_id IN (SELECT vod_id FROM $table WHERE id<=101)");
    checkVideoWords($model->hasVisible() && count($model->sitemap()) > 0 && min(array_column($model->active(),'id')) > 101,
        '首批全部失效时未继续翻游标');
    $pdo->exec("UPDATE $vod SET vod_lock=0");
    $restore = $pdo->prepare("UPDATE $table SET updated_at=? WHERE id=?");
    foreach ($all as $row) {
        $restore->execute([$row['updated_at'], $row['id']]);
    }
    $byWord = array_column($all, 'slug', 'keyword');
    $slug = $byWord['征途第2季多少集'];
    checkVideoWords($model->resolve($slug)['status'] === 200, '有效集数承诺被拒绝');
    $pdo->exec("UPDATE $vod SET vod_isend=0 WHERE vod_id=201");
    checkVideoWords($model->resolve($slug)['status'] === 301
        && !in_array($slug, array_column($model->active(), 'slug'), true), '总集数承诺未实时失效');
    $pdo->exec("UPDATE $vod SET vod_isend=1 WHERE vod_id=201");
    $pdo->exec("UPDATE $vod SET vod_name='征途第四季' WHERE vod_id=201");
    checkVideoWords($model->resolve($slug)['status'] === 301 && !$model->active([], [201]), '换季后旧季承诺仍然有效');
    $pdo->exec("UPDATE $vod SET vod_name='征途第二季' WHERE vod_id=201");
    $combo = $byWord['2023中国大陆悬疑电视剧征途第2季'];
    foreach (['vod_area'=>'中国香港', 'vod_year'=>'2021', 'vod_class'=>'喜剧'] as $field=>$new) {
        $oldValue = $pdo->query("SELECT $field FROM $vod WHERE vod_id=201")->fetchColumn();
        $pdo->exec("UPDATE $vod SET $field='$new' WHERE vod_id=201");
        checkVideoWords($model->resolve($combo)['status'] === 301 && $model->resolve($slug)['status'] === 200
            && !in_array($combo, array_column($model->active(), 'slug'), true)
            && strpos(Store::json($model->sitemap()), $combo) === false && $run(['--dry-run'])['expired'] === 1,
            '修正片库资料后未仅撤下受影响的组合词');
        $pdo->exec("UPDATE $vod SET $field='$oldValue' WHERE vod_id=201");
    }
    $pdo->exec("UPDATE $vod SET vod_year='2020' WHERE vod_id=206");
    checkVideoWords($model->resolve($byWord['重拍剧（2023年中国大陆版）选集'])['status'] === 301 && !$model->active([], [206]),
        '旧版年份仍被用于同名作品');
    $pdo->exec("UPDATE $vod SET vod_year='2023' WHERE vod_id=206");
    $pdo->exec("UPDATE $vod SET vod_name='另一部剧第二季' WHERE vod_id=201");
    checkVideoWords($model->resolve($slug)['status'] === 301 && !$model->active([], [201]), '同季换片后仍然展示原词');
    $pdo->exec("UPDATE $vod SET vod_name='征途第二季' WHERE vod_id=201");
    $public = $guest;
    unset($public['group_popedom'][22][3]);
    $public['group_popedom'][22][5] = 1;
    Cache::set('test_group_list', [1=>$public]);
    checkVideoWords(!$model->active([2]) && $model->resolve($slug)['status'] === 301, '试看权限泄漏');
    Cache::set('test_group_list', [1=>$guest]);
    $vodRow = $pdo->query("SELECT * FROM $vod WHERE vod_id=201")->fetch();
    $vodRow['vod_play_from'] = 'lzm3u8$$$lzm3u8';
    $vodRow['vod_play_url'] = '第1集$https://example.test/1$$$第1集$https://example.test/1';
    $lines = MoviePlayback::sources($vodRow, config('vodplayer'), false, true);
    checkVideoWords(!VodLongtail::completeSeries($vodRow, $lines), '两条线路同一集被相加');
    $vodRow['vod_actor'] = '未知';
    $vodRow['vod_blurb'] = $vodRow['vod_content'] = '';
    foreach (['电影评分','影片演员表','综艺嘉宾名单','动漫故事简介'] as $keyword) {
        checkVideoWords(!VodLongtail::supported(compact('keyword'), $vodRow, $lines), '无凭据承诺被允许');
    }

    $undo1 = ['--rollback=' . $first['batch_id']];
    $undo2 = ['--rollback=' . $second['batch_id']];
    $run($undo1, 2);
    checkVideoWords($rows() === $all && $refreshes === 2, '乱序回滚未中止');
    // 后续批次碰巧拥有完全一致的快照，也必须按审计 entry_id 倒序。
    $pdo->exec("INSERT INTO {$vod}_audit(batch_id,vod_id,target,before_json,after_json,evidence_json,state)
        SELECT '20261227000001-abcdef123456',vod_id,target,before_json,after_json,evidence_json,'pending'
        FROM {$vod}_audit WHERE batch_id='{$second['batch_id']}'");
    $run($undo2, 2);
    $pdo->exec("DELETE FROM {$vod}_audit WHERE batch_id='20261227000001-abcdef123456'");
    checkVideoWords($rows() === $all && $refreshes === 2, '同快照跨批次撤回未中止');
    $pdo->exec("UPDATE $table SET score=score+1 WHERE slug='$manual'");
    $run($undo2, 2);
    $pdo->exec("UPDATE $table SET score=score-1 WHERE slug='$manual'");
    checkVideoWords($rows() === $all && $refreshes === 2, '冲突后部分写入或刷新');
    $audit = $vod . '_audit';
    $where = "target='longtail' AND batch_id='{$second['batch_id']}'";
    $entry = $pdo->query("SELECT * FROM $audit WHERE $where")->fetch();
    $pdo->exec("INSERT INTO $audit(batch_id,vod_id,target,before_json,after_json,evidence_json,state)
        SELECT batch_id,vod_id,target,before_json,after_json,evidence_json,state FROM $audit WHERE $where");
    $run($undo2, 2);
    $pdo->exec("DELETE FROM $audit WHERE $where AND entry_id<>{$entry['entry_id']}");
    $altered = json_decode($entry['before_json'], true, 512, JSON_THROW_ON_ERROR);
    $altered[$before[2]['slug']]['score'] = '0';
    $replace = $pdo->prepare("UPDATE $audit SET before_json=?,evidence_json=? WHERE $where");
    $replace->execute([Store::json($altered), $entry['evidence_json']]);
    $run($undo2, 2);
    $replace->execute(['{', $entry['evidence_json']]);
    $run($undo2, 2);
    // 升级前的审计只有计数，仍须支持完整旧快照的正常倒序撤回。
    $legacy = json_decode($entry['evidence_json'], true, 512, JSON_THROW_ON_ERROR);
    unset($legacy['snapshot_sha256']);
    $replace->execute(['[]', Store::json($legacy)]);
    $run($undo2, 2);
    $replace->execute([$entry['before_json'], Store::json($legacy)]);
    $pdo->exec("INSERT INTO $alias VALUES ('保留的人工作品资料')");
    $run($undo2, 2);
    $pdo->exec("DELETE FROM $alias WHERE word_key='保留的人工作品资料'");
    checkVideoWords($rows() === $all && $refreshes === 2, '审计损坏、重复或新增标签占用时未整批中止');
    $run($undo2);
    checkVideoWords($rows() === $before, '第二批未恢复');
    $run($undo1);
    checkVideoWords($rows() === $initial && $refreshes === 4, '第一批未恢复人工词原值');
    // 用旧命令真实生成 12 × 8 电影词，迁移后所有既有 slug、来源、批号及时间均原样保留。
    $pdo->exec("DELETE FROM $table");
    $pdo->exec("DELETE FROM $alias");
    $pdo->exec("INSERT INTO {$vod}_signal(signal_vod_id,rank_week)
        SELECT vod_id,500 FROM $vod WHERE vod_id BETWEEN 101 AND 112");
    putenv('LONGTAIL_PROFILE');
    $pdo->exec("INSERT INTO $alias VALUES ('作品101在线观看')");
    $testAlias = $run(['--top=96','--per-movie=8']);
    checkVideoWords(!in_array('作品101在线观看', array_column($rows(), 'keyword'), true), '旧电影入口占用了标签别名');
    $run(['--rollback=' . $testAlias['batch_id']]);
    $pdo->exec("DELETE FROM $alias");
    $baseline = $run(['--top=96','--per-movie=8']);
    $old = $rows();
    checkVideoWords($baseline['active'] === 96 && $baseline['selected'] === 12 && count($old) === 96, '电影旧入口回归失败');
    putenv('LONGTAIL_PROFILE=P1');
    $migration = $run();
    $migrated = $rows();
    checkVideoWords($migration['inserted'] === 48 && !$migration['updated'] && !$migration['expired']
        && $migration['counts'] === CurrentVideos::QUOTAS && array_slice($migrated, 0, 96) === $old, '旧 96 词迁移发生破坏');
    putenv('LONGTAIL_PROFILE');
    $run(['--top=96'], 1);
    checkVideoWords($rows() === $migrated, '环境变量丢失导致非电影词被替换');
    $show = $pdo->query("SELECT * FROM $vod WHERE vod_id=201")->fetch();
    $related = model('LongtailRecommendations')->findRelated($show, ['keyword'=>'征途第2季选集','intent'=>'watch']);
    $cross = array_filter($related, static function ($item) { return $item['type']['cross']; });
    checkVideoWords($related && $related[0]['type_id'] == 22 && count($cross) > 0 && count($cross) <= 2
        && !in_array(25, array_column($related, 'type_id')) && !in_array(26, array_column($related, 'type_id')),
        '同根优先、跨类延伸或子树过滤错误');
    $pdo->exec("UPDATE $vod SET vod_pubdate='2099-01-01' WHERE vod_id=202");
    $pdo->exec("UPDATE $vod SET vod_name='电影预告片' WHERE vod_id=206");
    $pdo->exec("UPDATE $vod SET vod_douban_score=10 WHERE type_id<>22");
    $related = model('LongtailRecommendations')->findRelated($show, ['keyword'=>'征途第2季评分','intent'=>'info']);
    $cross = array_values(array_filter($related, static function ($item) { return $item['type']['cross']; }));
    checkVideoWords(count($cross) === 2 && $cross === array_slice($related, -2) && count($related) <= 12
        && !array_intersect([202,206], array_column($related,'vod_id')), '高分跨类抢占首位或推荐了未播、预告作品');
    echo "PASS  P1 quotas, 96-film migration, weekly cap, guardrails, episodes, manual terms, cursor, permissions, cross-channel and two rollbacks\n";
} finally {
    foreach (['vod_longtail','vod_audit','vod_signal','vod_tag_alias','vod','type','group'] as $name) {
        $pdo->exec("DROP TABLE IF EXISTS $prefix$name");
    }
    foreach (glob("$dir/*.php") as $file) {
        unlink($file);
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
