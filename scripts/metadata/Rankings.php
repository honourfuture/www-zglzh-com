<?php
namespace Zglzh\Metadata;

use RuntimeException;

final class Rankings
{
    private $store;
    private $players;

    public function __construct(Store $store)
    {
        $this->store = $store;
        $this->players = require dirname(__DIR__, 2) . '/application/extra/vodplayer.php';
    }

    public function clean(): int
    {
        $s = $this->store;
        $count = $last = 0;
        do {
            $rows = $s->db->query("SELECT vod_id,vod_hits,vod_hits_week,vod_hits_month,vod_time_hits FROM $s->vod
                WHERE vod_id>$last AND (vod_hits_week>vod_hits OR vod_hits_month>vod_hits OR
                (vod_time_hits=0 AND (vod_hits_week BETWEEN 1 AND 1000 OR vod_hits_month BETWEEN 1 AND 1000)))
                ORDER BY vod_id LIMIT 500")->fetchAll();
            foreach ($rows as $row) {
                $last = (int)$row['vod_id'];
                $reset = [];
                foreach (['vod_hits_week','vod_hits_month'] as $field) {
                    if ($row[$field] > $row['vod_hits'] || (!$row['vod_time_hits'] && $row[$field] <= 1000)) {
                        $reset[$field] = 0;
                    }
                }
                $s->change('ranking', $last, $row, $reset, ['reason'=>'impossible_or_unvisited_counter'],
                    array_intersect_key($row, array_flip(['vod_hits','vod_time_hits'])));
                ++$count;
            }
        } while (count($rows) === 500);
        return $count;
    }

    private function playable(array $vod): bool
    {
        $groups = explode('$$$', $vod['vod_play_url']);
        foreach (explode('$$$', $vod['vod_play_from']) as $index => $player) {
            if (empty($this->players[$player]['status']) || empty($groups[$index])) {
                continue;
            }
            foreach (explode('#', $groups[$index]) as $episode) {
                $parts = explode('$', $episode);
                $url = trim($parts[1] ?? $parts[0]);
                if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http','https'], true)
                    || trim((string)parse_url($url, PHP_URL_PATH), '/') === '' || parse_url($url, PHP_URL_USER) !== null) {
                    continue;
                }
                $host = trim(parse_url($url, PHP_URL_HOST), '[]');
                if (filter_var($host, FILTER_VALIDATE_IP)
                    ? filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
                    : strpos($host, '.') !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    // 单次顺序扫描窄字段，只有片名命中的行才读取大播放串，避免对榜单逐条全表 LIKE。
    private function local(array $charts): array
    {
        $s = $this->store;
        $names = $hits = [];
        foreach ($charts as $key => $chart) {
            $item = $chart['item'];
            foreach ([$item['title'], $item['original_title'] ?? ''] as $name) {
                $title = Matcher::titleKey($name);
                if ($title !== '') {
                    $names[$title][$key] = $key;
                }
            }
        }
        $last = 0;
        do {
            $rows = $s->db->query("SELECT vod_id,vod_name FROM $s->vod WHERE vod_id>$last AND vod_status=1
                AND vod_lock=0 AND vod_copyright=0 AND vod_play_from<>'' ORDER BY vod_id LIMIT 2000")->fetchAll();
            foreach ($rows as $row) {
                $last = (int)$row['vod_id'];
                $keys = $names[Matcher::titleKey($row['vod_name'])] ?? [];
                if (!$keys) {
                    continue;
                }
                $vod = $s->db->query("SELECT v.vod_id,v.vod_name,v.vod_year,v.type_id,v.vod_actor,v.vod_douban_id,
                    v.vod_douban_score,v.vod_level,v.vod_status,v.vod_lock,v.vod_copyright,v.vod_pic,v.vod_pic_slide,
                    v.vod_play_from,v.vod_play_url,t.type_name,p.type_name parent_name FROM $s->vod v
                    LEFT JOIN $s->type t ON t.type_id=v.type_id LEFT JOIN $s->type p ON p.type_id=t.type_pid
                    WHERE v.vod_id=$last AND v.vod_status=1 AND v.vod_lock=0 AND v.vod_copyright=0")->fetch();
                if (!$vod || !$this->playable($vod)) {
                    continue;
                }
                foreach ($keys as $key) {
                    $hits[$key][$last] = $vod;
                }
            }
        } while (count($rows) === 2000);
        return $hits;
    }

    private function candidates(Catalog $catalog, array $charts): array
    {
        $s = $this->store;
        $hits = $this->local($charts);
        $matches = [];
        foreach ($hits as $key => $rows) {
            $chart = $charts[$key];
            $item = $catalog->detail($chart['item']);
            if (!$item) {
                throw new RuntimeException("榜单详情缺失 $key，保留旧榜");
            }
            $eligible = [];
            foreach ($rows as $id => $vod) {
                $match = Matcher::match($vod, [$item]);
                if (!$match['candidate']) {
                    $s->review(['vod_id'=>$id, 'name'=>$vod['vod_name']] + $match);
                    continue;
                }
                $eligible[$id] = $vod;
            }
            if (count($eligible) !== 1) {
                if ($eligible) {
                    $s->review(['reason'=>'duplicate_local_versions','external'=>$key,'vod_ids'=>array_keys($eligible)]);
                }
                continue;
            }
            $id = key($eligible);
            $matches[$id][$item['source']][] = ['vod'=>current($eligible), 'item'=>$item, 'chart'=>$chart];
        }
        $ranked = [];
        foreach ($matches as $id => $sources) {
            if (count($sources['tmdb'] ?? []) > 1 || count($sources['douban'] ?? []) > 1) {
                $s->review(['vod_id'=>$id, 'reason'=>'multiple_chart_versions']);
                continue;
            }
            if (isset($sources['tmdb'], $sources['douban'])) {
                $movie = $sources['tmdb'][0]['item'];
                $subject = $sources['douban'][0]['item'];
                if ($movie['media_type'] !== $subject['media_type'] || $movie['year'] != $subject['year']) {
                    $s->review(['vod_id'=>$id, 'reason'=>'source_version_conflict']);
                    continue;
                }
            }
            $vod = $sources['tmdb'][0]['vod'] ?? $sources['douban'][0]['vod'];
            $week = $popular = $score = 0;
            $evidence = [];
            foreach ($sources as $source => $entries) {
                ['item'=>$item,'chart'=>$chart] = $entries[0];
                $factor = ($item['chinese'] ? 1.25 : 1) * ($source === 'douban' ? 0.8 : 1);
                $week += isset($chart['week']) ? $factor * 10000 / sqrt($chart['week']) : 0;
                $popular += isset($chart['popular']) ? $factor * 10000 / sqrt($chart['popular']) : 0;
                $score = Catalog::score($item) ?: $score;
                $evidence[$source] = ['id'=>$item['id'], 'type'=>$item['media_type'], 'year'=>$item['year'],
                    'week'=>$chart['week'] ?? null, 'popular'=>$chart['popular'] ?? null];
            }
            $score = $vod['vod_douban_score'] > 0 && $vod['vod_douban_score'] <= 10 ? $vod['vod_douban_score'] : $score;
            $ranked[$id] = ['vod'=>$vod, 'rank_week'=>(int)round($week), 'rank_popular'=>(int)round(0.65*$week + 0.35*$popular),
                'score'=>$score, 'year'=>$item['year'], 'evidence'=>$evidence];
        }
        uasort($ranked, function ($a, $b) {
            return $b['rank_popular'] <=> $a['rank_popular'] ?: $a['vod']['vod_id'] <=> $b['vod']['vod_id'];
        });
        return $ranked;
    }

    public function sync(Catalog $catalog, int $pages): array
    {
        $s = $this->store;
        // 先完整拉取、校验和选片，再允许更新，空榜或 API 出错时不清空原推荐。
        $ranked = $this->candidates($catalog, $catalog->charts($pages));
        if (!$ranked || !max(array_column($ranked, 'rank_week'))) {
            throw new RuntimeException('周榜无高置信度可播命中，保留旧榜和推荐');
        }
        $levels = [];
        $slides = $hots = 0;
        $year = (int)date('Y');
        foreach ($ranked as $id => $rank) {
            $row = $rank['vod'];
            if (!in_array((int)$row['vod_level'], [0,1,9], true)
                || min((int)$row['vod_year'], $rank['year']) < $year-1 || max((int)$row['vod_year'], $rank['year']) > $year) {
                continue;
            }
            if ($slides < 9 && $rank['rank_week'] >= 2000 && $rank['score'] >= 7 && Cover::eligible($row)) {
                $levels[$id] = 9;
                ++$slides;
            } elseif ($hots < 25 && $rank['score'] >= 6 && trim($row['vod_pic']) !== '') {
                $levels[$id] = 1;
                ++$hots;
            }
        }
        if (!$slides) {
            $s->review(['reason'=>'no_eligible_slides', 'message'=>'没有符合条件的轮播片，请检查 RANK_IMAGE_HOSTS 和片源，过期轮播会下架']);
        }
        $previous = $s->hasSignals ? $s->db->query("SELECT * FROM $s->signal WHERE rank_week>0 OR rank_popular>0")->fetchAll() : [];
        $oldLevels = $s->db->query("SELECT vod_id,vod_name,vod_level,vod_lock FROM $s->vod WHERE vod_level IN (1,9) AND vod_lock=0")->fetchAll();
        $conflicts = $s->conflicts;
        foreach ($ranked as $id => $rank) {
            $row = $rank['vod'];
            $guard = array_diff_key($row, array_flip(['vod_id','type_name','parent_name']));
            if (!$s->change('heat', $id, $s->getSignal($id), array_intersect_key($rank, array_flip(['rank_week','rank_popular'])),
                $rank['evidence'], $guard)) {
                continue;
            }
            if (isset($levels[$id])) {
                $s->change('ranking', $id, $row, ['vod_level'=>$levels[$id]], $rank['evidence'], $guard);
            }
        }
        if ($s->conflicts > $conflicts) {
            throw new RuntimeException('榜单写入时影片已变动，未清退原榜，请核对审计并重跑');
        }
        foreach ($previous as $row) {
            $id = (int)$row['signal_vod_id'];
            if (!isset($ranked[$id])) {
                $s->change('heat', $id, $row, ['rank_week'=>0,'rank_popular'=>0], ['reason'=>'off_chart']);
            }
        }
        foreach ($oldLevels as $row) {
            $id = (int)$row['vod_id'];
            if (!isset($levels[$id])) {
                $s->change('ranking', $id, $row, ['vod_level'=>0], ['reason'=>'expired_recommendation'],
                    ['vod_lock'=>0,'vod_name'=>$row['vod_name']]);
            }
        }
        return ['matched'=>count($ranked), 'slides'=>$slides, 'recommended'=>$hots, 'cleaned'=>$this->clean()];
    }
}
