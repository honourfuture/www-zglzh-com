<?php
declare(strict_types=1);

use Zglzh\Sources\DomainRules;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/sources/DomainRules.php';

function checkDomain($condition, string $case): void
{
    if (!$condition) {
        throw new RuntimeException($case);
    }
}

function rejectDomain(callable $operation, string $case): void
{
    try {
        $operation();
    } catch (RuntimeException $e) {
        return;
    }
    throw new RuntimeException('未拒绝 ' . $case);
}

$play = 'vod_play_url';
$pic = 'vod_pic';
$down = 'vod_down_url';
$rule = [
    'original'=>'p.bvvvvvvv7f.com', 'replacement'=>'p.bfedge7eu261208.com', 'executable'=>true,
    'fields'=>[['table'=>'vod', 'field'=>$play], ['table'=>'vod', 'field'=>'vod_name'], ['table'=>'art', 'field'=>$pic]],
];
$notices = [
    ['time'=>4, 'rules'=>[['executable'=>false, 'replacement'=>'blocked.test'] + $rule]],
    ['time'=>3, 'applied'=>true, 'rules'=>[$rule]],
    ['time'=>1, 'rules'=>[['replacement'=>'expired.test'] + $rule]],
];
$html = '<div class="rep-wrap" data-rep-data="' . htmlspecialchars(json_encode($notices), ENT_QUOTES) . '">';
$bf = new DomainRules(DomainRules::macrep('baofengzy', $html));
checkDomain($bf->all() === [['source'=>'baofengzy', 'field'=>$play, 'from'=>$rule['original'], 'to'=>$rule['replacement']]],
    '暴风须选最新可执行规则并筛选表名及字段');

$notices = [['rules'=>[
    ['original'=>'https://pic.lzzypic.com/', 'replacement'=>'https://viptulz.com/', 'fields'=>[['table'=>'vod','field'=>$pic]]],
    ['original'=>'viptulz.com', 'published_target'=>'img.lzipic.com', 'replacement'=>'p.lzp261224.com',
        'fields'=>[['table'=>'vod','field'=>$pic]]],
    ['original'=>'lzidw.com', 'replacement'=>'lzidw2025.com', 'fields'=>[['table'=>'vod','field'=>$down]]],
]]];
$lz = new DomainRules(DomainRules::macrep('lzizy', "<div data-rep-data='" . json_encode($notices) . "'>"));
checkDomain($lz->replace($pic, 'http://pic.lzzypic.com/a.jpg')['value'] === 'http://p.lzp261224.com/a.jpg',
    '量子兼容完整 URL 和历史中间目标');
checkDomain($lz->replace($down, '电影$https://lzidw.com/a')['value'] === '电影$https://lzidw2025.com/a', '量子下载字段');

$txt = "2026/07/09:原播放域名vod.feifei-video.com更换svip.feifei-play.com请及时更换\r\n"
    . "2026/12/11:原播放域名svip.feifei-play.com更换setup.ffzy-ting.com请及时更换！\r\n"
    . "被替换内容\r\nsvip.feifei-play.com\r\n替换为内容\r\nsetup.ffzy-ting.com\r\n";
$pictures = "2026/11/18:原图地址fffgood.com更换pic.feifeixiang.com\n2026/12/11:原图片地址pic.feifeixiang.com更换web.feifeiacc.vip";
$ff = new DomainRules(array_merge(DomainRules::feifan($play, $txt), DomainRules::feifan($pic, $pictures)));
checkDomain(count($ff->all()) === 4
    && $ff->replace($play, 'https://vod.feifei-video.com/a')['value'] === 'https://setup.ffzy-ting.com/a'
    && $ff->replace($pic, 'https://fffgood.com/a')['value'] === 'https://web.feifeiacc.vip/a',
    '非凡历史记录、旧版措辞和重复教程');
checkDomain(DomainRules::feifan($play, "被替换内容\na.test\n替换为内容\nb.test\n")[0]['to'] === 'b.test', '非凡教程');

