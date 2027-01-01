<?php
namespace Zglzh\Metadata;

use app\common\model\Vod;
use app\common\model\VodLongtail;
use app\common\util\LongtailWords;
use app\common\util\MoviePlayback;
use app\common\util\VideoTagRules;
use RuntimeException;

/** 覆盖只补缺，不对其他频道或健康的存量词重新排序。每一页都有独立的事务和回滚号。 */
final class MovieCoverage
{
    private $s;
    private $pool;
    private $table;
    private $state;
    private $hasState;
    private $indexed;
    private $roots;
    private $players;
    private $policy;
    private $now;
    private $perMovie;
    private $aliases;
    private $legacy;
    private $previewKeys = [];

    // 常规选片只核对小字段、配置和启用词数。内容/地址等大字段由采集更新时间触发复核。
    private const FINGERPRINT = "MD5(CONCAT_WS(CHAR(31),v.type_id_1,v.type_id,v.vod_status,v.vod_time,v.vod_name,
        v.vod_lock,v.vod_copyright,v.vod_pwd,v.vod_pwd_play,v.vod_jumpurl,v.vod_points,v.vod_points_play,
        v.vod_play_from,v.vod_year,v.vod_pubdate,v.vod_remarks,v.vod_state,v.vod_area,v.vod_class))";

    public function __construct(Store $s, LongtailPool $pool, int $now, int $perMovie)
    {
        $this->s = $s;
        $this->pool = $pool;
        $this->table = $s->vod . '_longtail';
        $this->state = $this->table . '_movie';
        $this->now = $now;
        $this->perMovie = $perMovie;
        $this->roots = TagCandidates::roots($s, true);
        $this->players = require dirname(__DIR__, 2) . '/application/extra/vodplayer.php';
        $config = require dirname(__DIR__, 2) . '/application/extra/maccms.php';
        $this->aliases = $pool->reservedKeys(true);
        $this->policy = sha1(Store::json([$perMovie, $this->roots, $this->players, $this->aliases,
            $config['app']['filter_words'] ?? '', $config['collect']['vod']['filter'] ?? '', getenv('LONGTAIL_BLOCK_WORDS')]));
        $probe = $s->db->prepare("SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index) FROM information_schema.statistics
            WHERE table_schema=DATABASE() AND table_name=? AND index_name='normal_word' AND non_unique=0");
        $probe->execute([$this->table]);
        $this->indexed = $probe->fetchColumn() === 'word_key';
        if (!$s->dry) {
            if (!$this->indexed) {
                throw new RuntimeException('请先按上线说明为旧词表增加 word_key 列和 normal_word 唯一索引');
            }
            $ddl = file_get_contents(dirname(__DIR__, 2) . '/docs/sql/2027-01-01-movie-coverage.sql');
            $s->db->exec(str_replace('mac_vod_longtail_movie', $this->state, $ddl));
        }
        $probe = $s->db->prepare('SELECT ENGINE FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
        $probe->execute([$this->state]);
        $engine = $probe->fetchColumn();
        $this->hasState = (bool)$engine;
        if (!$s->dry && $engine !== 'InnoDB') {
            throw new RuntimeException('电影覆盖状态表须为 InnoDB');
        }
        $this->legacy = $pool->legacyOwners($this->indexed);
    }

    // 状态为空时增量也能从零开始。无效影片有检查记录，避免每轮反复占满首批。
    private function candidates(int $cursor, int $limit, bool $all): array
    {
        $s = $this->s;
        $join = $filter = '';
        $active = $this->pool->exists()
            ? "(SELECT COUNT(*) FROM $this->table l WHERE l.vod_id=v.vod_id AND l.status=1)" : '0';
        if (!$all && $this->hasState) {
            $join = "LEFT JOIN $this->state m ON m.vod_id=v.vod_id";
            $filter = " AND (m.vod_id IS NULL OR m.fingerprint<>" . self::FINGERPRINT . "
                OR m.policy<>'$this->policy' OR m.active_count<>$active OR (m.eligible=1 AND m.covered=0)
                OR (m.eligible=0 AND m.checked_at<NOW()-INTERVAL 1 DAY))";
        }
        return $s->db->query("SELECT v.vod_id FROM $s->vod v FORCE INDEX (PRIMARY) $join
            WHERE v.vod_id>$cursor AND v.type_id_1=1 AND (v.vod_status=1 OR $active>0)
            $filter ORDER BY v.vod_id LIMIT $limit")->fetchAll(\PDO::FETCH_COLUMN);
    }

    // 单独顺序遍历已删片、转分类的托管词。不能每取一页电影就重新扫描一次全部旧词。
    private function removed(int $cursor): \Generator
    {
        if (!$this->indexed) {
            return;
        }
        $s = $this->s;
        $previous = $this->hasState ? "OR EXISTS (SELECT 1 FROM $this->state m WHERE m.vod_id=t.vod_id AND m.eligible=1)" : '';
        do {
            $ids = $s->db->query("SELECT DISTINCT t.vod_id FROM $this->table t FORCE INDEX (detail_order)
                LEFT JOIN $s->vod v ON v.vod_id=t.vod_id
                WHERE t.vod_id>$cursor AND t.status=1 AND t.source<>'manual' AND (v.vod_id IS NULL OR v.type_id_1<>1)
                AND (t.word_key IS NOT NULL $previous) ORDER BY t.vod_id LIMIT 500")->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                $cursor = (int)$id;
                yield $cursor;
            }
        } while (count($ids) === 500);
    }

    public function run(array $options, array &$summary): void
    {
        $cursor = (int)($options['after-id'] ?? 0);
        $size = (int)($options['batch-size'] ?? 500);
        $left = (int)($options['max-movies'] ?? PHP_INT_MAX);
        $all = isset($options['backfill-movies']);
        $summary += ['profile'=>'MOVIES', 'mode'=>$all ? 'backfill' : 'incremental', 'per_movie'=>$this->perMovie,
            'batches'=>0, 'last_vod_id'=>$cursor, 'has_more'=>true, 'eligible'=>0, 'covered'=>0, 'missing'=>0,
            'run_id'=>$this->s->batch, 'needs_migration'=>$this->pool->exists() && !$this->indexed];
        $removed = $this->removed($cursor);
        $pending = [];
        while ($left > 0) {
            $limit = min($size, $left);
            $ids = $this->candidates($cursor, $limit + 1, $all);
            $pending = array_values(array_filter($pending, static function ($id) use ($cursor) { return $id > $cursor; }));
            while (count($pending) <= $limit && $removed->valid()) {
                $pending[] = $removed->current();
                $removed->next();
            }
            $ids = array_unique(array_merge($ids, $pending));
            sort($ids, SORT_NUMERIC);
            if (!$ids) {
                $summary['has_more'] = false;
                break;
            }
            $more = count($ids) > $limit;
            $ids = array_slice($ids, 0, $limit);
            $batch = !$summary['batches'] ? $this->s->batch : date('YmdHis') . '-' . bin2hex(random_bytes(6));
            $stats = $this->page($ids, $batch);
            $left -= count($ids);
            $cursor = (int)end($ids);
            $summary['last_vod_id'] = $cursor;
            $summary['has_more'] = $more;
            ++$summary['batches'];
            $summary['scanned'] += count($ids);
            foreach ($stats as $key=>$n) {
                $summary[$key] += $n;
            }
            if ($stats['changes']) {
                $summary['batch_id'] = $batch;
                $summary['committed'] = !$this->s->dry;
                $summary['refresh_pending'] = !$this->s->dry;
            }
            echo Store::json(['run_id'=>$this->s->batch, 'batch_id'=>$batch, 'last_vod_id'=>$cursor, 'scanned'=>count($ids),
                'committed'=>!$this->s->dry, 'has_more'=>$more] + $stats) . PHP_EOL;
            if (!$more) {
                break;
            }
        }
    }

    private function videos(array $ids): \Generator
    {
        $s = $this->s;
        $signal = $s->hasSignals ? 'COALESCE(s.tmdb_score,0)' : '0';
        $join = $s->hasSignals ? "LEFT JOIN $s->signal s ON s.signal_vod_id=v.vod_id" : '';
        foreach (array_chunk($ids, 25) as $chunk) {
            $list = implode(',', array_map('intval', $chunk));
            $rows = $s->db->query("SELECT v.vod_id,v.type_id,v.type_id_1,v.vod_name,v.vod_year,v.vod_area,v.vod_class,
                v.vod_status,v.vod_lock,v.vod_copyright,v.vod_pwd,v.vod_pwd_play,v.vod_jumpurl,v.vod_points,v.vod_points_play,
                v.vod_remarks,v.vod_state,v.vod_serial,v.vod_isend,v.vod_total,v.vod_pubdate,v.vod_actor,v.vod_director,
                v.vod_content,v.vod_blurb,v.vod_douban_score,v.vod_play_from,v.vod_play_url,$signal AS tmdb_score,"
                . self::FINGERPRINT . " AS fingerprint FROM $s->vod v $join WHERE v.vod_id IN ($list)")->fetchAll();
            $rows = array_column(Vod::withPublicScores($rows), null, 'vod_id');
            foreach ($chunk as $id) {
                yield $id => $rows[$id] ?? null;
            }
        }
    }

    // 资料稀疏也有线路和影片资料两种可核实问法。重名先用年份、地区，仍冲突时明确标示本站编号。
    private function choices(array $v, string $title, array $lines): array
    {
        $terms = MovieKeywords::videoTerms($v, 1, $title, $lines);
        $version = LongtailWords::videoVersion($v);
        $variants = [$title];
        if ($version !== '') {
            $variants[] = $title . '（' . $version . '版）';
        }
        $variants[] = $title . '（影片编号' . $v['vod_id'] . '）';
        foreach ($variants as $name) {
            foreach (['播放线路'=>'watch','电影资料'=>'info','在线观看'=>'watch'] as $suffix=>$intent) {
                $terms[] = ['keyword'=>$name . $suffix, 'intent'=>$intent,'source'=>'template','weight'=>80];
            }
        }
        $result = [];
        foreach ($terms as $term) {
            $key = MovieKeywords::key($term['keyword']);
            if (isset($result[$key]) || isset($this->aliases[$key]) || isset($this->legacy[$key])
                || isset($this->previewKeys[sha1($key, true)]) || mb_strlen($term['keyword'], 'UTF-8') > 96
                || !VodLongtail::supported($term, $v, $lines, 1)) {
                continue;
            }
            $result[$key] = $term;
        }
        return $result;
    }

    private function occupied(array $keys): array
    {
        if (!$this->indexed) {
            return [];
        }
        $used = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $q = $this->s->db->prepare("SELECT word_key FROM $this->table WHERE word_key IN ($in)");
            $q->execute($chunk);
            $used += array_fill_keys($q->fetchAll(\PDO::FETCH_COLUMN), true);
        }
        return $used;
    }

    private function page(array $ids, string $batch): array
    {
        $s = $this->s;
        $date = date('Y-m-d H:i:s', $this->now);
        $rows = $this->pool->movieRows($ids, $this->indexed);
        $byMovie = $changes = $states = $choices = $keys = $guards = [];
        foreach ($rows as $slug=>$row) {
            $byMovie[$row['vod_id']][$row['keyword']] = $row;
        }
        $eligible = $covered = 0;
        foreach ($this->videos($ids) as $id=>$v) {
            $guards[$id] = sha1(Store::json($v));
            $movie = $v && (int)$v['type_id_1'] === 1;
            $reason = '';
            $lines = [];
            $title = '';
            if (!$movie || (int)$v['vod_status'] !== 1) {
                $reason = 'offline';
            } elseif (!isset($this->roots[$v['type_id']])) {
                $reason = 'category';
            } elseif (!VideoTagRules::eligible($v, $this->now)) {
                $reason = 'restricted';
            } elseif (!($lines = MoviePlayback::sources($v, $this->players, true))) {
                $reason = 'no_source';
            } elseif (($title = MovieKeywords::videoTitle($v['vod_name'], 1)) === '') {
                $reason = 'filtered_title';
                $s->review(['reason'=>'filtered_title','vod_id'=>$id]);
            }
            $valid = $reason === '';
            $eligible += (int)$valid;
            $count = $active = 0;
            foreach ($byMovie[$id] ?? [] as $row) {
                if (!$row['status']) {
                    continue;
                }
                $key = MovieKeywords::key($row['keyword']);
                $manual = $row['source'] === 'manual';
                if ($valid && !isset($this->aliases[$key]) && preg_match('/^[0-9a-f]{40}$/D', $row['slug'])
                    && ($manual || strpos($key, MovieKeywords::key($title)) !== false)
                    && VodLongtail::supported($row, $v, $lines, 1)) {
                    ++$count;
                    ++$active;
                } elseif ($manual) {
                    ++$active;
                    $s->review(['reason'=>'protected_term','vod_id'=>$id,'slug'=>$row['slug']]);
                } else {
                    $changes[$row['slug']] = ['status'=>'0','word_key'=>null,'batch_id'=>$batch,'updated_at'=>$date] + $row;
                }
            }
            if ($valid && $count < $this->perMovie) {
                $choices[$id] = $this->choices($v, $title, $lines);
                $keys += array_fill_keys(array_keys($choices[$id]), true);
            }
            $states[$id] = ['fingerprint'=>$v['fingerprint'] ?? '', 'eligible'=>(int)$valid, 'reason'=>$reason,
                'covered'=>$count, 'active_count'=>$active];
        }
        $used = $this->occupied(array_keys($keys));
        foreach ($choices as $id=>$terms) {
            foreach ($terms as $key=>$term) {
                if ($states[$id]['covered'] >= $this->perMovie) {
                    break;
                }
                $slug = sha1($id . '/' . $key);
                $old = $rows[$slug] ?? $byMovie[$id][$term['keyword']] ?? [];
                if (isset($used[$key]) || ($old && ($old['status'] || $old['source'] === 'manual'
                    || $old['vod_id'] != $id || $old['slug'] !== $slug))) {
                    continue;
                }
                $used[$key] = true;
                if ($s->dry) {
                    // 预览不写库，跨页只保留新增规范词的二进制摘要。
                    $this->previewKeys[sha1($key, true)] = true;
                }
                $changes[$slug] = ['vod_id'=>(string)$id,'keyword'=>$term['keyword'],'slug'=>$slug,
                    'intent'=>$term['intent'],'source'=>'template','score'=>(string)$term['weight'],'status'=>'1',
                    'batch_id'=>$batch,'created_at'=>$old['created_at'] ?? $date,'updated_at'=>$date,'word_key'=>$key] + $old;
                ++$states[$id]['covered'];
                ++$states[$id]['active_count'];
            }
        }
        foreach ($states as $id=>$state) {
            if ($state['covered']) {
                ++$covered;
            } elseif ($state['eligible']) {
                $s->review(['reason'=>'missing_movie_term','vod_id'=>$id]);
            }
        }
        $stats = ['eligible'=>$eligible, 'covered'=>$covered, 'missing'=>$eligible - $covered];
        if ($s->dry && $changes) {
            $sample = array_map(static function ($term) {
                return array_intersect_key($term, array_flip(['vod_id','keyword','slug','status']));
            }, array_slice(array_values($changes), 0, 3));
            echo Store::json(['preview_batch'=>$batch, 'sample'=>$sample]) . PHP_EOL;
        }
        if (!$s->dry) {
            // 主表可能是 MyISAM。组词后按原主键复查大字段，不把它们放进事务或审计。
            foreach ($this->videos($ids) as $id=>$v) {
                if ($guards[$id] !== sha1(Store::json($v))) {
                    throw new RuntimeException("影片 $id 在组词期间已变化，请重试本页");
                }
            }
            if ($this->roots !== TagCandidates::roots($s, true)
                || $this->players !== (require dirname(__DIR__, 2) . '/application/extra/vodplayer.php')) {
                throw new RuntimeException('权限或播放器发生变化，请重试本页');
            }
            $s->db->beginTransaction();
        }
        try {
            if (!$s->dry && ($rows !== $this->pool->movieRows($ids) || $this->aliases !== $this->pool->reservedKeys(true))) {
                throw new RuntimeException('电影词或标签别名发生变化，请重试本页');
            }
            $stats += $this->pool->movieDelta($rows, $changes, $batch);
            if (!$s->dry) {
                $this->saveStates($states);
                $s->db->commit();
            }
            return $stats + ['changes'=>count($changes)];
        } catch (\Throwable $e) {
            if ($s->db->inTransaction()) {
                $s->db->rollBack();
            }
            throw $e;
        }
    }

    private function saveStates(array $states): void
    {
        foreach (array_chunk($states, 250, true) as $chunk) {
            $rows = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,NOW())'));
            $args = [];
            foreach ($chunk as $id=>$state) {
                array_push($args, $id, $state['fingerprint'], $this->policy, $state['eligible'], $state['reason'],
                    $state['covered'], $state['active_count']);
            }
            $this->s->db->prepare("INSERT INTO $this->state (vod_id,fingerprint,policy,eligible,reason,covered,active_count,checked_at)
                VALUES $rows ON DUPLICATE KEY UPDATE fingerprint=VALUES(fingerprint),policy=VALUES(policy),
                eligible=VALUES(eligible),reason=VALUES(reason),covered=VALUES(covered),active_count=VALUES(active_count),checked_at=NOW()")->execute($args);
        }
    }
}
