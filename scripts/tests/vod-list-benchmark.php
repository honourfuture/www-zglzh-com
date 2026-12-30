<?php
// 默认只读本机测试库。--fixture 显式创建随机前缀的会话临时表，退出即释放。
use think\Cache;
use think\Config;
use think\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function checkVodBench($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

define('APP_PATH', dirname(__DIR__, 2) . '/application/');
define('MAC_PATH', '/');
define('ENTRANCE', 'index');
$db = require APP_PATH . 'database.php';
checkVodBench(in_array($db['hostname'], ['127.0.0.1', 'localhost'], true) && !$db['dsn']
    && $db['database'] === getenv('MACCMS_DB_DATABASE') && stripos($db['database'], 'test') !== false,
    '请设置 MACCMS_DB_DATABASE 为本地测试库');
$db['debug'] = true;
$db['sql_explain'] = false;
$run = 'benchmark_' . bin2hex(random_bytes(6));
if (in_array('--fixture', $argv, true)) {
    $db['prefix'] = $run . '_';
}
define('RUNTIME_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . $run . DIRECTORY_SEPARATOR);
define('TEMP_PATH', RUNTIME_PATH);
checkVodBench(mkdir(RUNTIME_PATH, 0700), '无法创建独立模板缓存目录');
register_shutdown_function(function () {
    if (class_exists(think\Log::class, false)) {
        think\Log::clear();
    }
    foreach (glob(RUNTIME_PATH . '*.php') as $file) {
        unlink($file);
    }
    rmdir(RUNTIME_PATH);
});
require dirname(__DIR__, 2) . '/thinkphp/base.php';
require THINK_PATH . 'helper.php';
require APP_PATH . 'common.php';
restore_exception_handler();
think\Loader::addNamespace('app', APP_PATH);
think\Request::instance()->module('index');
Config::set('database', $db);
Cache::init(['type' => 'File', 'path' => RUNTIME_PATH, 'cache_subdir' => false]);
$GLOBALS['config']['app'] = ['cache_flag' => 'test', 'cache_core' => 0, 'cache_time' => 30];
$GLOBALS['config']['view'] = ['vod_detail' => 2, 'label' => 2];
$GLOBALS['config']['path'] = ['vod_detail' => 'voddetail/{id}', 'suffix' => 'html'];
$types = [];
foreach (range(1, 41) as $i) {
    $types[$i] = ['type_id'=>$i, 'type_pid'=>$i < 10 ? 0 : 1 + intdiv($i - 10, 8),
        'type_mid'=>1, 'type_name'=>"分类$i", 'type_en'=>"c$i"];
}
if (in_array('--fixture', $argv, true)) {
    require __DIR__ . '/fixtures/vod-benchmark.php';
}
$version = Db::query('SELECT VERSION() AS v')[0]['v'];
$total = Db::name('Vod')->count();
printf("MySQL %s / PHP %s / %d movies, %d signals\n", $version, PHP_VERSION, $total, Db::name('VodSignal')->count());
checkVodBench($total >= 390000, '请先准备至少 39 万行的测试库');
$before = Db::query("SHOW SESSION STATUS LIKE 'Created_tmp_disk_tables'")[0]['Value'];
$log = [];
Db::listen(static function ($sql, $seconds) use (&$log) {
    if (preg_match('/^SELECT /i', $sql)) {
        $log[] = [$sql, $seconds * 1000];
    }
});
$tests = [];
foreach (['hits','hits_week','score','hits_month','time'] as $sort) {
    foreach (['all'=>0, 'category'=>1, 'single'=>10] as $name=>$type) {
        $tests["$sort/$name"] = [$sort, $type, 1, []];
    }
}
$tests['hits/deep'] = ['hits', 1, 15, []];
$tests['hits_week/deep'] = ['hits_week', 1, 15, []];
$tests['score/asc'] = ['score', 1, 1, ['order'=>'asc']];
$tests['score/filter'] = ['score', 1, 1, ['area'=>'大陆','lang'=>'国语','year'=>'2025']];
$tests['hits/filter'] = ['hits', 1, 1, ['area'=>'大陆','lang'=>'国语','year'=>'2025']];
$tests['hits_week/filter'] = ['hits_week', 1, 1, ['area'=>'大陆','lang'=>'国语','year'=>'2025']];
$tests['hits/top10'] = ['hits', 0, 1, []];
$failed = [];
foreach ($tests as $name=>[$by,$type,$page,$extra]) {
    $prefix = $run . '_' . $name;
    $GLOBALS['config']['app']['cache_flag'] = $prefix;
    Cache::set($prefix . '_type_list', $types);
    Cache::set($prefix . '_group_list', [1]);
    $GLOBALS['type_id'] = $type;
    $_REQUEST = $extra + ['page'=>$page];
    $params = ['by'=>$by, 'type'=>$type, 'order'=>'desc', 'num'=>36, 'paging'=>'yes',
        'pageurl'=>$type ? 'vod/show' : 'label/rank'];
    if ($name === 'hits/top10') {
        $params = ['by'=>$by, 'num'=>10, 'order'=>'desc'];
    }
    $log = [];
    $start = microtime(true);
    $result = model('Vod')->listCacheData($params);
    $ms = (microtime(true) - $start) * 1000;
    $cold = $log;
    $log = [];
    $start = microtime(true);
    $hit = model('Vod')->listCacheData($params);
    $warm = (microtime(true) - $start) * 1000;
    checkVodBench($cold && !$log && $result === $hit, "$name 命中缓存仍查库或数据有变化");
    $ids = array_column($result['list'], 'vod_id');
    checkVodBench($ids && count($ids) === count(array_unique($ids)), "$name 空页或重复 ID");
    printf("%-22s rows=%2d total=%6d cold=%7.2f ms cached=%5.2f ms\n", $name, count($ids), $result['total'], $ms, $warm);
    if ($ms >= 100) {
        $failed[] = $name;
    }
    foreach ($cold as [$sql,$elapsed]) {
        checkVodBench(!preg_match('/\b(LEFT JOIN|CASE WHEN|REGEXP|vod_content|vod_play_url|vod_down_url)\b|SELECT\s+\*/i', $sql), '出现高危列表 SQL');
        if (strpos($sql, '1=0') !== false) {
            continue;
        }
        $plan = Db::query('EXPLAIN ' . $sql);
        foreach ($plan as $row) {
            checkVodBench($row['rows'] < 390000 || stripos($row['Extra'] ?? '', 'Using temporary') === false
                || stripos($row['Extra'], 'Using filesort') === false, "$name 全表临时排序");
            if (in_array('--explain', $argv, true)) {
                printf(" %6.2f %s %s %s rows=%s %s\n", $elapsed, $row['table'], $row['type'], $row['key'], $row['rows'], $row['Extra']);
            }
        }
        if (in_array('--sql', $argv, true)) {
            echo $sql, "\n";
        }
    }
}
$after = Db::query("SHOW SESSION STATUS LIKE 'Created_tmp_disk_tables'")[0]['Value'];
printf("Created_tmp_disk_tables delta = %d (including EXPLAIN)\n", $after - $before);
if ($failed) {
    fwrite(STDERR, '超过或达到 100ms 的场景 ' . implode(', ', $failed) . PHP_EOL);
    exit(1);
}
