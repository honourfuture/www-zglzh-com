<?php
// MACCMS_DB_DATABASE=本地测试库 php scripts/tests/collect.php
// 只使用 127.0.0.1 上随机前缀的连接级临时表，禁止外部采集、下载和自动打标签。
use think\Cache;
use think\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(dirname(__DIR__, 2));
define('APP_PATH', getcwd() . '/application/');
define('MAC_PATH', '/');
require 'thinkphp/base.php';
require THINK_PATH . 'helper.php';
require APP_PATH . 'common.php';
think\Loader::addNamespace('app', APP_PATH);
think\Lang::load(APP_PATH . 'lang/zh-cn.php');
request()->module('common');

function checkCollect($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function importFixture($input, $opt = 0)
{
    $params = ['sync_pic_opt' => 0, 'filter' => 0, 'opt' => $opt];
    return model('Collect')->vod_data($params, ['data' => [$input]], 0);
}

$prefix = uniqid('collect_') . '_';
try {
    $db = require APP_PATH . 'database.php';
    checkCollect(getenv('MACCMS_DB_DATABASE') && $db['database'] === getenv('MACCMS_DB_DATABASE')
        && $db['hostname'] === '127.0.0.1' && !$db['dsn'] && !$db['deploy'], '请显式指定本机测试库 MACCMS_DB_DATABASE');
    $db['prefix'] = $prefix;
    config('database', $db);
    $sql = file_get_contents(APP_PATH . 'install/sql/install.sql');
    checkCollect(preg_match('/CREATE TABLE `mac_vod` (\(.+?\) ENGINE=MyISAM[^;]+)/s', $sql, $match), '缺少影片表定义');
    Db::execute("CREATE TEMPORARY TABLE {$prefix}vod " . $match[1]);
    Cache::init(['type' => 'File', 'path' => sys_get_temp_dir() . DIRECTORY_SEPARATOR, 'cache_subdir' => false]);
    Cache::set($prefix . '_type_list', [6 => ['type_pid' => 1]]);
    $cms = require APP_PATH . 'extra/maccms.php';
    $settings = [
        'hits_start' => 1, 'hits_end' => 1000, 'score' => 1, 'updown_start' => 1, 'updown_end' => 999,
        'inrule' => ',f,g', 'uprule' => ',a,c,e,f,g,h,i,k,r', 'pic' => 0, 'tag' => 0, 'psename' => 0,
        'psesyn' => 0, 'psernd' => 0, 'psearea' => 0, 'pselang' => 0, 'pseplayer' => 0, 'filter' => '',
    ];
    $GLOBALS['config'] = [
        'app' => ['cache_flag' => $prefix],
        'collect' => ['vod' => $settings + $cms['collect']['vod']],
    ];
    config('maccms', $GLOBALS['config']);
    config('vodplayer', ['test' => 1]);
    config('voddowner', []);
    $stats = ['vod_hits', 'vod_hits_week', 'vod_hits_month', 'vod_hits_day', 'vod_time_hits',
        'vod_level', 'vod_up', 'vod_down', 'vod_score', 'vod_score_all', 'vod_score_num', 'vod_douban_score'];
    $feed = [
        'vod_id' => 888, 'type_id' => 6, 'type_name' => '', 'vod_name' => '测试影片', 'vod_year' => 2025,
        'vod_area' => '地区甲', 'vod_lang' => '国语', 'vod_actor' => '演员甲', 'vod_director' => '导演甲',
        'vod_content' => '采集内容', 'vod_blurb' => '采集简介', 'vod_douban_id' => 1234567,
        'vod_play_from' => 'test', 'vod_play_url' => '1$https://example.test/1', 'vod_serial' => 1,
        'vod_lock' => 0, 'vod_stint_play' => 0, 'vod_stint_down' => 0, 'vod_total' => 2, 'vod_isend' => 0,
    ] + array_fill_keys($stats, 9) + array_fill_keys(['vod_pic', 'vod_class', 'vod_tag', 'vod_plot_name',
        'vod_plot_detail', 'vod_play_server', 'vod_play_note', 'vod_down_from', 'vod_down_url',
        'vod_down_server', 'vod_down_note'], '');
    importFixture($feed);
    $row = Db::name('vod')->find();
    checkCollect($row && $row['vod_id'] != 888 && $row['vod_douban_id'] == 1234567, '首采 ID 错误');
    foreach ($stats as $field) {
        checkCollect((float)$row[$field] === 0.0, '首采注入统计或评分 ' . $field);
    }
    $corrected = [
        'vod_year' => 2026, 'vod_actor' => '主演乙', 'vod_director' => '导演乙', 'vod_content' => '已校对内容',
        'vod_area' => '地区乙', 'vod_blurb' => '已校对简介', 'vod_score' => 8.5, 'vod_douban_score' => 8.5,
        'vod_hits_week' => 13, 'vod_level' => 9,
    ];
    Db::name('vod')->where('vod_id', $row['vod_id'])->update($corrected);
    $feed['vod_play_url'] = '2$https://example.test/2';
    $feed['vod_serial'] = 2;
    importFixture($feed);
    $after = Db::name('vod')->find();
    checkCollect(Db::name('vod')->count() == 1 && $after['vod_play_url'] === $feed['vod_play_url']
        && $after['vod_serial'] == 2, '校对后重复入库或阻断了正常剧集更新');
    foreach ($corrected as $field => $value) {
        checkCollect($after[$field] == $value, '二次采集覆盖 ' . $field);
    }
    $feed['vod_play_url'] = '3$https://example.test/3';
    foreach (['vod_year' => 2000, 'vod_lang' => '粤语', 'vod_douban_id' => '1234567abc'] as $field => $value) {
        importFixture([$field => $value] + $feed, 2);
        checkCollect(Db::name('vod')->value('vod_play_url') === $after['vod_play_url'], '放宽查重导致误合并 ' . $field);
    }
    $feed['vod_actor'] = $corrected['vod_actor'];
    $feed['vod_lang'] = '粤语';
    importFixture(['vod_douban_id' => 7654321] + $feed, 2);
    checkCollect(Db::name('vod')->value('vod_play_url') === $after['vod_play_url'], '误合并不同豆瓣 ID');
    importFixture($feed, 2);
    $after = Db::name('vod')->find();
    checkCollect($after['vod_lang'] === '国语' && $after['vod_play_url'] === $feed['vod_play_url'], '普通查重或语言保护失败');
    echo "视频采集入库回归通过\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    $failed = true;
} finally {
    if (isset($cms)) {
        Cache::rm($prefix . '_type_list');
    }
}
exit(isset($failed) ? 1 : 0);
