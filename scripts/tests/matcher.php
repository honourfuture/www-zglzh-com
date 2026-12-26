<?php
declare(strict_types=1);

use Zglzh\Metadata\Matcher;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/metadata/Matcher.php';

$checked = 0;
function checkMatch($actual, $expected, string $case): void
{
    global $checked;
    if ($actual !== $expected) {
        throw new RuntimeException($case . ' ' . var_export($actual, true) . ' != ' . var_export($expected, true));
    }
    ++$checked;
}

foreach ([
    ['庆余年第二季 全集（国语版）[HD]', '庆余年', 2],
    ['权力的游戏 第八季 粤语 TC', '权力的游戏', 8],
    ['剧名【第十二季】高清中字', '剧名', 12],
    ['剧名 第 23 季', '剧名', 23],
    ['剧名 s02', '剧名', 2],
    ['剧名 Season 3', '剧名', 3],
    ['剧名第一季第二季', '剧名', -1],
    ['蜘蛛侠2', '蜘蛛侠2', 0],
    ['银翼杀手2049', '银翼杀手2049', 0],
    ['电影 导演剪辑版', '电影 导演剪辑版', 0],
] as [$raw, $clean, $season]) {
    checkMatch(Matcher::cleanTitle($raw), $clean, $raw);
    checkMatch(Matcher::season($raw), $season, $raw);
}

$vod = [
    'vod_name' => '蜘蛛侠：英雄归来 国语HD', 'vod_year' => '2017', 'type_name' => '动作片',
    'parent_name' => '电影', 'vod_actor' => '汤姆·赫兰德，赞达亚', 'vod_douban_id' => '42',
];
$film = [
    'source' => 'tmdb', 'id' => 1, 'media_type' => 'movie', 'title' => '蜘蛛侠:英雄归来',
    'original_title' => 'Spider-Man: Homecoming', 'year' => 2017, 'actors' => ['汤姆 赫兰德', '赞达亚'],
    'genres' => [28],
];
$db = ['source' => 'douban', 'id' => 42] + $film;
$tv = ['media_type' => 'tv'] + $film;
$series = ['vod_name' => '蜘蛛侠英雄归来第二季', 'type_name' => '美剧', 'parent_name' => '电视剧'] + $vod;
foreach ([
    [$vod, [], 'no_candidates'],
    [$vod, [$film], 'matched'],
    [$vod, [['id' => '42wrong'] + $db], 'invalid_identity'],
    [$vod, [['id' => -1] + $film], 'invalid_identity'],
    [['vod_name' => 'Spider-Man: Homecoming'] + $vod, [$film], 'matched'],
    [['vod_name' => '蜘蛛侠：英雄归来2'] + $vod, [$film], 'title_mismatch'],
    [['vod_year' => '2019'] + $vod, [$film], 'year_mismatch'],
    [['vod_year' => '2016'] + $vod, [$film], 'matched'],
    [['vod_actor' => '未知'] + $vod, [$film], 'matched'],
    [['vod_actor' => '其他演员'] + $vod, [$film], 'cast_mismatch'],
    [['vod_actor' => '', 'vod_year' => '2018'] + $vod, [$film], 'insufficient_evidence'],
    [['vod_year' => '0'] + $vod, [$film], 'matched'],
    [['vod_year' => '20xx', 'vod_actor' => '赞达亚'] + $vod, [$film], 'insufficient_evidence'],
    [['vod_year' => '2017年', 'vod_actor' => '赞达亚,赞达亚'] + $vod, [$film], 'insufficient_evidence'],
    [['vod_year' => '0', 'vod_actor' => ''] + $vod, [$db], 'matched'],
    [$vod, [['id' => 43] + $db], 'douban_id_mismatch'],
    [$vod, [['year' => 0] + $film], 'missing_source_year'],
    [$vod, [$film, $film], 'matched'],
    [$vod, [$film, ['id' => 2, 'year' => 2018, 'actors' => ['其他']] + $film], 'ambiguous_versions'],
    [$vod, [$film, ['id' => 2, 'year' => 1990] + $film], 'matched'],
    [$vod, [$tv], 'media_mismatch'],
    [['type_name' => '电影解说'] + $vod, [$film], 'media_mismatch'],
    [$series, [$tv], 'season_mismatch'],
    [$series, [['season' => 1] + $tv], 'season_mismatch'],
    [$series, [['season' => 2] + $tv], 'matched'],
    [['type_name' => '动漫', 'parent_name' => ''] + $vod, [$film], 'genre_mismatch'],
    [['type_name' => '动漫', 'parent_name' => ''] + $vod, [['genres' => [16]] + $tv], 'matched'],
    [['type_name' => '综艺', 'parent_name' => ''] + $vod, [$tv], 'genre_mismatch'],
    [['type_name' => '大陆综艺', 'parent_name' => ''] + $vod, [['genres' => [10764]] + $tv], 'matched'],
] as $index => [$local, $options, $reason]) {
    $result = Matcher::match($local, $options);
    checkMatch($result['reason'], $reason, "case $index");
    checkMatch($result['candidate'] !== null, $reason === 'matched', "case $index");
    checkMatch(count($result['alternatives']), count($options), "case $index");
}
echo "Matcher OK ($checked)\n";
