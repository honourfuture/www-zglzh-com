<?php
namespace app\common\model;

use think\Db;

/** 前台只读取已发布的词池，详情页与静态生成共用同一份结果。 */
class VodLongtail extends Base
{
    protected $name = 'vod_longtail';

    public function home()
    {
        try {
            // 词池上限 100。小表按热度取词，主表按主键检查同步后下架、锁定的影片。
            $rows = Db::name('VodLongtail')->alias('lt')
                ->join('__VOD__ v', 'v.vod_id=lt.vod_id')
                ->field('lt.keyword,lt.intent,v.vod_id,v.vod_en,v.vod_time,v.type_id')
                ->where('lt.status', 1)->where('v.vod_status', 1)
                ->where('v.vod_lock', 0)->where('v.vod_copyright', 0)
                ->where('v.vod_play_from', '<>', '')->where('v.vod_play_url', '<>', '')
                ->order('lt.score DESC,lt.id DESC')->limit(100)->select();
        } catch (\Exception $e) {
            // 允许先更新主题再建表，不为每次读取额外执行表探测。
            return [];
        }
        if (!$rows) {
            return [];
        }

        // 按每部电影的最高分排序，轮换意图，避免整排都是“在线观看”。
        $films = [];
        foreach ($rows as $row) {
            $id = $row['vod_id'];
            if (!isset($films[$id][$row['intent']])) {
                $films[$id][$row['intent']] = $row;
            }
        }
        $types = model('Type')->getCache('type_list');
        $links = [];
        foreach ($films as $choices) {
            $intent = ['watch', 'info', 'combo'][count($links) % 3];
            $row = $choices[$intent] ?? reset($choices);
            if (isset($links[$row['keyword']])) {
                continue;
            }
            $row['type'] = $types[$row['type_id']] ?? ['type_en' => ''];
            $row['type_1'] = $types[$row['type']['type_pid'] ?? 0] ?? ['type_id' => 0, 'type_en' => ''];
            $links[$row['keyword']] = mac_url_vod_detail($row);
            if (count($links) === 6) {
                break;
            }
        }
        return $links;
    }

    public function detail(array $vod, array $sections, $site)
    {
        if (empty($vod['vod_status']) || !empty($vod['vod_lock']) || !empty($vod['vod_copyright'])
            || empty($vod['vod_play_list'])) {
            return [];
        }
        try {
            $rows = Db::name('VodLongtail')->field('keyword,intent')
                ->where('vod_id', (int)$vod['vod_id'])->where('status', 1)
                ->order('score DESC,id DESC')->limit(12)->select();
        } catch (\Exception $e) {
            return [];
        }
        if (!$rows) {
            return [];
        }

        // 片名和站名里的逗号不能引入额外关键词。
        $keywords = [$vod['vod_name'], ...array_slice(array_column($rows, 'keyword'), 0, 2), $site];
        $keywords = array_unique(str_replace([',', '，'], ' ', $keywords));
        if (empty($vod['type_1'])) {
            $vod['type_1'] = ['type_id' => 0, 'type_en' => ''];
        }
        $links = [];
        $url = mac_url_vod_detail($vod);
        foreach ($rows as $row) {
            $word = $row['keyword'];
            if ($row['intent'] === 'watch') {
                $target = 'playlist';
            } elseif (preg_match('/(剧情介绍|剧情简介|讲的是什么)$/u', $word)) {
                $target = 'movie-synopsis';
            } elseif (preg_match('/^类似.+的电影$|同类型电影$/u', $word)) {
                $target = 'movie-related';
            } elseif (preg_match('/评分(多少)?$/u', $word)) {
                $target = 'movie-rating';
            } else {
                $target = 'movie-overview';
            }
            // 每个实际渲染的区域只保留一条入口。
            $href = $url . '#' . $target;
            if (!empty($sections[$target]) && !in_array($href, $links, true)) {
                $links[$word] = $href;
            }
            if (count($links) === 3) {
                break;
            }
        }
        return ['keywords' => implode(',', $keywords), 'links' => $links];
    }
}
