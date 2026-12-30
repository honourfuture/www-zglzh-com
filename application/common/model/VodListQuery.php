<?php
namespace app\common\model;

use think\Db;

/** 排序阶段只处理主键和必要的数值。所有候选都先通过同一组可见性、分类与搜索条件。 */
final class VodListQuery
{
    private $where;
    private $bind;
    private $batches = [null];
    private $ranks = [];

    public function __construct(array $where, $bind = null)
    {
        if (isset($where['vod_id']) && is_array($where['vod_id'])
            && is_string($where['vod_id'][0]) && strtolower($where['vod_id'][0]) === 'in') {
            $ids = $where['vod_id'][1];
            $ids = array_unique(array_map('intval', is_array($ids) ? $ids : explode(',', $ids)));
            $this->batches = array_chunk($ids, 100);
            unset($where['vod_id']);
        }
        $this->where = $where;
        $this->bind = $bind;
    }

    private function query($batch, $signal = false)
    {
        $query = Db::name('Vod');
        if ($signal) {
            // 由信号表的有序范围驱动，先校验影片再 LIMIT，不丢弃低于全站 Top N 的分类热门影片。
            $query->table('(__VOD_SIGNAL__ STRAIGHT_JOIN __VOD__ ON signal_vod_id=vod_id)');
        }
        $where = $this->where;
        $raw = $where['_string'] ?? '';
        unset($where['_string']);
        if ($batch !== null) {
            $where['vod_id'] = ['in', $batch];
        }
        return $query->where($where)->where($raw, $this->bind);
    }

    public function count()
    {
        $total = 0;
        foreach ($this->batches as $batch) {
            $total += $this->query($batch)->count();
        }
        return $total;
    }

    // 高选择性的组合筛选先缩小到少量主键，避免为一个稀疏分类遍历所有 TMDB 评分。
    public function narrowCandidates()
    {
        if ($this->batches === [null]) {
            $ids = $this->query(null)->limit(1001)->column('vod_id');
            // 计数可能尚在缓存期，集合已变大时不能截断。
            if (count($ids) <= 1000) {
                $this->batches = array_chunk($ids, 100);
            }
        }
    }

    // 加索引前后允许独立发版。按列序探测，不能假定生产索引名称，更不能在请求里建索引。
    private static function hasHitIndex($field): bool
    {
        $table = Db::name('Vod')->getTable();
        $ordered = VodListCache::remember('count:index:' . $table, 600, static function () use ($table) {
            $indexes = [];
            foreach (Db::query("SHOW INDEX FROM $table") as $key) {
                $indexes[$key['Key_name']][$key['Seq_in_index']] = $key['Column_name'];
            }
            $ordered = [];
            foreach ($indexes as $columns) {
                if (($columns[1] ?? '') === 'vod_status' && ($columns[3] ?? '') === 'vod_id') {
                    $ordered[] = $columns[2];
                }
            }
            return $ordered;
        });
        return in_array($field, $ordered, true);
    }

    // 站内排序，以及后台、API 传入的普通排序。超长候选集各批只取前 offset+limit 个再全局归并。
    public function ids($order, int $offset, int $limit, string $condition = ''): array
    {
        if (!$this->batches || $limit < 1) {
            return [];
        }
        if (count($this->batches) === 1) {
            // 安装库为 MyISAM，单列点击索引并不保证同分的主键次序。
            // 先走单列索引取足，再仅对末位同分的集合按 ID 补齐，兼容升序与旧库。
            if (preg_match('/^(vod_hits(?:_week|_month)?) (asc|desc),vod_id desc$/iD', $order, $match)
                && (strtolower($match[2]) === 'asc' || !self::hasHitIndex($match[1]))) {
                $field = $match[1];
                $rows = $this->candidates($field, $match[2], $offset + $limit, $condition);
                $scores = array_column($rows, $field);
                $ids = array_column($rows, 'vod_id');
                array_multisort($scores, strtolower($match[2]) === 'asc' ? SORT_ASC : SORT_DESC,
                    SORT_NUMERIC, $ids, SORT_DESC, SORT_NUMERIC);
                return array_slice($ids, $offset, $limit);
            }
            return $this->query($this->batches[0])->where($condition)->order($order)
                ->limit($offset, $limit)->column('vod_id');
        }
        $keys = [];
        foreach (explode(',', $order ?: 'vod_id asc') as $term) {
            if (!preg_match('/^\s*(vod_\w+)(?:\s+(asc|desc))?\s*$/iD', $term, $m)) {
                throw new \InvalidArgumentException('批量影片排序字段无效');
            }
            $keys[$m[1]] = strtolower($m[2] ?? 'asc') === 'asc' ? 1 : -1;
        }
        $keys += ['vod_id' => -1];
        $batchOrder = [];
        foreach ($keys as $field => $direction) {
            $batchOrder[$field] = $direction === 1 ? 'asc' : 'desc';
        }
        $rows = [];
        foreach ($this->batches as $batch) {
            $part = $this->query($batch)->where($condition)->field(implode(',', array_keys($keys)))
                ->order($batchOrder)->limit($offset + $limit)->select();
            $rows = array_merge($rows, $part);
        }
        usort($rows, static function ($a, $b) use ($keys) {
            foreach ($keys as $field => $direction) {
                if ($cmp = $a[$field] <=> $b[$field]) {
                    return $direction * $cmp;
                }
            }
            return 0;
        });
        return array_column(array_slice($rows, $offset, $limit), 'vod_id');
    }

