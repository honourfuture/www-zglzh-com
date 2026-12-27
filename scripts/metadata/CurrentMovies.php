<?php
namespace Zglzh\Metadata;

use RuntimeException;

final class CurrentMovies
{
    private $store;
    private $players;
    private $types;
    private $now;
    private $suggest;
    private $guards = [];
    public $scanned = 0;
    public $errors = 0;

    public function __construct(Store $store, MovieSuggest $suggest, int $now)
    {
        $this->store = $store;
        $this->players = new Rankings($store);
        $this->types = $this->movieTypes();
        $this->now = $now;
        $this->suggest = $suggest;
    }

    private function movieTypes(): array
    {
        $s = $this->store;
        $types = $s->db->query("SELECT type_id,type_pid,type_name FROM $s->type WHERE type_mid=1 AND type_status=1")->fetchAll();
        return self::movieTypeIds($types);
    }

    public function typeIds(): array
    {
        return $this->types;
    }

    // 采集健康检查与长尾词共用同一套已启用视频分类口径。
    public static function movieTypeIds(array $types): array
    {
        $root = getenv('LONGTAIL_MOVIE_TYPE_ID');
        $ids = [];
        foreach ($types as $type) {
            if (!$type['type_pid'] && ($root !== false && $root !== '' ? (string)$type['type_id'] === $root : $type['type_name'] === '电影')) {
                $ids[] = (int)$type['type_id'];
            }
        }
        if (count($ids) !== 1) {
            throw new RuntimeException('找不到唯一启用的电影根分类，请核对 LONGTAIL_MOVIE_TYPE_ID');
        }
        // 以实际父子关系为准，不依赖历史采集可能漏填的 type_id_1。
        do {
            $count = count($ids);
            foreach ($types as $type) {
                if (in_array((int)$type['type_pid'], $ids, true) && !in_array((int)$type['type_id'], $ids, true)
                    && !preg_match('/预告|解说|花絮|剪辑/u', $type['type_name'])) {
                    $ids[] = (int)$type['type_id'];
                }
            }
        } while (count($ids) > $count);
        return $ids;
    }

    // 热榜的 rank_* 已是越高越热的分数。时效按自然日计算，避免每轮无意义的分数变更。
    public static function score(array $row, int $now): int
    {
        $year = (int)date('Y', $now);
        $published = 0;
        if (preg_match('~^(\d{4})[-./年](\d{1,2})[-./月](\d{1,2})(?!\d)~u', trim($row['vod_pubdate']), $date)
            && checkdate((int)$date[2], (int)$date[3], (int)$date[1])) {
            $published = mktime(0, 0, 0, (int)$date[2], (int)$date[3], (int)$date[1]);
        }
        if ($published > $now || (preg_match('/^\d{4}$/D', $row['vod_year']) && (int)$row['vod_year'] > $year)) {
            return 0;
        }
        $update = $row['vod_time'] <= $now ? (int)$row['vod_time'] : 0;
        $date = max($published, $update);
        $age = (int)ceil((strtotime('today', $now) - $date) / 86400);
        $fresh = max(0, 30 - $age);
        $rating = (float)$row['vod_douban_score'];
        if ($rating <= 0 || $rating > 10) {
            $rating = (float)$row['tmdb_score'];
        }
        $bonus = 10 * $fresh + ($rating > 0 && $rating <= 10 ? (int)round(10 * $rating) : 0);
        if ($row['rank_week'] > 0 || $row['rank_popular'] > 0) {
            $heat = 0.6 * $row['rank_week'] + 0.4 * $row['rank_popular'];
            return 20000 + min(1000000, (int)round($heat)) + $bonus;
        }
        if (!in_array((string)$row['vod_year'], [(string)$year, (string)($year-1)], true) || $age > 30
            || $row['vod_time_hits'] > $now) {
            return 0;
        }
        // 与前台的有效周/月点击口径一致，忽略未访问过的随机数和跨期计数。
        $week = strtotime('-' . date('w', $now) . ' days', strtotime('today', $now));
        $month = strtotime(date('Y-m-01', $now));
        $hits = 0;
        foreach (['vod_hits_week'=>$week, 'vod_hits_month'=>$month] as $field=>$start) {
            if ($row['vod_time_hits'] >= $start && $row[$field] > 0 && $row[$field] <= $row['vod_hits']) {
                $hits += $field === 'vod_hits_week' ? 3 * $row[$field] : $row[$field];
            }
        }
        return $hits > 0 ? min(15000, $hits) + $bonus : 0;
    }

