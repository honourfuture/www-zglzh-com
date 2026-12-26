<?php
namespace Zglzh\Metadata;

use app\common\model\Vod;
use app\common\util\MoviePlayback;
use app\common\util\VideoTagRules;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__ . '/MovieKeywords.php';

final class TagCandidates
{
    // 预检使用固定字段和 Schema 中的长度边界。正式导入前另跑完整 Draft 2020-12 校验。
    public static function read(array $paths): array
    {
        $schema = json_decode(file_get_contents(dirname(__DIR__, 2) . '/docs/seo-video-landing/tags.schema.json'), true, 32, JSON_THROW_ON_ERROR);
        $defs = $schema['$defs'];
        $columns = $defs['tag']['properties'];
        $tags = $names = [];
        foreach ($paths as $file) {
            if (strpos($file, '://') !== false || !stream_is_local($file) || !is_file($file) || filesize($file) > 2097152) {
                throw new InvalidArgumentException('只接受 2 MiB 以内的本地 JSON 文件');
            }
            $batch = json_decode(file_get_contents($file), false, 24, JSON_THROW_ON_ERROR);
            if (!is_array($batch) || !$batch || count($tags) + count($batch) > 100) {
                throw new InvalidArgumentException('批次必须为非空数组，一次最多 100 条');
            }
            foreach ($batch as $i=>$obj) {
                $where = basename($file) . '[' . $i . ']';
                $tag = (array)$obj;
                if (!is_object($obj) || array_diff_key($columns, $tag) || array_diff_key($tag, $columns)
                    || !is_object($tag['match_rules'])) {
                    throw new InvalidArgumentException("$where 字段不正确");
                }
                $slug = $tag['slug'];
                $category = $tag['category_id'];
                if (!is_string($slug) || !preg_match('/^[a-z][a-z0-9]*(?:-[a-z][a-z0-9]*)*$/D', $slug)
                    || strlen($slug) < 3 || strlen($slug) > 64 || isset($tags[$slug])
                    || in_array($slug, $columns['slug']['not']['enum'], true)
                    || !in_array($category, [0,1,2,3,4], true)
                    || !is_int($tag['priority']) || $tag['priority'] < 1 || $tag['priority'] > 100) {
                    throw new InvalidArgumentException("$where 路径重复或元数据非法");
                }
                foreach (['tag_name','seo_title','seo_description','intro'] as $field) {
                    self::text($tag[$field], $columns[$field], "$slug $field");
                }
                foreach (['aliases','seo_keywords'] as $field) {
                    self::terms($tag[$field], $columns[$field], "$slug $field");
                }
                foreach (array_merge([$tag['tag_name']], $tag['aliases']) as $word) {
                    $key = MovieKeywords::key($word);
                    if (isset($names[$key])) {
                        throw new InvalidArgumentException("$slug 与 {$names[$key]} 名称或别名冲突 $word");
                    }
                    $names[$key] = $slug;
                }
                if (preg_match_all('/\p{Han}/u', $tag['intro']) < 150 || !is_array($tag['faq'])
                    || count($tag['faq']) < 2 || count($tag['faq']) > 3) {
                    throw new InvalidArgumentException("$slug 导语或问答数量错误");
                }
                $questions = [];
                foreach ($tag['faq'] as $k=>$qa) {
                    $fields = $columns['faq']['items']['properties'];
                    if (!is_object($qa) || count((array)$qa) !== 2) {
                        throw new InvalidArgumentException("$slug 问答字段不完整");
                    }
                    foreach ($fields as $field=>$spec) {
                        self::text($qa->$field ?? null, $spec, "$slug $field");
                    }
                    $question = MovieKeywords::key($qa->question);
                    if (isset($questions[$question])) {
                        throw new InvalidArgumentException("$slug 重复提问");
                    }
                    $questions[$question] = true;
                    $tag['faq'][$k] = (array)$qa;
                }
                $rules = (array)$tag['match_rules'];
                $roots = $rules['roots'] ?? [];
                if (!$rules || array_diff_key($rules, $defs['rules']['properties'])
                    || ($category === 0) !== array_key_exists('roots', $rules)
                    || ($category === 0 && (!is_array($roots) || count($roots) < 2 || count($rules) < 2
                        || array_filter($roots, static function ($n) { return !in_array($n, [1,2,3,4], true); })
                        || count(array_unique($roots)) !== count($roots)))) {
                    throw new InvalidArgumentException("$slug 分类或规则错误");
                }
                foreach ($rules as $key=>$value) {
                    if (in_array($key, ['year_min','year_max'], true)) {
                        if (!is_int($value) || $value < 1888 || $value > (int)date('Y')) {
                            throw new InvalidArgumentException("$slug 年份非法或尚未到来");
                        }
                    } elseif (substr($key, -4) === '_any') {
                        self::terms($value, $defs['terms'], "$slug $key");
                    } elseif (($key === 'ongoing' && $value !== true)
                        || ($key === 'hot_days' && !in_array($value, [7,30], true))
                        || ($key === 'score_min' && ((!is_float($value) && !is_int($value)) || $value < 7 || $value > 10))) {
                        throw new InvalidArgumentException("$slug $key 条件非法");
                    }
                }
                if (($rules['year_min'] ?? 1888) > ($rules['year_max'] ?? (int)date('Y'))) {
                    throw new InvalidArgumentException("$slug 年份倒置");
                }
                $tag['match_rules'] = $rules;
                $tags[$slug] = $tag;
            }
        }
        return $tags;
    }

