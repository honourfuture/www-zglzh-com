<?php
use app\common\model\Vod;
use app\common\util\VideoLanding;
use app\common\util\VideoTagRules;
use Zglzh\Metadata\TagCandidates;
use think\Request;
use think\Route;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function tagAssert($ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

define('APP_PATH', dirname(__DIR__, 2) . '/application/');
define('MAC_PATH', '/');
define('ENTRANCE', 'index');
define('RUNTIME_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'seo_tags_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR);
define('TEMP_PATH', RUNTIME_PATH);
tagAssert(mkdir(TEMP_PATH, 0700), '临时模板目录');
register_shutdown_function(static function () {
    foreach (glob(TEMP_PATH . '*.php') as $file) {
        unlink($file);
    }
    rmdir(TEMP_PATH);
});
require dirname(__DIR__, 2) . '/thinkphp/base.php';
require THINK_PATH . 'helper.php';
require APP_PATH . 'common.php';
require ROOT_PATH . 'scripts/metadata/TagCandidates.php';
restore_exception_handler();
think\Loader::addNamespace('app', APP_PATH);
$config = require APP_PATH . 'config.php';
think\Config::set('url_html_suffix', $config['url_html_suffix']);
$GLOBALS['config']['upload'] = ['mode'=>'local'];
date_default_timezone_set('Asia/Shanghai');

$folder = ROOT_PATH . 'docs/seo-video-landing/';
$files = [$folder . 'examples-20.json', $folder . 'extra-50.json'];
$tags = TagCandidates::read($files);
tagAssert(count($tags) === 70 && count(TagCandidates::read([$files[0]])) === 20, '批次总数');
$tag = reset($tags);
$slug = $tag['slug'];
$invalid = $tag;
$invalid['match_rules']['sql'] = '1=1';
$bad = TEMP_PATH . 'bad.json';
file_put_contents($bad, json_encode([$invalid]));
$rejected = false;
try {
    TagCandidates::read([$bad]);
} catch (InvalidArgumentException $e) {
    $rejected = true;
} finally {
    unlink($bad);
}
tagAssert($rejected, '未知匹配条件未拒绝');
$copy = ['priority'=>1] + $tag;
$near = ['match_rules'=>['genre_any'=>['动作']]] + $copy;
$ten = array_fill(1, 10, 1);
$comparison = TagCandidates::compare(['main'=>$tag,'similar'=>$near,'same'=>$copy,'thin'=>$copy],
    ['main'=>$ten,'same'=>$ten,'similar'=>array_fill(2, 10, 1),'thin'=>array_fill(1, 5, 1)]);
tagAssert($comparison['main']['decision'] === 'candidate' && $comparison['same']['decision'] === 'merge'
    && $comparison['similar']['decision'] === 'overlap_review' && $comparison['thin']['decision'] === 'thin', '门槛及重合度');

$types = [];
foreach ([1=>0, 20=>1, 21=>1, 22=>22] as $id=>$pid) {
    $types[$id] = ['type_id'=>$id, 'type_mid'=>1, 'type_status'=>1, 'type_name'=>'类型', 'type_pid'=>$pid];
}
$guest = ['group_type'=>',20,21,22,', 'group_popedom'=>[20=>[2=>1,3=>1],21=>[2=>1],22=>[2=>1,3=>1]]];
tagAssert(VideoTagRules::roots($types, $guest) === [20=>1], '权限或循环分类');
$now = time();
$v = ['vod_name'=>'示例作品', 'vod_status'=>1, 'vod_class'=>'悬疑，动作', 'vod_area'=>'中国香港',
    'vod_actor'=>'成龙、甲', 'vod_director'=>'乙', 'vod_year'=>'1996', 'vod_douban_score'=>0, 'tmdb_score'=>8.1,
    'vod_remarks'=>'第2集', 'vod_time'=>$now, 'vod_total'=>6, 'vod_isend'=>0, 'vod_state'=>'',
    'vod_points'=>0, 'vod_points_play'=>0, 'vod_pubdate'=>'', 'vod_time_hits'=>$now, 'vod_hits'=>10, 'vod_hits_week'=>6];
$v = Vod::withPublicScores([$v])[0];
$tokens = VideoTagRules::tokens($v);
tagAssert(VideoTagRules::eligible($v, $now) && !VideoTagRules::eligible(['vod_lock'=>1] + $v, $now)
    && !VideoTagRules::eligible(['vod_points_play'=>1] + $v, $now), '可见性');
tagAssert(VideoTagRules::matches($tag['match_rules'], $v, $tokens, $now)
    && !VideoTagRules::matches(['actor_any'=>['成']], $v, $tokens, $now)
    && !VideoTagRules::matches(['year_max'=>1995], $v, $tokens, $now)
    && VideoTagRules::matches(['ongoing'=>true, 'hot_days'=>7, 'score_min'=>8], $v, $tokens, $now)
    && !VideoTagRules::matches(['score_min'=>9], $v, $tokens, $now)
    && !VideoTagRules::matches(['ongoing'=>true], ['vod_remarks'=>'已完结'] + $v, $tokens, $now), '精确匹配与证据');

Route::bind('index');
Route::import(VideoLanding::routes('tag/'));
Route::import(VideoLanding::routes('kw/'));
Route::import(require APP_PATH . 'route.php');
foreach (['tag/'=>'tag/index', 'tag/' . $slug . '-2.html'=>'tag/index', 'kw/'=>'kw/index',
    'kw/' . sha1('legacy') . '.html'=>'kw/index', 'show/12.html'=>'vod/detail',
    'player/12/index_1_1.html'=>'vod/play','rss/index.xml'=>'rss/index'] as $path=>$expected) {
    $request = Request::create('https://www.zglzh.com/' . $path);
    $route = Route::check($request, $request->path());
    tagAssert($route && implode('/', array_slice($route['module'], 1)) === $expected, '路由 ' . $path);
}
tagAssert(!VideoLanding::routes('tags/foo') && VideoLanding::parse('tag')['normalize']
    && VideoLanding::parse("tag/$slug-1.html")['normalize'] && VideoLanding::parse("tag/$slug-20.html", 'new')['page'] === 20
    && !VideoLanding::parse("tag/$slug.html", ['new']), '规范路径和排序');
foreach (['tag/index.html', 'tag/a-2-b.html', 'tag/Aaa.html', 'tag/abc-02.html', 'tag/abc-21.html',
    'tag/abc-0.html', 'tag/abc.xml', 'tag/abc.html/more', 'tag/../a.html'] as $path) {
    tagAssert(!VideoLanding::parse($path), '错误路径 ' . $path);
}

Request::instance()->module('index');
$live = $tag + ['tag_id'=>1,'status'=>1,'valid_count'=>25];
$old = ['status'=>2,'redirect_tag_id'=>2] + $live;
$redirect = ['tag_id'=>2,'slug'=>'alternate'] + $live;
$pathInfo = VideoLanding::parse("tag/$slug.html");
$gone = VideoLanding::decision($pathInfo, $old, ['status'=>2] + $redirect);
tagAssert(VideoLanding::decision($pathInfo, $live)['status'] === 200
    && VideoLanding::decision(VideoLanding::parse("tag/$slug-1.html"), $live)['status'] === 301
    && VideoLanding::decision(VideoLanding::parse("tag/$slug-3.html"), $live)['status'] === 404
    && VideoLanding::decision($pathInfo, ['valid_count'=>5] + $live)['status'] === 404
    && VideoLanding::decision($pathInfo, $old, $redirect)['headers']['Location'] === '/tag/alternate.html'
    && $gone['status'] === 404 && $gone['headers']['X-Robots-Tag'] === 'noindex', '标签生命周期');
$path = ROOT_PATH . 'template/conch/html/';
$template = new think\Template(['view_path'=>$path,'taglib_pre_load'=>'app\common\taglib\Maccms']);
$pages = [];
foreach (['tag/index','kw/hub','tag/detail'] as $file) {
    $source = $compiled = file_get_contents($path . $file . '.html');
    $template->parse($compiled);
    token_get_all($compiled, TOKEN_PARSE);
    tagAssert(substr_count($compiled, '<h1') === 1 && substr_count($compiled, 'rel="canonical"') === 1, "完整模板 $file");
    // 完整模板只编译，实际渲染时隔离会安装主题的 public/meta 及导航数据查询。
    $source = str_replace('{include file="module/seo-meta"}', file_get_contents($path . 'module/seo-meta.html'), $source);
    $source = str_replace('{include file="public/include"}', file($path . 'public/include.html')[0], $source);
    $pages[$file] = preg_replace('~\{include file="public/(meta|head|foot)"\}~', '', $source);
}
$render = static function ($source, $vars) use ($template) {
    ob_start();
    $template->display($source, $vars + ['maccms'=>['site_name'=>'示例站','path'=>'/']]);
    return ob_get_clean();
};
$blocks = [['title'=>'同类推荐', 'links'=>[['label'=>'选片 & 看点', 'url'=>'/kw/' . sha1('word') . '.html']],
    'more'=>['label'=>'更多','url'=>'/kw/']]];
foreach (['tag'=>'tag/index','kw'=>'kw/hub'] as $kind=>$file) {
    $html = $render($pages[$file], VideoLanding::hub($kind, $blocks) + ['hasTag'=>true,'hasKw'=>true]);
    tagAssert(strpos($html, '选片 &amp; 看点') !== false && strpos($html, 'https://www.zglzh.com/' . $kind . '/') !== false, $file);
}
$films = [];
foreach (range(1, 24) as $n) {
    $films[] = ['vod_name'=>'影片</script>' . $n, 'vod_year'=>'2024', 'vod_pic'=>'upload/test.jpg',
        'url'=>"/show/$n.html", 'score_source'=>'豆瓣', 'display_score'=>'8.1'];
}
foreach ([[1,'hot'], [2,'hot'], [1,'new'], [2,'score']] as [$num,$sort]) {
    $vars = VideoLanding::detail($tag, $films, $num, 48, $sort, $blocks);
    $html = $render($pages['tag/detail'], $vars);
    $first = $num === 1 && $sort === 'hot';
    tagAssert((strpos($html, $tag['intro']) !== false) === $first && (strpos($html, '选片问答') !== false) === $first,
        '导语与 FAQ 条件');
    tagAssert(strpos($html, 'href="https://www.zglzh.com' . VideoLanding::tagPath($slug, $num) . '"') !== false
        && (strpos($html, 'noindex,follow') !== false) === ($sort !== 'hot')
        && strpos($html, '影片&lt;/script&gt;1') !== false && strpos($html, '影片</script>') === false
        && substr_count($html, 'loading="lazy"') === 20 && substr_count($html, 'href="/show/') === 24, '页面信息与转义');
    $hasLd = preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $html, $m);
    tagAssert((bool)$hasLd === ($sort === 'hot'), '排序页结构化数据');
    if ($hasLd) {
        $graph = json_decode($m[1], true, 32, JSON_THROW_ON_ERROR)['@graph'];
        tagAssert(count($graph) === ($first ? 4 : 3) && count($graph[1]['itemListElement']) === 24
            && $graph[1]['itemListElement'][0]['item'] === 'https://www.zglzh.com/show/1.html'
            && (!$first || $graph[3]['mainEntity'][0]['acceptedAnswer']['text'] === $tag['faq'][0]['answer']), 'JSON-LD 内容');
    }
}
foreach (['rss','urlset'] as $mode) {
    $xml = $render('<root>{include file="rss/tag"}</root>', ['tagFeedMode'=>$mode,
        'tagItems'=>[['label'=>'甲 & 乙', 'url'=>'https://www.zglzh.com/tag/abc.html']]]);
    $doc = simplexml_load_string($xml);
    tagAssert($doc && ($mode === 'rss' ? (string)$doc->item->title === '甲 & 乙' : isset($doc->url->loc)), 'XML ' . $mode);
}
echo "70 candidates, rule gates, route compatibility, Conch templates, JSON-LD and XML OK\n";
