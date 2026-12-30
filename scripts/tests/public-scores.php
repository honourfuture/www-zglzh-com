<?php
// MACCMS_DB_DATABASE=...test... php scripts/tests/public-scores.php [--without-signals|--empty-rank]
use app\common\model\Vod;
use think\Cache;
use think\Config;
use think\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function checkPublicScore($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

define('APP_PATH', dirname(__DIR__, 2) . '/application/');
define('MAC_PATH', '/');
define('ENTRANCE', 'index');
$db = require APP_PATH . 'database.php';
checkPublicScore(in_array($db['hostname'], ['127.0.0.1', 'localhost'], true) && !$db['dsn']
    && $db['database'] === getenv('MACCMS_DB_DATABASE') && stripos($db['database'], 'test') !== false,
    '请设置 MACCMS_DB_DATABASE 为本地测试库');
$signals = !in_array('--without-signals', $argv, true);
$external = $signals && !in_array('--empty-rank', $argv, true);
$db['prefix'] = 'score_' . bin2hex(random_bytes(5)) . '_';
define('RUNTIME_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . $db['prefix'] . DIRECTORY_SEPARATOR);
define('TEMP_PATH', RUNTIME_PATH);
checkPublicScore(mkdir(RUNTIME_PATH, 0700), '无法创建独立模板缓存目录');
register_shutdown_function(function () {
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
$GLOBALS['config']['app'] = ['cache_flag' => 'test', 'cache_core' => 1, 'cache_time' => 30];
$GLOBALS['config']['view'] = ['vod_detail' => 2, 'label' => 2];
$GLOBALS['config']['path'] = ['vod_detail' => 'voddetail/{id}', 'suffix' => 'html'];
Cache::set('test_type_list', [
    1 => ['type_id' => 1, 'type_pid' => 1, 'type_name' => '电影'],
    2 => ['type_id' => 2, 'type_pid' => 2, 'type_name' => '剧集'],
]);
Cache::set('test_group_list', [1]);

// 只操作当前会话随机前缀的临时表，退出后由 MySQL 自动释放。
$vod = $db['prefix'] . 'vod';
$signal = $db['prefix'] . 'vod_signal';
$type = $db['prefix'] . 'type';
Db::execute("CREATE TEMPORARY TABLE $type (type_id INT PRIMARY KEY, type_name VARCHAR(50),
    type_pid INT DEFAULT 0, type_mid INT DEFAULT 1, type_status INT DEFAULT 1, type_sort INT DEFAULT 1)");
Db::execute("INSERT INTO $type(type_id, type_name) VALUES (1, '电影'), (2, '剧集')");
Db::execute("CREATE TEMPORARY TABLE $vod (vod_id INT PRIMARY KEY, vod_name VARCHAR(50),
    vod_status INT DEFAULT 1, type_id INT DEFAULT 1, vod_douban_score DECIMAL(3,1), vod_score DECIMAL(3,1),
    type_id_1 INT, vod_en VARCHAR(50), vod_time INT, vod_pic VARCHAR(50), vod_sub VARCHAR(50), vod_actor VARCHAR(50),
    vod_serial INT, vod_total INT, vod_remarks VARCHAR(50), vod_year INT, vod_area VARCHAR(50), vod_class VARCHAR(50),
    vod_blurb VARCHAR(50), vod_hits INT, vod_hits_week INT, vod_hits_month INT, vod_time_hits INT,
    group_id INT, vod_pic_thumb VARCHAR(50), vod_pic_slide VARCHAR(50), vod_director VARCHAR(50), vod_lang VARCHAR(50),
    vod_time_add INT, vod_duration INT, vod_version VARCHAR(20), vod_state VARCHAR(20), vod_level INT, vod_isend INT,
    vod_color VARCHAR(20), vod_pubdate VARCHAR(20), vod_hits_day INT, vod_douban_id INT,
    vod_score_num INT DEFAULT 50, vod_score_all INT DEFAULT 150)");
Db::execute("INSERT INTO $vod(vod_id, vod_name, vod_douban_score, vod_score, vod_hits, vod_hits_week, vod_hits_month, vod_time_hits)
    VALUES (1, '东北一家人', 8.5, 3.0, 60, 12, 19, UNIX_TIMESTAMP()),
    (2, '有校对', 0, 0.6, 20, 999, 999, UNIX_TIMESTAMP()), (3, '无校对', 0, 9.9, 200, 33, 44, UNIX_TIMESTAMP()),
    (4, '越界', 12, 1.0, 1000, 777, 888, UNIX_TIMESTAMP()-40*86400)");
if ($signals) {
    Db::execute("CREATE TEMPORARY TABLE $signal (signal_vod_id INT PRIMARY KEY,
        tmdb_score DECIMAL(3,1), rank_week INT DEFAULT 0, rank_popular INT DEFAULT 0)");
    Db::execute("INSERT INTO $signal(signal_vod_id, tmdb_score) VALUES (1, 7.0), (2, 8.8), (4, 15.0)");
    if ($external) {
        Db::execute("UPDATE $signal SET rank_week=300, rank_popular=600 WHERE signal_vod_id=1");
        Db::execute("UPDATE $signal SET rank_week=800, rank_popular=100 WHERE signal_vod_id=2");
    }
}
checkPublicScore(Vod::hasSignals() === $signals, '信号表探测失败');
$query = ['by' => 'score', 'num' => 4];
$desc = model('Vod')->listCacheData(['order' => 'desc'] + $query)['list'];
$asc = model('Vod')->listCacheData(['order' => 'asc'] + $query)['list'];
checkPublicScore(array_map('intval', array_column($desc, 'vod_id')) === ($signals ? [2, 1, 4, 3] : [1, 4, 3, 2]), '降序错误');
checkPublicScore(array_map('intval', array_column($asc, 'vod_id')) === ($signals ? [1, 2, 4, 3] : [1, 4, 3, 2]), '升序错误');
$template = new think\Template(['view_path' => ROOT_PATH . 'template/conch/html/']);
$scores = [1 => ['豆瓣', '8.5'], 2 => $signals ? ['TMDB', '8.8'] : ['', 0], 3 => ['', 0], 4 => ['', 0]];
foreach ($desc as $row) {
    [$source, $score] = $scores[$row['vod_id']];
    checkPublicScore([$row['score_source'], $row['display_score']] === [$source, $score], '评分来源错误');
    ob_start();
    $template->fetch('widget/scores', ['obj' => $row, 'maccms' => ['aid' => 14, 'mid' => 1, 'path_tpl' => '/']]);
    $html = ob_get_clean();
    checkPublicScore(strpos($html, $source ? $source . '评分' : '暂无评分') !== false
        && (!$score || strpos($html, "<span>$score</span>") !== false)
        && strpos($html, $row['vod_score']) === false && strpos($html, '次评分') === false, '评分模板错误');
    foreach (['vod-item', 'vod-item-one', 'rank-item'] as $widget) {
        ob_start();
        $template->fetch('widget/' . $widget, [
            'vo' => $row, 'key' => 1, 'rankBy' => 'hits', 'rankScoreTypes' => [1], 'rankShortTypes' => [],
            'conch' => ['theme' => ['cover' => ['score' => '1'], 'svideo' => ['id' => '9']]],
        ]);
        $card = ob_get_clean();
        checkPublicScore($score ? strpos($card, 'title="' . $source . '评分">' . $score . '</span>') !== false
            : strpos($card, 'hl-text-conch score') === false, $widget . ' 卡片评分错误');
    }
}
$ajax = (new ReflectionClass(app\index\controller\Ajax::class))->newInstanceWithoutConstructor();
$ajax->_param = ['id' => 1, 'mid' => 1, 'score' => 10];
$response = $ajax->score()->getData();
$after = Db::name('Vod')->where('vod_id', 1)->find();
checkPublicScore($response['data']['score'] === '8.5' && (float)$after['vod_score'] === 3.0
    && (int)$after['vod_score_num'] === 51 && (int)$after['vod_score_all'] === 160, '站内投票覆盖校对评分');

function checkRankOrder(array $query, array $expected)
{
    $result = model('Vod')->listCacheData($query + ['num' => 4, 'order' => 'desc']);
    checkPublicScore(array_map('intval', array_column($result['list'], 'vod_id')) === $expected,
        '热榜排序错误 ' . json_encode($query));
    return $result;
}

$week = $external ? [2, 1] : [3, 1];
$rank = ['fields' => 'rank'];
$result = checkRankOrder(['by' => 'hits_week'] + $rank, $week);
checkRankOrder(['by' => 'hits_week'], $week);
checkRankOrder(['by' => 'hits_month'] + $rank, [3, 1]);
checkRankOrder(['by' => 'hits'] + $rank, [4, 3, 1, 2]);
checkRankOrder(['by' => 'hits'], $external ? [1, 2, 4, 3] : [4, 3, 1, 2]);
$page = ['paging' => 'yes', 'pageurl' => 'label/rank', 'num' => 2];
$paged = checkRankOrder(['by' => 'hits'] + $page, $external ? [1, 2] : [4, 3]);
checkPublicScore((int)$paged['total'] === 4, '最热分页遗漏未上榜影片');
$_REQUEST['page'] = 2;
checkRankOrder(['by' => 'hits'] + $page, $external ? [4, 3] : [1, 2]);
checkRankOrder(['by' => 'hits_week'] + $page, $external ? [3, 4] : [4, 2]);
// 隔离站点头尾和广告，编译真实榜单和卡片模板。
$rankHtml = file_get_contents(ROOT_PATH . 'template/conch/html/widget/rank.html');
$rankHtml = preg_replace('~\{include file="(?:public|ads)/[^"]+"\}~', '', $rankHtml);
foreach ([0, 1, 2] as $tid) {
    $_REQUEST['tid'] = $tid;
    ob_start();
    $template->display($rankHtml, [
        'rankPage' => 'rankweek', 'rankPeriod' => '周榜', 'rankBy' => 'hits_week',
        'conch' => ['custom' => ['rank' => ['id' => '1,2', 'num' => 4]],
            'theme' => ['cover' => ['score' => '1'], 'svideo' => ['id' => '9']]],
    ]);
    $html = ob_get_clean();
    if ($tid === 2) {
        checkPublicScore(strpos($html, '暂无符合条件的影片') !== false, '空榜提示错误');
    } else {
        checkPublicScore(strpos($html, $external ? '外部热度' : '本周访问') !== false
            && (strpos($html, 'TMDB 等外部榜单') !== false) === $external
            && strpos($html, $external ? '>800</span>' : '>33</span>') !== false, '热度来源错误');
    }
}
checkPublicScore((int)Db::name('Vod')->where('vod_id', 2)->value('vod_hits_week') === 999, '外部热度覆盖站内计数');
echo 'Public scores & ranks OK (' . ($external ? 'external' : ($signals ? 'empty rank' : 'without signals')) . ')' . PHP_EOL;