    private static function text($value, array $spec, string $field): void
    {
        if (!is_string($value) || trim($value) !== $value || mb_strlen($value, 'UTF-8') < $spec['minLength']
            || mb_strlen($value, 'UTF-8') > $spec['maxLength'] || preg_match('/[<>{}\p{C}]/u', $value)
            || ($key = MovieKeywords::key($value)) === '' || MovieKeywords::blocked($key)
            || preg_match('/免费|未删减|完整版|全集无删|全网首发|永久有效|独家首播/u', $key)) {
            throw new InvalidArgumentException("$field 文案不符合长度或安全约束");
        }
    }

    private static function terms($values, array $spec, string $field): void
    {
        if (!is_array($values) || count($values) < $spec['minItems'] || count($values) > $spec['maxItems']) {
            throw new InvalidArgumentException("$field 数量错误");
        }
        foreach ($values as $v) {
            self::text($v, ['minLength'=>1, 'maxLength'=>48], $field);
        }
        if (count(array_unique($values)) !== count($values)) {
            throw new InvalidArgumentException("$field 重复词");
        }
    }

    private static function roots(Store $s): array
    {
        $types = $s->db->query("SELECT type_id,type_mid,type_pid,type_name,type_status FROM $s->type WHERE type_mid=1")->fetchAll();
        $types = array_column($types, null, 'type_id');
        foreach ([1=>'电影', 2=>'电视剧', 3=>'综艺', 4=>'动漫'] as $id=>$name) {
            if (($types[$id]['type_name'] ?? '') !== $name || $types[$id]['type_pid'] || !$types[$id]['type_status']) {
                throw new RuntimeException('四个启用根分类与配置不符，停止预检');
            }
        }
        $config = require dirname(__DIR__, 2) . '/application/extra/maccms.php';
        $guest = null;
        if (!isset($config['user']['status'])) {
            throw new RuntimeException('缺少会员配置');
        }
        if ($config['user']['status']) {
            $group = substr($s->type, 0, -4) . 'group';
            $guest = $s->db->query("SELECT group_type,group_popedom FROM $group WHERE group_id=1 AND group_status=1")->fetch();
            if (!$guest) {
                throw new RuntimeException('缺少启用的游客组');
            }
            $guest['group_popedom'] = json_decode($guest['group_popedom'], true, 32, JSON_THROW_ON_ERROR);
        }
        $roots = VideoTagRules::roots($types, $guest);
        if (!$roots) {
            throw new RuntimeException('没有同时允许游客访问详情和播放的分类');
        }
        return $roots;
    }

