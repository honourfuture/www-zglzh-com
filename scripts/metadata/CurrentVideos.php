<?php
namespace Zglzh\Metadata;

use app\common\model\Vod;
use app\common\model\VodLongtail;
use app\common\util\MoviePlayback;
use app\common\util\VideoTagRules;
use RuntimeException;

require_once __DIR__ . '/TagCandidates.php';

/** P1 一次构造全站目标池。任一根缺失，整批中止，绝不分四轮替换。 */
final class CurrentVideos
{
    public const QUOTAS = [1=>96, 2=>18, 3=>12, 4=>18];
    public $scanned = 0;
    public $errors = 0;
    public $counts = [1=>0, 2=>0, 3=>0, 4=>0];
    private $store;
    private $now;
    private $roots;
    private $players;
    private $guards = [];
    private $names = [];

    public function __construct(Store $s, int $now)
    {
        $this->store = $s;
        $this->now = $now;
        $this->players = require dirname(__DIR__, 2) . '/application/extra/vodplayer.php';
        $this->roots = TagCandidates::roots($s);
        if (array_diff(array_keys(self::QUOTAS), $this->roots)) {
            throw new RuntimeException('存在无游客访问权限的根分类，停止整池同步');
        }
    }

    private function reserved(): array
    {
        $s = $this->store;
        $table = $s->vod . '_tag_alias';
        $probe = $s->db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
        $probe->execute([$table]);
        if (!$probe->fetchColumn()) {
            return [];
        }
        return array_fill_keys($s->db->query("SELECT word_key FROM $table")->fetchAll(\PDO::FETCH_COLUMN), true);
    }

    // 不把未访问过的随机点击算作需求。常青组使用有本月有效点击且跨周仍有需求的旧片。
    private function group(array $v): ?array
    {
        $now = $this->now;
        $score = CurrentMovies::score($v, $now);
        $week = strtotime('-' . date('w', $now) . ' days', strtotime('today', $now));
        $hits = $v['vod_time_hits'] <= $now && $v['vod_time_hits'] >= strtotime(date('Y-m-01', $now))
            && $v['vod_hits_month'] <= $v['vod_hits'] ? (int)$v['vod_hits_month'] : 0;
        $weekly = $v['vod_time_hits'] >= $week && $v['vod_time_hits'] <= $now && $v['vod_hits_week'] <= $v['vod_hits']
            ? (int)$v['vod_hits_week'] : 0;
        if ($v['rank_week'] > 0 || $v['rank_popular'] > 0) {
            return ['hot', $score];
        }
        if ($hits > $weekly && $weekly > 0 && $v['vod_time'] < $now - 30 * 86400) {
            return ['evergreen', min(15000, $hits + 3 * $weekly)];
        }
        if ($score) {
            return ['hot', $score];
        }
        if ($v['vod_time'] <= $now && $v['vod_time'] >= $now - 30 * 86400) {
            return ['recent', 1 + (int)floor(($v['vod_time'] - $now + 30 * 86400) / 3600)];
        }
        return null;
    }

    private static function trimGroup(array &$group): void
    {
        uksort($group, static function ($a, $b) use ($group) {
            return $group[$b] <=> $group[$a] ?: $a <=> $b;
        });
        $group = array_slice($group, 0, 512, true);
    }

