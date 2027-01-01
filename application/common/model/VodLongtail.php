<?php
namespace app\common\model;

use app\common\util\LongtailWords;
use app\common\util\MoviePlayback;
use app\common\util\VideoTagRules;
use think\Db;

/** 入口、RSS 和独立页共用同一套网址与可展示条件。 */
class VodLongtail extends Base
{
    protected $name = 'vod_longtail';
    private const CANDIDATES = 192;
    private const SITEMAP_SIZE = 500;
    private const TERM_FIELDS = 'id,slug,vod_id,keyword,intent,source,status,updated_at,score';
    private const CHECK_FIELDS = 'vod_id,type_id,vod_status,vod_lock,vod_copyright,vod_pwd,vod_pwd_play,vod_jumpurl,'
        . 'vod_play_from,vod_play_url,vod_remarks,vod_points,vod_points_play,vod_douban_score,vod_name,vod_year,'
        . 'vod_area,vod_class,vod_lang,vod_actor,vod_director,vod_pubdate,vod_blurb,vod_content,vod_total,vod_state,vod_serial,vod_isend';

    public static function url($slug)
    {
        return preg_match('/^[a-f0-9]{40}$/D', $slug) ? MAC_PATH . 'kw/' . $slug . '.html' : '';
    }

    public static function canPublish(array $vod)
    {
        return !empty($vod['vod_status']) && empty($vod['vod_lock']) && empty($vod['vod_copyright'])
            && empty($vod['vod_pwd']) && empty($vod['vod_pwd_play']) && empty($vod['vod_jumpurl']);
    }

    // 公开页与站点地图按游客详情权限判断，即使生成请求来自已登录的管理员。
    public static function publicTypes(array $types)
    {
        $guest = empty($GLOBALS['config']['user']['status']) ? null : (model('Group')->getCache()[1] ?? []);
        return self::filterPublicTypes($types, $guest);
    }

    // CLI 直接读取游客组，不初始化前台会话或写入站点缓存。null 仅表示会员模块已关闭。
    public static function filterPublicTypes(array $types, ?array $guest)
    {
        return array_filter($types, static function ($type) use ($guest) {
            $id = $type['type_id'];
            return (int)($type['type_status'] ?? 1) === 1 && ($guest === null ||
                (!empty($guest['group_popedom'][$id][2]) && strpos(',' . ($guest['group_type'] ?? ''), ",$id,") !== false));
        });
    }

    public static function root(array $types, int $id): int
    {
        $seen = [];
        while (isset($types[$id]) && !isset($seen[$id])) {
            $type = $types[$id];
            if (empty($type['type_name']) || (int)($type['type_status'] ?? 1) !== 1
                || (int)($type['type_mid'] ?? 1) !== 1 || preg_match('/预告|解说|花絮|剪辑/u', $type['type_name'])) {
                break;
            }
            if (empty($type['type_pid'])) {
                return $id;
            }
            $seen[$id] = true;
            $id = (int)$type['type_pid'];
        }
        return 0;
    }

    // “可直接播放”必须有游客播放权，试看权限不能代替播放权。
    public static function playableTypes(array $types): array
    {
        $guest = empty($GLOBALS['config']['user']['status']) ? null : (model('Group')->getCache()[1] ?? []);
        return array_filter(self::filterPublicTypes($types, $guest), static function ($type) use ($guest) {
            return $guest === null || !empty($guest['group_popedom'][$type['type_id']][3]);
        });
    }

