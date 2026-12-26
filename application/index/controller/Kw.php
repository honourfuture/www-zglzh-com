<?php
namespace app\index\controller;

use app\common\model\Vod;
use app\common\model\VodLongtail;
use think\Response;

class Kw extends Base
{
    // 旧的 runtime/route.php 会覆盖动态路由，此时 ThinkPHP 把第二段解析为操作名。
    public function _empty()
    {
        return $this->index();
    }

    public function index()
    {
        // 路径是唯一身份来源。禁止通过 ?slug= 覆盖、混用其他扩展名或借用未知参数拼出新页面。
        if (!preg_match('~^kw/([a-f0-9]{40})\.html$~D', request()->pathinfo(), $match)) {
            return $this->notFound();
        }
        $model = model('VodLongtail');
        $page = $model->resolve($match[1]);
        if ($page['status'] === 404) {
            return $this->notFound();
        }
        if ($page['status'] === 301) {
            return Response::create('', 'html', 301, ['Location'=>$page['location'], 'Cache-Control'=>'no-store']);
        }

        $this->load_page_cache('kw/index');
        $term = $page['term'];
        $vod = Vod::withPublicScores([$page['vod']])[0];
        $related = model('LongtailRecommendations')->findRelated($vod, $term);
        $data = $this->presentation($vod, $term, $page['sources']);
        $this->assign($data + $model->relatedLinks($term) + ['related'=>$related]);
        return Response::create($this->label_fetch('kw/index', 0), 'html', 200);
    }

    private function notFound()
    {
        return Response::create('<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>未找到影片</title>'
            . '<h1>未找到影片</h1><a href="/">返回首页</a></html>', 'html', 404,
            ['Cache-Control'=>'no-store', 'X-Robots-Tag'=>'noindex']);
    }

    private static function text($value, $length)
    {
        $text = strip_tags(html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = trim(preg_replace('/[\s\p{Z}\p{C}]+/u', ' ', $text));
        if (in_array($text, ['0','暂无','未知','内详','不详','待定','N/A'], true)) {
            return '';
        }
        return mb_strlen($text, 'UTF-8') > $length ? mb_substr($text, 0, $length - 1, 'UTF-8') . '…' : $text;
    }

    private function presentation(array $vod, array $term, array $lines): array
    {
        $types = model('Type')->getCache('type_list');
        $category = $vod['type'];
        $visited = [];
        while (!empty($types[$category['type_pid']]) && !isset($visited[$category['type_id']])) {
            $visited[$category['type_id']] = true;
            $category = $types[$category['type_pid']];
        }
        $category['type'] = $category;
        $category['type_1'] = ['type_id'=>0, 'type_en'=>''];
        $categoryUrl = mac_url_type($category);
        $categoryName = $category['type_name'];
        $detailUrl = mac_url_vod_detail($vod);
        $playUrl = mac_url_vod_play($vod, ['sid'=>$lines[0]['sid'], 'nid'=>$lines[0]['nid']]);
        $sources = [];
        foreach (array_slice($lines, 0, 8) as $line) {
            $sources[] = self::text($line['name'], 32) . ' · ' . $line['count'] . ' 个播放选项';
        }

        foreach (['vod_year','vod_area','vod_class','vod_actor','vod_director','vod_pubdate','vod_name'] as $field) {
            $vod[$field] = self::text($vod[$field], 120);
        }
        $vod['vod_content'] = self::text($vod['vod_content'], 360) ?: self::text($vod['vod_blurb'], 255);
        $first = static function ($value) {
            return trim(preg_split('/[,，、;；\/／|]+/u', $value)[0]);
        };
        $actor = $first($vod['vod_actor']);
        $director = $first($vod['vod_director']);
        $genre = $first($vod['vod_class']) ?: ($vod['type']['type_name'] ?? '');
        $year = preg_match('/^\d{4}$/D', $vod['vod_year']) ? $vod['vod_year'] . '年' : '';
        $area = $first($vod['vod_area']);
        $conditions = array_values(array_filter([$year, $area, $genre, $actor ? $actor . '出演' : '', $director ? $director . '执导' : '']));
        $word = $term['keyword'];
        $name = '《' . $vod['vod_name'] . '》';
        if ($term['intent'] === 'watch') {
            $guide = $name . '收录了 ' . count($lines) . ' 条播放线路。可直接播放，或在影片详情中选择线路。';
        } elseif (preg_match('/评分/u', $word) && $vod['display_score']) {
            $guide = $name . '的' . $vod['score_source'] . '评分为 ' . $vod['display_score'] . ' 分。';
        } elseif (preg_match('/演员|主演/u', $word) && $actor) {
            $guide = $actor . '出演了' . $name . '，下方列出影片的演职员和相关作品。';
        } elseif (preg_match('/导演|执导/u', $word) && $director) {
            $guide = $name . '由' . $director . '执导。';
        } elseif (preg_match('/上映/u', $word) && ($vod['vod_pubdate'] || $year)) {
            $guide = $name . '的上映时间为' . ($vod['vod_pubdate'] ?: $year) . '。';
        } elseif ($term['intent'] === 'combo' || preg_match('/^类似|同类型|什么类型/u', $word)) {
            $guide = '从' . $name . '出发，按题材、年代和演职员寻找相关电影。';
        } else {
            $guide = '了解' . $name . '的故事和演职员，查看影片资料与相关作品。';
        }
        $keywords = implode(',', array_unique(array_filter([str_replace([',','，'], ' ', $word), $year, $genre, $actor])));
        $facts = implode('、', array_filter([$year, $area, $genre, $actor ? $actor . '主演' : '']));
        $description = self::text($word . '。' . ($facts ? $facts . '。' : '') . ($vod['vod_content'] ?: $guide), 150);
        $canonicalUrl = mac_canonical_url(VodLongtail::url($term['slug']));
        return ['obj'=>$vod] + compact('term','canonicalUrl','keywords','description','guide','categoryName',
            'categoryUrl','detailUrl','playUrl','sources','conditions');
    }
}
