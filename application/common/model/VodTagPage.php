<?php
namespace app\common\model;

use app\common\util\LongtailWords;
use app\common\util\MoviePlayback;
use app\common\util\VideoLanding;
use app\common\util\VideoTagRules;
use RuntimeException;
use think\Db;
use think\exception\PDOException;

/** 只读已发布版本。入口、详情、反查及 XML 共用游客可见性和成片校验。 */
class VodTagPage extends Base
{
    protected $name = 'vod_tag_page';
    private const RANKS = ['hot'=>'hot_rank', 'score'=>'score_rank', 'new'=>'new_rank'];
    private const VOD_FIELDS = 'vod_id,type_id,vod_name,vod_en,vod_time,vod_pic,vod_year,vod_status,vod_lock,'
        . 'vod_copyright,vod_pwd,vod_pwd_play,vod_jumpurl,vod_play_from,vod_play_url,vod_remarks,vod_points,'
        . 'vod_points_play,vod_douban_score,vod_state,vod_pubdate,vod_class,vod_area,vod_actor,vod_director,'
        . 'vod_isend,vod_total,vod_hits,vod_hits_week,vod_hits_month,vod_time_hits';

    // 允许先部署 PHP 后建表。拒绝将连接错误或未知列当作无数据。
    private static function missingTable(PDOException $e): void
    {
        if ((int)($e->getData()['PDO Error Info']['Driver Error Code'] ?? 0) !== 1146) {
            throw $e;
        }
    }

    private function pages(array $where = []): array
    {
        try {
            $rows = Db::name('VodTagPage')->where($where)->order('priority DESC,tag_id DESC')->select();
        } catch (PDOException $e) {
            self::missingTable($e);
            return [];
        }
        $tags = [];
        foreach ($rows as $row) {
            if (!VideoLanding::tagPath($row['slug'])) {
                continue;
            }
            foreach (['match_rules','aliases','seo_keywords','faq'] as $field) {
                $row[$field] = json_decode($row[$field], true, 32, JSON_THROW_ON_ERROR);
            }
            $tags[(int)$row['tag_id']] = $row;
        }
        return $tags;
    }

    private function published(array $where = []): array
    {
        return $this->pages(['status'=>1,'valid_count'=>['>=',6],'active_version'=>['>',0],
            'redirect_tag_id'=>['null','']] + $where);
    }

    /** 指定页取固定名次，禁止从下一页补位。跨类片单还要为各根分类取证。 */
    private function ranked(array $tag, string $sort, int $page): array
    {
        $rank = self::RANKS[$sort];
        $start = ($page - 1) * VideoLanding::PAGE_SIZE + 1;
        $end = min((int)$tag['valid_count'], $page * VideoLanding::PAGE_SIZE);
        if ($start > $end) {
            return [];
        }
        $rows = Db::name('VodTagMap')->where('tag_id', (int)$tag['tag_id'])->where('version', $tag['active_version'])
            ->whereBetween($rank, [$start, $end])->order($rank)->select();
        if (count($rows) !== $end - $start + 1) {
            throw new RuntimeException('标签映射版本或名次不完整');
        }
        return $rows;
    }

    /** 同批影片只取一次播放串。只返回通过活动映射、当前规则和游客权限检查的作品。 */
    private function verified(array $tags, array $maps, bool $render): array
    {
        if (!$maps) {
            return [];
        }
        $types = model('Type')->getCache('type_list') ?: [];
        $guest = empty($GLOBALS['config']['user']['status']) ? null : (model('Group')->getCache()[1] ?? []);
        $roots = VideoTagRules::roots($types, $guest);
        $players = config('vodplayer') ?: [];
        $ids = $out = [];
        $now = time();
        foreach ($maps as $m) {
            $id = (int)$m['tag_id'];
            if (isset($tags[$id]) && $tags[$id]['active_version'] == $m['version']) {
                $ids[(int)$m['vod_id']][$id] = $m;
            }
        }
        foreach (array_chunk(array_keys($ids), 100) as $chunk) {
            $rows = Db::name('Vod')->field(self::VOD_FIELDS)->whereIn('vod_id', $chunk)->select();
            foreach (Vod::withPublicScores($rows) as $v) {
                $root = $roots[$v['type_id']] ?? 0;
                if (!$root || !VideoTagRules::eligible($v, $now) || !MoviePlayback::sources($v, $players, true)) {
                    continue;
                }
                if ($render) {
                    $v['type'] = $types[$v['type_id']];
                    $v['type_1'] = $types[$v['type']['type_pid']] ?? ['type_id'=>0,'type_en'=>''];
                }
                $tokens = VideoTagRules::tokens($v);
                foreach ($ids[$v['vod_id']] as $id=>$m) {
                    $rules = $tags[$id]['match_rules'];
                    if ($root != $m['root_id'] || $v['type_id'] != $m['type_id']
                        || !in_array($root, $rules['roots'] ?? [(int)$tags[$id]['category_id']], true)
                        || !VideoTagRules::matches($rules, $v, $tokens, $now)) {
                        continue;
                    }
                    $out[$id][$v['vod_id']] = ['root'=>$root, 'card'=>$render ? self::card($v) : []];
                }
            }
        }
        return $out;
    }