    public static function scan(Store $s, array $tags, int $now): array
    {
        $roots = self::roots($s);
        $players = require dirname(__DIR__, 2) . '/application/extra/vodplayer.php';
        $matches = $byRoot = $raw = [];
        foreach ($tags as $slug=>$tag) {
            $matches[$slug] = [];
            $raw[$slug] = 0;
            foreach ($tag['match_rules']['roots'] ?? [$tag['category_id']] as $root) {
                $byRoot[$root][$slug] = $tag['match_rules'];
            }
        }
        $signals = $s->hasSignals ? 'COALESCE(s.tmdb_score,0)' : '0';
        $join = $s->hasSignals ? "LEFT JOIN $s->signal s ON s.signal_vod_id=v.vod_id" : '';
        $cursor = $scanned = $checked = 0;
        do {
            $batch = $s->db->query("SELECT v.vod_id,v.type_id,v.vod_name,v.vod_year,v.vod_area,v.vod_class,
                v.vod_actor,v.vod_director,v.vod_douban_id,v.vod_douban_score,$signals AS tmdb_score,v.vod_pubdate,v.vod_status,
                v.vod_lock,v.vod_copyright,v.vod_pwd,v.vod_pwd_play,v.vod_jumpurl,v.vod_points,v.vod_points_play,
                v.vod_remarks,v.vod_state,v.vod_isend,v.vod_total,v.vod_time,v.vod_time_hits,
                v.vod_hits,v.vod_hits_week,v.vod_hits_month
                FROM $s->vod v $join WHERE v.vod_id>$cursor AND v.vod_status=1 ORDER BY v.vod_id LIMIT 500")->fetchAll();
            $ids = $works = [];
            foreach (Vod::withPublicScores($batch) as $v) {
                $cursor = (int)$v['vod_id'];
                ++$scanned;
                $root = $roots[$v['type_id']] ?? 0;
                if (!isset($byRoot[$root]) || !VideoTagRules::eligible($v, $now)) {
                    continue;
                }
                $tokens = VideoTagRules::tokens($v);
                foreach ($byRoot[$root] as $slug=>$rules) {
                    if (VideoTagRules::matches($rules, $v, $tokens, $now)) {
                        $ids[$cursor][$slug] = $root;
                    }
                }
                if (isset($ids[$cursor])) {
                    $title = MovieKeywords::title($v['vod_name']);
                    $season = Matcher::season($v['vod_name']);
                    if ($title === '' || $season < 0) {
                        unset($ids[$cursor]);
                        continue;
                    }
                    $works[$cursor] = (int)$v['vod_douban_id'] > 0 ? 'd:' . (int)$v['vod_douban_id']
                        : implode(':', ['t', $root, MovieKeywords::key($title), $v['vod_year'], $season]);
                }
            }
            foreach (array_chunk(array_keys($ids), 64) as $chunk) {
                $in = implode(',', $chunk);
                $rows = $s->db->query("SELECT vod_id,vod_play_from,vod_play_url FROM $s->vod WHERE vod_id IN ($in) ORDER BY vod_id");
                while ($v = $rows->fetch()) {
                    ++$checked;
                    if (MoviePlayback::sources($v, $players, true)) {
                        foreach ($ids[$v['vod_id']] as $slug=>$root) {
                            ++$raw[$slug];
                            $work = $works[$v['vod_id']];
                            $matches[$slug][$work] = $matches[$slug][$work] ?? $root;
                        }
                    }
                }
            }
        } while (count($batch) === 500);
        $decisions = self::compare($tags, $matches);
        foreach ($raw as $slug=>$num) {
            $decisions[$slug]['rows'] = $num;
        }
        return ['as_of'=>date(DATE_ATOM, $now), 'published'=>$scanned, 'source_checks'=>$checked,
            'signals'=>$s->hasSignals, 'tags'=>$decisions];
    }

    // 只比较当前输入，生产写入时需同时纳入已启用标签。先保留高优先级，再处理低优先级。
    public static function compare(array $tags, array $matches): array
    {
        $order = array_keys($tags);
        usort($order, static function ($a, $b) use ($tags) {
            return $tags[$b]['priority'] <=> $tags[$a]['priority'] ?: strcmp($a, $b);
        });
        $keepers = $result = [];
        foreach ($order as $slug) {
            $tag = $tags[$slug];
            $set = $matches[$slug];
            $counts = array_count_values($set);
            $reason = 'candidate';
            $best = 0;
            $other = null;
            if (count($set) < 6) {
                $reason = 'thin';
            } elseif (!$tag['category_id'] && array_diff($tag['match_rules']['roots'], array_keys($counts))) {
                $reason = 'missing_root';
            } else {
                foreach ($keepers as $key) {
                    $prev = $matches[$key];
                    if ($tags[$key]['category_id'] !== $tag['category_id']
                        || min(count($set), count($prev)) < 0.7 * max(count($set), count($prev))) {
                        continue;
                    }
                    $both = count(array_intersect_key($prev, $set));
                    $j = $both / (count($set) + count($prev) - $both);
                    if ($j >= 0.70 && $j > $best) {
                        $best = $j;
                        $other = $key;
                    }
                }
                if ($other !== null) {
                    $reason = $best >= 0.85 && self::signature($tags[$other]) === self::signature($tag)
                        ? 'merge' : 'overlap_review';
                } else {
                    $keepers[] = $slug;
                }
            }
            $result[$slug] = ['name'=>$tag['tag_name'], 'count'=>count($set), 'by_root'=>$counts, 'decision'=>$reason,
                'related'=>$other, 'jaccard'=>$other === null ? null : round($best, 4)];
        }
        return $result;
    }

    private static function signature(array $tag): array
    {
        $rules = $tag['match_rules'];
        ksort($rules);
        foreach ($rules as &$values) {
            if (is_array($values)) {
                sort($values);
            }
        }
        unset($values);
        return $rules;
    }
}
