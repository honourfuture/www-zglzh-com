<?php
namespace app\common\util;

use app\common\model\VodLongtail;

/** 输入已由离线批次校验。只认结构化资料，条件之间取交集，同一组候选值取并集。 */
final class VideoTagRules
{
    public const FIELDS = [
        'genre_any'=>'vod_class', 'area_any'=>'vod_area',
        'actor_any'=>'vod_actor', 'director_any'=>'vod_director',
    ];

    public static function roots(array $types, ?array $guest): array
    {
        $result = [];
        foreach (VodLongtail::filterPublicTypes($types, $guest) as $type) {
            $id = (int)$type['type_id'];
            if ($guest !== null && empty($guest['group_popedom'][$id][3])) {
                continue;
            }
            $cursor = $id;
            $seen = [];
            while (isset($types[$cursor]) && !isset($seen[$cursor])) {
                $node = $types[$cursor];
                if ((int)$node['type_status'] !== 1 || (int)$node['type_mid'] !== 1
                    || preg_match('/预告|解说|花絮|剪辑/u', $node['type_name'])) {
                    break;
                }
                $seen[$cursor] = true;
                if (!(int)$node['type_pid']) {
                    if (in_array($cursor, [1, 2, 3, 4], true)) {
                        $result[$id] = $cursor;
                    }
                    break;
                }
                $cursor = (int)$node['type_pid'];
            }
        }
        return $result;
    }

    public static function eligible(array $v, int $now): bool
    {
        if ((int)$v['vod_status'] !== 1 || !VodLongtail::canPublish($v)
            || $v['vod_points'] || $v['vod_points_play'] || trim($v['vod_name']) === ''
            || preg_match('/预告|花絮|抢先看|即将上映|暂无资源/u', $v['vod_remarks'] . $v['vod_state'])
            || preg_match('/(?:预告片|电影解说|幕后花絮)[】）\]]?$/u', trim($v['vod_name']))) {
            return false;
        }
        if (preg_match('/^\d{4}$/D', $v['vod_year']) && (int)$v['vod_year'] > (int)date('Y', $now)) {
            return false;
        }
        if (preg_match('~^(\d{4})[-./年](\d{1,2})[-./月](\d{1,2})(?!\d)~u', trim($v['vod_pubdate']), $d)
            && checkdate((int)$d[2], (int)$d[3], (int)$d[1])
            && mktime(0, 0, 0, (int)$d[2], (int)$d[3], (int)$d[1]) > $now) {
            return false;
        }
        return true;
    }

    public static function tokens(array $v): array
    {
        $out = [];
        foreach (self::FIELDS as $key=>$column) {
            $out[$key] = array_map('trim', preg_split('~[,，、;；/／|]+~u', (string)$v[$column], -1, PREG_SPLIT_NO_EMPTY));
        }
        return $out;
    }

    public static function matches(array $r, array $v, array $tokens, int $now): bool
    {
        if (isset($r['year_min']) || isset($r['year_max'])) {
            if (!preg_match('/^\d{4}$/D', $v['vod_year']) || (int)$v['vod_year'] < ($r['year_min'] ?? 1888)
                || (int)$v['vod_year'] > ($r['year_max'] ?? (int)date('Y', $now))) {
                return false;
            }
        }
        if (isset($r['score_min']) && (empty($v['score_source']) || (float)$v['display_score'] < $r['score_min'])) {
            return false;
        }
        foreach (self::FIELDS as $key=>$unused) {
            if (isset($r[$key]) && !array_intersect($tokens[$key], $r[$key])) {
                return false;
            }
        }
        if (isset($r['name_contains_any'])) {
            $found = false;
            foreach ($r['name_contains_any'] as $word) {
                if (mb_strpos($v['vod_name'], $word, 0, 'UTF-8') !== false) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }
        if (!empty($r['ongoing'])) {
            $remarks = trim($v['vod_remarks']);
            if ($v['vod_isend'] || $v['vod_time'] < $now - 14 * 86400 || $v['vod_time'] > $now
                || preg_match('/完结|收官|全集|大结局|全\d+集/u', $remarks . $v['vod_state'])
                || !preg_match('/^(?:更新至|更新到|第)\s*第?(\d+)\s*[集话期]$/uD', $remarks, $m)
                || (int)$m[1] <= 0 || (int)$v['vod_total'] <= (int)$m[1]) {
                return false;
            }
        }
        if (isset($r['hot_days'])) {
            $week = $r['hot_days'] === 7;
            $hits = (int)$v[$week ? 'vod_hits_week' : 'vod_hits_month'];
            $start = $week ? strtotime('-' . date('w', $now) . ' days', strtotime('today', $now))
                : strtotime(date('Y-m-01', $now));
            if ($hits <= 0 || $hits > (int)$v['vod_hits'] || $v['vod_time_hits'] < $start || $v['vod_time_hits'] > $now) {
                return false;
            }
        }
        return true;
    }
}
