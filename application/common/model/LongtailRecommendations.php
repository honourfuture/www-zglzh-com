<?php
namespace app\common\model;

use app\common\util\MoviePlayback;
use think\Db;

class LongtailRecommendations extends Base
{
    protected $name = 'vod';

    private const CHANNELS = [1=>'电影', 2=>'电视剧', 3=>'综艺', 4=>'动漫'];

    // 旧电影库可指定非标准根。扩展类别只认已核验的编号和名称。
    private static function channels(array $types, int $typeId): array
    {
        $root = VodLongtail::root($types, $typeId);
        $old = (string)getenv('LONGTAIL_MOVIE_TYPE_ID');
        $name = $types[$root]['type_name'] ?? '';
        if (!$root || (($old !== '' ? (int)$old !== $root : strpos($name, '电影') === false)
            && (self::CHANNELS[$root] ?? '') !== $name)) {
            return [];
        }
        $result = [];
        foreach (VodLongtail::playableTypes($types) as $id=>$type) {
            $other = VodLongtail::root($types, $id);
            if ($other === $root || (isset(self::CHANNELS[$other]) && $types[$other]['type_name'] === self::CHANNELS[$other])) {
                $result[$id] = $type + ['channel'=>$types[$other]['type_name'], 'cross'=>$other !== $root];
            }
        }
        return $result;
    }

    private static function tokens(string $text): array
    {
        $text = preg_replace('/\bN\/A\b/iu', '', strip_tags($text));
        $parts = preg_split('/[,，、;；\/／|]+/u', $text);
        return array_values(array_diff(array_map('trim', $parts),
            ['', '0', '无', '未知', '暂无', '内详', '不详', '待定', '佚名', 'null', 'unknown']));
    }

    private static function titleKey(string $name): string
    {
        $name = mb_convert_kana(strip_tags($name), 'as', 'UTF-8');
        $name = preg_replace('/(?:[\s(【]*(?:国语|粤语|中文字幕|中英双字|(?<![a-z])HD)版?[】)\s]*)+$/iu', '', $name);
        return mb_strtolower(preg_replace('/[\s\p{Z}\p{P}]+/u', '', $name), 'UTF-8');
    }

    // 分别按现有索引等值或前缀召回少量 ID，不做 %演员% 扫描。多值字段在评分时复核完整词。
    private static function candidates(array $filters, array $types, int $exclude): array
    {
        $ids = [];
        foreach ($filters as $field => $value) {
            if (!$value) {
                continue;
            }
            $query = Db::name('Vod')->where('vod_status', 1);
            if ($field !== 'type_id') {
                $query->where('type_id', 'in', $types);
            }
            if (in_array($field, ['vod_actor', 'vod_director', 'vod_class'], true)) {
                $query->where($field, 'like', addcslashes($value, '%_\\') . '%');
            } else {
                $query->where($field, '=', $value);
            }
            $ids = array_merge($ids, $query->limit(48)->column('vod_id'));
        }
        $query = Db::name('Vod')->alias('v')->field('v.vod_id,v.vod_en,v.vod_time,v.type_id,v.vod_name,v.vod_pic,'
            . 'v.vod_year,v.vod_class,v.vod_area,v.vod_actor,v.vod_director,v.vod_remarks,v.vod_state,v.vod_douban_score');
        if (Vod::hasSignals()) {
            foreach (['rank_week', 'rank_popular'] as $field) {
                $ids = array_merge($ids, Db::name('VodSignal')->where($field, '>', 0)
                    ->order($field, 'desc')->limit(48)->column('signal_vod_id'));
            }
            $query->join('__VOD_SIGNAL__ s', 's.signal_vod_id=v.vod_id', 'LEFT')
                ->field('s.tmdb_score,s.rank_week,s.rank_popular');
        }
        $ids = array_diff(array_unique($ids), [$exclude]);
        if (!$ids) {
            return [];
        }
        return Vod::withPublicScores($query->where('v.vod_id', 'in', $ids)->where('v.type_id', 'in', $types)
            ->where('v.vod_status', 1)->where('v.vod_lock', 0)->where('v.vod_copyright', 0)
            ->where('v.vod_points', 0)->where('v.vod_points_play', 0)
            ->where('v.vod_jumpurl', '')->where('v.vod_pwd', '')->where('v.vod_pwd_play', '')
            ->where('v.vod_play_from', '<>', '')->where('v.vod_play_url', '<>', '')->select());
    }

