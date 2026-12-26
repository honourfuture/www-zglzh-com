<?php
namespace Zglzh\Sources;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/SourceClient.php';

final class Collector
{
    public const SOURCES = ['baofengzy','feifanzy','lzizy','guangsuzy'];
    public const PLAYERS = [
        'baofengzy'=>'bfzym3u8', 'feifanzy'=>'ffm3u8', 'lzizy'=>'lzm3u8', 'guangsuzy'=>'gsm3u8',
    ];
    private const API = [
        'baofengzy'=>'https://pbs.bfzyapi.com/api.php/provide/vod/at/json/',
        'feifanzy'=>'http://cj.ffzyapi.com/api.php/provide/vod/from/ffm3u8/at/json/',
        'lzizy'=>'https://cj.lziapi.com/api.php/provide/vod/from/lzm3u8/at/json/',
        'guangsuzy'=>'https://api.guangsuapi.com/api.php/provide/vod/from/gsm3u8/at/json/',
    ];

    private $client;

    public function __construct(SourceClient $client)
    {
        $this->client = $client;
    }

    private static function number($value): bool
    {
        return (is_string($value) || is_int($value)) && ctype_digit((string)$value);
    }

    public static function playUrl(array $row, string $player): string
    {
        if (!empty($row['dl'])) {
            $url = $row['dl'][$player] ?? '';
        } else {
            if (!is_string($row['vod_play_from'] ?? null) || !is_string($row['vod_play_url'] ?? null)) {
                return '';
            }
            $groups = explode('$$$', $row['vod_play_from']);
            $index = array_search($player, $groups, true);
            $urls = explode('$$$', $row['vod_play_url']);
            if ($index === false || count($groups) !== count($urls)) {
                return '';
            }
            $url = $urls[$index];
        }
        // 不能让错位分组、空集或异常协议覆盖一条已有的完整线路。
        if (!is_string($url) || strpos($url, '$$$') !== false) {
            return '';
        }
        $episodes = explode('#', rtrim(trim($url), '#'));
        foreach ($episodes as $index=>$episode) {
            // 光速部分长剧的集名后带制表符。只清理集名和首尾空白，不改签名 URL。
            if (!preg_match('~^(?:([^$<>"\'\\\\]*)\$)?\s*(https?://[a-z0-9.-]+(?::\d{1,5})?/[^<>"\'\\\\\x00-\x20\x7f]+)$~iD', trim($episode), $matches)
                || preg_match('~[\x{10000}-\x{10ffff}]~u', $matches[2])) {
                return '';
            }
            $label = trim(preg_replace('~[\x00-\x1f\x7f\x{10000}-\x{10ffff}]+~u', ' ', $matches[1]));
            $episodes[$index] = ($label === '' ? '' : $label . '$') . $matches[2];
        }
        return implode('#', $episodes);
    }

