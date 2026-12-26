<?php
// MACCMS_DB_DATABASE=<含 test 的本机测试库> php scripts/tests/vod-importer.php
namespace Zglzh\Metadata;

use RuntimeException;
use think\Db;
use Zglzh\Sources\VodImporter;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// 不访问真实图床，提供一个不可达的地址验证本地化限时降级。
function gethostbynamel($host)
{
    ++$GLOBALS['lookups'];
    if (!empty($GLOBALS['concurrentId'])) {
        Db::name('vod')->where('vod_id', $GLOBALS['concurrentId'])->update(['vod_play_url'=>'人工修改']);
        unset($GLOBALS['concurrentId']);
    }
    return ['127.0.0.1'];
}

function checkImporter(bool $ok, string $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$root = dirname(__DIR__, 2);
$lookups = 0;
try {
    $db = require $root . '/application/database.php';
    checkImporter($db['hostname'] === '127.0.0.1' && !$db['dsn'] && !$db['deploy']
        && $db['database'] === getenv('MACCMS_DB_DATABASE') && stripos($db['database'], 'test') !== false,
        '请将 MACCMS_DB_DATABASE 显式设为库名含 test 的本机测试库');
    $prefix = 'import_' . bin2hex(random_bytes(6)) . '_';
    putenv("MACCMS_DB_PREFIX=$prefix");
    putenv('COLLECT_IMAGE_HOSTS=images.example');
    putenv('LONGTAIL_MOVIE_TYPE_ID=1');
    require_once $root . '/scripts/sources/VodImporter.php';
    $importer = new VodImporter();
    $sql = file_get_contents(APP_PATH . 'install/sql/install.sql');
    checkImporter(preg_match('/CREATE TABLE \x60mac_vod\x60 (\(.+?\) ENGINE=MyISAM[^;]+)/s', $sql, $match) === 1, '缺少影片表');
    Db::execute("CREATE TEMPORARY TABLE {$prefix}vod " . $match[1]);
    Db::execute("CREATE TEMPORARY TABLE {$prefix}type (type_id INT PRIMARY KEY, type_pid INT,
        type_name VARCHAR(50), type_status INT, type_mid INT) DEFAULT CHARSET=utf8");
    Db::execute("INSERT INTO {$prefix}type VALUES (1,0,'影片',1,1),(20,1,'动作片',1,1),(21,1,'禁用',0,1),
        (22,1,'文章',1,2),(2,0,'剧集',1,1),(29,2,'国产剧',1,1)");
    $sources = ['guangsuzy'=>'gsm3u8', 'baofengzy'=>'bfzym3u8', 'feifanzy'=>'ffm3u8', 'lzizy'=>'lzm3u8'];
    $ids = [];
    $onChange = static function (int $id) use (&$ids) { $ids[] = $id; };
    $movie = [
        'vod_name'=>'测试影片', 'vod_year'=>2026, 'vod_douban_id'=>1234567, 'vod_lang'=>'国语',
        'vod_director'=>'导演甲', 'vod_actor'=>'主演甲', 'vod_pic'=>'https://images.example/img.jpg',
        'vod_content'=>'<p>正文</p><script>test()</script>', 'vod_jumpurl'=>'https://example.org/',
        'vod_score'=>9, 'vod_douban_score'=>9, 'vod_hits'=>500, 'vod_hits_week'=>500,
        'vod_up'=>500, 'vod_down'=>500, 'vod_lock'=>1, 'vod_level'=>9,
    ];
    ob_start();
    foreach ($sources as $source=>$player) {
        $type = $source === 'baofengzy' ? 21 : 6;
        checkImporter($importer->bindings($source) === [$type=>20], "实际电影绑定错误 $source");
        $url = '正片$https://' . $source . '.example/1.m3u8';
        $feed = ['type_id'=>$type, 'vod_play_from'=>'other$$$' . $player, 'vod_play_url'=>'ignore$$$' . $url] + $movie;
        if ($source === 'feifanzy') {
            $feed = ['dl'=>[$player=>$url], 'vod_pic'=>''] + $movie + ['type_id'=>$type];
        }
        $report = $importer->import($source, [$feed], $onChange);
        $row = Db::name('vod')->find();
        checkImporter($row && Db::name('vod')->count() == 1 && $row['type_id'] == 20 && $row['type_id_1'] == 1,
            "重复入库或分类错误 $source");
        checkImporter($report[$source === 'guangsuzy' ? 'inserted' : 'updated'] === 1
            && end($ids) == $row['vod_id'] && strpos($row['vod_play_url'], $url) !== false, "未补线路 $source");
        if ($source === 'guangsuzy') {
            foreach (['vod_lock','vod_score','vod_douban_score','vod_hits','vod_hits_week','vod_level','vod_up','vod_down'] as $field) {
                checkImporter((float)$row[$field] === 0.0, "首采注入 $field");
            }
            checkImporter(!$row['vod_jumpurl'] && strpos($row['vod_content'], '<') === false
                && $report['poster_fallback'] === 1 && $lookups === 1, '注入 HTML、跳转或封面降级失败');
            Db::name('vod')->where('vod_id', $row['vod_id'])->update(['vod_actor'=>'校对演员', 'vod_director'=>'校对导演',
                'vod_hits_week'=>10, 'vod_douban_score'=>8.2]);
        }
    }
    checkImporter(count($ids) === 4 && $row['vod_play_from'] === implode('$$$', $sources)
        && $row['vod_pic'] === $movie['vod_pic'] && $row['vod_actor'] === '校对演员'
        && $row['vod_hits_week'] == 10 && $row['vod_douban_score'] == 8.2, '补线破坏已校对字段或其他来源');
    $report = $importer->import('lzizy', [
        $feed, ['type_id'=>7] + $feed, ['type_id'=>8] + $feed,
        ['vod_play_url'=>'x$$$正片$javascript:alert(1)'] + $feed,
        ['vod_play_from'=>'gsm3u8'] + $feed, ['vod_play_url'=>'正片$https://example.org/1'] + $feed,
        ['dl'=>['lzm3u8'=>[]]] + $feed, ['vod_name'=>[]] + $feed, null,
    ], $onChange);
    checkImporter($report['invalid'] === 6 && $report['unbound'] === 2 && $report['skipped'] === 1
        && count($ids) === 4 && Db::name('vod')->find() === $row, '异常行、禁用分类或重复补采触发写入');
    $concurrentId = $row['vod_id'];
    $race = ['dl'=>['lzm3u8'=>'更新$https://example.org/2'], 'vod_pic'=>'https://images.example/new.jpg'] + $feed;
    $report = $importer->import('lzizy', [$race], $onChange);
    checkImporter($report['skipped'] === 1 && count($ids) === 4 && Db::name('vod')->value('vod_play_url') === '人工修改',
        '网络等待过程中覆盖了并发修改');
    Db::name('vod')->where('vod_id', $row['vod_id'])->update(['vod_lock'=>1]);
    $report = $importer->import('lzizy', [['dl'=>['lzm3u8'=>'更新$https://example.org/2']] + $feed], $onChange);
    checkImporter($report['skipped'] === 1 && count($ids) === 4, '锁定影片被更新');
    $batch = [];
    for ($n=0; $n<4; ++$n) {
        $batch[] = ['vod_name'=>"剧集$n", 'type_id'=>13] + $feed;
    }
    $report = $importer->import('lzizy', $batch, $onChange);
    checkImporter($lookups === 3 && $report['inserted'] === 4 && $report['poster_fallback'] === 4,
        '非电影已绑定分类、一页多行或图床熔断错误');
    checkImporter(ob_get_clean() === '', '入库意外输出页面内容');
    echo "VodImporter OK\n";
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
