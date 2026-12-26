<?php
namespace app\common\model;

use app\common\util\MoviePlayback;
use think\Db;

/** 入口、RSS 和独立页共用同一套网址与可展示条件。 */
class VodLongtail extends Base
{
    protected $name = 'vod_longtail';
    private const TERM_FIELDS = 'slug,vod_id,keyword,intent,status,updated_at';
    private const CHECK_FIELDS = 'vod_id,type_id,vod_status,vod_lock,vod_copyright,vod_pwd,vod_pwd_play,vod_jumpurl,'
        . 'vod_play_from,vod_play_url,vod_remarks,vod_points,vod_points_play,vod_douban_score';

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

    // 两次同步之间原片资料可能已被修订，不能继续发布失去依据的版本或评分承诺。
    private static function supported(array $term, array $vod)
    {
        $word = $term['keyword'];
        $remarks = trim($vod['vod_remarks'] ?? '');
        if (strpos($word, '豆瓣评分') !== false && !($vod['vod_douban_score'] > 0 && $vod['vod_douban_score'] <= 10)) {
            return false;
        }
        if (strpos($word, '免费') !== false && (!in_array($remarks, ['免费','免费观看'], true)
            || $vod['vod_points'] || $vod['vod_points_play'])) {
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

    private function active()
    {
        try {
            $rows = Db::name('VodLongtail')->field(self::TERM_FIELDS)->where('status', 1)
                ->order('score DESC,id DESC')->limit(100)->select();
            if (!$rows) {
                return [];
            }
            // 每部影片只传输并检查一次播放串，不对每个词发起查询。
            $ids = array_unique(array_column($rows, 'vod_id'));
            $movies = Db::name('Vod')->field(self::CHECK_FIELDS)->where('vod_id', 'in', $ids)->select();
        } catch (\Exception $e) {
            return [];
        }
        $players = config('vodplayer');
        $types = self::publicTypes(model('Type')->getCache('type_list') ?: []);
        $eligible = [];
        foreach ($movies as $vod) {
            if (isset($types[$vod['type_id']]) && self::canPublish($vod) && MoviePlayback::sources($vod, $players, true)) {
                $eligible[$vod['vod_id']] = $vod;
            }
        }
        return array_filter($rows, static function ($row) use ($eligible) {
            return isset($eligible[$row['vod_id']]) && self::url($row['slug']) !== ''
                && self::supported($row, $eligible[$row['vod_id']]);
        });
    }

    private function popularLinks(array $rows, $exclude = 0)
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
            if (count($links) === 6) {
                break;
            }
        }
        return $links;
    }

    public function home()
    {
        return $this->popularLinks($this->active());
    }

    public function sitemap()
    {
        $items = [];
        foreach ($this->active() as $row) {
            $items[] = ['url'=>mac_canonical_url(self::url($row['slug'])), 'keyword'=>$row['keyword']];
        }
        return $items;
    }

    public function detail(array $vod, $site)
    {
        if (!self::canPublish($vod) || empty($vod['vod_play_list'])) {
            return [];
        }
        try {
            $rows = Db::name('VodLongtail')->field(self::TERM_FIELDS)
                ->where('vod_id', (int)$vod['vod_id'])->where('status', 1)
                ->order('score DESC,id DESC')->limit(12)->select();
        } catch (\Exception $e) {
            return [];
        }
        if (!$rows || !isset(self::publicTypes(model('Type')->getCache('type_list') ?: [])[$vod['type_id']])
            || !MoviePlayback::sources($vod, config('vodplayer'), true)) {
            return [];
        }
        // 每个意图优先一个，保留最高两词供详情 SEO 使用。
        $links = $keywords = $intents = [];
        foreach ($rows as $row) {
            $url = self::url($row['slug']);
            if (!$url || !self::supported($row, $vod)) {
                continue;
            }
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
        $rows = $this->active();
        $same = [];
        foreach ($rows as $row) {
            if ($row['vod_id'] == $term['vod_id'] && $row['slug'] !== $term['slug']) {
                $same[$row['keyword']] = self::url($row['slug']);
                if (count($same) === 4) {
                    break;
                }
            }
        }
        return ['sameLinks'=>$same, 'hotLinks'=>$this->popularLinks($rows, $term['vod_id'])];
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
        $vod = Db::name('Vod')->field(self::CHECK_FIELDS . ',vod_name,vod_en,vod_time,vod_pic,vod_year,'
            . 'vod_area,vod_class,vod_actor,vod_director,vod_pubdate,vod_blurb,vod_content')
            ->where('vod_id', (int)$term['vod_id'])->where('vod_status', 1)->find();
        if (!$vod) {
            return ['status'=>404];
        }
        $types = model('Type')->getCache('type_list') ?: [];
        $vod['type'] = $types[$vod['type_id']] ?? ['type_id'=>$vod['type_id'], 'type_pid'=>0, 'type_en'=>''];
        $vod['type_1'] = $types[$vod['type']['type_pid']] ?? ['type_id'=>0, 'type_en'=>''];
        $sources = MoviePlayback::sources($vod, config('vodplayer'));
        if ((int)$term['status'] !== 1 || !isset(self::publicTypes($types)[$vod['type_id']])
            || !self::canPublish($vod) || !$sources || !self::supported($term, $vod)) {
            return ['status'=>301, 'location'=>mac_url_vod_detail($vod)];
        }
        unset($vod['vod_play_url']);
        return ['status'=>200, 'term'=>$term, 'vod'=>$vod, 'sources'=>$sources];
    }
}
