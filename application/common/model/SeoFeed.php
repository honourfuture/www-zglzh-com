<?php
namespace app\common\model;

use app\common\util\MoviePlayback;
use think\Db;

/** 动态 XML 与后台直接生成复用同一份公开清单。影片和文章随落地页一起参与整页缓存摘要。 */
class SeoFeed extends Base
{
    public function items(string $feed): array
    {
        $enabled = model('SeoLinks')->enabled();
        $rss = $feed === 'index';
        $keywords = model('VodLongtail')->sitemap($enabled && $rss);
        $tags = $enabled ? model('VodTagPage')->sitemapItems($rss ? 'rss' : 'urlset') : [];
        $seen = array_fill_keys(array_column(array_merge($keywords, $tags), 'url'), true);
        $seen[mac_canonical_url(MAC_PATH)] = true;
        $types = model('Type')->getCache('type_list') ?: [];
        $public = VodLongtail::publicTypes($types);
        $playable = $feed === 'google' ? VodLongtail::playableTypes($types) : [];
        $catalog = [];
        foreach (['vod'=>1, 'art'=>2] as $kind=>$mid) {
            $ids = [];
            foreach ($public as $type) {
                if ((int)$type['type_mid'] === $mid) {
                    $ids[] = (int)$type['type_id'];
                }
            }
            if (!$ids) {
                continue;
            }
            foreach (self::latest($kind, $feed, $ids) as $row) {
                $row['type'] = $types[$row['type_id']];
                $row['type_1'] = $types[$row['type']['type_pid']] ?? ['type_id'=>0,'type_en'=>''];
                $path = $kind === 'vod' ? mac_url_vod_detail($row) : mac_url_art_detail($row, ['page'=>1]);
                $url = mac_canonical_url($path);
                if (!$path || isset($seen[$url])) {
                    continue;
                }
                $seen[$url] = true;
                $item = ['url'=>$url, 'updated'=>$row[$kind . '_time']];
                if ($rss) {
                    $item['title'] = trim($row[$kind . '_name'] . ' ' . $row[$kind . '_remarks']);
                    $item['description'] = mac_filter_html($row[$kind . '_content']);
                } elseif ($feed === 'google') {
                    $item['image'] = self::imageUrl($row[$kind . '_pic']);
                    if ($kind === 'vod' && $item['image'] && isset($playable[$row['type_id']])) {
                        $item += self::video($row, $seen);
                    }
                }
                $catalog[] = $item;
            }
        }
        return compact('catalog', 'keywords', 'tags');
    }

    // 不命中通用列表缓存，先按游客详情权限过滤，再各取最近 100 条。百度不读取剧情或播放串。
    private static function latest(string $kind, string $feed, array $ids): array
    {
        $fields = ['id','en','time'];
        if ($feed === 'index') {
            $fields = array_merge($fields, ['name','remarks','content']);
        } elseif ($feed === 'google') {
            $fields[] = 'pic';
            if ($kind === 'vod') {
                $fields = array_merge($fields, ['name','content','hits','play_from','play_url','pwd_play','points','points_play']);
            }
        }
        $where = [$kind . '_status'=>1, $kind . '_pwd'=>'', $kind . '_jumpurl'=>''];
        if ($kind === 'vod') {
            $where['vod_copyright'] = 0;
        } elseif (!empty($GLOBALS['config']['user']['status'])) {
            $where[($GLOBALS['config']['user']['art_points_type'] ?? 0) == 1 ? 'art_points' : 'art_points_detail'] = 0;
        }
        // 排序只投影主键，避免将正文或整串播放地址写入排序临时表。
        $key = $kind . '_id';
        $latest = Db::name(ucfirst($kind))->where($where)->whereIn('type_id', $ids)
            ->order($kind . '_time DESC,' . $key . ' DESC')->limit(100)->column($key);
        if (!$latest) {
            return [];
        }
        // 两次查询之间可能下架或变更分类。回表复核权限，按第一次查询顺序出站。
        $rows = Db::name(ucfirst($kind))->field('type_id,' . $kind . '_' . implode(',' . $kind . '_', $fields))
            ->where($where)->whereIn('type_id', $ids)->whereIn($key, $latest)->select();
        $byId = array_column($rows, null, $key);
        $ordered = [];
        foreach ($latest as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }
        return $ordered;
    }

    // 站内播放器使用 player_loc。无可用线路时保留公开详情，禁止把实际播放串传给模板。
    private static function video(array $row, array &$seen): array
    {
        $description = trim(mac_filter_html($row['vod_content']));
        if ($row['vod_pwd_play'] || $row['vod_points'] || $row['vod_points_play']
            || trim($row['vod_name']) === '' || $description === '') {
            return [];
        }
        $line = MoviePlayback::sources($row, config('vodplayer') ?: [], true)[0] ?? null;
        if (!$line) {
            return [];
        }
        $path = mac_url_vod_play($row, ['sid'=>$line['sid'], 'nid'=>$line['nid']]);
        $play = mac_canonical_url($path);
        // 依赖查询串的静态播放模式不能去参数后当成规范播放页。
        if (!$path || strpos($path, '?') !== false || isset($seen[$play])) {
            return [];
        }
        $seen[$play] = true;
        return ['play'=>$play, 'title'=>$row['vod_name'], 'views'=>$row['vod_hits'],
            'description'=>mb_substr($description, 0, 2048, 'UTF-8')];
    }

    private static function imageUrl(string $pic): string
    {
        $url = $pic === '' ? '' : mac_url_img($pic);
        if (strpos($url, '//') === 0) {
            $url = 'https:' . $url;
        } elseif (strpos($url, '/') === 0) {
            $url = mac_canonical_url($url);
        }
        return preg_match('~^https?://~i', $url) && parse_url($url, PHP_URL_HOST) && parse_url($url, PHP_URL_USER) === null
            ? $url : '';
    }
}
