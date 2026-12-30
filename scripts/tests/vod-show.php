<?php
// 真实控制器、海螺筛选页、卡片与两套翻页组件。共用前台临时表和隔离模板目录。
use app\index\controller\Vod;
use think\Cache;
use think\Db;
use think\Request;
use think\exception\HttpException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/fixtures/video-web.php';
putenv('SEO_VIDEO_LANDING=0');
$GLOBALS['config']['app']['cache_page'] = 0;
$GLOBALS['config']['app']['cache_core'] = 0;
$GLOBALS['config']['app']['show'] = 1;
$GLOBALS['config']['app']['show_verify'] = 0;
$GLOBALS['config']['app']['ajax_page'] = 1;
$guest[1]['group_popedom'][20][1] = 1;
$types[20]['type_tpl_list'] = '';
Cache::set('test_group_list', $guest);
Cache::set('test_type_list', $types);

mkdir(RUNTIME_PATH . 'vod', 0700);
foreach (['page','page-sm','vod-item'] as $widget) {
    copy($base . "widget/$widget.html", RUNTIME_PATH . "module/$widget.html");
}
$tpl = file_get_contents($base . 'vod/show.html');
$tpl = preg_replace('~\{include file="(?:public/[^"]+|ads/[^"]+|module/filter)"\}~', '', $tpl);
$tpl = str_replace('file="widget/', 'file="module/', $tpl);
$theme = ['svideo'=>['id'=>'9'], 'cover'=>['wide'=>'','tag'=>1,'score'=>'20'], 'vod'=>['url'=>0]];
file_put_contents(RUNTIME_PATH . 'vod/show.html', '{php}$conch = ' . var_export(['theme'=>$theme], true) . ';{/php}' . $tpl);

// 分类 20 共 3601 条，482 属于另一分类。第 100 页依然应完整显示 36 张卡片。
foreach (array_chunk(range(483, 3602), 100) as $chunk) {
    $rows = [];
    foreach ($chunk as $id) {
        $rows[] = ['vod_id'=>$id, 'vod_name'=>"影片$id"] + $movies[0];
    }
    Db::name('Vod')->insertAll($rows);
}
Db::execute("UPDATE $vod SET vod_time=vod_id, vod_hits=vod_id, vod_lang='国语', vod_letter='A'");
$show = static function (int $page, array $filters = [], string $action = 'show') {
    $_REQUEST = ['id'=>'c20', 'page'=>$page] + $filters;
    Request::create('https://www.zglzh.com/vodshow/c20.html')->module('index')->controller('Vod')->action($action);
    return (new Vod())->$action();
};
$cards = static function (string $html): array {
    preg_match_all('~<a class="hl-item-thumb hl-lazy"[^>]*href="/show/(\d+)\.html"~', $html, $matches);
    return array_map('intval', $matches[1]);
};
$filters = ['area'=>'中国香港', 'lang'=>'国语', 'year'=>'2025', 'letter'=>'A', 'by'=>'hits'];
$ids = [];
for ($i = 1; $i <= 100; ++$i) {
    $html = $show($i, $filters);
    $pageIds = $cards($html);
    webCheck(count($pageIds) === 36 && substr_count($html, "$i&nbsp;/&nbsp;100") === 2
        && strpos($html, "html('3601')") !== false, "第 $i 页卡片数量、总数或翻页组件错误");
    $ids = array_merge($ids, $pageIds);
}
webCheck($ids === array_merge(range(3602,483), range(481,2)), '分页有遗漏、重复或跨分类混入');
webCheck(strpos($html, '---101---') === false && strpos($html, 'PAGELINK') === false
    && substr_count($html, '---100---2025.html" class="hl-disad"') >= 2, '末页仍生成越界翻页链接');
$before = Db::$queryTimes;
webCheck($show(100, $filters) === $html && Db::$queryTimes === $before, '关闭整页和核心缓存时列表缓存未命中');
webCheck($cards($show(1)) === range(3602,3567) && $cards($show(1, ['by'=>'score'])) === range(3602,3567),
    '默认时间排序或同分排序错误');
$empty = $show(1, ['year'=>'1991']);
webCheck(!$cards($empty) && strpos($empty, '暂无数据') !== false, '空筛选误回退到全分类列表');
foreach (['show','ajax_show'] as $action) {
    $before = Db::$queryTimes;
    try {
        $show(101, $filters, $action);
        throw new RuntimeException("$action 超过 100 页未拦截");
    } catch (HttpException $e) {
        webCheck($e->getStatusCode() === 404 && Db::$queryTimes === $before, "$action 越界应在发出影片查询前返回 404");
    }
}

// 包含非 ASCII 分隔符、大小写相近的演员串，及不能作为完整成员匹配的子串。
$_REQUEST = [];
foreach ([1=>'Ann Lee', 2=>'甲,Ann Lee', 3=>'甲， Ann Lee　、乙', 4=>'乙/Ann Lee|丙',
    5=>'ann lee', 6=>'Ann Leex', 7=>'XAnn Lee', 8=>'Ann  Lee', 9=>'Ann Lee ', 482=>'Ann Lee'] as $id=>$name) {
    Db::name('Vod')->where('vod_id', $id)->update(['vod_actor'=>$name]);
}
Db::connect()->setConfig('debug', true);
$scans = 0;
Db::listen(static function ($sql) use (&$scans) {
    if (stripos($sql, 'LOCATE(') !== false) {
        ++$scans;
    }
});
$actor = static function (array $params): array {
    $result = model('Vod')->listCacheData($params + ['actorexact'=>'Ann Lee','by'=>'id','order'=>'asc','num'=>20]);
    return array_map('intval', array_column($result['list'], 'vod_id'));
};
webCheck($actor(['type'=>20]) === [1,2,3,4,9] && $scans === 1, '精确演员匹配或首查次数错误');
webCheck($actor(['type'=>21]) === [482] && $actor(['ids'=>'2,3,6']) === [2,3]
    && $actor(['type'=>20,'not'=>'1,4']) === [2,3,9] && $scans === 1, '演员 ID 缓存未跨筛选复用或交集错误');
webCheck($actor(['actorexact'=>'ann lee']) === [5] && $actor(['actorexact'=>'Ann  Lee']) === [8]
    && !$actor(['actorexact'=>'Ann Lee,甲']), '大小写、内部空格或非法演员名匹配错误');
$params = ['by'=>'rnd', 'type'=>20, 'num'=>12, 'not'=>'1,2'];
$random = model('Vod')->listCacheData($params)['list'];
$before = Db::$queryTimes;
$picked = array_column($random, 'vod_id');
webCheck(count(array_unique($picked)) === 12 && !array_intersect([1,2,482], $picked)
    && $random === model('Vod')->listCacheData($params)['list'] && Db::$queryTimes === $before,
    '随机侧栏应保持筛选和排除条件，并在缓存期内复用候选');
echo "PASS  Conch show 100 pages, 3600 ordered cards, page 101 blocked, case-sensitive actor filter reuse\n";