    private static function card(array $vod): array
    {
        $url = mac_url_vod_detail($vod);
        if (strpos($url, MAC_PATH) !== 0 || strpos($url, '//') === 0 || preg_match('~[\x00-\x20\\\\]~', $url)) {
            throw new RuntimeException('非站内详情链接');
        }
        $pic = trim($vod['vod_pic']);
        // 海报使用站内相对路径或已配置的远程图片域，不接受采集字段中的任意协议。
        if (preg_match('~[\x00-\x20\\\\]~', $pic) || strpos($pic, '//') === 0
            || (parse_url($pic, PHP_URL_SCHEME) !== null && (!preg_match('~^https?://~i', $pic)
                || !parse_url($pic, PHP_URL_HOST) || parse_url($pic, PHP_URL_USER) !== null
                || !in_array(parse_url($pic, PHP_URL_HOST), [
                    parse_url(mac_canonical_url(MAC_PATH), PHP_URL_HOST),
                    parse_url($GLOBALS['config']['upload']['remoteurl'] ?? '', PHP_URL_HOST),
                ], true)))) {
            $pic = '';
        }
        return ['url'=>$url, 'vod_pic'=>$pic] + array_intersect_key($vod,
            array_flip(['vod_name','vod_year','display_score','score_source']));
    }

    private function currentMaps()
    {
        return Db::name('VodTagMap')->alias('m')->field('m.*')
            ->join('__VOD_TAG_PAGE__ p', 'p.tag_id=m.tag_id AND p.active_version=m.version')
            ->where('p.status', 1)->where('p.valid_count', '>=', 6);
    }

    /**
     * 复核默认首屏和调用方指定的名次或影片。首屏验证足量后不扫描整张大表。
     * 返回 [有效标签, 按标签及影片 ID 索引的实时卡片]。
     */
    private function checked(array $tags, array $extra = [], bool $render = false): array
    {
        if (!$tags) {
            return [[], []];
        }
        $first = $maps = $proofIds = $groups = [];
        try {
            // 广场和多片反查按同一批标签读取首屏，不逐标签查询。
            $batch = $this->currentMaps()->whereIn('m.tag_id', array_keys($tags))
                ->whereBetween('m.hot_rank', [1, VideoLanding::PAGE_SIZE])->order('m.tag_id,m.hot_rank')->select();
            foreach ($batch as $mapping) {
                $id = $mapping['tag_id'];
                if ($mapping['version'] == $tags[$id]['active_version']) {
                    $groups[$id][] = $mapping;
                }
            }
            foreach ($tags as $id=>$tag) {
                $rows = $groups[$id] ?? [];
                if (count($rows) !== min((int)$tag['valid_count'], VideoLanding::PAGE_SIZE)) {
                    throw new RuntimeException('标签首屏版本或名次不完整');
                }
                $first[$id] = array_column($rows, 'vod_id');
                foreach (array_diff($tag['match_rules']['roots'] ?? [], array_column($rows, 'root_id')) as $root) {
                    $proof = Db::name('VodTagMap')->where('tag_id', $id)->where('version', $tag['active_version'])
                        ->where('root_id', $root)->limit(VideoLanding::PAGE_SIZE)->select();
                    $rows = array_merge($rows, $proof);
                }
                $proofIds[$id] = array_column($rows, 'vod_id');
                $maps = array_merge($maps, $rows);
            }
        } catch (PDOException $e) {
            self::missingTable($e);
            return [[], []];
        }
        $good = $this->verified($tags, array_merge($maps, $extra), $render);
        foreach ($tags as $id=>$tag) {
            // 二页、排序、反查额外加载的作品不得改变首屏入围条件。
            $films = array_intersect_key($good[$id] ?? [], array_flip($proofIds[$id]));
            $ids = array_values(array_intersect($first[$id], array_keys($films)));
            // 跨类的额外映射只能证明根分类覆盖，不算首屏可展示作品。
            if (count($ids) < 6 || array_diff($tag['match_rules']['roots'] ?? [], array_column($films, 'root'))) {
                unset($tags[$id]);
                continue;
            }
            $tags[$id]['ids'] = array_map('intval', $ids);
        }
        return [$tags, $good];
    }

    public function active(): array
    {
        return $this->checked($this->published())[0];
    }

    public function hasVisible(): bool
    {
        foreach ($this->published() as $id=>$tag) {
            if ($this->checked([$id=>$tag])[0]) {
                return true;
            }
        }
        return false;
    }

