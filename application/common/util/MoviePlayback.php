<?php
namespace app\common\util;

/** CLI 和前台按相同规则判断播放地址。保留原始组、集编号，不把源地址传给长尾页。 */
final class MoviePlayback
{
    public static function sources(array $vod, array $players, bool $firstOnly = false, bool $episodes = false): array
    {
        $groups = explode('$$$', $vod['vod_play_url']);
        $sources = [];
        foreach (explode('$$$', $vod['vod_play_from']) as $index => $player) {
            if (empty($players[$player]['status']) || empty($groups[$index])) {
                continue;
            }
            $count = 0;
            $items = [];
            foreach (explode('#', $groups[$index]) as $number => $episode) {
                $parts = explode('$', $episode);
                $url = trim($parts[1] ?? $parts[0]);
                if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http','https'], true)
                    || trim((string)parse_url($url, PHP_URL_PATH), '/') === '' || parse_url($url, PHP_URL_USER) !== null) {
                    continue;
                }
                $host = trim(parse_url($url, PHP_URL_HOST), '[]');
                if (filter_var($host, FILTER_VALIDATE_IP)
                    ? filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
                    : strpos($host, '.') !== false) {
                    if ($count === 0) {
                        $first = $number + 1;
                    }
                    ++$count;
                    // 保留原线路/集号，只给可识别的正片生成选集链接。多源不能相加推算总集数。
                    if ($episodes && isset($parts[1])
                        && preg_match('/^(?:第\s*)?(\d{1,4}|\d{8})\s*(集|话|期)?$/uD', trim($parts[0]), $m)
                        && (int)$m[1] > 0) {
                        $n = (int)$m[1];
                        if (!isset($items[$n])) {
                            $items[$n] = ['nid'=>$number + 1, 'label'=>$n > 9999 ? (string)$n : '第' . $n . ($m[2] ?? '集')];
                        }
                    }
                    if ($firstOnly) {
                        break;
                    }
                }
            }
            if ($count) {
                $line = ['sid'=>$index + 1, 'nid'=>$first, 'count'=>$count,
                    'name'=>trim($players[$player]['show'] ?? '') ?: '线路' . ($index + 1)];
                if ($episodes) {
                    ksort($items);
                    $line['episodes'] = $items;
                }
                $sources[] = $line;
                if ($firstOnly) {
                    break;
                }
            }
        }
        return $sources;
    }
}