    public function findRelated(array $vod, array $term): array
    {
        $typeId = (int)$vod['type_id'];
        $types = self::channels(model('Type')->getCache('type_list') ?: [], $typeId);
        $players = config('vodplayer');
        if (!isset($types[$typeId]) || !$players) {
            return [];
        }
        $cast = array_slice(self::tokens($vod['vod_actor'] ?? ''), 0, 3);
        $directors = self::tokens($vod['vod_director'] ?? '');
        $genres = self::tokens($vod['vod_class'] ?? '');
        $areas = self::tokens($vod['vod_area'] ?? '');
        $year = preg_match('/^\d{4}$/D', $vod['vod_year'] ?? '') && $vod['vod_year'] >= 1888 && $vod['vod_year'] <= date('Y')
            ? $vod['vod_year'] : '';
        $keyword = $term['keyword'];
        $castFocus = preg_match('/演员|主演/u', $keyword);
        $directorFocus = preg_match('/执导|导演/u', $keyword);
        $genreFocus = preg_match('/^类似|同类型|什么类型|剧情/u', $keyword);
        $periodFocus = ($term['intent'] === 'combo' && !$castFocus && !$directorFocus) || strpos($keyword, '上映') !== false;
        $rows = self::candidates([
            'type_id' => $typeId, 'vod_year' => $year, 'vod_area' => $areas[0] ?? '',
            'vod_class' => $genres[0] ?? '', 'vod_actor' => $cast[0] ?? '',
            'vod_director' => $directorFocus ? ($directors[0] ?? '') : '',
        ], array_keys($types), (int)$vod['vod_id']);

        $ranked = [];
        foreach ($rows as $row) {
            if (preg_match('/预告|花絮|抢先看|即将上映|暂无资源/u', $row['vod_remarks'] . $row['vod_state'])) {
                continue;
            }
            $facts = [];
            $actor = array_intersect($cast, self::tokens($row['vod_actor']));
            $director = array_intersect($directors, self::tokens($row['vod_director']));
            $genre = array_intersect($genres, self::tokens($row['vod_class']));
            $area = array_intersect($areas, self::tokens($row['vod_area']));
            $target = $types[$row['type_id']];
            $channel = $target['channel'];
            if ($target['cross'] && !$actor && !$director && !$genre) {
                continue;
            }
            if ($actor) {
                $facts[reset($actor) . (in_array($channel, ['综艺','动漫'], true) ? '也在演职表中' : '也有出演')] = $castFocus ? 100 : 36;
            }
            if ($director) {
                $facts[reset($director) . '执导'] = $directorFocus ? 100 : 28;
            }
            if ($genre) {
                $facts['同为' . preg_replace('/片$/u', '', reset($genre)) . '题材'] = $genreFocus ? 100 : 30;
            } elseif ($typeId === (int)$row['type_id'] && $types[$typeId]['type_pid']) {
                $facts['同属' . $types[$typeId]['type_name']] = $genreFocus ? 54 : 21;
            }
            if ($area && !$target['cross']) {
                $facts['同为' . reset($area) . $channel] = $periodFocus ? 30 : 9;
            }
            if ($year && $row['vod_year'] == $year && !$target['cross']) {
                $facts['同为' . $year . '年' . $channel] = $periodFocus ? 42 : 12;
            }
            $heat = max((int)($row['rank_week'] ?? 0), (int)($row['rank_popular'] ?? 0));
            if ($heat > 0) {
                $facts[!empty($row['rank_week']) ? '本周热榜' : '人气榜' . $channel] =
                    ($term['intent'] === 'watch' ? 65 : 12) + min(12, (int)log($heat, 2));
            }
            if (!$facts) {
                continue;
            }
            arsort($facts);
            $row['reason'] = key($facts);
            $weight = array_sum($facts);
            if ($target['cross']) {
                $row['reason'] = $channel . ' · ' . $row['reason'];
                $weight = min(25, $weight);
            }
            if (strpos($keyword, '评分') !== false) {
                $weight += 5 * $row['display_score'];
            }
            // 仅在同分时用词条打散，不让多种意图的页面总是出现同一批卡片。
            $key = crc32(($term['slug'] ?? $keyword) . '/' . $row['vod_id']);
            $ranked[$row['vod_id']] = ['weight' => $weight, 'tie' => $key, 'row' => $row];
        }
        if (!$ranked) {
            return [];
        }
        uasort($ranked, static function ($a, $b) {
            return $b['weight'] <=> $a['weight'] ?: $a['tie'] <=> $b['tie'];
        });

        // 大字段只为排名靠前的候选批量读取，播放串不进入视图。
        $shortlist = array_slice(array_keys($ranked), 0, 32);
        $streams = Db::name('Vod')->where('vod_id', 'in', $shortlist)
            ->column('vod_play_from,vod_play_url', 'vod_id');
        $result = [];
        $crossCount = 0;
        $names = [self::titleKey($vod['vod_name']) => true];
        foreach ($shortlist as $id) {
            $row = $ranked[$id]['row'];
            $name = self::titleKey($row['vod_name']);
            if (!$name || isset($names[$name]) || empty($streams[$id]) || !MoviePlayback::sources($streams[$id], $players, true)) {
                continue;
            }
            if ($types[$row['type_id']]['cross'] && ++$crossCount > 2) {
                continue;
            }
            $names[$name] = true;
            $row['type'] = $types[$row['type_id']];
            $row['type_1'] = $types[$row['type']['type_pid']] ?? ['type_id' => 0, 'type_en' => ''];
            $row['url'] = mac_url_vod_detail($row);
            $result[] = $row;
            if (count($result) === 12) {
                break;
            }
        }
        return $result;
    }
}