    // 排序只指定一个索引列，避免周榜、热门榜因跨表次序或升降序混用而临时排序。
    // 多读一条检测末尾同分，遇到并列只重取这一分值，交给调用者完成精确次序。
    private function candidates($field, $direction, $need, $condition, $extra = ''): array
    {
        $rows = [];
        foreach ($this->batches as $batch) {
            $signal = in_array($field, ['rank_week','rank_popular','tmdb_score'], true);
            $fields = "vod_id,$field" . $extra;
            $part = $this->query($batch, $signal)->where($condition)->field($fields)
                ->order($field, $direction)->limit($need + 1)->select();
            if (count($part) > $need) {
                $next = array_pop($part);
                $last = end($part)[$field];
                if ($last == $next[$field]) {
                    while ($part && end($part)[$field] == $last) {
                        array_pop($part);
                    }
                    $ties = $this->query($batch, $signal)->where($condition)->field($fields)->where($field, '=', $last);
                    if (!$extra) {
                        // 点击或评分相同的可能有数万条。只补齐本页边界所需的 ID。
                        $ties->order($field === 'tmdb_score' ? 'signal_vod_id' : 'vod_id', 'desc')
                            ->limit($need - count($part));
                    }
                    $part = array_merge($part, $ties->select());
                }
            }
            $rows = array_merge($rows, $part);
        }
        return $rows;
    }

    private function scoreIds($direction, $offset, $limit): array
    {
        $need = $offset + $limit;
        $valid = 'vod_douban_score > 0 AND vod_douban_score <= 10';
        $missing = "(vod_douban_score IS NULL OR NOT ($valid))";
        $scores = array_column($this->candidates('vod_douban_score', $direction, $need, $valid),
            'vod_douban_score', 'vod_id');
        if (Vod::hasSignals()) {
            $tmdb = 'tmdb_score > 0 AND tmdb_score <= 10';
            $scores += array_column($this->candidates('tmdb_score', $direction, $need, "$tmdb AND $missing"),
                'tmdb_score', 'vod_id');
            $signals = Db::name('VodSignal')->getTable();
            $missing .= " AND NOT EXISTS (SELECT 1 FROM $signals WHERE signal_vod_id=vod_id AND $tmdb)";
        }
        $ids = array_keys($scores);
        array_multisort($scores, $direction === 'asc' ? SORT_ASC : SORT_DESC, SORT_NUMERIC, $ids, SORT_DESC, SORT_NUMERIC);
        $page = array_slice($ids, $offset, $limit);
        // 只在跨越有分/无分边界时才访问未评分集合，两种方向都把未评分作品放在最后。
        if (count($page) < $limit) {
            $page = array_merge($page, $this->ids('vod_id desc', max(0, $offset - count($ids)),
                $limit - count($page), $missing));
        }
        return $page;
    }

