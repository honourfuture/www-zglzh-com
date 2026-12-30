<?php
namespace Zglzh\Metadata;

use PDO;
use RuntimeException;

final class Proofread
{
    private $store;
    private $catalog;

    public function __construct(Store $store, Catalog $catalog)
    {
        $this->store = $store;
        $this->catalog = $catalog;
    }

    // 固定本批的 ID 和优先顺序，避免更新年份、评分后按 OFFSET 翻页跳过记录。
    private function queue(string $scope): array
    {
        $s = $this->store;
        $ids = [];
        $append = function (string $sql) use (&$ids, $s) {
            $stmt = $s->db->query($sql);
            while (($id = $stmt->fetchColumn()) !== false) {
                $ids[(int)$id] = true;
            }
        };
        $published = "SELECT vod_id FROM $s->vod WHERE vod_status=1";
        if ($scope !== 'recent') {
            $append("$published AND vod_level>0 ORDER BY vod_level DESC,vod_id");
            $append("$published ORDER BY vod_time DESC,vod_id DESC LIMIT 100");
            foreach ([1,2,3,4] as $type) {
                $append("$published AND (type_id_1=$type OR type_id=$type) ORDER BY vod_time DESC,vod_id DESC LIMIT 25");
            }
            if ($s->hasSignals) {
                $append("SELECT signal_vod_id FROM $s->signal WHERE rank_week>0 OR rank_popular>0 ORDER BY rank_week DESC,rank_popular DESC");
            }
            foreach (['vod_hits','vod_hits_week','vod_hits_month'] as $field) {
                $append("$published ORDER BY $field DESC,vod_id DESC LIMIT 2000");
            }
        }
        if ($scope === 'hot') {
            return array_keys($ids);
        }

        // recent / all 共用一次主键扫描。只传年份和缺项标记，不在库内按正文表达式全表排序。
        // 先保留上面的热门队列，再按近期缺项、近期完整、其余缺项、其余完整分别追加，组内 ID 升序。
        $recent = "vod_status=1 AND vod_year IN ('2024','2025','2026')";
        $filter = $scope === 'recent' ? " AND $recent" : '';
        $buckets = [[], [], [], []];
        $last = 0;
        $end = (int)$s->db->query("SELECT MAX(vod_id) FROM $s->vod")->fetchColumn();
        while ($last < $end) {
            $rows = $s->db->query("SELECT vod_id,vod_year,($recent) AS is_recent,
                (vod_score IN (0,1) OR TRIM(vod_actor)='' OR TRIM(vod_blurb)='' OR TRIM(vod_content)='') AS missing_data
                FROM $s->vod FORCE INDEX (PRIMARY) WHERE vod_id>$last AND vod_id<=$end$filter
                ORDER BY vod_id LIMIT 1000")->fetchAll();
            if (!$rows) {
                break;
            }
            foreach ($rows as $row) {
                $last = (int)$row['vod_id'];
                if (!isset($ids[$last])) {
                    $bad = $row['missing_data'] || !preg_match('/^[1-9][0-9]{3}$/D', $row['vod_year']);
                    $buckets[($row['is_recent'] ? 0 : 2) + ($bad ? 0 : 1)][] = $last;
                }
            }
        }
        return array_merge(array_keys($ids), ...$buckets);
    }

    private static function save(string $path, array $data): void
    {
        $json = Store::json($data);
        if (file_put_contents($path . '.tmp', $json, LOCK_EX) !== strlen($json) || !rename($path . '.tmp', $path)) {
            throw new RuntimeException('断点写入失败');
        }
    }

    public function run(string $scope, int $limit, bool $resume): array
    {
        $s = $this->store;
        $base = $s->directory . $s->batch;
        if ($resume) {
            $s->assertResumable();
            if (!is_file($base . '.queue.json') || !is_file($base . '.state.json')) {
                throw new RuntimeException('缺少该批次的断点文件，请检查数据库、运行用户和状态目录');
            }
            $queue = json_decode(file_get_contents($base . '.queue.json'), true, 512, JSON_THROW_ON_ERROR);
            $state = json_decode(file_get_contents($base . '.state.json'), true, 512, JSON_THROW_ON_ERROR);
            if ($state['dry'] !== $s->dry || ($scope && $scope !== $state['scope']) || count($queue) !== $state['total']) {
                throw new RuntimeException('续跑必须沿用同一 dry-run 模式和范围');
            }
        } else {
            $scope = $scope ?: 'hot';
            $queue = $this->queue($scope);
            $state = ['dry'=>$s->dry, 'scope'=>$scope, 'position'=>0, 'total'=>count($queue)];
            self::save($base . '.queue.json', $queue);
            self::save($base . '.state.json', $state);
        }
        $stop = min(count($queue), $state['position'] + $limit);
        while ($state['position'] < $stop) {
            $ids = array_slice($queue, $state['position'], min(50, $stop - $state['position']));
            $keys = implode(',', array_map('intval', $ids));
            $rows = $s->db->query("SELECT v.vod_id,v.type_id,v.vod_name,v.vod_year,v.vod_area,v.vod_lang,
                v.vod_actor,v.vod_director,v.vod_blurb,v.vod_content,v.vod_douban_score,v.vod_douban_id,v.vod_score,
                v.vod_lock,t.type_name,p.type_name parent_name FROM $s->vod v
                LEFT JOIN $s->type t ON v.type_id=t.type_id LEFT JOIN $s->type p ON p.type_id=t.type_pid
                WHERE v.vod_id IN ($keys)")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
            foreach ($ids as $id) {
                $vod = $rows[$id] ?? null;
                if (!$vod || $vod['vod_lock']) {
                    $s->review(['vod_id'=>$id,'reason'=>$vod ? 'locked' : 'missing']);
                } else {
                    $this->correct($id, $vod);
                }
                ++$state['position'];
                self::save($base . '.state.json', $state);
            }
        }
        return $state;
    }

    private function correct(int $id, array $vod): void
    {
        $s = $this->store;
        [$match, $db] = $this->catalog->lookup($vod);
        $item = $match['candidate'];
        if (!$item) {
            $s->review(['vod_id'=>$id,'name'=>$vod['vod_name'],'year'=>$vod['vod_year']] + $match);
            return;
        }
        $evidence = ['source'=>$item['source'], 'id'=>$item['id'], 'type'=>$item['media_type'],
            'season'=>$item['season'] ?? 0, 'confidence'=>$match['confidence'], 'douban_id'=>$vod['vod_douban_id']];
        $fields = Catalog::fields($vod, $item, $db);
        $guard = array_intersect_key($vod, array_flip(['vod_name','type_id','vod_actor','vod_year','vod_lock','vod_douban_id','vod_douban_score']));
        if (!$s->change('metadata', $id, $vod, $fields, $evidence, $guard)) {
            return;
        }
        if ($item['source'] === 'tmdb' && Catalog::score($item)) {
            $s->change('rating', $id, $s->getSignal($id), ['tmdb_score'=>number_format(Catalog::score($item), 1, '.', '')],
                $evidence, array_replace($guard, array_intersect_key($fields, $guard)));
        }
    }
}
