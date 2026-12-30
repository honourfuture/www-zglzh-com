<?php
// 仅使用当前连接的 MySQL 临时表。--without-signals 在独立进程内验证信号表不存在的情况。
use think\Cache;
use think\Config;
use think\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function checkRecommendations($ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

define('APP_PATH', dirname(__DIR__, 2) . '/application/');
define('MAC_PATH', '/');
define('ENTRANCE', 'index');
$db = require APP_PATH . 'database.php';
checkRecommendations($db['hostname'] === '127.0.0.1' && !$db['dsn'] && stripos($db['database'], 'test') !== false
    && $db['database'] === getenv('MACCMS_DB_DATABASE'), '请显式设置 MACCMS_DB_DATABASE 为本地测试库');
$signals = !in_array('--without-signals', $argv, true);
putenv('LONGTAIL_MOVIE_TYPE_ID');
$db['prefix'] = 'lt_rec_' . bin2hex(random_bytes(5)) . '_';
define('RUNTIME_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . $db['prefix'] . DIRECTORY_SEPARATOR);
define('TEMP_PATH', RUNTIME_PATH);
checkRecommendations(mkdir(RUNTIME_PATH, 0700), '临时目录创建失败');
register_shutdown_function(static function () {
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
think\Route::import(require APP_PATH . 'route.php');
Config::set('database', $db);
Config::set('pathinfo_depr', '/');
Config::set('url_html_suffix', 'html');
Config::set('vodplayer', ['enabled' => ['status' => 1], 'disabled' => ['status' => 0]]);
Cache::init(['type' => 'File', 'path' => RUNTIME_PATH, 'cache_subdir' => false]);
$GLOBALS['config']['app'] = ['cache_flag' => 'test'];
$GLOBALS['config']['view'] = ['vod_detail' => 0];
$GLOBALS['config']['rewrite'] = ['vod_id' => 0, 'status' => 1, 'suffix_hide' => 0];
$types = [];
foreach ([11=>[0,'电影'], 21=>[11,'剧情片'], 22=>[11,'动作片'], 23=>[22,'犯罪片'], 24=>[11,'电影解说'],
    25=>[11,'停用分类'], 26=>[25,'隐藏分类'], 31=>[0,'电视剧']] as $id => [$pid, $name]) {
    $types[$id] = ['type_id'=>$id,'type_pid'=>$pid,'type_en'=>'type' . $id,'type_name'=>$name,'type_status'=>(int)($id !== 25)];
}
Cache::set('test_type_list', $types);
$table = $db['prefix'] . 'vod';
$signal = $table . '_signal';
$schema = file_get_contents(APP_PATH . 'install/sql/install.sql');
checkRecommendations(preg_match('/CREATE TABLE .mac_vod. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $schema, $matches), '影片表结构变化');
Db::execute("CREATE TEMPORARY TABLE $table " . $matches[1]);
$add = static function ($id, $values = []) {
    Db::name('Vod')->insert($values + [
        'vod_id'=>$id, 'vod_name'=>'影片' . $id, 'type_id'=>22, 'vod_status'=>1, 'vod_pic'=>'poster.jpg',
        'vod_play_from'=>'enabled', 'vod_play_url'=>'正片$https://example.test/watch', 'vod_score'=>9.8,
        'vod_content'=>'', 'vod_down_url'=>'', 'vod_plot_name'=>'', 'vod_plot_detail'=>'',
    ]);
};
$common = ['type_id'=>21,'vod_year'=>'2025','vod_area'=>'中国大陆','vod_class'=>'悬疑,剧情',
    'vod_actor'=>'演员甲,演员乙','vod_director'=>'导演丙'];
$add(1, $common);
$add(2, ['vod_actor'=>'演员甲，其他人']);
$add(3, ['vod_actor'=>'演员甲乙']);
$add(4, ['type_id'=>23,'vod_class'=>'悬疑、犯罪','vod_douban_score'=>8.5]);
$add(5, ['type_id'=>11,'vod_year'=>'2025','vod_area'=>'中国大陆']);
$add(6);
$add(7, ['type_id'=>21, 'vod_actor'=>'其他人、演员乙']);
$add(8, ['vod_director'=>'导演丙']);
$add(9, ['vod_name'=>'影片１（国语）HD'] + $common);
foreach ([['type_id'=>31], ['type_id'=>24], ['type_id'=>26], ['vod_status'=>0], ['vod_lock'=>1],
    ['vod_copyright'=>1], ['vod_pwd_play'=>'x'], ['vod_jumpurl'=>'/elsewhere'], ['vod_remarks'=>'预告片'],
    ['vod_play_from'=>'disabled'], ['vod_play_url'=>''], ['vod_play_url'=>'正片$bad']] as $key => $change) {
    $add(10 + $key, $change + $common);
}
if ($signals) {
    Db::execute("CREATE TEMPORARY TABLE $signal (signal_vod_id INT PRIMARY KEY, tmdb_score DECIMAL(3,1),
        rank_week INT, rank_popular INT, KEY week_order(rank_week), KEY popular_order(rank_popular)) ENGINE=InnoDB");
    Db::execute("INSERT INTO $signal VALUES (2,8.1,0,0),(4,8.9,0,0),(6,7.6,500,200),(10,7.9,10000,0)");
}
$main = Db::name('Vod')->where('vod_id', 1)->find();
checkRecommendations(!model('LongtailRecommendations')->findRelated(['type_id'=>31] + $main, ['keyword'=>'影片1演员表','intent'=>'info']),
    '非电影主分类不能产生电影推荐');
$recommend = static function ($keyword, $intent = 'info') use ($main) {
    $term = ['keyword'=>$keyword, 'intent'=>$intent, 'slug'=>sha1($keyword)];
    return model('LongtailRecommendations')->findRelated($main, $term);
};
$cast = $recommend('影片1演员表');
$list = array_column($cast, null, 'vod_id');
checkRecommendations(count($list) === ($signals ? 5 : 4) && isset($list[2], $list[4], $list[5], $list[7])
    && ($signals === isset($list[6])), '分类、状态、播放校验或演员边界错误');
checkRecommendations($cast[0]['vod_id'] == 7 && strpos($cast[0]['reason'], '演员乙') !== false, '演职员页未优先匹配完整演员名');
checkRecommendations($list[4]['type_1']['type_id'] === 22 && $list[4]['url'] === '/show/4.html'
    && $list[4]['score_source'] === '豆瓣' && $list[4]['display_score'] === '8.5', '分类、详情链接或豆瓣评分错误');
checkRecommendations($list[2]['display_score'] === ($signals ? '8.1' : 0) && $list[2]['score_source'] === ($signals ? 'TMDB' : '')
    && !isset($list[2]['vod_play_url']), '可信分降级或播放地址泄露');
checkRecommendations($recommend('类似影片1的电影')[0]['vod_id'] == 4, '相似电影未优先匹配题材');
checkRecommendations($recommend('2025中国大陆悬疑电影影片1', 'combo')[0]['vod_id'] == 5, '组合页未优先同年同地区电影');
checkRecommendations($recommend('导演丙执导的《影片1》', 'combo')[0]['vod_id'] == 8, '导演页未优先同导演作品');
if ($signals) {
    checkRecommendations($recommend('影片1在线观看', 'watch')[0]['vod_id'] == 6, '观看页未优先热榜电影');
}
foreach (range(30, 65) as $id) {
    $add($id, ['vod_name'=>'测试' . (int)floor($id / 2)] + $common);
}
$before = Db::$queryTimes;
$rows = $recommend('影片1剧情简介');
$queries = Db::$queryTimes - $before;
checkRecommendations(count($rows) === 12 && count(array_unique(array_column($rows, 'vod_name'))) === 12
    && $queries <= 9, '上限、同名去重或批量读取错误');
checkRecommendations($rows === $recommend('影片1剧情简介') && $rows !== $recommend('影片1剧情介绍'), '同一词条排序应稳定，不同词条同分顺序应错开');

// 三路互不重叠的候选先填满第一批。最后一路只命中一位同演员作品，必须参与全局排序。
foreach (range(100, 147) as $id) {
    $add($id, ['vod_year'=>'1937']);
    $add($id + 100, ['vod_area'=>'测试地区']);
    $add($id + 200, ['vod_class'=>'测试类型']);
}
$add(400, ['vod_actor'=>'测试主演']);
$expanded = ['vod_year'=>'1937', 'vod_area'=>'测试地区', 'vod_class'=>'测试类型', 'vod_actor'=>'测试主演'] + $main;
$before = Db::$queryTimes;
$rows = model('LongtailRecommendations')->findRelated($expanded, ['keyword'=>'影片1演员表','intent'=>'info']);
$batched = Db::$queryTimes - $before;
checkRecommendations($batched === $queries + 1 && count($rows) === 12 && $rows[0]['vod_id'] == 400,
    '候选回表应拆为两批，保留最后一批的高分作品');
echo 'Longtail recommendations OK (' . ($signals ? 'signals' : 'without signals') . ", $queries/$batched queries)\n";
