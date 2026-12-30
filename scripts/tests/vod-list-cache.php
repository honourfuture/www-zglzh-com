<?php
// php scripts/tests/vod-list-cache.php [--with-db]，可选的统计测试只使用本地测试库的会话临时表。
use app\common\model\VodListCache;
use think\Cache;
use think\Config;
use think\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function checkVodCache($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$worker = ($argv[1] ?? '') === '--worker';
$run = $worker ? $argv[2] : bin2hex(random_bytes(8));
checkVodCache(preg_match('/^[0-9a-f]{16}$/D', $run), '非法测试目录');
define('APP_PATH', dirname(__DIR__, 2) . '/application/');
define('RUNTIME_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vod_cache_' . $run . DIRECTORY_SEPARATOR);
if (!$worker) {
    checkVodCache(mkdir(RUNTIME_PATH, 0700), '无法创建测试目录');
}
require dirname(__DIR__, 2) . '/thinkphp/base.php';
restore_exception_handler();
think\App::$debug = false;
think\Log::init(['type' => 'File', 'path' => RUNTIME_PATH, 'single' => true]);
if (!$worker) {
    register_shutdown_function(static function () {
        foreach (glob(RUNTIME_PATH . '*') as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir(RUNTIME_PATH);
    });
}
think\Loader::addNamespace('app', APP_PATH);
Cache::init(['type' => 'File', 'path' => RUNTIME_PATH, 'cache_subdir' => false]);
$GLOBALS['config']['app'] = ['cache_flag' => 'vodtest', 'cache_core' => 0, 'cache_page' => 0];

if ($worker) {
    $phase = $argv[3];
    $base = RUNTIME_PATH . $phase;
    touch($base . '.ready-' . getmypid());
    $stop = microtime(true) + 15;
    while (!is_file($base . '.go')) {
        checkVodCache(microtime(true) < $stop, '等待并发信号超时');
        usleep(5000);
    }
    $result = VodListCache::remember('list:' . $phase, 60, static function () use ($base) {
        file_put_contents($base . '.calls', "load\n", FILE_APPEND | LOCK_EX);
        usleep(250000);
        return ['rows' => str_repeat('电影', 7000)];
    });
    checkVodCache($result === ['rows' => str_repeat('电影', 7000)] || ($phase === 'stale' && $result === []),
        '并发结果错误');
    echo $result ? 'fresh' : 'stale';
    exit;
}

foreach (['cold', 'stale'] as $phase) {
    if ($phase === 'stale') {
        VodListCache::remember('list:stale', 1, static function () { return []; });
        sleep(1);
    }
    $base = RUNTIME_PATH . $phase;
    $jobs = [];
    for ($i = 0; $i < 16; ++$i) {
        $process = proc_open([PHP_BINARY, '-n', __FILE__, '--worker', $run, $phase],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        checkVodCache(is_resource($process), 'worker 启动失败');
        $jobs[] = [$process, $pipes];
    }
    $limit = microtime(true) + 10;
    while (count(glob($base . '.ready-*')) < count($jobs) && microtime(true) < $limit) {
        usleep(10000);
    }
    touch($base . '.go');
    $fresh = 0;
    foreach ($jobs as [$process, $pipes]) {
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        checkVodCache(proc_close($process) === 0 && in_array($output, ['fresh', 'stale'], true), $error . $output);
        $fresh += (int)($output === 'fresh');
    }
    checkVodCache(count(file($base . '.calls')) === 1, '并发冷启动/过期重复执行 loader');
    checkVodCache($phase === 'cold' ? $fresh === 16 : ($fresh > 0 && $fresh < 16), '过期并发未复用旧值');
    echo "$phase OK (16 workers, 1 loader, $fresh fresh)\n";
}

$fail = static function () { throw new RuntimeException('loader failure'); };
try {
    VodListCache::remember('count:empty', 60, $fail);
    throw new RuntimeException('异常被隐藏');
} catch (RuntimeException $e) {
    checkVodCache($e->getMessage() === 'loader failure', '未传递 loader 异常');
}
VodListCache::remember('count:empty', 60, static function () { return 0; });
checkVodCache(VodListCache::remember('count:empty', 60, $fail) === 0, '未缓存 0');
checkVodCache(VodListCache::remember('count:empty', 0, static function () { return 3; }) === 3, '禁用 TTL 失效');
$GLOBALS['config']['app']['cache_flag'] = 'other';
checkVodCache(VodListCache::remember('count:empty', 60, static function () { return 9; }) === 9, '站点间误命中');

// 构造槽碰撞，检查替换时是否验证全键。
$slots = [];
for ($i = 0; $i <= 512; ++$i) {
    $key = "count:test-$i";
    $slot = hexdec(substr(hash('sha256', $key), 0, 4)) % 512;
    if (isset($slots[$slot])) {
        $original = $slots[$slot];
        VodListCache::remember($original, 60, static function () { return 1; });
        checkVodCache(VodListCache::remember($key, 60, static function () { return 2; }) === 2, '槽碰撞返回其他筛选结果');
        checkVodCache(VodListCache::remember($original, 60, static function () { return 3; }) === 3, '槽未替换');
        break;
    }
    $slots[$slot] = $key;
}
echo "Cache isolation, collision, failure and zero result OK\n";

// 锁住所有筛选执行槽，已有缓存仍可读，不同组合的额外冷查应被拒绝。
VodListCache::remember('show:hit', 60, static function () { return 1; });
$workers = [];
for ($i = 0; $i < VodListCache::SHOW_WORKERS; ++$i) {
    $workers[$i] = fopen(RUNTIME_PATH . 'vod-show-' . $i . '.php', 'c');
    checkVodCache(flock($workers[$i], LOCK_EX | LOCK_NB), '筛选执行槽泄漏');
}
checkVodCache(VodListCache::remember('show:hit', 60, $fail) === 1, '筛选命中不应占执行槽');
try {
    VodListCache::remember('show:overload', 60, $fail);
    throw new RuntimeException('并发超限未被拦截');
} catch (think\exception\HttpException $e) {
    checkVodCache($e->getStatusCode() === 503 && $e->getHeaders()['Retry-After'] === '3', '繁忙响应错误');
} finally {
    foreach ($workers as $workerLock) {
        fclose($workerLock);
    }
}
echo "Show concurrency limit and warm hit OK\n";

if (in_array('--with-db', $argv, true)) {
    $db = require APP_PATH . 'database.php';
    checkVodCache(in_array($db['hostname'], ['127.0.0.1', 'localhost'], true) && !$db['dsn']
        && $db['database'] === getenv('MACCMS_DB_DATABASE') && stripos($db['database'], 'test') !== false,
        '请设置 MACCMS_DB_DATABASE 为本地测试库');
    $db['prefix'] = $prefix = 'stats_' . $run . '_';
    require THINK_PATH . 'helper.php';
    require APP_PATH . 'common.php';
    think\Request::instance()->module('index');
    Config::set('database', $db);
    $today = strtotime('today');
    Db::execute("CREATE TEMPORARY TABLE {$prefix}vod (vod_id INT PRIMARY KEY, type_id INT, type_id_1 INT,
        vod_status INT, vod_time INT, INDEX (vod_time))");
    Db::execute("INSERT INTO {$prefix}vod VALUES (1,2,1,1,$today),(2,2,1,1,1),(3,2,1,0,$today)");
    checkVodCache(mac_data_count(0, 'today', 'vod') === 1, '今日更新数错误');
    Db::execute("INSERT INTO {$prefix}vod VALUES (4,3,1,1,$today)");
    checkVodCache(mac_data_count(0, 'today', 'vod') === 1, '今日统计未命中缓存');
    foreach (['art','topic','actor','role','website'] as $table) {
        Db::execute("CREATE TEMPORARY TABLE {$prefix}{$table} ({$table}_id INT PRIMARY KEY,
            type_id INT, type_id_1 INT, {$table}_status INT, {$table}_time INT)");
    }
    checkVodCache(mac_data_count(2) === 2 && mac_data_count(1) === 3, '分类汇总错误');
    Db::execute("INSERT INTO {$prefix}vod VALUES (5,2,1,1,$today)");
    checkVodCache(mac_data_count(2) === 2 && mac_data_count(1) === 3, '分类汇总未命中缓存');
    echo "Today and category counts OK\n";
}

// 和已有刷新测试共用可选的本机隔离 Redis，仅清理本次随机前缀与站点标识生成的键。
if ($port = getenv('SOURCE_TEST_REDIS_PORT')) {
    require dirname(__DIR__) . '/metadata/LongtailRefresh.php';
    $server = new Redis();
    checkVodCache(ctype_digit($port) && (int)$port > 0 && (int)$port <= 65535
        && $server->connect('127.0.0.1', (int)$port, 2), '未连接隔离 Redis');
    $namespace = 'vl_' . $run . ':';
    $flag = $GLOBALS['config']['app']['cache_flag'] = 'cache' . bin2hex(random_bytes(6));
    Cache::reset_init(['type' => 'redis', 'host' => '127.0.0.1', 'port' => (int)$port, 'prefix' => $namespace]);
    try {
        foreach (['list:redis' => [str_repeat('测试', 5000)], 'count:redis' => 0, 'stats:adminTypes' => []] as $key => $value) {
            VodListCache::remember($key, 60, static function () use ($value) { return $value; });
            checkVodCache(VodListCache::remember($key, 60, $fail) === $value, 'Redis 列表缓存未命中');
        }
    } finally {
        $deleted = Zglzh\Metadata\LongtailRefresh::purge($server, $flag, $namespace);
    }
    checkVodCache($deleted === 3, '未正确刷新 Redis 缓存键');
    echo "Redis list, count, stats and purge OK\n";
}
