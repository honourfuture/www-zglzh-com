<?php
namespace Zglzh\Metadata;

use PDO;
use RuntimeException;

require_once __DIR__ . '/TagCandidates.php';

/** P1 只处理本批输入，未提交的标签保留原状。受 Store 同库同前缀互斥锁保护。 */
final class TagPool
{
    private $s;
    private $page;
    private $map;
    private $alias;
    private $exists;
    private const WITHDRAW = ['thin','missing_root','p1_ongoing_hold'];
    private const JSON_FIELDS = ['aliases','match_rules','seo_keywords','faq'];
    private const FIELDS = ['slug','tag_name','category_id','aliases','match_rules','seo_title','seo_keywords',
        'seo_description','intro','faq','priority','status','redirect_tag_id','active_version','valid_count',
        'review_reason','batch_id','content_hash','created_at','updated_at','checked_at'];

    public function __construct(Store $s, bool $install)
    {
        $this->s = $s;
        $this->page = $s->vod . '_tag_page';
        $this->map = $s->vod . '_tag_map';
        $this->alias = $s->vod . '_tag_alias';
        if ($install && !$s->dry) {
            // MySQL DDL 隐式提交。仅在发布时建表，禁止在切版事务或回滚时补表。
            $ddl = file_get_contents(dirname(__DIR__, 2) . '/docs/sql/2026-12-27-video-tags.sql');
            $sql = preg_replace('/^\s*--[^\r\n]*/m', '', $ddl);
            foreach (explode(';', trim($sql)) as $statement) {
                if (trim($statement) !== '') {
                    $s->db->exec(str_replace('mac_vod_tag_', $s->vod . '_tag_', $statement));
                }
            }
        }
        $probe = $s->db->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name IN (?,?,?,?)');
        $probe->execute([$this->page, $this->map, $this->alias, $s->audit]);
        $engines = $probe->fetchAll(PDO::FETCH_KEY_PAIR);
        $tables = array_intersect_key($engines, array_flip([$this->page, $this->map, $this->alias]));
        $this->exists = count($tables) === 3;
        if ((!$this->exists && (!$s->dry || $tables || !$install))
            || (!$s->dry && (!isset($engines[$s->audit]) || array_diff($engines, ['InnoDB'])))) {
            throw new RuntimeException('请核对三张标签表和审计表是否齐全且均为 InnoDB');
        }
    }

    // 编辑稿 JSON 由 MySQL 规范化。前后快照均从表重新读取，严格比对所有列及词的归属。
    private function snapshot(bool $lock = false): array
    {
        $pages = [];
        if ($this->exists) {
            $suffix = $lock ? ' FOR UPDATE' : '';
            $ids = [];
            foreach ($this->s->db->query("SELECT * FROM $this->page ORDER BY tag_id$suffix") as $row) {
                $ids[$row['tag_id']] = $row['slug'];
                $pages[$row['slug']] = ['page'=>$row, 'words'=>[]];
            }
            foreach ($this->s->db->query("SELECT * FROM $this->alias ORDER BY word_key$suffix") as $word) {
                if (!isset($ids[$word['tag_id']])) {
                    throw new RuntimeException('发现无主标签别名');
                }
                $pages[$ids[$word['tag_id']]]['words'][] = $word;
            }
        }
        return $pages;
    }

    private static function editorial(array $page): array
    {
        $tag = array_intersect_key($page, array_flip(array_slice(self::FIELDS, 0, 11)));
        foreach (self::JSON_FIELDS as $field) {
            $tag[$field] = json_decode($tag[$field], true, 32, JSON_THROW_ON_ERROR);
        }
        $tag['category_id'] = (int)$tag['category_id'];
        $tag['priority'] = (int)$tag['priority'];
        return $tag;
    }

