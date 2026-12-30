<?php
// 使用临时随机前缀的真实 MyISAM/InnoDB 表。只替换外部 HTTP 传输，不改写校对、SQL 或回滚逻辑。
use Zglzh\Metadata\Api;
use Zglzh\Metadata\Catalog;
use Zglzh\Metadata\Command;
use Zglzh\Metadata\Proofread;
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
    'TMDB_IMAGE_BASE_URL'=>'',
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
$responses = [];
$images = $imageRequests = $created = [];
$fetch = function (array $options) use (&$movies,&$responses,$tv,&$images,&$imageRequests) {
    $url = $options[CURLOPT_URL];
    if (preg_match('~^https://image\.tmdb\.org/t/p/w1280/([\w-]+\.png)$~D', $url, $match)) {
        $imageRequests[] = $match[1];
        return isset($images[$match[1]]) ? [200, $images[$match[1]], 0, 0, 'image/png'] : [404, '', 0, 0];
    }
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    verifyMetadata(strpos($url, 'https://test.example/3/') === 0 && $query['language'] === 'zh-CN'
        && !isset($query['api_key']) && in_array('Authorization: Bearer sample-bearer', $options[CURLOPT_HTTPHEADER])
        && $options[CURLOPT_PROXY] === 'socks5://127.0.0.1:1080' && $options[CURLOPT_IPRESOLVE] === CURL_IPRESOLVE_V4, '鉴权或代理参数错误');
    $path = substr(parse_url($url, PHP_URL_PATH), 2);
    if (isset($responses[$path])) {
        return $responses[$path];
    }
    if ($path === '/search/movie') {
        $data = ['results'=>array_values(array_filter($movies, function ($item) use ($query) {
            return $item['title'] === $query['query'];
        }))];
    } elseif (preg_match('~^/movie/([0-9]+)$~D', $path, $m)) {
        verifyMetadata($query['append_to_response'] === 'credits', '缺演职员');
        $data = $movies[$m[1]];
    } elseif (in_array($path, ['/trending/movie/week','/movie/popular'])) {
        $data = ['results'=>[$movies[10],$movies[30],$movies[60]]];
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
$preview = function (...$args) use ($run) {
    ob_start();
    try {
        $result = $run(true, '--dry-run', ...$args);
        $lines = array_map(function ($line) {
            return json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }, explode(PHP_EOL, trim(ob_get_contents())));
        return [$result, $lines];
    } finally {
        ob_end_clean();
    }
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
    // 首次校对前，20 票可用，19 票不足；有效豆瓣分优先。未过轮播门槛不应请求图片。
    $pdo->exec("UPDATE $vod SET vod_douban_score=6.4 WHERE vod_id=10");
    $pdo->exec("UPDATE $vod SET vod_pic_slide='upload/404.jpg' WHERE vod_id=60");
    $original = $movies;
    $png = file_get_contents("$root/$pic");
    foreach ([10,60] as $id) {
        $movies[$id]['backdrop_path'] = "/$prefix$id.png";
        $movies[$id]['vote_count'] = $id === 10 ? 20 : 19;
        // IEND 前加唯一的合法 tEXt 块，避免命中站点已有文件，也无需安装 GD。
        $chunk = "tEXtComment\0$prefix$id";
        $images["$prefix$id.png"] = substr($png, 0, -12) . pack('N', strlen($chunk) - 4) . $chunk
            . pack('N', crc32($chunk)) . substr($png, -12);
    }
    [$low,$lines] = $preview();
    $ratings = array_filter($lines, function ($line) { return ($line['target'] ?? '') === 'rating'; });
    verifyMetadata(!$imageRequests && !$low['slides'] && $low['recommended'] === 1 && !empty($low['warning'])
        && array_column($ratings, 'vod_id') === [10] && current($ratings)['after']['tmdb_score'] === '7.8'
        && current($ratings)['evidence']['gate_score'] === 6.4
        && in_array('no_eligible_slides', array_column(array_column($lines, 'review'), 'reason'), true),
        '低票或豆瓣优先门槛错误，或缺少预览告警');
    $pdo->exec("UPDATE $vod SET vod_douban_score=0 WHERE vod_id=10");
    $movies[60]['vote_count'] = 20;
    $start = $rows();
    [$plan,$lines] = $preview();
    verifyMetadata($plan['slides'] === 2 && $plan['backdrops'] === 2 && $rows() === $start && !file_exists($dir),
        '热榜预览未补图、写库或保存了状态');
    foreach ($lines as $line) {
        if (($line['target'] ?? '') === 'ranking' && isset($line['after']['vod_pic_slide'])) {
            $path = $line['after']['vod_pic_slide'];
            verifyMetadata($line['after']['vod_level'] == 9 && preg_match('~^upload/vod/(?:[\w-]+/)*[\w.-]+\.png$~D', $path)
                && !file_exists("$root/$path"), '预览路径异常或图片已落盘');
            $created[$line['vod_id']] = $path;
        }
    }
    verifyMetadata(isset($created[10], $created[60]), '预览缺少空图或坏图的替换路径');
    $dry = $run(false, '--scope=all', '--limit=1', '--dry-run');
    verifyMetadata($dry['position'] === 1 && $dry['changes'] && $rows() === $start, '预览不应写库');
    verifyMetadata(!$pdo->query("SHOW TABLES LIKE '$signal'")->fetchColumn() && !$pdo->query("SHOW TABLES LIKE '$audit'")->fetchColumn(), '预览不能建表');
    $sync = $run(true);
    $hot = $rows();
    foreach ($created as $id => $path) {
        verifyMetadata($hot[$id]['vod_level'] == 9 && $hot[$id]['vod_pic_slide'] === $path
            && $hot[$id]['vod_pic'] === $start[$id]['vod_pic'] && $hot[$id]['vod_douban_score'] == 0
            && $hot[$id]['vod_score'] === $start[$id]['vod_score'] && file_get_contents("$root/$path") === $images["$prefix$id.png"]
            && $pdo->query("SELECT tmdb_score FROM $signal WHERE signal_vod_id=$id")->fetchColumn() == 7.8,
            '补图或首次热榜评分写入错误');
    }
    $imageRequests = [];
    verifyMetadata($sync['backdrops'] === 2 && $run(true)['changes'] === 0 && !$imageRequests, '重跑重复下载或更新');
    $movies[60]['vote_count'] = 19;
    [$below] = $preview();
    verifyMetadata($below['slides'] === 1 && !$below['recommended'] && $below['changes'] === 1,
        '本轮低票应退出推荐且不覆盖旧可信分');
    $movies[60]['vote_count'] = 20;
    $pdo->exec("UPDATE $vod SET vod_pic_slide='upload/manual.jpg' WHERE vod_id=60");
    $conflict = $run(true, '--rollback=' . $sync['batch_id'], '--dry-run');
    verifyMetadata($conflict['conflicts'] === 1 && $rows()[60]['vod_pic_slide'] === 'upload/manual.jpg',
        '回滚预览未发现人工改图冲突');
    $pdo->prepare("UPDATE $vod SET vod_pic_slide=? WHERE vod_id=60")->execute([$created[60]]);
    $run(true, '--rollback=' . $sync['batch_id']);
    verifyMetadata($rows() === $start && !$pdo->query("SELECT COUNT(*) FROM $signal")->fetchColumn()
        && is_file("$root/{$created[60]}"), '图片或信号未回滚，或误删共用缓存');

    // 下载失败、图片太小均不计入轮播。既保护榜内会降到 1 级的旧片，也保护掉榜的旧片。
    $pdo->exec("UPDATE $vod SET vod_level=9,vod_pic='upload/404.jpg' WHERE vod_id=10");
    $movies[10]['backdrop_path'] = '/missing.png';
    $movies[60]['backdrop_path'] = '/small.png';
    $images['small.png'] = file_get_contents("$root/template/conch/asset/img/logo_white.png");
    $keep = $run(true);
    $kept = $rows();
    $reports = glob("$dir/*/{$keep['batch_id']}.review.jsonl");
    verifyMetadata($imageRequests === ['missing.png','small.png'] && !$keep['slides'] && $keep['preserved_slides'] === 2 && $keep['recommended'] === 1
        && $kept[10]['vod_level'] == 9 && $kept[20]['vod_level'] == 9 && $kept[60]['vod_level'] == 1
        && !empty($keep['warning']) && $reports && strpos(file_get_contents($reports[0]), 'no_eligible_slides') !== false,
        '空轮播保护或待审告警缺失');
    [$force] = $preview('--allow-empty-slides');
    verifyMetadata($force['recommended'] === 2 && !$force['preserved_slides'] && $rows() === $kept, '清空预览错误');
    $clear = $run(true, '--allow-empty-slides');
    verifyMetadata(!$clear['slides'] && $rows()[10]['vod_level'] == 1 && $rows()[20]['vod_level'] == 0, '显式清空无效');
    $run(true, '--rollback=' . $clear['batch_id']);
    $run(true, '--rollback=' . $keep['batch_id']);
    $pdo->prepare("UPDATE $vod SET vod_level=0,vod_pic=? WHERE vod_id=10")->execute([$pic]);
    $movies = $original;
    verifyMetadata($rows() === $start, '保留和清空轮播后未正确回滚');

    // 只破坏详情，保留能正常匹配的搜索结果。首条是推荐片，随后按 vod_time、vod_id 倒序。
    $responses = [
        '/movie/20'=>[200, Store::json(['title'=>'<b></b>', 'original_title'=>' '] + $movies[20]), 0, 0],
        '/movie/60'=>[200, Store::json(['credits'=>['crew'=>[]]] + $movies[60]), 0, 0],
    ];
    $partial = $run(false, '--scope=all', '--limit=2');
    $batch = $partial['batch_id'];
    $base = dirname(glob("$dir/*/$batch.state.json")[0]) . DIRECTORY_SEPARATOR . $batch;
    $state = file_get_contents("$base.state.json");
    $report = file_get_contents("$base.review.jsonl");
    $reviews = array_map(function ($line) {
        return json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    }, explode("\n", trim($report)));
    verifyMetadata(json_decode($state, true, 512, JSON_THROW_ON_ERROR)['position'] === 2
        && array_column($reviews, 'vod_id') === [20,60]
        && array_column($reviews, 'reason') === ['incomplete_upstream','incomplete_upstream']
        && !$partial['changes'] && $rows() === $start && !$pdo->query("SELECT COUNT(*) FROM $signal")->fetchColumn(),
        '残缺详情应逐条待审并保存断点，不能写入元数据或评分');
    // 反复续跑同一条。Retry-After 超过上限，直接验证失败路径，无需实际等待退避。
    foreach ([
        ['/movie/50', [0, false, 121, 28], 'cURL 28'],
        ['/movie/50', [200, '{"id":50}', 0, 28], 'cURL 28'],
        ['/search/movie', [401, '', 0, 0], 'HTTP 401'],
        ['/movie/50', [429, '', 121, 0], 'HTTP 429'],
        ['/movie/50', [503, '', 121, 0], 'HTTP 503'],
        ['/search/movie', [200, '{"page":1}', 0, 0], 'TMDB'],
        ['/search/movie', [200, '{"results":{}}', 0, 0], 'TMDB'],
        ['/search/movie', [200, '{"results":"invalid"}', 0, 0], 'TMDB'],
        ['/movie/50', [200, '{}', 0, 0], 'TMDB'],
        ['/movie/50', [200, '{"id":50,"credits":{"success":false}}', 0, 0], 'TMDB'],
        ['/movie/50', [200, '{"id":50,"credits":{"cast":"invalid"}}', 0, 0], 'TMDB'],
        ['/movie/50', [200, '{"id":50,"credits":{"cast":{}}}', 0, 0], 'TMDB'],
        ['/movie/50', [200, Store::json($movies[20]), 0, 0], 'TMDB'],
    ] as [$path, $response, $expected]) {
        $responses = [$path=>$response];
        try {
            $run(false, "--resume=$batch", '--limit=1');
            throw new RuntimeException('模拟上游故障未中止');
        } catch (RuntimeException $e) {
            verifyMetadata(stripos($e->getMessage(), $expected) !== false, "$path 未上报 $expected");
        }
        verifyMetadata(file_get_contents("$base.state.json") === $state && file_get_contents("$base.review.jsonl") === $report
            && $rows() === $start, "$path 故障时误推进断点、追加待审或写库");
    }
    $responses = [];
    $recovered = $run(false, "--resume=$batch", '--limit=1');
    verifyMetadata($recovered['position'] === 3 && $rows()[50]['vod_year'] == 2012
        && file_get_contents("$base.review.jsonl") === $report, '恢复后未从原断点校对下一条');
    $run(false, "--rollback=$batch");

    $first = $run(false, '--scope=all', '--limit', '1');
    $meta = $first['batch_id'];
    verifyMetadata($rows()[20]['vod_score'] == 8.5, '未优先修复推荐片/豆瓣分');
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
    $signals = $pdo->query("SELECT * FROM $signal ORDER BY signal_vod_id")->fetchAll();
    foreach ([
        ['/trending/movie/week', ['results'=>[]], '榜单为空'],
        ['/trending/movie/week', ['results'=>[$movies[10], ['id'=>0,'title'=>'残缺项']]], '作品标识或片名'],
        ['/movie/10', ['title'=>'','original_title'=>'测试新片'] + $movies[10], '作品标识或片名'],
        ['/movie/10', ['credits'=>[]] + $movies[10], '演职员数据缺失'],
    ] as [$path, $payload, $expected]) {
        $responses = [$path=>[200, Store::json($payload), 0, 0]];
        try {
            $run(true);
            throw new RuntimeException('异常榜单不应成功');
        } catch (RuntimeException $e) {
            verifyMetadata(strpos($e->getMessage(), $expected) !== false && $rows() === $hot
                && $pdo->query("SELECT * FROM $signal ORDER BY signal_vod_id")->fetchAll() === $signals,
                "$path 未保留原有榜单和推荐");
        }
    }
    $responses = [];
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
        return [200,'{"id":10,"title":"测试新片"}',0,0];
    });
    $client->request('/movie/10');
    $store = new Store(require "$root/application/database.php", false, 'test-guard');
    foreach (['vod_id','vod_play_from','vod_play_url','vod_down_url','vod_name','vod_level','vod_pic_slide'] as $key) {
        try {
            $store->change('metadata', 10, ['vod_id'=>10] + $start[10], [$key=>'bad']);
            throw new RuntimeException('未阻止越界字段');
        } catch (RuntimeException $e) {
            verifyMetadata(strpos($e->getMessage(), '白名单') !== false, "字段越界 $key");
        }
    }
    verifyMetadata(!$store->change('metadata', 10, $start[10], ['vod_actor'=>'不应写入'], [], ['vod_name'=>'已更名'])
        && $store->conflicts === 1 && $rows() === $start, '原值校验失败');

    // 跨过主键批次和热门 2000 条边界，验证缺项优先、去重、组内顺序和断点文件。
    $pdo->exec("UPDATE $vod SET vod_status=0,vod_year=IF(vod_id=50,'未知','2019'),
        vod_score=8,vod_actor='甲',vod_blurb='简介',vod_content='剧情'");
    foreach (array_chunk(range(100, 2102), 250) as $chunk) {
        $values = [];
        foreach ($chunk as $id) {
            $content = in_array($id, [101,1100], true) ? '  ' : '剧情';
            $values[] = "($id,1,'2025',8,'甲','简介','$content','','','','')";
        }
        $pdo->exec("INSERT INTO $vod (vod_id,vod_status,vod_year,vod_score,vod_actor,vod_blurb,vod_content,
            vod_play_url,vod_down_url,vod_plot_name,vod_plot_detail) VALUES " . implode(',', $values));
    }
    $job = new Proofread($store, new Catalog($client));
    foreach ([
        'recent'=>array_merge([101,1100,100], range(102,1099), range(1101,2102)),
        'all'=>array_merge(range(2102,103), [101,100,102,50,10,20,30,40,60]),
    ] as $scope=>$expected) {
        $job->run($scope, 0, false);
        $queue = json_decode(file_get_contents($store->directory . $store->batch . '.queue.json'), true);
        verifyMetadata($queue === $expected, "校对队列 $scope 的分批顺序或去重错误");
    }
    unset($job);
    unset($store);
    echo "PASS  metadata, rankings, audit, rollback, auth, proxy\n";
} finally {
    foreach (['vod','type','vod_signal','vod_audit'] as $table) {
        $pdo->exec("DROP TABLE IF EXISTS $prefix$table");
    }
    if (is_file("$root/$pic")) {
        unlink("$root/$pic");
    }
    foreach ($created as $id => $path) {
        if (is_file("$root/$path") && file_get_contents("$root/$path") === $images["$prefix$id.png"]) {
            unlink("$root/$path");
        }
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
