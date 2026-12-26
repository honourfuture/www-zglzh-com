<?php
namespace app\common\util;

/** CLI 和前台按相同规则判断播放地址。保留原始组、集编号，不把源地址传给长尾页。 */
final class MoviePlayback
{
    public static function sources(array $vod, array $players, bool $firstOnly = false): array
    {
        $groups = explode('$$$', $vod['vod_play_url']);
        $sources = [];
        foreach (explode('$$$', $vod['vod_play_from']) as $index => $player) {
            if (empty($players[$player]['status']) || empty($groups[$index])) {
                continue;
            }
            $count = 0;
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
                    if ($firstOnly) {
                        break;
                    }
                }
            }
            if ($count) {
                $sources[] = ['sid'=>$index + 1, 'nid'=>$first, 'count'=>$count,
                    'name'=>trim($players[$player]['show'] ?? '') ?: '线路' . ($index + 1)];
                if ($firstOnly) {
                    break;
                }
            }
        }
        return $sources;
    }
}
