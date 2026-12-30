<?php
// 仅使用当前 MySQL 会话内随机前缀的影片表与后台查重快照。
use think\Config;
use think\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('APP_PATH', dirname(__DIR__, 2) . '/application/');
define('ENTRANCE', 'admin');
require dirname(__DIR__, 2) . '/thinkphp/base.php';
require THINK_PATH . 'helper.php';
require APP_PATH . 'common.php';
restore_exception_handler();
think\Loader::addNamespace('app', APP_PATH);
think\Request::instance()->module('admin');
$db = require APP_PATH . 'database.php';
if ($db['hostname'] !== '127.0.0.1' || $db['dsn'] || !ctype_digit((string)$db['hostport'])
    || $db['database'] !== getenv('MACCMS_DB_DATABASE') || !preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/iD', $db['database'])) {
    throw new RuntimeException('须显式指定本机测试库，库名含 test');
}
$db['prefix'] = 'test_admin_' . bin2hex(random_bytes(7)) . '_';
Config::set('database', $db);
$vod = $db['prefix'] . 'vod';
$snapshot = $db['prefix'] . 'tmpvod';
$schema = file_get_contents(APP_PATH . 'install/sql/install.sql');
if (!preg_match('/CREATE TABLE .mac_vod. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $schema, $m)) {
    throw new RuntimeException('影片表结构变更');
}
Db::execute("CREATE TEMPORARY TABLE $vod " . $m[1]);
Db::execute("CREATE TEMPORARY TABLE $snapshot (id1 INT UNSIGNED, name1 VARCHAR(1024) NOT NULL DEFAULT '') ENGINE=MyISAM");
foreach ([1=>'甲', 2=>'乙', 3=>'甲', 4=>'丙', 5=>'丙'] as $id=>$name) {
    Db::name('Vod')->insert(['vod_id'=>$id, 'vod_name'=>$name, 'vod_status'=>(int)($id !== 5), 'vod_time'=>$id,
        'vod_content'=>"剧情$id", 'vod_play_url'=>"播放$id", 'vod_down_url'=>'', 'vod_plot_name'=>'', 'vod_plot_detail'=>'']);
}
Db::execute("INSERT INTO $snapshot SELECT MIN(vod_id),vod_name FROM $vod GROUP BY vod_name HAVING COUNT(*)>1");
Db::name('Vod')->insert(['vod_id'=>6, 'vod_name'=>'乙', 'vod_status'=>0, 'vod_content'=>'', 'vod_play_url'=>'',
    'vod_down_url'=>'', 'vod_plot_name'=>'', 'vod_plot_detail'=>'']);
$model = model('Vod');
$where = ['vod_status'=>1];
$repeat = $model->listRepeatData($where, 'vod_id asc', 2, 2, 0, 'vod_id,vod_name', 0);
if ($repeat['total'] != 3 || count($repeat['list']) !== 1 || $repeat['list'][0]['vod_name'] !== '丙'
    || isset($repeat['list'][0]['vod_content'])) {
    throw new RuntimeException('查重应按原片名快照、按当前筛选分页');
}
$detail = $model->listData($where, 'vod_time desc', 2, 2, 0, '*', 0, 0);
if ($detail['total'] != 0 || array_column($detail['list'], 'vod_play_url') !== ['播放2','播放1']
    || $detail['list'][0]['vod_content'] !== '剧情2') {
    throw new RuntimeException('静态生成回表顺序、完整字段或跳过分页统计错误');
}
echo "PASS  admin duplicate name snapshot, paging, projection and full detail hydration\n";
