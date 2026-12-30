<?php
// php scripts/check-search.php（离线）
// 可选 --mysql 只在 127.0.0.1 测试库创建连接级临时表，使用 MACCMS_DB_* 环境变量。
use app\common\model\VodSearch;
use app\index\controller\Base;
use app\index\SearchResponse;
use think\Db;
use think\exception\HttpResponseException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_PATH', dirname(__DIR__) . '/application/');
define('MAC_PATH', '/');
require dirname(__DIR__) . '/thinkphp/base.php';
require THINK_PATH . 'helper.php';
require APP_PATH . 'common.php';
think\Loader::addNamespace('app', APP_PATH);
think\Lang::load(APP_PATH . 'lang/zh-cn.php');
think\Session::init(['auto_start' => true, 'path' => sys_get_temp_dir()]);

function checkSearch($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class SearchTestController extends Base
{
    public function __construct() {}

    public function checkPage($page)
    {
        try {
            $this->check_search(['page' => $page]);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        }
    }
}

function checkSearchCache()
{
    $db = getenv('MACCMS_DB_DATABASE');
    checkSearch($db && getenv('MACCMS_DB_USERNAME'), '请在环境变量指定本机测试库和账号');
    $prefix = uniqid('test_') . '_';
    config('database', [
        'type' => 'mysql', 'hostname' => '127.0.0.1', 'hostport' => getenv('MACCMS_DB_HOSTPORT') ?: '3306',
        'database' => $db, 'username' => getenv('MACCMS_DB_USERNAME'), 'password' => (string)getenv('MACCMS_DB_PASSWORD'),
        'charset' => 'utf8mb4', 'prefix' => $prefix,
    ]);
    Db::execute("CREATE TEMPORARY TABLE {$prefix}vod (vod_id INT PRIMARY KEY, vod_name VARCHAR(255))");
    Db::execute("CREATE TEMPORARY TABLE {$prefix}vod_search (
        search_key CHAR(32) PRIMARY KEY, search_word VARCHAR(128), search_field VARCHAR(64),
        search_hit_count BIGINT, search_last_hit_time INT, search_update_time INT,
        search_result_count INT, search_result_ids MEDIUMTEXT)");
    Db::execute("INSERT INTO {$prefix}vod VALUES (7, 'Maria Rosaria Russo')");
    $model = new VodSearch();
    $name = 'Maria Rosaria Russo';
    checkSearch($model->getResultIdList($name, 'vod_name') === [7], '冷查询失败');
    // 模拟采集追加数据后，另一个仍持有“缓存未命中”结果的请求尝试插入相同主键。
    Db::execute("UPDATE {$prefix}vod_search SET search_result_ids='7,9', search_result_count=2");
    $model->where('1=0');
    checkSearch($model->getResultIdList($name, 'vod_name') === [7], '未覆盖并发插入路径');
    checkSearch($model->getResultIdList($name, 'vod_name') === [7, 9], '覆盖了已有缓存');
    checkSearch((int)Db::name('vod_search')->value('search_hit_count') === 3, '命中次数未正确累加');
    Db::execute("INSERT INTO {$prefix}vod VALUES (11, '另一部影片')");
    checkSearch($model->getResultIdList($name . ',另一部', 'vod_name', true) === [7,9,11], '多词检索漏掉后一个词的首个 ID');
}

try {
    $GLOBALS['config']['app'] = ['search' => 1, 'search_verify' => 0, 'search_timespan' => 30, 'search_len' => ''];
    $name = 'Maria Rosaria Russo';
    $terms = ['wd' => $name, 'name' => $name, 'actor' => $name, 'director' => $name];
    checkSearch(mac_search_len_check($terms) === $terms, '姓名被截断');
    $p = mac_search_len_check(['wd' => str_repeat('影', 63) . '🎬剧', 'tag' => str_repeat('剧', 11)]);
    checkSearch($p['wd'] === str_repeat('影', 63) . '🎬' && mb_strlen($p['tag'], 'UTF-8') === 10, 'UTF-8 上限错误');
    $GLOBALS['config']['app']['search_len'] = '10';
    checkSearch(mac_search_len_check($terms)['actor'] === 'Maria Rosa', '未保留站点显式限制');

    $controller = new SearchTestController();
    checkSearch($controller->checkPage(1) === null, '第一次查询被限流');
    $last = time() - 10;
    session('last_searchtime', $last);
    $response = $controller->checkPage(1);
    checkSearch($response && $response->getCode() === 429 && $response->getHeader('Cache-Control') === 'no-store'
        && (int)$response->getHeader('Retry-After') > 0 && (int)$response->getHeader('Retry-After') <= 20
        && session('last_searchtime') === $last, '限流响应或重试时间错误');
    checkSearch($controller->checkPage(2) === null, '正常翻页被限流');
    request()->server(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    $ajax = $controller->checkPage(1);
    checkSearch($ajax->getCode() === 429 && json_decode($ajax->getContent(), true)['code'] === 0, 'AJAX 限流响应错误');
    request()->server(['HTTP_X_REQUESTED_WITH' => '']);
    $GLOBALS['config']['app']['search'] = 0;
    checkSearch($controller->checkPage(1)->getCode() === 403, '关闭搜索时状态码错误');

    SearchResponse::registerErrorPage();
    ob_start();
    echo 'partial content';
    $fallback = think\Error::getExceptionHandler()->render(new RuntimeException('private SQL'));
    checkSearch($fallback->getCode() === 503 && $fallback->getHeader('Retry-After') === '30'
        && $fallback->getHeader('Cache-Control') === 'no-store'
        && strpos($fallback->getContent(), 'private SQL') === false, '异常响应错误');
    if (in_array('--mysql', $argv, true)) {
        checkSearchCache();
    }
    echo "搜索回归通过\n";
} catch (Exception $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} finally {
    session_destroy();
}