    private function candidates(): array
    {
        $s = $this->store;
        $year = (int)date('Y', $this->now);
        $previous = $year - 1;
        $types = implode(',', $this->types);
        $signals = $s->hasSignals ? 's.rank_week,s.rank_popular,s.tmdb_score' : '0 rank_week,0 rank_popular,0 tmdb_score';
        $join = $s->hasSignals ? "LEFT JOIN $s->signal s ON s.signal_vod_id=v.vod_id" : '';
        $ranked = $s->hasSignals ? 'OR s.rank_week>0 OR s.rank_popular>0' : '';
        $last = 0;
        $scores = [];
        do {
            $rows = $s->db->query("SELECT v.vod_id,v.vod_year,v.vod_pubdate,v.vod_time,v.vod_douban_score,
                v.vod_hits,v.vod_hits_week,v.vod_hits_month,v.vod_time_hits,$signals
                FROM $s->vod v $join WHERE v.vod_id>$last AND v.type_id IN ($types)
                AND v.vod_status=1 AND v.vod_lock=0 AND v.vod_copyright=0 AND v.vod_play_from<>''
                AND (v.vod_year IN ('$year','$previous') $ranked)
                ORDER BY v.vod_id LIMIT 1000")->fetchAll();
            foreach ($rows as $row) {
                $last = (int)$row['vod_id'];
                ++$this->scanned;
                $score = self::score($row, $this->now);
                if ($score) {
                    $scores[$last] = $score;
                }
            }
        } while (count($rows) === 1000);
        uksort($scores, static function ($a, $b) use ($scores) {
            return $scores[$b] <=> $scores[$a] ?: $a <=> $b;
        });
        return $scores;
    }

    // 仅为需要组词的候选按主键读取播放串。生成期间不持有 MyISAM 表锁或 InnoDB 行锁。
    private function movie(int $id): ?array
    {
        $s = $this->store;
        $types = implode(',', $this->types);
        $tmdb = $s->hasSignals ? "COALESCE((SELECT tmdb_score FROM $s->signal WHERE signal_vod_id=$id),0)" : '0';
        $row = $s->db->query("SELECT v.vod_id,v.vod_name,v.vod_sub,v.vod_year,v.vod_area,v.vod_class,
                v.vod_actor,v.vod_director,v.vod_remarks,v.vod_douban_score,v.vod_points_play,v.vod_points,
                v.vod_pubdate,v.vod_state,v.vod_play_from,v.vod_play_url,
                v.vod_content<>'' AS has_content,$tmdb AS tmdb_score,t.type_name
            FROM $s->vod v JOIN $s->type t ON v.type_id=t.type_id
            WHERE v.vod_id=$id AND v.type_id IN ($types) AND t.type_status=1
                AND v.vod_status=1 AND v.vod_lock=0 AND v.vod_copyright=0 AND v.vod_jumpurl=''
                AND v.vod_pwd='' AND v.vod_pwd_play=''")->fetch();
        if (!$row || preg_match('/预告|花絮|抢先看|即将上映|暂无资源/u', $row['vod_remarks'] . $row['vod_state'])
            || preg_match('/(?:预告片|电影解说|幕后花絮)[】）\]]?$/u', trim($row['vod_name']))
            || !$this->players->playable($row)) {
            return null;
        }
        return $row;
    }

    public function pool(int $limit, int $perMovie, array $previous = [], array $seen = []): array
    {
        $pool = $manual = [];
        foreach ($previous as $slug=>$term) {
            if ($term['source'] !== 'manual') {
                continue;
            }
            $key = MovieKeywords::key($term['keyword']);
            if (!$key || MovieKeywords::blocked($key) || isset($seen[$key]) || count($pool) >= $limit) {
                throw new RuntimeException('人工词重复、被屏蔽或超过上限，请先复核');
            }
            $seen[$key] = true;
            $pool[$slug] = $term;
            $manual[$term['vod_id']] = ($manual[$term['vod_id']] ?? 0) + 1;
        }
        foreach ($this->candidates() as $id=>$score) {
            $reserved = $manual[$id] ?? 0;
            $take = min($perMovie - $reserved, $limit - count($pool));
            if ($take <= 0 || $take + $reserved < 6) {
                continue;
            }
            $vod = $this->movie($id);
            if (!$vod) {
                continue;
            }
            $terms = MovieKeywords::generate($vod);
            if (count($terms) >= 6) {
                try {
                    $extra = $this->suggest->fetch($vod['vod_name']);
                    if ($extra) {
                        $terms = MovieKeywords::generate($vod, $extra);
                    }
                } catch (\Throwable $e) {
                    ++$this->errors;
                    $this->store->review(['vod_id'=>$id, 'reason'=>'suggest_failed']);
                }
            }
            $selected = [];
            foreach ($terms as $term) {
                $key = MovieKeywords::key($term['keyword']);
                if ($key !== '' && !isset($seen[$key])) {
                    $slug = sha1($id . '/' . $key);
                    $selected[$key] = ['vod_id'=>(string)$id, 'keyword'=>$term['keyword'], 'slug'=>$slug,
                        'intent'=>$term['intent'], 'source'=>$term['source'], 'score'=>(string)($score * 100 + $term['weight']),
                        'status'=>'1'];
                }
                if (count($selected) === $take) {
                    break;
                }
            }
            if (count($selected) + $reserved < 6) {
                $this->store->review(['vod_id'=>$id, 'reason'=>'insufficient_unique_keywords']);
                continue;
            }
            $this->guards[$id] = sha1(Store::json($vod));
            foreach ($selected as $key=>$term) {
                $seen[$key] = true;
                $pool[$term['slug']] = $term;
            }
        }
        return $pool;
    }

    public function checkMovies(): void
    {
        foreach ($this->guards as $id=>$guard) {
            if (sha1(Store::json($this->movie($id))) !== $guard) {
                $this->store->review(['vod_id'=>$id, 'reason'=>'concurrent_change']);
                throw new RuntimeException('组词期间影片已变动，请重跑');
            }
        }
    }
}