    /** 不能把 WAF 的 HTTP 200、错误播放器、重复页或中间空页当作成功。 */
    private static function decode(string $body, int $page, string $player, array $seen): ?array
    {
        $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !in_array($data['code'] ?? null, [1,'1'], true) || !is_array($data['list'] ?? null)) {
            return null;
        }
        foreach (['page','pagecount','total'] as $key) {
            if (!self::number($data[$key] ?? null)) {
                return null;
            }
            $data[$key] = (int)$data[$key];
        }
        if ($data['page'] !== $page || $data['pagecount'] > 2000) {
            return null;
        }
        if (!$data['list']) {
            // 允许首屏零更新，也允许滚动窗口内最后一页在请求前已过期。
            return ($data['total'] === 0 && $data['pagecount'] <= 1)
                || ($page > 1 && $data['pagecount'] > 0 && $page > $data['pagecount']) ? $data : null;
        }
        if ($data['total'] < count($data['list']) || $data['pagecount'] < $page || $data['pagecount'] > $data['total']) {
            return null;
        }
        $playable = false;
        foreach ($data['list'] as $row) {
            if (!is_array($row) || !self::number($row['vod_id'] ?? null) || !self::number($row['type_id'] ?? null)
                || !is_string($row['vod_name'] ?? null)) {
                return null;
            }
            $playable = $playable || self::playUrl($row, $player) !== '';
        }
        $data['signature'] = sha1(implode(',', array_column($data['list'], 'vod_id')));
        return $playable && !isset($seen[$data['signature']]) ? $data : null;
    }

    public function run(array $sources, int $hours, bool $checkOnly, callable $bindings, callable $import = null): array
    {
        if (!$sources || array_diff($sources, self::SOURCES) || (!$checkOnly && ($hours < 1 || !$import))) {
            throw new RuntimeException('采集站点、时间窗口或入库参数无效');
        }
        $summary = ['sources'=>[], 'errors'=>0];
        $hours = $checkOnly ? 24 : $hours;
        foreach (array_unique($sources) as $source) {
            $start = microtime(true);
            $attempts = $this->client->attempts;
            $result = ['ok'=>false, 'hours'=>$hours, 'total'=>null, 'pages'=>0, 'rows'=>0,
                'movie_bindings'=>[], 'stats'=>[]];
            $stage = 'bindings';
            $page = 1;
            try {
                try {
                    $result['movie_bindings'] = $bindings($source);
                } catch (Throwable $e) {
                    if (!$checkOnly) {
                        throw $e;
                    }
                }
                if (!$result['movie_bindings'] && !$checkOnly) {
                    throw new RuntimeException('电影绑定无效');
                }
                $seen = [];
                do {
                    $stage = 'fetch';
                    $url = self::API[$source] . '?' . http_build_query(['ac'=>'videolist', 'pg'=>$page, 'h'=>$hours]);
                    $before = $this->client->attempts;
                    try {
                        $data = $this->client->api($source, $url, static function ($body) use ($page, $source, $seen) {
                            return self::decode($body, $page, self::PLAYERS[$source], $seen);
                        });
                    } finally {
                        // 即使备用成功，巡检也能看到主站超时和失败次数。
                        if ($this->client->attempts > $before) {
                            foreach ($this->client->lastFailures as $failure) {
                                $result['network_failures'][$failure] = ($result['network_failures'][$failure] ?? 0) + 1;
                            }
                        }
                    }
                    if ($page === 1) {
                        $result['total'] = $data['total'];
                        $result['pagecount'] = $data['pagecount'];
                    }
                    ++$result['pages'];
                    $result['rows'] += count($data['list']);
                    if ($checkOnly || !$data['list']) {
                        break;
                    }
                    $seen[$data['signature']] = true;
                    $stage = 'import';
                    foreach ($import($source, $data['list']) as $key=>$count) {
                        $result['stats'][$key] = ($result['stats'][$key] ?? 0) + $count;
                    }
                    // 以首屏页数为上限，避免持续更新的上游把一次补采拖成无限循环。
                    ++$page;
                } while ($page <= min($result['pagecount'], $data['pagecount']));
                $stage = 'bindings';
                if (!$result['movie_bindings']) {
                    throw new RuntimeException('电影绑定无效');
                }
                $result['ok'] = true;
            } catch (Throwable $e) {
                ++$summary['errors'];
                $result['stage'] = $stage;
                $result['failed_page'] = $page;
                // 入库异常可能包含原始 SQL、片名或 URL，禁止原样写入采集日志。
                $errors = ['fetch'=>'采集请求异常', 'bindings'=>'电影分类绑定或播放器配置异常', 'import'=>'采集入库异常'];
                $result['error'] = $stage === 'fetch' && $e instanceof RuntimeException ? $e->getMessage() : $errors[$stage];
            }
            $result['attempts'] = $this->client->attempts - $attempts;
            $result['host'] = $result['attempts'] ? $this->client->lastHost : null;
            $result['elapsed_ms'] = (int)round((microtime(true) - $start) * 1000);
            $summary['sources'][$source] = $result;
        }
        return $summary;
    }
}
