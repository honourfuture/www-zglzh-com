<?php
namespace Zglzh\Metadata;

use RuntimeException;

/** 四类共用一个前后快照和批号。快照同时包含可能复用的过期行。 */
final class LongtailPool
{
    private $s;
    private $table;
    private $exists;
    private $previous;
    private $auditExists;
    private const FIELDS = 'id,vod_id,keyword,slug,intent,source,score,status,batch_id,created_at,updated_at';

    public function __construct(Store $s, bool $publish = true)
    {
        $this->s = $s;
        $this->table = $s->vod . '_longtail';
        if ($publish && !$s->dry) {
            $ddl = file_get_contents(dirname(__DIR__, 2) . '/docs/sql/2026-12-26-movie-longtail.sql');
            $s->db->exec(str_replace('mac_vod_longtail', $this->table, $ddl));
        }
        $probe = $s->db->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name IN (?,?)');
        $probe->execute([$this->table, $s->audit]);
        $engines = $probe->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->exists = isset($engines[$this->table]);
        $this->auditExists = isset($engines[$s->audit]);
        if (!$s->dry && (($engines[$this->table] ?? '') !== 'InnoDB' || ($engines[$s->audit] ?? '') !== 'InnoDB')) {
            throw new RuntimeException('长尾词与审计表必须使用 InnoDB');
        }
    }

    public function previous(): array
    {
        return $this->previous = $this->snapshot([]);
    }

    // 电影旧入口和四类模式共享保留词。提交/撤回时在事务内重读，避免人工停用或占用的词被重新放出。
    public function reservedKeys(): array
    {
        $s = $this->s;
        $lock = $s->db->inTransaction() ? ' FOR UPDATE' : '';
        $keys = [];
        if ($this->exists) {
            $words = $s->db->query("SELECT keyword FROM $this->table WHERE source='manual' AND status<>1$lock")
                ->fetchAll(\PDO::FETCH_COLUMN);
            $keys = array_fill_keys(array_map([MovieKeywords::class, 'key'], $words), true);
        }
        $alias = $s->vod . '_tag_alias';
        $probe = $s->db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
        $probe->execute([$alias]);
        if ($probe->fetchColumn()) {
            $keys += array_fill_keys($s->db->query("SELECT word_key FROM $alias$lock")->fetchAll(\PDO::FETCH_COLUMN), true);
        }
        return $keys;
    }

    private function occupied(array $rows): bool
    {
        $seen = $this->reservedKeys();
        foreach ($rows as $row) {
            if (!$row['status']) {
                continue;
            }
            $key = MovieKeywords::key($row['keyword']);
            if (isset($seen[$key])) {
                return true;
            }
            $seen[$key] = true;
        }
        return false;
    }