    public function byWord(string $word): ?array
    {
        $key = LongtailWords::key($word);
        if ($key === '' || mb_strlen($key, 'UTF-8') > 96) {
            return null;
        }
        try {
            $id = (int)Db::name('VodTagAlias')->where('word_key', $key)->value('tag_id');
        } catch (PDOException $e) {
            self::missingTable($e);
            return null;
        }
        return $id ? ($this->checked($this->published(['tag_id'=>$id]))[0][$id] ?? null) : null;
    }

    public function forVod(int $vodId): array
    {
        return $this->forVideos([$vodId]);
    }

    public function forVideos(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        try {
            // 限定活动版本，避免多次重算后把回滚保留的历史映射全部读回 PHP。
            $rows = $this->currentMaps()->whereIn('m.vod_id', array_map('intval', $ids))
                ->order('p.priority DESC,m.hot_rank,m.tag_id')->select();
        } catch (PDOException $e) {
            self::missingTable($e);
            return [];
        }
        if (!$rows) {
            return [];
        }
        $tags = $this->published(['tag_id'=>['in', array_unique(array_column($rows, 'tag_id'))]]);
        [$tags, $good] = $this->checked($tags, $rows);
        $hits = [];
        foreach ($rows as $row) {
            $id = $row['tag_id'];
            if (isset($tags[$id], $good[$id][$row['vod_id']]) && $row['version'] == $tags[$id]['active_version']) {
                $hits[$id][] = (int)$row['vod_id'];
            }
        }
        $result = [];
        foreach ($hits as $id=>$films) {
            $result[$id] = ['ids'=>$films] + $tags[$id];
        }
        return $result;
    }

    public function resolve(array $route): array
    {
        $result = ['tag'=>null, 'replacement'=>null, 'films'=>[], 'context'=>[]];
        if (!isset(self::RANKS[$route['sort'] ?? '']) || !VideoLanding::tagPath($route['slug'] ?? '', $route['page'] ?? 0)) {
            return $result;
        }
        $tags = $this->pages(['slug'=>$route['slug']]);
        if (!$tags) {
            return $result;
        }
        $tag = reset($tags);
        $id = (int)$tag['tag_id'];
        $target = (int)$tag['redirect_tag_id'];
        if (in_array((int)$tag['status'], [2,3], true) && $target && $target !== $id) {
            $result['tag'] = $tag;
            $result['replacement'] = $this->checked($this->published(['tag_id'=>$target]))[0][$target] ?? null;
            return $result;
        }
        if ((int)$tag['status'] !== 1 || $target || !$tag['active_version'] || $tag['valid_count'] < 6
            || $route['page'] > ceil($tag['valid_count'] / VideoLanding::PAGE_SIZE)) {
            return $result;
        }
        $first = $route['sort'] === 'hot' && $route['page'] === 1;
        try {
            $page = $first ? [] : $this->ranked($tag, $route['sort'], $route['page']);
            // 非默认排序的 canonical 指向同页号热度序列。首屏已由 checked 复核。
            $canonical = $route['sort'] !== 'hot' && $route['page'] > 1
                ? $this->ranked($tag, 'hot', $route['page']) : [];
        } catch (PDOException $e) {
            self::missingTable($e);
            return $result;
        }
        [$visible, $good] = $this->checked($tags, array_merge($page, $canonical), true);
        if (!isset($visible[$id]) || ($canonical && !array_intersect(array_column($canonical, 'vod_id'), array_keys($good[$id])))) {
            return $result;
        }
        $ids = $first ? $visible[$id]['ids'] : array_column($page, 'vod_id');
        $current = [];
        foreach ($ids as $vodId) {
            if (isset($good[$id][$vodId])) {
                $current[] = (int)$vodId;
                $result['films'][] = $good[$id][$vodId]['card'];
            }
        }
        if ($current) {
            $result['tag'] = $tag;
            $result['context'] = ['tag'=>$tag, 'page'=>$route['page'], 'ids'=>$current];
        }
        return $result;
    }

    public function sitemapItems(string $mode = 'urlset'): array
    {
        $tags = $this->active();
        $items = [];
        if ($mode === 'urlset') {
            if ($tags) {
                $items[] = ['label'=>'全部影视标签', 'url'=>mac_canonical_url(MAC_PATH . 'tag/')];
            }
            if (model('SeoLinks')->hasKw()) {
                $items[] = ['label'=>'热搜广场', 'url'=>mac_canonical_url(MAC_PATH . 'kw/')];
            }
        }
        foreach ($tags as $tag) {
            if ($mode === 'rss' && strtotime($tag['updated_at']) < time() - 7 * 86400) {
                continue;
            }
            $items[] = ['label'=>$tag['tag_name'], 'url'=>mac_canonical_url(VideoLanding::tagPath($tag['slug']))];
        }
        return $items;
    }
}