    public function publicIds(string $by, string $direction, bool $rank, bool $paged, int $offset, int $limit): array
    {
        if ($by === 'score') {
            return $this->scoreIds($direction, $offset, $limit);
        }
        if ($by === 'rnd') {
            // 只取随机起点之后的一小段合格主键，尾部不够时绕回。稀疏主键不需要构造全表 range。
            $max = (int)Db::name('Vod')->max('vod_id');
            $pivot = mt_rand(1, max(1, $max));
            $size = max(48, $limit);
            $ids = $this->ids('vod_id asc', 0, $size, "vod_id >= $pivot");
            $ids = array_merge($ids, $this->ids('vod_id asc', 0, $size - count($ids), "vod_id < $pivot"));
            shuffle($ids);
            return array_slice($ids, 0, $limit);
        }
        $local = 'vod_' . $by;
        $weekly = $by === 'hits_week';
        $period = $weekly || $by === 'hits_month';
        $strict = $rank || !$paged;
        $now = time();
        $start = $weekly ? strtotime('-' . date('w') . ' days', strtotime('today')) : strtotime(date('Y-m-01'));
        $page = [];
        $exclude = '';
        if (($weekly || ($by === 'hits' && !$rank)) && Vod::hasSignals()) {
            $signal = $weekly ? 'rank_week' : 'rank_popular';
            $rows = $this->candidates($signal, $direction, $offset + $limit, "$signal > 0",
                $weekly ? ',vod_hits,vod_time_hits,vod_hits_week' : ',vod_hits');
            $onlyWeek = $weekly && $strict;
            if ($rows || ($onlyWeek && Db::name('VodSignal')->where($signal, '>', 0)->value($signal))) {
                $metrics = [];
                foreach ($rows as $row) {
                    $id = $row['vod_id'];
                    $this->ranks[$id] = $row[$signal];
                    $metrics[$id] = $onlyWeek ? 0 : (!$weekly ? $row['vod_hits'] :
                        ($row['vod_time_hits'] >= $start && $row['vod_time_hits'] <= $now
                        && $row[$local] <= $row['vod_hits'] ? $row[$local] : 0));
                }
                $ids = array_keys($metrics);
                $sort = $direction === 'asc' ? SORT_ASC : SORT_DESC;
                $scores = array_values($this->ranks);
                array_multisort($scores, $sort, SORT_NUMERIC, $metrics, $sort, SORT_NUMERIC,
                    $ids, $onlyWeek ? SORT_ASC : SORT_DESC, SORT_NUMERIC);
                $page = array_slice($ids, $offset, $limit);
                if ($onlyWeek || count($page) === $limit) {
                    return $page;
                }
                $offset = max(0, $offset - count($ids));
                $limit -= count($page);
                $signals = Db::name('VodSignal')->getTable();
                $exclude = "NOT EXISTS (SELECT 1 FROM $signals WHERE signal_vod_id=vod_id AND $signal > 0)";
            }
        }
        if (!$period) {
            $order = "$local $direction" . ($by === 'hits' ? ',vod_id desc' : '');
            return array_merge($page, $this->ids($order, $offset, $limit, $exclude));
        }

        // 周/月未重置和异常值等价于 0。升序时先翻零值段，降序时先翻有效段，独立榜单只取有效段。
        $valid = "vod_time_hits BETWEEN $start AND $now AND $local > 0 AND $local <= vod_hits";
        $segments = [$valid => "$local $direction,vod_id desc"];
        if (!$strict) {
            $segments["NOT ($valid)"] = 'vod_id desc';
            if ($direction === 'asc') {
                $segments = array_reverse($segments, true);
            }
        }
        foreach ($segments as $condition => $order) {
            $condition = $exclude ? "$exclude AND ($condition)" : $condition;
            $ids = $this->ids($order, 0, $offset + $limit, $condition);
            $part = array_slice($ids, $offset, $limit);
            $page = array_merge($page, $part);
            $limit -= count($part);
            if (!$limit) {
                break;
            }
            $offset = max(0, $offset - count($ids));
        }
        return $page;
    }

    public function rows(array $ids, $field, string $by = ''): array
    {
        $result = [];
        $addId = is_string($field) && $field !== '*' && !preg_match('/(?:^|,)\s*vod_id\s*(?:,|$)/i', $field);
        foreach (array_chunk($ids, 100) as $batch) {
            $query = Db::name('Vod')->where('vod_id', 'in', $batch);
            $query->where(array_intersect_key($this->where, array_flip(['vod_status','type_id','type_id|type_id_1'])));
            $rows = $query->field($addId ? "vod_id,$field" : $field)->select();
            $map = array_column($rows, null, 'vod_id');
            foreach ($batch as $id) {
                if (isset($map[$id])) {
                    $row = $map[$id];
                    if ($addId) {
                        unset($row['vod_id']);
                    }
                    if (isset($this->ranks[$id])) {
                        $row[$by === 'hits_week' ? 'rank_week' : 'rank_popular'] = $this->ranks[$id];
                    }
                    $result[] = $row;
                }
            }
        }
        return $result;
    }
}
