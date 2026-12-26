<?php
declare(strict_types=1);

namespace app\api\controller;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// 在控制器命名空间内模拟请求、标记文件和配置保存。只验证真实 index() 选中的任务。
const RUNTIME_PATH = 'test-runtime/';
const APP_PATH = 'test-application/';

class Base
{
    public function __construct() {}
    public function error($message) {}
}

function is_file($path)
{
    return $path === RUNTIME_PATH . 'collect-sources.cli' && $GLOBALS['cliCollect'];
}

function input() { return $GLOBALS['query']; }
function config() { return $GLOBALS['configTasks']; }
function lang($key) { return $key; }
function mac_echo($message) {}

function mac_arr2file($path, $tasks)
{
    $GLOBALS['saved'] = $tasks;
    return false; // 在实际写入、采集和生成首页之前返回。
}

require_once dirname(__DIR__, 2) . '/application/api/controller/Timming.php';

function assertTask(array $tasks, bool $enabled, array $query, array $expected): void
{
    $GLOBALS['configTasks'] = $GLOBALS['saved'] = $tasks;
    $GLOBALS['cliCollect'] = $enabled;
    $GLOBALS['query'] = $query + ['enforce'=>'0'];
    (new Timming())->index();
    $changed = array_keys(array_filter($GLOBALS['saved'], static function ($task, $key) use ($tasks) {
        return $task !== $tasks[$key];
    }, ARRAY_FILTER_USE_BOTH));
    if ($changed !== $expected || array_keys($tasks) !== array_keys($GLOBALS['saved'])) {
        throw new RuntimeException('轮询任务错误 ' . json_encode(compact('query', 'expected', 'changed')));
    }
}

$base = ['status'=>'1', 'file'=>'collect', 'runtime'=>time() - 7200, 'weeks'=>'0123456',
    'hours'=>implode(',', array_map(fn($hour) => sprintf('%02d', $hour), range(0, 23)))];
$tasks = [];
foreach (['baofengzy'=>'mid=1&', 'feifanzy'=>'', 'lzizy'=>'mid=&', 'guangsuzy'=>'mid=1&'] as $source=>$mid) {
    $tasks[$source] = ['name'=>$source, 'param'=>"ac=cj&h=168&{$mid}cjflag=$source&cjurl=https%3A%2F%2Fapi.test"] + $base;
}
$tasks['day'] = ['name'=>'day', 'param'=>'ac=cjday&rday=24&cjflag=%62aofengzy'] + $base;
$bb = ['name'=>'bb', 'file'=>'make', 'param'=>'ac=index'] + $base;
assertTask($tasks, false, [], ['baofengzy']);
assertTask($tasks, true, [], []);
assertTask($tasks, true, ['name'=>'', 'enforce'=>'1'], []);
assertTask($tasks, true, ['name'=>'lzizy'], ['lzizy']);
assertTask($tasks + ['bb'=>$bb], true, [], ['bb']);
assertTask($tasks + ['bb'=>$bb], true, ['name'=>'bb','enforce'=>'1'], ['bb']);
assertTask($tasks + ['bb'=>$bb], true, ['name'=>'missing'], []);
foreach (['2','8','9','11'] as $mid) {
    $other = ['name'=>'other', 'param'=>"cjflag=lzizy&mid=$mid"] + $base;
    assertTask($tasks + ['other'=>$other], true, [], ['other']);
}
foreach (['cjflag=baofengzy2', 'cjflag=other&url=%3Fcjflag%3Dlzizy', 'cjflag[]=guangsuzy', 'ac=cj'] as $param) {
    assertTask($tasks + ['other'=>['name'=>'other','param'=>$param] + $base], true, [], ['other']);
}
assertTask(['cj'=>['name'=>'cj','file'=>'cj','param'=>'cjflag=lzizy'] + $base], true, [], ['cj']);
assertTask($tasks, false, [], ['baofengzy']);
echo "四站采集接管开关、其他定时任务及指定名称入口验证通过\n";
