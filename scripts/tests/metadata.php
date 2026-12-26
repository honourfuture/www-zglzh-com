<?php
// 使用临时随机前缀的真实 MyISAM/InnoDB 表。只替换外部 HTTP 传输，不改写校对、SQL 或回滚逻辑。
use Zglzh\Metadata\Api;
use Zglzh\Metadata\Command;
use Zglzh\Metadata\Store;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = dirname(__DIR__, 2);
require "$root/scripts/metadata/Command.php";

function verifyMetadata($ok, string $msg): void
{
    if (!$ok) {
        throw new RuntimeException($msg);
    }
}

$cfg = require "$root/application/database.php";
verifyMetadata($cfg['hostname'] === '127.0.0.1' && !$cfg['dsn'] && preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/iD', $cfg['database'])
    && $cfg['database'] === getenv('MACCMS_DB_DATABASE'), '请显式设置 MACCMS_DB_DATABASE 为本机测试库，库名须含 test');
$prefix = 'test_' . bin2hex(random_bytes(6)) . '_';
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix;
$pic = 'upload/' . $prefix . '.png';
foreach (['MACCMS_DB_PREFIX'=>$prefix, 'VOD_STATE_DIR'=>$dir, 'TMDB_BASE_URL'=>'https://test.example/3/',
    'TMDB_PROXY'=>'socks5://127.0.0.1:1080', 'TMDB_IP_VERSION'=>'4', 'TMDB_API_KEY'=>'sample-key',
    'TMDB_READ_ACCESS_TOKEN'=>'sample-bearer', 'DOUBAN_BASE_URL'=>'', 'DOUBAN_ACCESS_TOKEN'=>''] as $key => $value) {
    putenv("$key=$value");
}
$pdo = new PDO("mysql:host=127.0.0.1;port={$cfg['hostport']};dbname={$cfg['database']};charset=utf8mb4",
    $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$vod = $prefix . 'vod';
$signal = $prefix . 'vod_signal';
$audit = $prefix . 'vod_audit';
$year = (int)date('Y');
$fixture = function ($id, $title, $year) {
    return ['id'=>$id,'title'=>$title,'release_date'=>"$year-01-01",'original_language'=>'zh','origin_country'=>['CN'],
        'vote_average'=>7.82,'vote_count'=>120,'overview'=>'<b>验证简介</b>',
        'credits'=>['cast'=>[['name'=>'演员甲'],['name'=>'演员乙']], 'crew'=>[['job'=>'Director','name'=>'导演丙']]]];
};
$movies = [
    10=>$fixture(10,'测试新片',$year), 20=>$fixture(20,'往日影片',2017),
    30=>$fixture(30,'不可播放',$year), 40=>$fixture(40,'重名电影',$year),
    41=>$fixture(41,'重名电影',$year), 50=>$fixture(50,'年份不明',2012),
    60=>$fixture(60,'普通海报',$year),
];
$tv = ['id'=>99,'name'=>'其他剧集','first_air_date'=>"$year-01-02"];
$empty = false;
$interrupted = false;
$fetch = function (array $options) use (&$movies,&$empty,&$interrupted,$tv) {
    if ($interrupted) {
        return [401, 'unauthorized', 0, 0];
    }
    $url = $options[CURLOPT_URL];
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    verifyMetadata(strpos($url, 'https://test.example/3/') === 0 && $query['language'] === 'zh-CN'
        && !isset($query['api_key']) && in_array('Authorization: Bearer sample-bearer', $options[CURLOPT_HTTPHEADER])
        && $options[CURLOPT_PROXY] === 'socks5://127.0.0.1:1080' && $options[CURLOPT_IPRESOLVE] === CURL_IPRESOLVE_V4, '鉴权或代理参数错误');
    $path = substr(parse_url($url, PHP_URL_PATH), 2);
    if ($path === '/search/movie') {
        $data = ['results'=>array_values(array_filter($movies, function ($item) use ($query) {
            return $item['title'] === $query['query'];
        }))];
    } elseif (preg_match('~^/movie/([0-9]+)$~D', $path, $m)) {
        verifyMetadata($query['append_to_response'] === 'credits', '缺演职员');
        $data = $movies[$m[1]];
    } elseif (in_array($path, ['/trending/movie/week','/movie/popular'])) {
        $data = ['results'=>$empty ? [] : [$movies[10],$movies[30],$movies[60]]];
    } elseif (in_array($path, ['/trending/tv/week','/tv/popular'])) {
        $data = ['results'=>[$tv]];
    } else {
        throw new RuntimeException("未知样本路径 $path");
    }
    return [200, Store::json($data), 0, 0];
};
$run = function ($charts, ...$args) use ($fetch) {
    $argv = array_merge([$charts ? 'sync-hot-rankings.php' : 'proofread-metadata.php'], $args);
    if (!preg_match('/--rollback=/', implode(' ', $args))) {
        $argv[] = '--rate=10';
    }
    return Command::run($argv, $charts, $fetch);
};
$rows = function () use ($pdo, $vod) {
    return $pdo->query("SELECT * FROM $vod ORDER BY vod_id")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
};
try {
    $schema = file_get_contents("$root/application/install/sql/install.sql");
    foreach (['type','vod'] as $table) {
        verifyMetadata(preg_match('/CREATE TABLE .mac_' . $table . '. (\(.+?\) ENGINE=MyISAM[^;]+)/s', $schema, $m), '安装 SQL 格式变更');
        $pdo->exec("CREATE TABLE $prefix$table " . $m[1]);
    }
    $pdo->exec("INSERT INTO {$prefix}type(type_id,type_name,type_extend) VALUES (1,'电影','')");
    verifyMetadata(copy("$root/template/conch/asset/img/1.png", "$root/$pic"), '无法准备封面样本');
    $stmt = $pdo->prepare("INSERT INTO $vod(vod_id,type_id,vod_name,vod_actor,vod_year,vod_content,vod_status,vod_pic,
        vod_play_from,vod_play_url,vod_down_url,vod_plot_name,vod_plot_detail,vod_score,vod_hits,vod_hits_week,
        vod_hits_month,vod_time_hits,vod_level,vod_douban_id,vod_douban_score) VALUES
        (?,1,?,?,?,'',1,?,'lzm3u8',?,'download','','',0.6,1200,?,25,?,?,?,?)");
    foreach ($movies as $id => $movie) {
        if ($id === 41) {
            continue;
        }
        $stmt->execute([$id, $movie['title'] . ($id === 10 ? '国语HD' : ''), $id === 50 ? '演员甲,演员乙' : '',
            $id === 50 ? '0' : substr($movie['release_date'],0,4), $id === 60 ? 'upload/404.jpg' : $pic,
            $id === 30 ? '第一集$bad' : '正片$https://example.test/movie.m3u8',
            $id === 10 ? 1300 : 966, $id === 20 ? 0 : time(), $id === 20 ? 9 : 0, $id === 20 ? 555 : 0, $id === 20 ? 8.5 : 0]);
    }
    $start = $rows();
    $dry = $run(false, '--scope=all', '--limit=1', '--dry-run');
    verifyMetadata($dry['position'] === 1 && $dry['changes'] && $rows() === $start, '预览不应写库');
    verifyMetadata(!$pdo->query("SHOW TABLES LIKE '$signal'")->fetchColumn() && !$pdo->query("SHOW TABLES LIKE '$audit'")->fetchColumn(), '预览不能建表');
    $first = $run(false, '--scope=all', '--limit', '1');
    $meta = $first['batch_id'];
    verifyMetadata($rows()[20]['vod_score'] == 8.5, '未优先修复推荐片/豆瓣分');
    $interrupted = true;
    try {
        $run(false, "--resume=$meta");
        throw new RuntimeException('模拟认证失败未中止');
    } catch (RuntimeException $e) {
        verifyMetadata(strpos($e->getMessage(), 'HTTP 401') !== false, '认证错误未上报');
    }
    $interrupted = false;
    $rest = $run(false, "--resume=$meta", '--limit=100');
    $corrected = $rows();
    verifyMetadata($rest['position'] === 6 && $rest['reviews'] === 1 && $corrected[40] === $start[40], '断点或同名歧义处理失败');
    verifyMetadata($corrected[10]['vod_score'] == 7.8 && $corrected[10]['vod_douban_score'] == 0
        && $corrected[10]['vod_actor'] === '演员甲,演员乙' && $corrected[10]['vod_content'] === '验证简介'
        && $corrected[50]['vod_year'] == 2012, '元数据校对失败');
    verifyMetadata($run(false,'--scope=all')['changes'] === 0, '校对重跑不幂等');
    verifyMetadata($run(true,'--dry-run')['changes'] && $rows() === $corrected, '热榜预览写库');
    $rank = $run(true);
    $hot = $rows();
    verifyMetadata($rank['matched'] === 2 && $rank['slides'] === 1 && $rank['recommended'] === 1
        && $hot[10]['vod_level'] == 9 && $hot[20]['vod_level'] == 0 && $hot[60]['vod_level'] == 1
        && $hot[10]['vod_hits_week'] == 0 && $hot[20]['vod_hits_week'] == 0 && $hot[60]['vod_hits_week'] == 966
        && $hot[30]['vod_level'] == 0 && $pdo->query("SELECT COUNT(*) FROM $signal WHERE rank_week>0")->fetchColumn() == 2,
        '推荐、周榜清理或播放筛选失败');
    foreach ($hot as $id=>$row) {
        foreach (['vod_play_from','vod_play_url','vod_down_url','vod_hits','vod_time_hits','vod_en'] as $key) {
            verifyMetadata($row[$key] === $start[$id][$key], "受保护字段变更 $key");
        }
    }
    verifyMetadata($run(true)['changes'] === 0, '热榜重跑不幂等');
    $empty = true;
    try {
        $run(true);
        throw new RuntimeException('空榜不应成功');
    } catch (RuntimeException $e) {
        verifyMetadata(strpos($e->getMessage(), '榜单为空') !== false && $rows() === $hot, '空榜保护失败');
    }
    putenv('TMDB_READ_ACCESS_TOKEN');
    putenv('TMDB_API_KEY');
    $undo = '--rollback=' . $rank['batch_id'];
    verifyMetadata($run(true,$undo,'--dry-run')['changes'] && $rows() === $hot, '回滚预览失败');
    $run(true, $undo);
    verifyMetadata($rows() === $corrected && !$run(true,$undo)['changes'], '热榜回滚未恢复原状');
    $pdo->exec("UPDATE $vod SET vod_actor='人工修改' WHERE vod_id=10");
    $conflict = $run(false, "--rollback=$meta");
    verifyMetadata($conflict['conflicts'] === 1 && $rows()[10]['vod_actor'] === '人工修改', '并发编辑保护失败');
    $pdo->exec("UPDATE $vod SET vod_actor='演员甲,演员乙' WHERE vod_id=10");
    $run(false, "--rollback=$meta");
    verifyMetadata($rows() === $start && !$pdo->query("SELECT COUNT(*) FROM $signal")->fetchColumn(), '元数据回滚未逐字段恢复');
    verifyMetadata(!$pdo->query("SELECT COUNT(*) FROM $audit WHERE state NOT IN ('applied','undone') OR after_json REGEXP 'vod_play|vod_down_url|vod_id'")->fetchColumn(),
        '存在未完成的审计或越界字段');
    // 上一批已回滚。同一批次重复撤销时不能撤掉下一批的同值更新。
    $next = $run(true, '--cleanup-only');
    verifyMetadata($next['changes'] === 2 && !$run(true,$undo)['changes'] && $rows()[10]['vod_hits_week'] == 0, '旧回滚误撤后续变更');
    // 模拟 MyISAM 已更新、进程在确认审计状态前退出。
    $pdo->prepare("UPDATE $audit SET state='prepared' WHERE batch_id=?")->execute([$next['batch_id']]);
    $run(true,'--rollback=' . $next['batch_id']);
    verifyMetadata($rows() === $start, '单独清理未恢复');
    putenv('TMDB_API_KEY=sample-key');
    putenv('TMDB_PROXY=http://127.0.0.1:3128');
    putenv('TMDB_IP_VERSION=auto');
    try {
        $run(false,"--resume=$meta");
        throw new RuntimeException('已回滚批次不能续跑');
    } catch (RuntimeException $e) {
        verifyMetadata(strpos($e->getMessage(), '新开校对批次') !== false, '已回滚批次未封存');
    }
    $client = new Api(1, function ($options) {
        verifyMetadata(strpos($options[CURLOPT_URL], 'api_key=sample-key') !== false && count($options[CURLOPT_HTTPHEADER]) === 1
            && $options[CURLOPT_IPRESOLVE] === CURL_IPRESOLVE_WHATEVER && $options[CURLOPT_PROXY] === 'http://127.0.0.1:3128', '密钥回退或代理错误');
        return [200,'{}',0,0];
    });
    $client->request('/movie/10');
    $store = new Store(require "$root/application/database.php", false, 'test-guard');
    foreach (['vod_id','vod_play_from','vod_play_url','vod_down_url','vod_name','vod_level'] as $key) {
        try {
            $store->change('metadata', 10, ['vod_id'=>10] + $start[10], [$key=>'bad']);
            throw new RuntimeException('未阻止越界字段');
        } catch (RuntimeException $e) {
            verifyMetadata(strpos($e->getMessage(), '白名单') !== false, "字段越界 $key");
        }
    }
    verifyMetadata(!$store->change('metadata', 10, $start[10], ['vod_actor'=>'不应写入'], [], ['vod_name'=>'已更名'])
        && $store->conflicts === 1 && $rows() === $start, '原值校验失败');
    unset($store);
    echo "PASS  metadata, rankings, audit, rollback, auth, proxy\n";
} finally {
    foreach (['vod','type','vod_signal','vod_audit'] as $table) {
        $pdo->exec("DROP TABLE IF EXISTS $prefix$table");
    }
    if (is_file("$root/$pic")) {
        unlink("$root/$pic");
    }
    foreach (glob("$dir/*", GLOB_ONLYDIR) as $state) {
        foreach (glob("$state/*") as $path) {
            unlink($path);
        }
        rmdir($state);
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}
