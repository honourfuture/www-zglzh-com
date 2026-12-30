<?php
// 使用视频前台共用的本机临时表、真实 AJAX 控制器与隔离文件缓存。
use app\index\controller\Ajax;
use think\Cache;
use think\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/fixtures/video-web.php';

$GLOBALS['config']['app']['search'] = 1;
$GLOBALS['config']['app']['cache_core'] = 0;
Db::execute("UPDATE $vod SET vod_time=vod_id,vod_status=IF(vod_id=481,0,1)");
$ajax = (new ReflectionClass(Ajax::class))->newInstanceWithoutConstructor();
$ajax->_param = ['mid'=>1,'page'=>1,'limit'=>10,'tid'=>0];
$first = $ajax->data()->getData();
$writes = Cache::$writeTimes;
webCheck($first === $ajax->data()->getData() && Cache::$writeTimes === $writes, '影片 AJAX 未复用缓存');
$row = $first['list'][0];
webCheck(count($first['list']) === 10 && $row['vod_id'] == 482 && $row['vod_score'] === '8.0'
    && $row['detail_link'] === '/show/482.html' && !array_intersect(['vod_play_url','vod_down_url','vod_content','vod_plot_detail'], array_keys($row)),
    'AJAX 首条、评分、链接或字段错误');
$ajax->_param['page'] = 2;
webCheck($ajax->data()->getData()['list'][0]['vod_id'] == 471, 'AJAX 缓存混用分页');
$ajax->_param = ['mid'=>1,'wd'=>'影片','limit'=>9999];
$suggest = $ajax->suggest()->getData();
$writes = Cache::$writeTimes;
webCheck($suggest === $ajax->suggest()->getData() && Cache::$writeTimes === $writes, '联想词未复用缓存');
webCheck(count($suggest['list']) === 20 && $suggest['total'] == 481 && $suggest['list'][0]['id'] == 482
    && $suggest['list'][1]['name'] === '影片480', '联想词上限、下架过滤或别名回表错误');
$GLOBALS['config']['app']['popedom_filter'] = 1;
$GLOBALS['user']['group']['group_type'] = ',1,20,';
webCheck($ajax->suggest()->getData()['list'][0]['id'] == 480, '联想词缓存跨分类权限');
$ajax->_param['wd'] = '影片12';
$ajax->_param['limit'] = 3;
webCheck(count($ajax->suggest()->getData()['list']) === 3 && $ajax->suggest()->getData()['list'][0]['id'] == 129,
    '联想词缓存混用关键词或条数');
$ajax->_param = ['mid'=>1,'page'=>1,'limit'=>10,'tid'=>0];
webCheck($ajax->data()->getData()['list'][0]['vod_id'] == 480, 'AJAX 页缓存跨分类权限');
$ajax->_param['tid'] = 21;
webCheck($ajax->data()->getData()['list'] === [], '指定分类不能绕过 AJAX 分类权限');
echo "PASS  AJAX list, scores, suggestion aliases, limits and independent cache keys\n";