    // 按进入启用池的变化计数。仅改权重不消耗名额，重新激活仍计数。
    public function additionsThisWeek(): int
    {
        if (!$this->auditExists) {
            return 0;
        }
        $s = $this->s;
        $batches = $s->db->query("SELECT before_json,after_json FROM $s->audit
            WHERE target='longtail' AND vod_id=0 AND state IN ('pending','applied')
            AND created_at >= NOW() - INTERVAL 7 DAY");
        $count = 0;
        while ($batch = $batches->fetch()) {
            $before = json_decode($batch['before_json'], true, 512, JSON_THROW_ON_ERROR);
            foreach (json_decode($batch['after_json'], true, 512, JSON_THROW_ON_ERROR) as $slug=>$term) {
                if ($term['status'] && empty($before[$slug]['status'])) {
                    ++$count;
                }
            }
        }
        return $count;
    }

    public function guardMovies(array $types): void
    {
        if (!$this->exists) {
            return;
        }
        $ids = implode(',', array_map('intval', $types));
        if ($this->s->db->query("SELECT 1 FROM $this->table t LEFT JOIN {$this->s->vod} v ON t.vod_id=v.vod_id
            WHERE t.status=1 AND (v.vod_id IS NULL OR v.type_id NOT IN ($ids)) LIMIT 1")->fetchColumn()) {
            throw new RuntimeException('启用池含非电影或无法确认分类的词，请使用 LONGTAIL_PROFILE=P1');
        }
    }

    private function snapshot(array $slugs): array
    {
        if (!$this->exists) {
            return [];
        }
        $where = $slugs ? ' OR slug IN (' . implode(',', array_fill(0, count($slugs), '?')) . ')' : '';
        $lock = $this->s->db->inTransaction() ? ' FOR UPDATE' : '';
        $read = $this->s->db->prepare('SELECT ' . self::FIELDS . " FROM $this->table WHERE status=1$where ORDER BY slug$lock");
        $read->execute($slugs);
        return array_column($read->fetchAll(), null, 'slug');
    }

    private function apply(array $before, array $after): array
    {
        $s = $this->s;
        $counts = ['inserted'=>0, 'updated'=>0, 'expired'=>0, 'deleted'=>0];
        foreach ($after + $before as $slug=>$_) {
            $old = $before[$slug] ?? null;
            $new = $after[$slug] ?? null;
            if ($old && $new && !array_diff_assoc($new, $old)) {
                continue;
            }
            $action = !$old ? 'inserted' : (!$new ? 'deleted' : ($old['status'] && !$new['status'] ? 'expired' : 'updated'));
            if ($s->dry) {
                echo Store::json(['target'=>'longtail', 'action'=>$action, 'before'=>$old, 'after'=>$new]) . PHP_EOL;
            } elseif (!$new) {
                $s->db->prepare("DELETE FROM $this->table WHERE id=?")->execute([$old['id']]);
            } elseif (!$old) {
                $s->db->prepare("INSERT INTO $this->table (vod_id,keyword,slug,intent,source,score,status,batch_id,created_at,updated_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?)")->execute([$new['vod_id'], $new['keyword'], $slug, $new['intent'],
                    $new['source'], $new['score'], $new['status'], $new['batch_id'], $new['created_at'], $new['updated_at']]);
            } else {
                $s->db->prepare("UPDATE $this->table SET keyword=?,intent=?,source=?,score=?,status=?,batch_id=?,updated_at=?
                    WHERE id=?")->execute([$new['keyword'], $new['intent'], $new['source'], $new['score'], $new['status'],
                        $new['batch_id'], $new['updated_at'], $old['id']]);
            }
            ++$counts[$action];
        }
        $s->changes = array_sum($counts);
        return $counts;
    }

    private function publish(array $pool, int $now): array
    {
        $s = $this->s;
        $before = $this->snapshot(array_keys($pool));
        if ($this->previous !== null && array_filter($before, static function ($row) {
            return $row['status'];
        }) !== $this->previous) {
            throw new RuntimeException('选词期间启用池已变化，请重新预览');
        }
        $after = $before;
        if ($this->occupied($pool)) {
            throw new RuntimeException('规范词重复、被人工停用或已由标签占用，请重新预览');
        }
        $date = date('Y-m-d H:i:s', $now);
        foreach ($before as $slug=>$old) {
            if (!isset($pool[$slug])) {
                if ($old['source'] === 'manual') {
                    throw new RuntimeException('拒绝自动停用人工词');
                }
                $after[$slug] = ['status'=>'0', 'updated_at'=>$date, 'batch_id'=>$s->batch] + $old;
            }
        }
        foreach ($pool as $slug=>$row) {
            $old = $before[$slug] ?? [];
            if ($old && $old['source'] === 'manual') {
                if (!$old['status'] || array_diff_assoc($row, $old)) {
                    throw new RuntimeException('人工词被覆盖或自动重新启用，已停止发布');
                }
                continue;
            }
            if (array_diff_assoc($row, $old)) {
                $after[$slug] = $row + ['batch_id'=>$s->batch, 'updated_at'=>$date, 'created_at'=>$old['created_at'] ?? $date] + $old;
            }
        }
        $stats = $this->apply($before, $after);
        if (!$s->dry && $s->changes) {
            $audit = $s->db->prepare("INSERT INTO $s->audit
                (batch_id,vod_id,target,before_json,after_json,evidence_json,state) VALUES (?,0,'longtail',?,?,?,'pending')");
            $oldJson = Store::json($before);
            $newJson = Store::json($this->snapshot(array_keys($after)));
            $checksum = hash('sha256', $s->batch . "\n" . $oldJson . "\n" . $newJson);
            $audit->execute([$s->batch, $oldJson, $newJson, Store::json($stats + ['snapshot_sha256'=>$checksum])]);
        }
        return $stats + ['active'=>count($pool)];
    }

    private function undo(string $batch): array
    {
        $s = $this->s;
        $read = $s->db->prepare("SELECT entry_id,before_json,after_json,evidence_json,state FROM $s->audit
            WHERE target='longtail' AND vod_id=0 AND batch_id=?" . ($s->dry ? '' : ' FOR UPDATE'));
        $read->execute([$batch]);
        $entry = $read->fetch();
        if (!$entry) {
            throw new RuntimeException('未找到对应长尾词批次');
        }
        if ($read->fetch()) {
            ++$s->conflicts;
            $s->review(['reason'=>'duplicate_longtail_audit', 'original_batch'=>$batch]);
            return [];
        }
        if (in_array($entry['state'], ['undo_pending', 'undone'], true)) {
            return ['already_undone'=>true];
        }
        $latest = $s->db->query("SELECT batch_id FROM $s->audit WHERE vod_id=0 AND target='longtail'
            AND state IN ('pending','applied') ORDER BY entry_id DESC LIMIT 1")->fetchColumn();
        if ($latest !== $batch || !in_array($entry['state'], ['pending','applied'], true)) {
            ++$s->conflicts;
            $s->review(['reason'=>'rollback_order', 'original_batch'=>$batch]);
            return [];
        }
        $before = json_decode($entry['before_json'], true);
        $after = json_decode($entry['after_json'], true);
        $evidence = json_decode($entry['evidence_json'], true);
        // 全池比对防止旧批次复活掉榜词，或部分还原后突破总量/单片上限。
        // 兼容历史批次仅有变更计数的证据，新批次另校验完整前后快照，防止残缺前镜像误删已有词。
        if (!is_array($before) || !is_array($after) || !$after || !is_array($evidence)
            || (array_key_exists('snapshot_sha256', $evidence) && $evidence['snapshot_sha256']
                !== hash('sha256', $batch . "\n" . $entry['before_json'] . "\n" . $entry['after_json']))
            || array_diff_key($before, $after) || count($after) - count($before) !== ($evidence['inserted'] ?? null)
            || $this->snapshot(array_keys($after)) !== $after || !$this->canRestore($before, $after)
            || $this->occupied($before)) {
            ++$s->conflicts;
            $s->review(['reason'=>'rollback_conflict', 'original_batch'=>$batch]);
            return [];
        }
        $stats = $this->apply($after, $before);
        if (!$s->dry) {
            $s->db->prepare("UPDATE $s->audit SET state='undo_pending' WHERE entry_id=?")->execute([$entry['entry_id']]);
        }
        return $stats + ['active'=>array_sum(array_column($before, 'status'))];
    }

    private function canRestore(array $before, array $after): bool
    {
        foreach ($after as $slug=>$row) {
            $old = $before[$slug] ?? null;
            if ($row['source'] === 'manual' && $row !== $old) {
                return false;
            }
            if (!array_key_exists($slug, $before)) {
                continue;
            }
            if (!is_array($old) || array_keys($old) !== array_keys($row) || $old['id'] !== $row['id']
                || $old['slug'] !== $slug || $old['vod_id'] !== $row['vod_id'] || $old['created_at'] !== $row['created_at']) {
                return false;
            }
        }
        return true;
    }

    public function change(array $pool, int $now, ?string $rollback): array
    {
        $s = $this->s;
        if (!$s->dry) {
            $s->db->beginTransaction();
        }
        try {
            $stats = $rollback === null ? $this->publish($pool, $now) : $this->undo($rollback);
            if (!$s->dry) {
                $s->db->commit();
            }
            return $stats;
        } catch (\Throwable $e) {
            if ($s->db->inTransaction()) {
                $s->db->rollBack();
            }
            throw $e;
        }
    }

    // DML 和待刷新标记原子提交。外部刷新失败或进程退出后，下轮零变动也会重试。
    public static function refresh(Store $s, bool $force, callable $refresh): array
    {
        return $s->refreshPending('longtail', $force, $refresh);
    }
}