$local = DomainRules::fromJson("\xEF\xBB\xBF" . '[
    {"source":"guangsuzy","field":"vod_play_url","from":"A.test","to":"old.test"},
    {"source":"guangsuzy","field":"vod_play_url","from":"a.test","to":"b.test"},
    {"source":"guangsuzy","field":"vod_play_url","from":"b.test","to":"c.test"},
    {"source":"local","field":"vod_pic","from":"a.test","to":"image.test"}
]');
$rules = new DomainRules($local);
$before = '高清$HTTP://A.test:8080/s/a.test?key=secret#2$https://a.test?u=https://a.test$$$$https://b.test/a$m3u8';
$expected = '高清$HTTP://c.test:8080/s/a.test?key=secret#2$https://c.test?u=https://a.test$$$$https://c.test/a$m3u8';
$result = $rules->replace($play, $before);
checkDomain($result['value'] === $expected && $result['hits'] === [
    ['before'=>'HTTP://A.test:8080/s/a.test', 'after'=>'HTTP://c.test:8080/s/a.test', 'count'=>2],
    ['before'=>'https://b.test/a', 'after'=>'https://c.test/a', 'count'=>1],
], '多线路、多集、协议大小写、端口、脱敏样本和单次匹配统计');
checkDomain($rules->replace($play, $expected) === ['value'=>$expected, 'hits'=>[]], '二次替换须零命中');
checkDomain($rules->replace($pic, 'https://a.test/a?u=https://a.test/a')['value'] === 'https://image.test/a?u=https://a.test/a',
    '同域名按字段独立收敛');
checkDomain($rules->replace($play, 'https://a.test$$$http://b.test#无名$https://a.test/中文')['value']
    === 'https://c.test$$$http://c.test#无名$https://c.test/中文', '无路径及中文路径');
$nested = 'http://other.test/a$https://a.test/1#2$http://other.test/?q=$https://b.test/2';
checkDomain($rules->replace($play, $nested . '#3$https://a.test/3')['value'] === $nested . '#3$https://c.test/3',
    '外域路径或参数中的 $ 链接误改，连带影响后续集');
foreach ([
    'https://a.test.evil/s', 'https://sub.a.test/s', 'https://aa.test/s', 'https://a.test-xyz/s',
    'https://a.test@evil.test/', 'https://a.test:8080@evil.test/', 'https://user@a.test/', 'https://a.test:99999/',
    'https://other.test/?next=https://a.test/foo', 'https://other.test/https://a.test/foo', '/upload/a.test/a.png',
    'http://other.test/?next=$https://a.test/foo', 'http://other.test/a$https://a.test/foo',
    'ftp://a.test/', '//a.test/', 'abchttps://a.test/', '提示 https://a.test/', 'a.test',
] as $value) {
    foreach ([$play, $pic] as $field) {
        checkDomain($rules->replace($field, $value) === ['value'=>$value,'hits'=>[]], '误改 ' . $value);
    }
}

$builtin = new DomainRules(DomainRules::builtin());
foreach ([
    'p.bvvvvvvv7f.com'=>'p.bfedge7eu261208.com', 'fengbao12.com'=>'baofeng12.com',
    's1.fengbao9.com'=>'v.baofeng9.com', 'c1.ddbbffcdn.com'=>'c1.bfedge3eu261208.com',
    'p.bvvvvvvvvv1f.com'=>'p.bfedge1eu261208.com', 'v.baofeng10.com'=>'v.fengbao10.com',
    'vip.lz-cdn8.com'=>'lzcdnv8.com', 'vip1.lz-cdn8.com'=>'lzcdnv8.com', 'vip.ffzy-video.com'=>'setup.ffzy-ting.com',
] as $from=>$to) {
    checkDomain($builtin->replace($play, "https://$from/path")['value'] === "https://$to/path", '缺少内置规则 ' . $from);
}
checkDomain($builtin->replace($pic, 'https://img.image8899.net/a')['value'] === 'https://web.feifeiacc.vip/a', '七段封面链');

rejectDomain(fn() => new DomainRules(array_merge($local, [['from'=>'c.test','to'=>'a.test'] + $local[0]])), '循环链');
rejectDomain(fn() => new DomainRules([['from'=>'x.test','to'=>'X.test'] + $local[0]]), '自循环');
rejectDomain(fn() => $rules->replace('vod_content', 'https://a.test'), '非白名单字段');
rejectDomain(fn() => DomainRules::macrep('lzizy', 'data-rep-data="bad"'), '错误 JSON');
rejectDomain(fn() => DomainRules::feifan($play, $pictures), '错误公告类型');
foreach ([['field'=>'vod_name'], ['from'=>'user@a.test'], ['to'=>'x.test/path'], ['to'=>'127.0.0.1'], ['to'=>'bad-.test']] as $bad) {
    rejectDomain(fn() => DomainRules::fromJson(json_encode([$bad + $local[0]])), '错误本地规则');
}
echo "域名公告解析、规则收敛、字段与 URL 边界验证通过\n";
