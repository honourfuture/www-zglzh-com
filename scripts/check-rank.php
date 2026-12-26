<?php
// 在有影视数据、启用海螺主题和伪静态的本地测试站运行。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!isset($argv[1]) || !preg_match('~^http://127\.0\.0\.1(:\d+)?$~D', $argv[1])) {
    fwrite(STDERR, "用法：php scripts/check-rank.php http://127.0.0.1:8080\n");
    exit(2);
}

function checkRankPage($origin, $path, $selected)
{
    $context = stream_context_create(['http' => ['user_agent' => 'RankCheck/1.0', 'follow_location' => 0, 'timeout' => 10]]);
    $html = file_get_contents($origin . $path, false, $context);
    if (!$html || !preg_match('~^HTTP/\S+ 200 ~', $http_response_header[0])
        || substr_count($html, '<ul class="hl-rank-list ') !== 1
        || !preg_match('~>Top(\d+)~', $html, $top)
        || !preg_match('~class="hl-tabs-btn hl-slide-swiper active" href="([^"]+)"~', $html, $active)
        || $active[1] !== $selected
        || strpos($html, 'rel="canonical" href="https://www.zglzh.com' . $selected . '"') === false) {
        throw new RuntimeException($path . ' 未正确渲染唯一榜单、选中分类或规范网址');
    }

    preg_match_all('~class="hl-item-hits">\s*<span[^>]*>(\d+)</span>~', $html, $hits);
    $sorted = $hits[1];
    rsort($sorted, SORT_NUMERIC);
    $empty = strpos($html, 'class="hl-rank-empty ') !== false;
    if ($empty !== empty($sorted) || count($sorted) > $top[1] || $sorted !== $hits[1]
        || count($sorted) !== substr_count($html, 'class="hl-item-num"')) {
        throw new RuntimeException($path . ' 榜单条数或人气排序不正确');
    }
    printf("%s  %d 条  %d B\n", $path, count($sorted), strlen($html));
    return $html;
}

foreach (['rank', 'rankmonth', 'rankweek'] as $page) {
    $path = '/label/' . $page . '.html';
    $html = checkRankPage($argv[1], $path, $path);
    if (!preg_match('~href="(' . preg_quote($path, '~') . '\?tid=\d+)"~', $html, $category)) {
        throw new RuntimeException($path . ' 缺少可访问的分类链接');
    }
    checkRankPage($argv[1], $category[1] . '&utm_source=check', $category[1]);
    checkRankPage($argv[1], $path . '?tid=-1', $path);
    checkRankPage($argv[1], $path, $path);
}