    private static function present(string $value): bool
    {
        $text = LongtailWords::normalize(strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return !in_array(mb_strtolower($text, 'UTF-8'), ['', '暂无','未知','内详','不详','待定','佚名','0','n/a','null','unknown'], true);
    }

    public static function completeSeries(array $vod, array $lines): bool
    {
        $total = (int)$vod['vod_total'];
        if (!$total || !$vod['vod_isend'] || ($vod['vod_serial'] && (string)$total !== (string)$vod['vod_serial'])
            || preg_match('/更新至|更新到|连载/u', $vod['vod_remarks'] . $vod['vod_state'])
            || (preg_match('/(?:全|共|第)\s*(\d+)\s*[集话]/u', $vod['vod_remarks'], $matches) && (int)$matches[1] !== $total)) {
            return false;
        }
        // 只有同一路正片从第一集连续到最后一集，才有足够证据回答总集数。
        $complete = false;
        foreach ($lines as $line) {
            $episodes = $line['episodes'] ?? [];
            if ($episodes && max(array_keys($episodes)) > $total) {
                return false;
            }
            if (count($episodes) === $total && array_keys($episodes) === range(1, $total)) {
                $complete = true;
            }
        }
        return $complete;
    }

    // 按当前资料重建四类模板中明示的主体和筛选条件，避免换片、改地区或修正年份后继续承诺旧版本。
    private static function matchesTemplate(array $term, array $vod, int $root): bool
    {
        if (($term['source'] ?? '') !== 'template' || $root < 1 || $root > 4) {
            return true;
        }
        $word = $term['keyword'];
        $prefix = $suffix = '';
        if ($term['intent'] === 'combo') {
            // 旧电影组合允许省略字段或使用分类名，演员、导演和别名另按原规则核对。
            if (!preg_match('/^.+(?:电影|电视剧|综艺|动漫).+/u', $word) || preg_match('/主演的《|执导的《|又名/u', $word)) {
                return true;
            }
            if ($root === 1 && !preg_match('/^\d{4}.+电影.+/u', $word)) {
                return true;
            }
            $area = preg_split('~[,、;/|]+~u', LongtailWords::normalize($vod['vod_area']))[0];
            $genre = preg_split('~[,、;/|]+~u', LongtailWords::normalize($vod['vod_class']))[0];
            if ($root === 1 && (!$area || !$genre)) {
                return substr($word, 0, 4) === $vod['vod_year'];
            }
            $prefix = LongtailWords::videoSubject($root, $vod['vod_year'], $area, $genre);
            if ($prefix === '') {
                return false;
            }
        } elseif (preg_match('/(选集|往期节目|多少集|嘉宾名单|节目简介|故事简介|剧情介绍|播放线路|演员表)$/uD', $word, $match)) {
            $suffix = $match[1];
            if ($root === 1 && !preg_match('/版）|选集|往期节目|多少集|嘉宾名单|节目简介|故事简介/u', $word)) {
                return true;
            }
        } else {
            return true;
        }
        $name = LongtailWords::videoName($vod['vod_name'], $root);
        if ($name === '') {
            return false;
        }
        $key = LongtailWords::key($word);
        $version = LongtailWords::videoVersion($vod);
        return $key === LongtailWords::key($prefix . $name . $suffix)
            || ($version && $key === LongtailWords::key($prefix . $name . '（' . $version . '版）' . $suffix));
    }

    // CLI 保留人工词、入口批量展示、独立页三处共用相同的证据。
    public static function supported(array $term, array $vod, array $lines, int $root = 0): bool
    {
        $word = $term['keyword'];
        $key = LongtailWords::key($word);
        if (preg_match('/第(\d+)季/u', $word, $season)
            && LongtailWords::parseTitle(mb_convert_kana($vod['vod_name'], 'as', 'UTF-8'))[1] !== (int)$season[1]) {
            return false;
        }
        $remarks = trim($vod['vod_remarks'] ?? '');
        if ($key === '' || LongtailWords::blocked($key) || !$lines || $vod['vod_points'] || $vod['vod_points_play']
            || !self::matchesTemplate($term, $vod, $root)
            || preg_match('/预告|花絮|抢先看|即将上映|暂无资源/u', $remarks . ($vod['vod_state'] ?? ''))) {
            return false;
        }
        if ((strpos($word, '评分') !== false && empty($vod['display_score']))
            || (strpos($word, '豆瓣评分') !== false && $vod['score_source'] !== '豆瓣')
            || (stripos($word, 'TMDB评分') !== false && $vod['score_source'] !== 'TMDB')) {
            return false;
        }
        if (preg_match('/剧情介绍|剧情简介|故事简介|节目简介|讲的是什么/u', $word)
            && !self::present($vod['vod_content'] ?? '') && !self::present($vod['vod_blurb'] ?? '')) {
            return false;
        }
        if ((preg_match('/演员表|演员名单|主演/u', $word) && !self::present($vod['vod_actor'] ?? ''))
            || (preg_match('/导演是谁|执导/u', $word) && !self::present($vod['vod_director'] ?? ''))
            || (preg_match('/上映时间|什么时候上映/u', $word)
                && !self::present($vod['vod_pubdate'] ?? '') && !preg_match('/^\d{4}$/D', $vod['vod_year'] ?? ''))) {
            return false;
        }
        if (preg_match('/^(.+?)(主演|执导)的《/u', $word, $person)) {
            $field = $person[2] === '主演' ? 'vod_actor' : 'vod_director';
            $names = preg_split('~[,，、;；/／|]+~u', $vod[$field]);
            if (!in_array(LongtailWords::key($person[1]), array_map([LongtailWords::class, 'key'], $names), true)) {
                return false;
            }
        }
        if (preg_match('/(嘉宾|主持|配音)(?:名单|阵容|是谁)/u', $word, $role)) {
            $description = strip_tags(($vod['vod_blurb'] ?? '') . ' ' . ($vod['vod_content'] ?? ''));
            if (!preg_match('/' . $role[1] . '(?:名单|阵容|人)?\s*[：:]\s*([\p{L}]{2,})/u', $description, $match)
                || !self::present($match[1])) {
                return false;
            }
        }
        if (preg_match('/选集|往期节目/u', $word) && !array_filter(array_column($lines, 'episodes'))) {
            return false;
        }
        if (preg_match('/多少集|总集数/u', $word) && !self::completeSeries($vod, $lines)) {
            return false;
        }
        if (strpos($word, '免费') !== false && !in_array($remarks, ['免费','免费观看'], true)) {
            return false;
        }
        if (strpos($word, '未删减') !== false && !in_array($remarks, ['未删减','未删减版'], true)) {
            return false;
        }
        if (strpos($word, '完整版') !== false) {
            $allowed = strpos($word, '高清完整版') !== false ? ['高清完整版','HD完整版'] : ['完整版','高清完整版','HD完整版'];
            return in_array($remarks, $allowed, true);
        }
        return true;
    }

    // 只允许限定结果集的前台查询。未安装长尾表时旧页面仍可使用。
    private static function limited($query, int $limit): array
    {
        try {
            return $query->limit($limit)->select();
        } catch (\think\exception\PDOException $e) {
            if ((int)($e->getData()['PDO Error Info']['Driver Error Code'] ?? 0) === 1146) {
                return [];
            }
            throw $e;
        }
    }

    private static function allowedTypes(array $roots = [], array $typeIds = []): array
    {
        $allowed = [];
        $types = model('Type')->getCache('type_list') ?: [];
        foreach (self::playableTypes($types) as $id=>$type) {
            $root = self::root($types, (int)$id);
            if ($root && (!$roots || in_array($root, $roots)) && (!$typeIds || in_array($id, $typeIds))) {
                $allowed[$id] = $root;
            }
        }
        return $allowed;
    }

    // 先限制候选再取播放串。第一批全部失效时仍复核余下候选。
    private static function visibleTerms(array $candidates, array $allowed, int $size = 100): \Generator
    {
        if (!$allowed) {
            return;
        }
        foreach (array_chunk($candidates, $size) as $rows) {
            $ids = array_unique(array_column($rows, 'vod_id'));
            $movies = Db::name('Vod')->field(self::CHECK_FIELDS)->where('vod_id', 'in', $ids)
                ->where('type_id', 'in', array_keys($allowed))->select();
            $eligible = $lines = $episodes = [];
            foreach ($rows as $row) {
                if (preg_match('/选集|往期节目|多少集|总集数/u', $row['keyword'])) {
                    $episodes[$row['vod_id']] = true;
                }
            }
            foreach (Vod::withPublicScores($movies) as $vod) {
                if (VideoTagRules::eligible($vod, time())) {
                    $id = $vod['vod_id'];
                    $eligible[$id] = $vod;
                    $lines[$id] = MoviePlayback::sources($vod, config('vodplayer'), empty($episodes[$id]), isset($episodes[$id]));
                }
            }
            foreach ($rows as $row) {
                $id = $row['vod_id'];
                if (!isset($eligible[$id]) || !self::url($row['slug'])) {
                    continue;
                }
                $vod = $eligible[$id];
                if (!self::supported($row, $vod, $lines[$id], $allowed[$vod['type_id']])) {
                    continue;
                }
                yield $row + ['url'=>self::url($row['slug']), 'root_id'=>$allowed[$vod['type_id']], 'type_id'=>(int)$vod['type_id']]
                    + array_intersect_key($vod, array_flip(['vod_name','vod_year','vod_area','vod_lang','vod_class']));
            }
        }
    }

    public function hasVisible(): bool
    {
        // 与 P1 广场的四个分区一致。其他根下的合法旧词仍能通过原独立地址访问。
        $allowed = self::allowedTypes([1,2,3,4]);
        if (!$allowed) {
            return false;
        }
        $first = self::ranked([], [], 12);
        if (self::visibleTerms($first, $allowed)->valid()) {
            return true;
        }
        return count($first) === 12 && self::visibleTerms(array_slice(self::ranked([]), 12), $allowed)->valid();
    }

    private static function ranked(array $vodIds, array $types = [], int $limit = self::CANDIDATES): array
    {
        $query = Db::name('VodLongtail')->alias('t')->field('t.' . str_replace(',', ',t.', self::TERM_FIELDS))
            ->where('t.status', 1)->order('t.score DESC,t.id DESC');
        // 详情按 detail_order 等值取本片。首页按 home_order 取热门，频道须先限定子树。
        if (count($vodIds) === 1) {
            return self::limited($query->where('t.vod_id', (int)reset($vodIds)), 24);
        }
        if ($vodIds) {
            $query->whereIn('t.vod_id', array_map('intval', $vodIds));
        } elseif ($types) {
            $query->join('__VOD__ v', 'v.vod_id=t.vod_id')->whereIn('v.type_id', $types)->where('v.vod_status', 1);
        }
        return self::limited($query, $limit);
    }

    public function active(array $roots = [], array $vodIds = [], array $typeIds = []): array
    {
        $allowed = self::allowedTypes($roots, $typeIds);
        if (!$allowed) {
            return [];
        }
        $rows = self::ranked($vodIds, $roots || $typeIds ? array_keys($allowed) : []);
        return iterator_to_array(self::visibleTerms($rows, $allowed), false);
    }

    public function byWord(string $word): array
    {
        $key = LongtailWords::key($word);
        if ($key === '' || mb_strlen($key, 'UTF-8') > 96) {
            return [];
        }
        try {
            $query = Db::name('VodLongtail')->field(self::TERM_FIELDS)->where('word_key', $key)
                ->where('status', 1)->order('score DESC,id DESC');
            $rows = self::limited($query, 12);
        } catch (\think\exception\PDOException $e) {
            // 旧站可先上 PHP，再迁移规范词列。其他 SQL 错误不能被吞掉。
            if ((int)($e->getData()['PDO Error Info']['Driver Error Code'] ?? 0) !== 1054) {
                throw $e;
            }
            $rows = [];
        }
        // 已有手工词和 P1 词可能没有 word_key，只补查有限热门候选。
        $matches = array_filter($rows ?: self::ranked([]), static function ($row) use ($key) {
            return LongtailWords::key($row['keyword']) === $key;
        });
        return iterator_to_array(self::visibleTerms($matches, self::allowedTypes()), false);
    }

    private function popularLinks(array $rows, $exclude = 0, int $limit = 6)
    {
        $films = [];
        foreach ($rows as $row) {
            $id = $row['vod_id'];
            if ($id != $exclude && !isset($films[$id][$row['intent']])) {
                $films[$id][$row['intent']] = $row;
            }
        }
        $links = [];
        foreach ($films as $choices) {
            $intent = ['watch', 'info', 'combo'][count($links) % 3];
            $row = $choices[$intent] ?? reset($choices);
            $links[$row['keyword']] = self::url($row['slug']);
            if (count($links) >= $limit) {
                break;
            }
        }
        return $links;
    }

    public function home(int $limit = 6)
    {
        return $limit > 0 ? $this->popularLinks($this->active(), 0, $limit) : [];
    }

    // 索引只读启用词的 ID 区间，跳过完全空缺的区间。下线不会导致其他分片整体移位。
    public function sitemapPages(): array
    {
        $query = Db::name('VodLongtail')->field('FLOOR((id-1)/' . self::SITEMAP_SIZE . ') + 1 AS shard')
            ->where('status', 1)->group('shard')->order('shard ASC');
        return array_column(self::limited($query, 50000), 'shard');
    }

    // 旧的三份 XML 只列最新一批。全量站点地图以主键区间分片，不做深 OFFSET。
    public function sitemap(bool $recent = false, int $page = 0): array
    {
        $query = Db::name('VodLongtail')->field(self::TERM_FIELDS)->where('status', 1);
        if ($page > 0) {
            $end = $page * self::SITEMAP_SIZE;
            $query->whereBetween('id', [$end - self::SITEMAP_SIZE + 1, $end]);
        }
        $rows = self::limited($query->order('id DESC'), self::SITEMAP_SIZE);
        if ($recent) {
            $since = time() - 7 * 86400;
            $rows = array_filter($rows, static function ($row) use ($since) {
                return strtotime($row['updated_at']) >= $since;
            });
        }
        $items = [];
        foreach (self::visibleTerms($rows, self::allowedTypes()) as $row) {
            $items[] = ['url'=>mac_canonical_url(self::url($row['slug'])), 'keyword'=>$row['keyword']];
        }
        return $items;
    }

    public function detail(array $vod, $site)
    {
        if (!self::canPublish($vod) || empty($vod['vod_play_list'])) {
            return [];
        }
        $rows = $this->active([], [(int)$vod['vod_id']]);
        if (!$rows || !MoviePlayback::sources($vod, config('vodplayer'), true)) {
            return [];
        }
        // 每个意图优先一个，保留最高两词供详情 SEO 使用。
        $links = $keywords = $intents = [];
        foreach ($rows as $row) {
            $url = self::url($row['slug']);
            $keywords[] = $row['keyword'];
            if (!isset($intents[$row['intent']]) && count($links) < 3) {
                $links[$row['keyword']] = $url;
                $intents[$row['intent']] = true;
            }
        }
        if (!$links) {
            return [];
        }
        $keywords = [$vod['vod_name'], ...array_slice($keywords, 0, 2), $site];
        $keywords = array_unique(str_replace([',', '，'], ' ', $keywords));
        return ['keywords'=>implode(',', $keywords), 'links'=>$links];
    }

    public function relatedLinks(array $term)
    {
        $rows = $this->active([], [(int)$term['vod_id']]);
        $same = [];
        foreach ($rows as $row) {
            if ($row['slug'] !== $term['slug']) {
                $same[$row['keyword']] = self::url($row['slug']);
                if (count($same) === 4) {
                    break;
                }
            }
        }
        $local = $rows ? $this->active([$rows[0]['root_id']]) : [];
        return ['sameLinks'=>$same, 'hotLinks'=>$this->popularLinks($local, $term['vod_id'])];
    }

    /** 每次请求先读实时状态，过期或下架时不允许旧整页缓存抢先返回 200。 */
    public function resolve($slug)
    {
        if (!self::url($slug)) {
            return ['status'=>404];
        }
        try {
            $term = Db::name('VodLongtail')->field(self::TERM_FIELDS)->where('slug', $slug)->find();
        } catch (\think\exception\PDOException $e) {
            $error = $e->getData()['PDO Error Info'] ?? [];
            if ((int)($error['Driver Error Code'] ?? 0) !== 1146) {
                throw $e;
            }
            return ['status'=>404];
        }
        if (!$term) {
            return ['status'=>404];
        }
        $vod = Db::name('Vod')->field(self::CHECK_FIELDS . ',vod_en,vod_time,vod_pic')
            ->where('vod_id', (int)$term['vod_id'])->where('vod_status', 1)->find();
        if (!$vod) {
            return ['status'=>404];
        }
        $types = model('Type')->getCache('type_list') ?: [];
        $vod['type'] = $types[$vod['type_id']] ?? ['type_id'=>$vod['type_id'], 'type_pid'=>0, 'type_en'=>''];
        $vod['type_1'] = $types[$vod['type']['type_pid']] ?? ['type_id'=>0, 'type_en'=>''];
        $root = self::root($types, (int)$vod['type_id']);
        $vod = Vod::withPublicScores([$vod])[0];
        $sources = MoviePlayback::sources($vod, config('vodplayer'), false, true);
        if ((int)$term['status'] !== 1 || !$root || !isset(self::playableTypes($types)[$vod['type_id']])
            || !VideoTagRules::eligible($vod, time()) || !$sources || !self::supported($term, $vod, $sources, $root)) {
            return ['status'=>301, 'location'=>mac_url_vod_detail($vod)];
        }
        unset($vod['vod_play_url']);
        return ['status'=>200, 'root_id'=>$root, 'term'=>$term, 'vod'=>$vod, 'sources'=>$sources];
    }
}
