<?php
namespace Zglzh\Metadata;

use PDO;
use RuntimeException;

/** MyISAM 也能使用。先提交审计，再按原值条件更新，意外中断时 prepared 仍可回滚。 */
final class Store
{
    private const FIELDS = [
        'metadata' => ['vod_year', 'vod_area', 'vod_lang', 'vod_director', 'vod_actor',
            'vod_blurb', 'vod_content', 'vod_score', 'vod_douban_score', 'vod_douban_id', 'vod_en'],
        'ranking' => ['vod_hits_week', 'vod_hits_month', 'vod_level', 'vod_pic_slide'],
        'rating' => ['tmdb_score'],
        'heat' => ['rank_week', 'rank_popular'],
        'domains' => ['vod_play_url', 'vod_pic', 'vod_down_url'],
    ];
    private const EMPTY_SIGNAL = ['tmdb_score' => '0.0', 'rank_week' => '0', 'rank_popular' => '0'];

    public $db;
    public $vod;
    public $type;
    public $signal;
    public $hasSignals;
    public $batch;
    public $dry;
    public $directory;
    public $changes = 0;
    public $reviews = 0;
    public $conflicts = 0;
    public $audit;
    private $purpose;

    public function __construct(array $config, bool $dry, string $batch, bool $inlinePreview = false, string $purpose = 'metadata')
    {
        $this->purpose = $purpose;
        $prefix = $config['prefix'];
        if (!preg_match('/^[a-zA-Z0-9_]*$/D', $prefix) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $config['database'])) {
            throw new RuntimeException('请检查站点数据库名称和表前缀');
        }
        $this->dry = $dry;
        $this->batch = $batch;
        $this->vod = $prefix . 'vod';
        $this->type = $prefix . 'type';
        $this->signal = $prefix . 'vod_signal';
        $this->audit = $prefix . 'vod_audit';
        $dsn = $config['dsn'] ?: "mysql:host={$config['hostname']};port={$config['hostport']};dbname={$config['database']}";
        $this->db = new PDO($dsn, $config['username'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_STRINGIFY_FETCHES => true,
        ]);
        $this->db->exec("SET NAMES utf8mb4");
        $this->db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        $database = $this->db->query('SELECT DATABASE()')->fetchColumn();
        if ($database !== $config['database']) {
            throw new RuntimeException('DSN 选择的库与站点库名不一致');
        }
        $key = sha1($database . '/' . $prefix);
        if (!$this->db->query("SELECT GET_LOCK('vod_sync_$key',0)")->fetchColumn()) {
            throw new RuntimeException('当前库已有校对、热榜、长尾词、采集、域名替换或回滚任务运行中');
        }
        $this->db->query("SELECT vod_id FROM $this->vod LIMIT 0");
        // 热榜预览直接输出待审行，不创建任何目录。校对预览仍需在站外保存续跑断点。
        if ((!$dry || !$inlinePreview) && $purpose !== 'existing') {
            $home = getenv('HOME') ?: getenv('USERPROFILE');
            $base = getenv('VOD_STATE_DIR') ?: ($home ? $home . '/.zglzh' : '');
            if (!$base || (!is_dir($base) && !mkdir($base, 0700, true))) {
                throw new RuntimeException('请配置 Web 根目录以外的 VOD_STATE_DIR');
            }
            $root = realpath(dirname(__DIR__, 2)) . DIRECTORY_SEPARATOR;
            $this->directory = realpath($base) . DIRECTORY_SEPARATOR . sha1($dsn . '/' . $prefix) . DIRECTORY_SEPARATOR;
            if (!realpath($base) || is_link(rtrim($this->directory, DIRECTORY_SEPARATOR))
                || stripos($this->directory, $root) === 0 || (!is_dir($this->directory) && !mkdir($this->directory, 0700))) {
                throw new RuntimeException('状态目录须可写且位于 Web 根目录以外');
            }
        }
        if ($purpose === 'collect') {
            return; // 采集复用站外目录与互斥锁，入库仍由 MacCMS 负责。
        }
        if (!$dry && $purpose !== 'existing') {
            $this->db->exec("CREATE TABLE IF NOT EXISTS $this->audit (
                entry_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, batch_id VARCHAR(48) NOT NULL,
                vod_id INT UNSIGNED NOT NULL, target VARCHAR(16) NOT NULL,
                before_json LONGTEXT NOT NULL, after_json LONGTEXT NOT NULL, evidence_json TEXT NOT NULL,
                state VARCHAR(12) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY batch_entries (batch_id,entry_id), KEY vod_entries (vod_id,entry_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if ($purpose === 'domains') {
            return;
        }
        if (!$dry && !in_array($purpose, ['tags', 'existing'], true)) {
            $this->db->exec("CREATE TABLE IF NOT EXISTS $this->signal (
                signal_vod_id INT UNSIGNED PRIMARY KEY, tmdb_score DECIMAL(3,1) NOT NULL DEFAULT 0,
                rank_week INT UNSIGNED NOT NULL DEFAULT 0, rank_popular INT UNSIGNED NOT NULL DEFAULT 0,
                KEY week_order (rank_week), KEY popular_order (rank_popular)
            ) ENGINE=InnoDB");
        }
        $probe = $this->db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
        $probe->execute([$this->signal]);
        $this->hasSignals = (bool)$probe->fetchColumn();
    }

    public static function json($value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // 两个发布器共享刷新逻辑，确认范围仅限本 target 在刷新开始前已提交的待办。
    public function refreshPending(string $target, bool $force, callable $refresh): array
    {
        if ($this->dry) {
            return [];
        }
        if ($force) {
            $probe = $this->db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
            $probe->execute([$this->audit]);
            if (!$probe->fetchColumn()) {
                return $refresh();
            }
        }
        $where = "target=? AND vod_id=0 AND state IN ('pending','undo_pending')";
        $query = $this->db->prepare("SELECT MAX(entry_id) FROM $this->audit WHERE $where");
        $query->execute([$target]);
        $last = $query->fetchColumn();
        if (!$last && !$force) {
            return [];
        }
        $result = $refresh();
        if ($last) {
            $this->db->prepare("UPDATE $this->audit SET state=IF(state='pending','applied','undone')
                WHERE $where AND entry_id<=?")->execute([$target, $last]);
        }
        return $result;
    }

    public function review(array $info): void
    {
        if ($this->directory === null) {
            echo self::json(['review'=>$info]) . PHP_EOL;
            $this->reviews++;
            return;
        }
        $line = self::json($info) . "\n";
        if (file_put_contents($this->directory . $this->batch . '.review.jsonl', $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('无法保存待审报告');
        }
        $this->reviews++;
    }

    public function getSignal(int $id): array
    {
        if (!$this->hasSignals) {
            return self::EMPTY_SIGNAL;
        }
        return $this->db->query("SELECT * FROM $this->signal WHERE signal_vod_id=$id")->fetch() ?: self::EMPTY_SIGNAL;
    }

    public function assertResumable(): void
    {
        if (!$this->dry) {
            $query = $this->db->prepare("SELECT 1 FROM $this->audit WHERE batch_id=? AND state='undone' LIMIT 1");
            $query->execute([$this->batch]);
            if ($query->fetchColumn()) {
                throw new RuntimeException('该批次已执行回滚，请新开校对批次');
            }
        }
    }

    public function change(string $target, int $id, array $before, array $values, array $evidence = [], array $guard = []): bool
    {
        if (($target === 'domains') !== ($this->purpose === 'domains')
            || !isset(self::FIELDS[$target]) || array_diff(array_keys($values), self::FIELDS[$target])
            || array_diff_key($values, $before) || $id < 1) {
            throw new RuntimeException('拒绝非白名单字段或缺少原值的更新');
        }
        $after = [];
        foreach ($values as $key => $value) {
            if ((string)$value !== (string)$before[$key]) {
                $after[$key] = (string)$value;
            }
        }
        if (!$after) {
            return true;
        }
        $old = [];
        foreach ($after as $key => $value) {
            $old[$key] = (string)$before[$key];
        }
        if (isset($guard['vod_name'])) {
            $evidence['vod_name'] = $guard['vod_name'];
        }
        if ($this->dry) {
            if ($target !== 'domains') {
                echo self::json(['vod_id'=>$id, 'target'=>$target, 'before'=>$old, 'after'=>$after, 'evidence'=>$evidence]) . PHP_EOL;
            }
            $this->changes++;
            return true;
        }
        $side = in_array($target, ['rating', 'heat'], true);
        $table = $side ? $this->signal : $this->vod;
        $pk = $side ? 'signal_vod_id' : 'vod_id';
        $guardFields = ['vod_name', 'vod_year', 'vod_actor', 'type_id', 'vod_douban_id', 'vod_douban_score',
            'vod_status', 'vod_lock', 'vod_copyright', 'vod_play_url', 'vod_play_from', 'vod_pic', 'vod_pic_slide',
            'vod_hits', 'vod_time_hits', 'vod_level'];
        if (array_diff(array_keys($guard), $guardFields)) {
            throw new RuntimeException('未知校验字段');
        }
        $audit = $this->db->prepare("INSERT INTO $this->audit
            (batch_id,vod_id,target,before_json,after_json,evidence_json,state) VALUES (?,?,?,?,?,?,'prepared')");
        $audit->execute([$this->batch, $id, $target, self::json($old), self::json($after), self::json($evidence)]);
        $entry = $this->db->lastInsertId();
        $set = implode(',', array_map(function ($key) { return "$key=?"; }, array_keys($after)));
        $where = "$pk=$id";
        $args = array_values($after);
        foreach ($old + ($side ? [] : $guard) as $key => $value) {
            $where .= " AND BINARY $key=BINARY ?";
            $args[] = $value;
        }
        if ($side && !isset($before['signal_vod_id'])) {
            $columns = implode(',', array_keys($after));
            $params = implode(',', array_fill(0, count($after), '?'));
            $sql = "INSERT INTO $table ($pk,$columns) SELECT $id,$params FROM $this->vod WHERE vod_id=$id";
            $args = array_values($after);
        } else {
            $sql = "UPDATE $table SET $set WHERE $where";
        }
        // 空信号行与不存在等价。回滚首次插入时，若其他任务已写入另一类信号则保留它。
        if ($side && isset($evidence['undo']) && !array_diff_assoc(array_replace($before, $after), self::EMPTY_SIGNAL + ['signal_vod_id' => (string)$id])) {
            $sql = "DELETE FROM $table WHERE $pk=$id AND tmdb_score=? AND rank_week=? AND rank_popular=?";
            $args = [$before['tmdb_score'], $before['rank_week'], $before['rank_popular']];
        }
        if ($side && $guard) {
            $sql .= " AND EXISTS (SELECT 1 FROM $this->vod v WHERE v.vod_id=$id";
            foreach ($guard as $key => $value) {
                $sql .= " AND BINARY v.$key=BINARY ?";
                $args[] = $value;
            }
            $sql .= ')';
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        $ok = $stmt->rowCount() === 1;
        $state = $ok ? 'applied' : 'skipped';
        $this->db->exec("UPDATE $this->audit SET state='$state' WHERE entry_id=$entry");
        if (!$ok) {
            $this->review(['reason'=>'concurrent_change', 'vod_id'=>$id, 'entry_id'=>$entry, 'fields'=>array_keys($old)]);
            $this->conflicts++;
            return false;
        }
        $this->changes++;
        return true;
    }

    public function rollback(string $batch, ?callable $onChange = null): void
    {
        // 防止从域名工具回滚评分等其他批次，或绕开域名工具的缓存刷新。
        $scope = $this->purpose === 'domains' ? "target='domains'" : "target NOT IN ('domains','tag_page','longtail')";
        $last = PHP_INT_MAX;
        $found = false;
        do {
            $read = $this->db->prepare("SELECT * FROM $this->audit WHERE batch_id=? AND $scope AND entry_id<?
                AND state IN ('applied','prepared','undone') ORDER BY entry_id DESC LIMIT 100");
            $read->execute([$batch, $last]);
            $entries = $read->fetchAll();
            foreach ($entries as $entry) {
                $found = true;
                $last = (int)$entry['entry_id'];
                if ($entry['state'] === 'undone') {
                    continue;
                }
                $target = $entry['target'];
                $id = (int)$entry['vod_id'];
                $old = json_decode($entry['before_json'], true, 512, JSON_THROW_ON_ERROR);
                $new = json_decode($entry['after_json'], true, 512, JSON_THROW_ON_ERROR);
                if (!isset(self::FIELDS[$target]) || !$new || array_keys($old) !== array_keys($new)
                    || array_diff(array_keys($new), self::FIELDS[$target])) {
                    throw new RuntimeException('审计字段校验失败');
                }
                $columns = implode(',', array_keys($old));
                $now = in_array($target, ['rating','heat'], true) ? $this->getSignal($id)
                    : $this->db->query("SELECT $columns FROM $this->vod WHERE vod_id=$id")->fetch();
                if (!$now || array_diff_assoc($old, $now)) {
                    $evidence = json_decode($entry['evidence_json'], true, 512, JSON_THROW_ON_ERROR);
                    $guard = [];
                    if (isset($evidence['vod_name']) || isset($new['vod_level'])) {
                        $identity = $this->db->query("SELECT vod_name,vod_lock FROM $this->vod WHERE vod_id=$id")->fetch();
                        if (!$identity || $identity['vod_lock'] || (isset($evidence['vod_name']) && $identity['vod_name'] !== $evidence['vod_name'])) {
                            $now = false;
                        } else {
                            $guard = $identity;
                        }
                    }
                    if (!$now || array_diff_assoc($new, $now)) {
                        $this->review(['reason'=>'rollback_conflict', 'entry_id'=>$last, 'vod_id'=>$id, 'fields'=>array_keys($new)]);
                        $this->conflicts++;
                        continue;
                    }
                    if (!$this->change($target, $id, $now, $old, ['undo'=>$last, 'original_batch'=>$batch], $guard)) {
                        continue;
                    }
                    if (!$this->dry && $onChange) {
                        $onChange($id);
                    }
                }
                // 已还原的条目不可再次操作，即便后来另一批写入同一个值。
                if (!$this->dry) {
                    $this->db->exec("UPDATE $this->audit SET state='undone' WHERE entry_id=$last");
                }
            }
        } while (count($entries) === 100);
        if (!$found) {
            throw new RuntimeException('未找到该批次的可回滚记录');
        }
    }
}
