<?php
// 独立 MySQL 临时表，直接验证推荐窗口、长尾深页、旧列兼容和分片 XML。
use app\common\util\VideoLanding;
use app\index\controller\Rss;
use think\Db;
use think\Request;
use think\Route;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/fixtures/video-web.php';

$model = model('VodLongtail');
$links = model('SeoLinks');
$rows = [];
for ($id = 1; $id <= 481; ++$id) {
    foreach (['watch'=>'播放线路','info'=>'剧情介绍','combo'=>'选片指南'] as $intent=>$suffix) {
        $word = "影片$id$suffix";
        $rows[] = ['vod_id'=>$id, 'keyword'=>$word, 'word_key'=>$word, 'slug'=>sha1("$id/$intent"),
            'intent'=>$intent, 'source'=>'template', 'score'=>1000-$id, 'batch_id'=>'fixture',
            'created_at'=>date('Y-m-d H:i:s'), 'updated_at'=>date('Y-m-d H:i:s')];
    }
}
foreach (array_chunk($rows, 100) as $part) {
    Db::name('VodLongtail')->insertAll($part);
}
$large = in_array('--large', $argv, true);
if ($large) {
    // 额外 140 × 481 部电影，每片三词。只在显式指定 --large 时占用大样本所需的临时空间。
    Db::execute("CREATE TEMPORARY TABLE {$vod}_pages AS SELECT vod_id FROM $vod WHERE vod_id<=140");
    Db::execute("CREATE TEMPORARY TABLE {$vod}_base AS SELECT vod_id FROM $vod WHERE vod_id<=481");
    Db::execute("INSERT INTO $vod (vod_id,type_id,type_id_1,vod_status,vod_name,vod_year,vod_area,vod_class,
        vod_play_from,vod_play_url,vod_content,vod_down_url,vod_plot_name,vod_plot_detail)
        SELECT p.vod_id*481+b.vod_id+1,20,1,1,CONCAT('样片',p.vod_id*481+b.vod_id+1),'2025','中国香港','动作',
        'ok','https://private.example/1','剧情简介','','','' FROM {$vod}_pages p CROSS JOIN {$vod}_base b");
    $offset = 1445;
    foreach (['watch'=>'播放线路','info'=>'剧情介绍','combo'=>'选片指南'] as $intent=>$suffix) {
        Db::execute("INSERT INTO $terms (id,vod_id,keyword,word_key,slug,intent,source,score,status,batch_id,created_at,updated_at)
            SELECT $offset+vod_id-483,vod_id,CONCAT(vod_name,'$suffix'),CONCAT(vod_name,'$suffix'),SHA1(CONCAT(vod_id,'/$intent')),
            '$intent','template',1,1,'fixture',NOW(),NOW() FROM $vod WHERE vod_id>482");
        $offset += 67340;
    }
}
// 旧版 ThinkPHP 调试日志会把上次插入的问号参数套到无参数查询上。先切换到命名参数。
Db::query('SELECT :probe AS probe', ['probe'=>1]);
Db::connect()->setConfig('debug', true);
$queries = [];
Db::listen(static function ($sql) use (&$queries, $terms) {
    if (stripos($sql, 'SELECT ') === 0 && strpos($sql, $terms) !== false) {
        $queries[] = trim($sql);
    }
});
$active = $model->active();
webCheck(count($active) === 192 && (int)$active[0]['vod_id'] === 1
    && !in_array(481, array_column($active, 'vod_id')), '全站候选量或排序错误');
webCheck(count($queries) === 1 && preg_match('/LIMIT\s+192\b/i', $queries[0]), '首页查询未在 SQL 限制结果集');
$homePlan = Db::query('EXPLAIN ' . $queries[0])[0];
webCheck(count($model->home()) === 6 && count($model->active([2])) === 1, '首页或小类被全站热词挤出');
$movie = Db::name('Vod')->where('vod_id', 481)->find();
$queries = [];
$detail = $model->detail($movie + ['vod_play_list'=>[1]], '测试');
webCheck(count($detail['links']) === 3 && isset($detail['links']['影片481播放线路']), '详情未独立查本片');
webCheck(count($queries) === 1 && preg_match('/vod_id\W+=\D*481\b/i', $queries[0])
    && preg_match('/ORDER BY.+score.+DESC.+id.+DESC.+LIMIT\s+24\b/i', $queries[0]), '详情查询未按单片和索引顺序限定');
$detailPlan = Db::query('EXPLAIN ' . $queries[0])[0];
$own = $links->blocks('kw', ['vod_id'=>481, 'type_id'=>20, 'exclude_slug'=>sha1('481/watch')]);
$own = array_column($own, 'links', 'title');
webCheck(count($own['本片其他看点']) === 2 && !in_array('影片481播放线路', array_column($own['本片其他看点'], 'label')),
    '独立页的同片词被截断，或产生地址自链');
$playlist = $links->blocks('tag', ['tag'=>['tag_id'=>1], 'ids'=>[480], 'page'=>20]);
$playlist = array_column($playlist, 'links', 'title');
webCheck($playlist['片单热搜'][0]['label'] === '影片480播放线路', '片单深页未首先匹配本页成员');
$search = $links->blocks('search', ['word'=>'《影片481》 播放线路', 'empty'=>true]);
$search = array_column($search, 'links', 'title');
webCheck($search['相关热搜'][0]['label'] === '影片481播放线路', '热门候选以外的规范词检索失败');
webCheck(count($model->sitemap()) === 500 && count($model->sitemap(true)) === 500, '普通 XML 未封顶');

$GLOBALS['config']['site']['site_url'] = 'www.zgglzh.com.example.org';
webCheck(mac_canonical_url('/kw/') === 'https://www.zglzh.com/kw/', '配置中未信任的主机被接受');
$GLOBALS['config']['site']['site_url'] = 'www.zgglzh.com';
$baseUrl = 'https://www.zgglzh.com/rss/longtail.xml';
$render = static function (string $url) {
    $request = Request::create($url);
    $rules = VideoLanding::routes($request->pathinfo());
    webCheck($rules && !VideoLanding::routes('rss/google.xml') && !VideoLanding::routes('rss/longtail.html'),
        '动态路由应只接管长尾 XML');
    Route::import($rules);
    $route = Route::check($request, $request->path());
    webCheck($route && implode('/', array_slice($route['module'], 1)) === 'rss/longtail', '长尾 Sitemap 路由失效');
    $request->module('index')->controller('Rss')->action('longtail');
    ob_start();
    (new Rss())->longtail();
    $xml = ob_get_clean();
    $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
    webCheck($doc && strpos($xml, 'private.example') === false, '长尾 XML 无法解析或泄漏播放串');
    return array_map('strval', $doc->xpath('//*[local-name()="loc"]'));
};
$queries = [];
$pages = $render($baseUrl);
if ($large) {
    $counts = [count($pages), count($render($pages[400])), count($render(end($pages)))];
    webCheck($counts === [407,500,464], '大样本深页或尾页不完整 ' . implode(',', $counts));
    webCheck(count($queries) === 3 && preg_match('/BETWEEN.+LIMIT\s+500\b/i', $queries[1]), '索引或分片存在重复读取');
    $shardPlan = Db::query('EXPLAIN ' . $queries[1])[0];
    webCheck($shardPlan['key'] === 'PRIMARY', '分片未按主键查找 ' . json_encode($shardPlan));
    webCheck($homePlan['key'] === 'home_order' && $detailPlan['key'] === 'detail_order',
        '大样本未命中排序索引 ' . json_encode([$homePlan, $detailPlan]));
    printf("PASS  67822 videos, 203464 terms, 407 XML shards, EXPLAIN home=%s detail=%s shard=%s, PHP peak %d bytes\n",
        $homePlan['key'], $detailPlan['key'], $shardPlan['key'], memory_get_peak_usage(true));
    exit;
}
webCheck($pages === [$baseUrl . '?page=1', $baseUrl . '?page=2', $baseUrl . '?page=3'], '长尾分页地址错误');
$seen = [];
foreach ($pages as $i=>$url) {
    $items = $render($url);
    webCheck(count($items) === [500,500,444][$i] && !array_intersect($items, $seen), '分页串页、边界丢词或重复');
    $seen = array_merge($seen, $items);
}
webCheck(in_array('https://www.zgglzh.com' . $kw, $seen)
    && in_array('https://www.zgglzh.com/kw/' . sha1('481/combo') . '.html', $seen), '站点地图首尾或域名错误');
Db::execute("UPDATE $vod SET vod_status=0 WHERE vod_id=481");
webCheck(count($render($pages[2])) === 441 && !$model->byWord('影片481播放线路'), '下架后缓存仍包含末页影片');
Db::execute("UPDATE $terms SET status=0 WHERE id BETWEEN 501 AND 1000");
webCheck($render($baseUrl) === [$pages[0], $pages[2]], '空区间未跳过或后续分片发生偏移');
Db::execute("ALTER TABLE $terms DROP COLUMN word_key");
webCheck(count($model->byWord('影片1播放线路')) === 1 && !$model->byWord('影片481播放线路'), '旧版表结构兼容错误');
printf("PASS  bounded recommendations, targeted search, detail and tag links, canonical hosts and 1444 terms in three XML shards (EXPLAIN home=%s, detail=%s)\n",
    $homePlan['key'] ?? $homePlan['type'], $detailPlan['key'] ?? $detailPlan['type']);
