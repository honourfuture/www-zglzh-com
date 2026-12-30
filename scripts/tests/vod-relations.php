<?php
// 复用临时表和海螺环境，验证关联列表的跨批次排序和字段。
use think\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/fixtures/video-web.php';

$schema = file_get_contents(APP_PATH . 'install/sql/install.sql');
foreach (['role', 'topic'] as $name) {
    webCheck(preg_match('/CREATE TABLE .mac_' . $name . '. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $schema, $m), '关联表结构变化');
    Db::execute('CREATE TEMPORARY TABLE ' . $db['prefix'] . $name . ' ' . $m[1]);
}
$GLOBALS['config']['app']['cache_core'] = 0;
Db::execute("UPDATE $vod SET vod_time=vod_id, vod_douban_id=vod_id+1000, vod_director='甲'");
Db::execute("INSERT INTO {$db['prefix']}role (role_id, role_rid, role_content)
    SELECT vod_id, vod_id, '' FROM $vod WHERE vod_id <= 125");
$roles = model('Role')->listData([], 'role_id asc', 1, 125)['list'];
webCheck(count($roles) === 125 && $roles[124]['data']['vod_name'] === '影片125'
    && $roles[124]['data']['vod_douban_id'] == 1125 && $roles[124]['data']['vod_director'] === '甲'
    && $roles[124]['data']['type']['type_name'] === '动作片'
    && !isset($roles[124]['data']['vod_content']) && !isset($roles[124]['data']['vod_play_url']), '角色关联影片或接口字段错误');

Db::execute("UPDATE $vod SET vod_status=0 WHERE vod_id=125");
Db::name('Topic')->insert(['topic_id'=>1, 'topic_en'=>'movies', 'topic_rel_vod'=>implode(',', range(1, 225)),
    'topic_rel_art'=>'', 'topic_content'=>'', 'topic_extend'=>'']);
$topic = model('Topic')->infoData(['topic_id'=>['eq',1], 'topic_en'=>['eq','movies']])['info']['vod_list'];
webCheck(array_map('intval', array_column($topic, 'vod_id')) === array_values(array_diff(range(225,1), [125]))
    && $topic[0]['display_score'] === '8.0' && $topic[0]['score_source'] === '豆瓣'
    && !isset($topic[0]['vod_play_url']) && !isset($topic[0]['vod_content']) && !isset($topic[0]['vod_down_url']),
    '专题跨批次时间排序、上下架或精简字段错误');
echo "PASS  Role and topic video batches, public fields and chronological order\n";