    // 大库分批扫窄字段。各根、各组独立排序，避免电影把其他频道挤出候选。
    private function candidates(): array
    {
        $s = $this->store;
        $signals = $s->hasSignals ? 'COALESCE(s.rank_week,0) rank_week,COALESCE(s.rank_popular,0) rank_popular,COALESCE(s.tmdb_score,0) tmdb_score'
            : '0 rank_week,0 rank_popular,0 tmdb_score';
        $join = $s->hasSignals ? "LEFT JOIN $s->signal s ON s.signal_vod_id=v.vod_id" : '';
        $cursor = 0;
        $groups = [];
        do {
            $rows = $s->db->query("SELECT v.vod_id,v.type_id,v.vod_name,v.vod_year,v.vod_pubdate,v.vod_time,v.vod_douban_score,
                v.vod_area,v.vod_hits,v.vod_hits_week,v.vod_hits_month,v.vod_time_hits,$signals
                FROM $s->vod v $join WHERE v.vod_id>$cursor AND v.vod_status=1 AND v.vod_lock=0
                AND v.vod_copyright=0 AND v.vod_play_from<>'' ORDER BY v.vod_id LIMIT 1000")->fetchAll();
            foreach ($rows as $v) {
                ++$this->scanned;
                $cursor = (int)$v['vod_id'];
                $root = $this->roots[$v['type_id']] ?? 0;
                if (!$root || !($rank = $this->group($v))) {
                    continue;
                }
                $name = MovieKeywords::videoTitle($v['vod_name'], $root);
                if ($name === '') {
                    continue;
                }
                $this->noteName($v, $name);
                [$group,$score] = $rank;
                $groups[$root][$group][$cursor] = $score;
                if (count($groups[$root][$group]) === 1024) {
                    self::trimGroup($groups[$root][$group]);
                }
            }
        } while (count($rows) === 1000);
        foreach ($groups as &$sets) {
            foreach ($sets as &$scores) {
                self::trimGroup($scores);
            }
        }
        return $groups;
    }

    private function noteName(array $v, string $title): void
    {
        $key = MovieKeywords::key($title);
        $year = preg_match('/^\d{4}$/D', $v['vod_year']) && $v['vod_year'] >= 1888 && $v['vod_year'] <= date('Y')
            ? $v['vod_year'] . '年' : '';
        $area = preg_split('~[,，、;；/／|]+~u', $v['vod_area'])[0];
        $area = preg_match('/^[\p{L}]{2,10}$/uD', $area) && !in_array($area, ['未知','不详','暂无','内详'], true) ? $area : '';
        $this->names[$key][$v['vod_id']] = $year . $area;
    }

    private function distinctTitle(array $v, int $root): string
    {
        $name = MovieKeywords::videoTitle($v['vod_name'], $root);
        $versions = $this->names[MovieKeywords::key($name)] ?? [];
        if (count($versions) < 2) {
            return $name;
        }
        $version = $versions[$v['vod_id']] ?? '';
        if (!$version || array_count_values($versions)[$version] !== 1) {
            $this->store->review(['reason'=>'ambiguous_video','vod_id'=>$v['vod_id']]);
            return '';
        }
        return $name . '（' . $version . '版）';
    }

    // 仅对待选主键读取大字段，不在扫描时传输全库简介和播放串。
    private function videos(array $ids): array
    {
        $s = $this->store;
        $result = [];
        $signals = $s->hasSignals ? 'COALESCE(s.tmdb_score,0) tmdb_score' : '0 tmdb_score';
        $join = $s->hasSignals ? "LEFT JOIN $s->signal s ON s.signal_vod_id=v.vod_id" : '';
        foreach (array_chunk($ids, 50) as $chunk) {
            $list = implode(',', array_map('intval', $chunk));
            $rows = $s->db->query("SELECT v.vod_id,v.type_id,v.vod_name,v.vod_year,v.vod_area,v.vod_class,v.vod_status,
                v.vod_lock,v.vod_copyright,v.vod_pwd,v.vod_pwd_play,v.vod_jumpurl,v.vod_points,v.vod_points_play,
                v.vod_remarks,v.vod_state,v.vod_serial,v.vod_isend,v.vod_total,v.vod_pubdate,v.vod_actor,v.vod_director,
                v.vod_content,v.vod_blurb,v.vod_douban_score,v.vod_play_from,v.vod_play_url,$signals
                FROM $s->vod v $join WHERE v.vod_id IN ($list)")->fetchAll();
            foreach (Vod::withPublicScores($rows) as $v) {
                if (!isset($this->roots[$v['type_id']]) || !VideoTagRules::eligible($v, $this->now)) {
                    continue;
                }
                $lines = MoviePlayback::sources($v, $this->players, false, true);
                if ($lines) {
                    $result[$v['vod_id']] = [$v, $lines];
                }
            }
        }
        return $result;
    }

    public function pool(LongtailPool $table, array $previous, int $budget): array
    {
        $pool = $used = [];
        $seen = $this->reserved() + $table->inactiveManualKeys();
        $retained = $this->videos(array_unique(array_column($previous, 'vod_id')));
        foreach ($previous as $slug=>$term) {
            $id = $term['vod_id'];
            if (!isset($retained[$id]) || !VodLongtail::supported($term, ...$retained[$id])) {
                $this->store->review(['reason'=>'invalid_previous','slug'=>$slug]);
                if ($term['source'] === 'manual') {
                    throw new RuntimeException('人工词已失去依据，前台已屏蔽，请人工复核后重跑');
                }
                continue;
            }
            [$v] = $retained[$id];
            $root = $this->roots[$v['type_id']];
            $key = MovieKeywords::key($term['keyword']);
            if (isset($seen[$key]) || ++$this->counts[$root] > self::QUOTAS[$root]) {
                throw new RuntimeException('已启用词存在重复、占用标签别名或超出分类配额，请先复核');
            }
            $this->noteName($v, MovieKeywords::videoTitle($v['vod_name'], $root));
            $this->guards[$id] = sha1(Store::json($v));
            $pool[$slug] = $term;
            $used[$id][$term['intent']] = $seen[$key] = true;
        }
        unset($retained);
        if (count($pool) * 10 < count($previous) * 9) {
            throw new RuntimeException('旧词淘汰超过 10%，请检查权限、播放器与片库');
        }
        if (!$budget || $this->counts === self::QUOTAS) {
            return $pool;
        }
        $groups = $this->candidates();
        $new = [];
        foreach (self::QUOTAS as $root=>$cap) {
            $need = min($cap - $this->counts[$root], $budget);
            if ($need <= 0) {
                continue;
            }
            $fresh = (int)floor($need * 0.2);
            $old = (int)floor($need * 0.3);
            $limits = ['hot'=>$need - $fresh - $old, 'evergreen'=>$old, 'recent'=>$fresh];
            $choices = [];
            foreach ($limits as $group=>$target) {
                $scores = $groups[$root][$group] ?? [];
                $rank = 0;
                foreach (array_chunk(array_keys($scores), 32) as $ids) {
                    $rows = $this->videos($ids);
                    foreach ($ids as $id) {
                        ++$rank;
                        if (!isset($rows[$id])) {
                            continue;
                        }
                        [$v,$lines] = $rows[$id];
                        $title = $this->distinctTitle($v, $root);
                        if (!$title) {
                            continue;
                        }
                        foreach (MovieKeywords::videoTerms($v, $root, $title, $lines) as $term) {
                            $key = MovieKeywords::key($term['keyword']);
                            if (isset($seen[$key]) || isset($used[$id][$term['intent']]) || count($used[$id] ?? []) >= 3) {
                                continue;
                            }
                            $seen[$key] = $used[$id][$term['intent']] = true;
                            $slug = sha1($id . '/' . $key);
                            $score = 10000 - (int)floor(9999 * ($rank - 1) / count($scores));
                            $choices[$group][] = ['vod_id'=>(string)$id, 'keyword'=>$term['keyword'], 'slug'=>$slug,
                                'intent'=>$term['intent'], 'source'=>'template', 'status'=>'1',
                                'score'=>(string)($score * 100 + $term['weight'])];
                            $this->guards[$id] = sha1(Store::json($v));
                            if (count($choices[$group]) >= $need) {
                                break 3;
                            }
                        }
                    }
                }
            }
            // 先按 50/30/20 选，单组资料不足时只用同根其余合格候选补位。
            $fallback = $new[$root] = [];
            foreach ($limits as $group=>$target) {
                $set = $choices[$group] ?? [];
                $new[$root] = array_merge($new[$root], array_slice($set, 0, $target));
                $fallback = array_merge($fallback, array_slice($set, $target));
            }
            $new[$root] = array_slice(array_merge($new[$root], $fallback), 0, $need);
        }
        // 若另设七天新增上限，跨根轮流取，避免单个频道先耗尽本周预算。
        for ($n = 0; $budget > 0; ++$n) {
            $added = false;
            foreach ($new as $root=>$rows) {
                if ($budget > 0 && isset($rows[$n])) {
                    $pool[$rows[$n]['slug']] = $rows[$n];
                    ++$this->counts[$root];
                    --$budget;
                    $added = true;
                }
            }
            if (!$added) {
                break;
            }
        }
        if (!$pool) {
            throw new RuntimeException('无合格词，停止整池替换');
        }
        $this->guards = array_intersect_key($this->guards, array_flip(array_column($pool, 'vod_id')));
        return $pool;
    }

    public function checkMovies(): void
    {
        if ($this->roots !== TagCandidates::roots($this->store)
            || $this->players !== (require dirname(__DIR__, 2) . '/application/extra/vodplayer.php')) {
            throw new RuntimeException('组词期间分类、游客权限或播放器有变化，请重跑');
        }
        $now = $this->videos(array_keys($this->guards));
        foreach ($this->guards as $id=>$hash) {
            if (!isset($now[$id]) || sha1(Store::json($now[$id][0])) !== $hash) {
                throw new RuntimeException('组词期间影片已变动，请重跑');
            }
        }
    }
}