    private static function rank(array $records): array
    {
        $rows = [];
        foreach ($records as $item) {
            $rows[$item['vod_id']] = [$item['vod_id'], $item['root_id'], $item['type_id']];
        }
        ksort($rows, SORT_NUMERIC);
        foreach (['hot','score','new'] as $key) {
            usort($records, static function ($a, $b) use ($key) {
                return $b[$key] <=> $a[$key] ?: $a['vod_id'] <=> $b['vod_id'];
            });
            foreach ($records as $i=>$row) {
                $rows[$row['vod_id']][] = $i + 1;
            }
        }
        return array_values($rows);
    }

    private function mapping(array $page): array
    {
        // 撤回须同时锁定活动版本和待恢复版本，避免核验后到切换指针前映射被改动。
        $lock = $this->s->db->inTransaction() ? ' FOR UPDATE' : '';
        $stmt = $this->s->db->prepare("SELECT vod_id,root_id,type_id,hot_rank,score_rank,new_rank FROM $this->map
            WHERE tag_id=? AND version=? ORDER BY vod_id$lock");
        $stmt->execute([$page['tag_id'], $page['active_version']]);
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            $rows[] = array_map('intval', $row);
        }
        return $rows;
    }

    // 与长尾发布器共用 Store 互斥锁。按主键只读分页，在 PHP 规范化后仅保留本批命中词。
    private function longtailKeys(array $wanted): array
    {
        if (!$wanted) {
            return [];
        }
        $db = $this->s->db;
        $table = $this->s->vod . '_longtail';
        $probe = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
        $probe->execute([$table]);
        if (!$probe->fetchColumn()) {
            return [];
        }
        $cursor = 0;
        $hits = [];
        $legacy = '';
        $column = $db->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
            AND table_name=? AND column_name='word_key'");
        $column->execute([$table]);
        if ($column->fetchColumn()) {
            foreach (array_chunk(array_keys($wanted), 500) as $chunk) {
                $keys = implode(',', array_fill(0, count($chunk), '?'));
                $lookup = $db->prepare("SELECT word_key FROM $table WHERE status=1 AND word_key IN ($keys)");
                $lookup->execute($chunk);
                $hits += array_fill_keys($lookup->fetchAll(PDO::FETCH_COLUMN), true);
            }
            $legacy = 'word_key IS NULL AND';
        }
        $read = $db->prepare("SELECT id,keyword FROM $table
            WHERE $legacy id>? AND status=1 ORDER BY id LIMIT 1000");
        do {
            $read->execute([$cursor]);
            $rows = $read->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($rows as $cursor=>$word) {
                $key = MovieKeywords::key($word);
                if (isset($wanted[$key])) {
                    $hits[$key] = true;
                }
            }
        } while (count($rows) === 1000 && count($hits) < count($wanted));
        return $hits;
    }

    // 实写和撤回都按即将生效的别名检查，撤回时不能拿现有别名代替历史别名。
    private function hasLongtailConflict(array $snapshots): bool
    {
        $wanted = [];
        foreach ($snapshots as $snapshot) {
            foreach ($snapshot['words'] as $word) {
                $wanted[$word['word_key']] = true;
            }
        }
        return (bool)$this->longtailKeys($wanted);
    }

    private static function digest(array $tag, int $status, string $reason, array $rows): string
    {
        ksort($tag);
        ksort($tag['match_rules']);
        foreach ($tag['faq'] as &$qa) {
            ksort($qa);
        }
        return hash('sha256', Store::json([$tag, $status, $reason, $rows]));
    }

    private function compare(array $tags, array $records, array $before): array
    {
        $sets = $existing = [];
        foreach ($tags as $slug=>$tag) {
            $sets[$slug] = array_map(static function ($v) { return $v['root_id']; }, $records[$slug]);
            if (($before[$slug]['page']['status'] ?? '') === '1') {
                $tags[$slug]['priority'] += 100; // 同批先对账旧页，再评估新页
            }
        }
        $query = $this->s->db->prepare("SELECT m.root_id,v.vod_douban_id,v.vod_name,v.vod_year
            FROM $this->map m JOIN {$this->s->vod} v ON v.vod_id=m.vod_id WHERE m.tag_id=? AND m.version=?");
        foreach ($before as $slug=>$snapshot) {
            $page = $snapshot['page'];
            if ($page['status'] === '1' && !isset($tags[$slug])) {
                $existing[$slug] = true;
                $tags[$slug] = self::editorial($page);
                $sets[$slug] = [];
                $query->execute([$page['tag_id'], $page['active_version']]);
                while ($row = $query->fetch()) {
                    $key = TagCandidates::workKey($row, (int)$row['root_id']);
                    if ($key !== '') {
                        $sets[$slug][$key] = (int)$row['root_id'];
                    }
                }
            }
        }
        return TagCandidates::compare($tags, $sets, $existing);
    }

    private function plan(array $tags, array $records, array $before, int $limit, array &$report): array
    {
        $owners = $changes = $wanted = [];
        foreach ($tags as $tag) {
            foreach (array_merge([$tag['tag_name']], $tag['aliases']) as $word) {
                $wanted[MovieKeywords::key($word)] = true;
            }
        }
        $reserved = $this->longtailKeys($wanted);
        $active = 0;
        foreach ($before as $slug=>$old) {
            $active += (int)($old['page']['status'] === '1');
            foreach ($old['words'] as $word) {
                $owners[$word['word_key']] = $slug;
            }
        }
        $decisions = $before ? $this->compare($tags, $records, $before) : $report['tags'];
        foreach ($tags as $slug=>$tag) {
            $page = $before[$slug]['page'] ?? [];
            $live = ($page['status'] ?? '') === '1';
            $decision = $decisions[$slug];
            $reason = $decision['decision'] === 'candidate' ? '' : $decision['decision'];
            // 站外明确复核前不放宽“在更”承诺。P1 固定下线此题，不以普通剧集凑数。
            if ($slug === 'mainland-ongoing-dramas') {
                $reason = 'p1_ongoing_hold';
            }
            // 无效片单仍需下线，别名冲突不能遮蔽作品不足等撤回原因。
            if (!in_array($reason, self::WITHDRAW, true)) {
                foreach (array_merge([$tag['tag_name']], $tag['aliases']) as $word) {
                    $key = MovieKeywords::key($word);
                    if (isset($reserved[$key])) {
                        $reason = 'longtail_conflict';
                        break;
                    }
                    if (($owners[$key] ?? $slug) !== $slug) {
                        $reason = 'alias_conflict';
                    }
                }
            }
            if (!empty($page['redirect_tag_id']) || ($page['status'] ?? '') === '2') {
                $reason = 'redirect_review';
            }
            if (!$live && !$reason && $active >= $limit) {
                $reason = 'limit';
            }
            $report['tags'][$slug] = ['decision'=>$reason ?: 'publish'] + $decision + $report['tags'][$slug];
            if ($reason) {
                ++$this->s->reviews;
                // 同意图也须人工审核合并。不得覆盖已有重定向、超额建页或因改稿冲突误撤旧页。
                if (in_array($reason, ['limit','redirect_review'], true)
                    || ($live && !in_array($reason, self::WITHDRAW, true))) {
                    continue;
                }
            }
            $status = !$reason ? 1 : ($live || ($page['status'] ?? '') === '3' ? 3 : 0);
            $active += (int)($status === 1) - (int)$live;
            $rows = $status === 1 ? self::rank($records[$slug]) : [];
            $hash = self::digest($tag, $status, $reason, $rows);
            if ($page && $page['content_hash'] === $hash && (int)$page['status'] === $status) {
                continue;
            }
            $changes[$slug] = compact('tag','status','reason','rows','hash');
        }
        $report['active'] = $active;
        return $changes;
    }

    private function write(array $page, array $words): int
    {
        $db = $this->s->db;
        $columns = implode('=?,', self::FIELDS) . '=?';
        $values = [];
        foreach (self::FIELDS as $key) {
            $values[] = $page[$key];
        }
        if (isset($page['tag_id'])) {
            $id = (int)$page['tag_id'];
            $db->prepare("UPDATE $this->page SET $columns WHERE tag_id=?")->execute(array_merge($values, [$id]));
            $db->prepare("DELETE FROM $this->alias WHERE tag_id=?")->execute([$id]);
        } else {
            $db->prepare("INSERT INTO $this->page SET $columns")->execute($values);
            $id = (int)$db->lastInsertId();
        }
        if ($words) {
            $add = $db->prepare("INSERT INTO $this->alias (tag_id,word_key,label,is_primary) VALUES (?,?,?,?)");
            foreach ($words as $word) {
                $add->execute([$id, $word['word_key'], $word['label'], $word['is_primary']]);
            }
        }
        return $id;
    }

    private function switchPage(array $change, array $old, string $date): void
    {
        $s = $this->s;
        $tag = $change['tag'];
        $words = [];
        if ($change['status'] === 1) {
            foreach (array_merge([$tag['tag_name']], $tag['aliases']) as $i=>$word) {
                $words[] = ['word_key'=>MovieKeywords::key($word), 'label'=>$word, 'is_primary'=>(int)($i === 0)];
            }
        }
        foreach (self::JSON_FIELDS as $field) {
            $tag[$field] = Store::json($tag[$field]);
        }
        $id = $this->write($tag + ['status'=>$change['status'], 'active_version'=>0, 'redirect_tag_id'=>null,
            'valid_count'=>count($change['rows']), 'review_reason'=>$change['reason'], 'content_hash'=>$change['hash'],
            'batch_id'=>$s->batch, 'updated_at'=>$date, 'checked_at'=>$date, 'created_at'=>$old['created_at'] ?? $date] + $old, $words);
        if (!$change['rows']) {
            return;
        }
        $version = $s->db->query("SELECT COALESCE(MAX(version),0)+1 FROM $this->map WHERE tag_id=$id")->fetchColumn();
        foreach (array_chunk($change['rows'], 250) as $chunk) {
            $sql = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?)'));
            $values = [];
            foreach ($chunk as $row) {
                array_push($values, $id, $version, ...$row);
            }
            $s->db->prepare("INSERT INTO $this->map (tag_id,version,vod_id,root_id,type_id,hot_rank,score_rank,new_rank)
                VALUES $sql")->execute($values);
        }
        $s->db->prepare("UPDATE $this->page SET active_version=? WHERE tag_id=?")->execute([$version, $id]);
    }

    private function transaction(callable $operation): array
    {
        $db = $this->s->db;
        $db->beginTransaction();
        try {
            $result = $operation();
            $db->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public function publish(array $tags, int $limit, int $now, string $inputHash): array
    {
        $s = $this->s;
        $before = $this->snapshot();
        $records = [];
        $report = TagCandidates::scan($s, $tags, $now, $records);
        $changes = $this->plan($tags, $records, $before, $limit, $report);
        if (!$changes || $s->dry) {
            $s->changes = count($changes);
            return $report;
        }
        $ids = $evidence = [];
        foreach ($changes as $slug=>$change) {
            foreach ($change['rows'] as $row) {
                $ids[$row[0]] = true;
            }
            if ($change['rows']) {
                $evidence[$slug] = hash('sha256', Store::json($records[$slug]));
            }
        }
        unset($records);
        if ($ids) {
            $selected = [];
            $keys = array_keys($ids);
            sort($keys, SORT_NUMERIC);
            TagCandidates::scan($s, array_intersect_key($tags, $changes), time(), $selected, $keys);
            foreach ($changes as $slug=>$change) {
                if ($change['rows'] && hash('sha256', Store::json($selected[$slug])) !== $evidence[$slug]) {
                    throw new RuntimeException('片库、权限或排序已变化，请重新计算');
                }
            }
        }
        $this->transaction(function () use ($s, $before, $changes, $now, $inputHash) {
            if ($this->snapshot(true) !== $before) {
                throw new RuntimeException('标签或别名并发变化，已停止发布');
            }
            foreach ($changes as $slug=>$change) {
                $this->switchPage($change, $before[$slug]['page'] ?? [], date('Y-m-d H:i:s', $now));
            }
            $after = $this->snapshot();
            if ($this->hasLongtailConflict(array_intersect_key($after, $changes))) {
                throw new RuntimeException('长尾词归属并发变化，已停止发布');
            }
            $audit = $s->db->prepare("INSERT INTO $s->audit
                (batch_id,vod_id,target,before_json,after_json,evidence_json,state) VALUES (?,0,'tag_page',?,?,?,'pending')");
            foreach ($changes as $slug=>$change) {
                if ($this->mapping($after[$slug]['page']) !== $change['rows']) {
                    throw new RuntimeException('新版本映射或名次不完整');
                }
                $old = Store::json($before[$slug] ?? null);
                $new = Store::json($after[$slug]);
                $audit->execute([$s->batch, $old, $new,
                    Store::json(['slug'=>$slug, 'input_sha256'=>$inputHash, 'reason'=>$change['reason'],
                        'batch_size'=>count($changes), 'snapshot_sha256'=>hash('sha256', $old . "\n" . $new)])]);
            }
            return [];
        });
        $s->changes = count($changes);
        return $report;
    }

    private function conflict(string $reason): array
    {
        ++$this->s->conflicts;
        return ['reason'=>$reason];
    }

    // 仅恢复当时已公开的作品，不要求同一批作品仍保持旧热度次序。拒绝缺失、改写或已失效的历史版本。
    private function canRestore(array $page): bool
    {
        if ($page['status'] !== '1') {
            return true;
        }
        $tag = self::editorial($page);
        $rows = $this->mapping($page);
        if (count($rows) < 6 || count($rows) !== (int)$page['valid_count']
            || self::digest($tag, 1, '', $rows) !== $page['content_hash']) {
            return false;
        }
        $records = [];
        $slug = $page['slug'];
        $result = TagCandidates::scan($this->s, [$slug=>$tag], time(), $records, array_column($rows, 0));
        $current = array_column($records[$slug], null, 'vod_id');
        if ($result['tags'][$slug]['decision'] !== 'candidate' || count($current) !== count($rows)) {
            return false;
        }
        foreach ($rows as $row) {
            if (($current[$row[0]]['root_id'] ?? null) !== $row[1] || $current[$row[0]]['type_id'] !== $row[2]) {
                return false;
            }
        }
        return true;
    }

    private static function auditSnapshots(array $entry, int $batchSize): ?array
    {
        try {
            $evidence = json_decode($entry['evidence_json'], true, 32, JSON_THROW_ON_ERROR);
            $after = json_decode($entry['after_json'], true, 32, JSON_THROW_ON_ERROR);
            $before = json_decode($entry['before_json'], true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return null;
        }
        $slug = $evidence['slug'] ?? null;
        if (!is_string($slug) || ($after['page']['slug'] ?? null) !== $slug
            || ($before !== null && (!is_array($before['words'] ?? null) || !isset($before['page']['tag_id'])
                || array_diff(self::FIELDS, array_keys($before['page']))))) {
            return null;
        }
        if (array_key_exists('batch_size', $evidence) || array_key_exists('snapshot_sha256', $evidence)) {
            $hash = hash('sha256', $entry['before_json'] . "\n" . $entry['after_json']);
            if (($evidence['batch_size'] ?? null) !== $batchSize || ($evidence['snapshot_sha256'] ?? null) !== $hash) {
                return null;
            }
        }
        return [$slug, $before, $after];
    }

    private function undo(string $batch): array
    {
        $s = $this->s;
        $where = "target='tag_page' AND vod_id=0";
        $read = $s->db->prepare("SELECT entry_id,before_json,after_json,evidence_json,state FROM $s->audit
            WHERE $where AND batch_id=? ORDER BY entry_id DESC" . ($s->dry ? '' : ' FOR UPDATE'));
        $read->execute([$batch]);
        $entries = $read->fetchAll();
        if (!$entries) {
            $probe = $s->db->prepare("SELECT 1 FROM $this->page WHERE batch_id=? LIMIT 1");
            $probe->execute([$batch]);
            if ($probe->fetchColumn()) {
                return $this->conflict('rollback_incomplete');
            }
            throw new RuntimeException('未找到标签批次');
        }
        $states = array_unique(array_column($entries, 'state'));
        if (!array_diff($states, ['undone','undo_pending'])) {
            return ['already_undone'=>true];
        }
        $latest = $s->db->query("SELECT batch_id FROM $s->audit WHERE $where AND state IN ('pending','applied')
            ORDER BY entry_id DESC LIMIT 1")->fetchColumn();
        if ($latest !== $batch || array_diff($states, ['pending','applied'])) {
            return $this->conflict('rollback_order');
        }
        $pages = $this->snapshot(!$s->dry);
        $owners = $restore = $expected = [];
        foreach ($pages as $slug=>$snapshot) {
            if ($snapshot['page']['batch_id'] === $batch) {
                $expected[$slug] = true;
            }
            foreach ($snapshot['words'] as $word) {
                $owners[$word['word_key']] = $slug;
            }
        }
        // 旧批次没有数量和摘要，仍可通过页面批号与审计逐一对应，禁止部分撤回。
        if (count($expected) !== count($entries)) {
            return $this->conflict('rollback_incomplete');
        }
        foreach ($entries as $entry) {
            $snapshots = self::auditSnapshots($entry, count($entries));
            if (!$snapshots) {
                return $this->conflict('rollback_audit');
            }
            [$slug, $before, $after] = $snapshots;
            if (!isset($expected[$slug]) || isset($restore[$slug])) {
                return $this->conflict('rollback_incomplete');
            }
            $page = $after['page'];
            if (($pages[$slug] ?? null) !== $after || $page['batch_id'] !== $batch
                || ($page['status'] === '1' && self::digest(self::editorial($page), 1, '', $this->mapping($page)) !== $page['content_hash'])) {
                return $this->conflict('rollback_snapshot');
            }
            if ($before === null) {
                // 保留 slug 墓碑与历史版本，防止新发布重用已撤回的版本号。
                $before = ['page'=>['status'=>'3','active_version'=>'0','valid_count'=>'0','redirect_tag_id'=>null,
                    'review_reason'=>'rolled_back','content_hash'=>str_repeat('0', 64)] + $page, 'words'=>[]];
            }
            if ($before['page']['tag_id'] !== $page['tag_id'] || $before['page']['slug'] !== $slug
                || !$this->canRestore($before['page'])) {
                return $this->conflict('rollback_ineligible');
            }
            foreach ($before['words'] as $word) {
                if (($owners[$word['word_key']] ?? $slug) !== $slug) {
                    return $this->conflict('rollback_alias');
                }
            }
            $restore[$slug] = $before;
        }
        if ($this->hasLongtailConflict($restore)) {
            return $this->conflict('rollback_longtail');
        }
        if (!$s->dry) {
            foreach ($restore as $snapshot) {
                $this->write($snapshot['page'], $snapshot['words']);
            }
            $s->db->prepare("UPDATE $s->audit SET state='undo_pending' WHERE $where AND batch_id=?")->execute([$batch]);
        }
        return ['restored'=>count($restore)];
    }

    public function rollback(string $batch): array
    {
        $result = $this->s->dry ? $this->undo($batch) : $this->transaction(function () use ($batch) {
            return $this->undo($batch);
        });
        $this->s->changes = $result['restored'] ?? 0;
        return $result;
    }

    public static function refresh(Store $s, bool $force, callable $refresh): array
    {
        return $s->refreshPending('tag_page', $force, $refresh);
    }
}
