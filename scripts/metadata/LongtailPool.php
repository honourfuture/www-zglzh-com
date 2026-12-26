<?php
namespace Zglzh\Metadata;

use RuntimeException;

/** 每轮最多 100 个启用词。按整池保存前后快照，包含可能复用的过期行。 */
final class LongtailPool
{
    private $s;
    private $table;
    private $exists;
    private const FIELDS = 'id,vod_id,keyword,slug,intent,source,score,status,batch_id,created_at,updated_at';

    public function __construct(Store $s)
    {
        $this->s = $s;
        $this->table = $s->vod . '_longtail';
        if (!$s->dry) {
            $ddl = file_get_contents(dirname(__DIR__, 2) . '/docs/sql/2026-12-26-movie-longtail.sql');
            $s->db->exec(str_replace('mac_vod_longtail', $this->table, $ddl));
        }
        $probe = $s->db->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name IN (?,?)');
        $probe->execute([$this->table, $s->audit]);
        $engines = $probe->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->exists = isset($engines[$this->table]);
        if (!$s->dry && (($engines[$this->table] ?? '') !== 'InnoDB' || ($engines[$s->audit] ?? '') !== 'InnoDB')) {
            throw new RuntimeException('长尾词与审计表必须使用 InnoDB');
        }
    }

    private function snapshot(array $slugs): array
    {
        if (!$this->exists) {
            return [];
        }
        $where = $slugs ? ' OR slug IN (' . implode(',', array_fill(0, count($slugs), '?')) . ')' : '';
        $lock = $this->s->dry ? '' : ' FOR UPDATE';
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
        $after = $before;
        $date = date('Y-m-d H:i:s', $now);
        foreach ($before as $slug=>$old) {
            if (!isset($pool[$slug])) {
                $after[$slug] = ['status'=>'0', 'updated_at'=>$date, 'batch_id'=>$s->batch] + $old;
            }
        }
        foreach ($pool as $slug=>$row) {
            $old = $before[$slug] ?? [];
            if ($old && $old['source'] === 'manual') {
                $row['source'] = 'manual';
            }
            if (array_diff_assoc($row, $old)) {
                $after[$slug] = $row + ['batch_id'=>$s->batch, 'updated_at'=>$date, 'created_at'=>$old['created_at'] ?? $date] + $old;
            }
        }
        $stats = $this->apply($before, $after);
        if (!$s->dry && $s->changes) {
            $audit = $s->db->prepare("INSERT INTO $s->audit
                (batch_id,vod_id,target,before_json,after_json,evidence_json,state) VALUES (?,0,'longtail',?,?,?,'pending')");
            $audit->execute([$s->batch, Store::json($before), Store::json($this->snapshot(array_keys($after))), Store::json($stats)]);
        }
        return $stats + ['active'=>count($pool)];
    }

    private function undo(string $batch): array
    {
        $s = $this->s;
        $read = $s->db->prepare("SELECT entry_id,before_json,after_json,state FROM $s->audit
            WHERE target='longtail' AND batch_id=?" . ($s->dry ? '' : ' FOR UPDATE'));
        $read->execute([$batch]);
        $entry = $read->fetch();
        if (!$entry) {
            throw new RuntimeException('未找到对应长尾词批次');
        }
        if (in_array($entry['state'], ['undo_pending', 'undone'], true)) {
            return ['already_undone'=>true];
        }
        $before = json_decode($entry['before_json'], true, 512, JSON_THROW_ON_ERROR);
        $after = json_decode($entry['after_json'], true, 512, JSON_THROW_ON_ERROR);
        // 全池比对防止旧批次复活掉榜词，或部分还原后突破总量/单片上限。
        if (!$after || array_diff_key($before, $after) || $this->snapshot(array_keys($after)) !== $after) {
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
        $pending = "vod_id=0 AND target='longtail' AND state IN ('pending','undo_pending')";
        if ($s->dry || (!$force && !$s->db->query("SELECT 1 FROM $s->audit WHERE $pending LIMIT 1")->fetchColumn())) {
            return [];
        }
        $result = $refresh();
        $s->db->exec("UPDATE $s->audit SET state=IF(state='pending','applied','undone') WHERE $pending");
        return $result;
    }
}
