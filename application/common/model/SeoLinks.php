<?php
namespace app\common\model;

use app\common\util\LongtailWords;
use app\common\util\VideoLanding;
use think\Db;

/** 只为已审核且当前仍可访问的片单、单片词生成内链。开关不撤销已发布的 URL。 */
class SeoLinks extends Base
{
    private const ROOTS = [1=>'电影', 2=>'电视剧', 3=>'综艺', 4=>'动漫', 0=>'跨类精选'];
    private const HUBS = ['tag'=>'全部标签', 'kw'=>'热搜广场'];

    public function enabled(): bool
    {
        return getenv('SEO_VIDEO_LANDING') !== '0';
    }

    public function hasTag(): bool
    {
        return model('VodTagPage')->hasVisible();
    }

    public function hasKw(): bool
    {
        return model('VodLongtail')->hasVisible();
    }

    /** 非落地页的公共导航可独立降级，不能让推荐故障中断播放。 */
    public function menu(string $kind): bool
    {
        try {
            return $this->enabled() && ($kind === 'tag' ? $this->hasTag() : $this->hasKw());
        } catch (\Throwable $e) {
            error_log('Video menu unavailable: ' . get_class($e));
            return false;
        }
    }

    private static function hubLink(string $kind): array
    {
        return ['label'=>self::HUBS[$kind], 'url'=>MAC_PATH . $kind . '/'];
    }

    private static function tags(array $rows): array
    {
        $links = [];
        foreach ($rows as $row) {
            $url = VideoLanding::tagPath($row['slug']);
            if ($url !== '') {
                $links[] = ['label'=>$row['tag_name'], 'url'=>$url];
            }
        }
        return $links;
    }

    /** 默认每片一词，各片轮换意图。已选定单片时允许展示其他意图。 */
    private static function terms(array $rows, bool $own = false): array
    {
        $films = $links = [];
        foreach ($rows as $term) {
            $url = VodLongtail::url($term['slug']);
            if (!$url) {
                continue;
            }
            $id = $term['vod_id'];
            $intent = $term['intent'];
            if (!isset($films[$id][$intent])) {
                $films[$id][$intent] = ['label'=>$term['keyword'], 'url'=>$url];
            }
        }
        foreach ($films as $choices) {
            if ($own) {
                foreach (['watch','info','combo'] as $intent) {
                    if (isset($choices[$intent])) {
                        $links[] = $choices[$intent];
                    }
                }
            } else {
                $links[] = $choices[['watch','info','combo'][count($links) % 3]] ?? reset($choices);
            }
        }
        return $links;
    }

    private static function add(array &$blocks, string $title, array $links, int $limit, string $seed, array $more = []): void
    {
        $urls = $words = $unique = [];
        foreach ($blocks as $block) {
            foreach ($block['links'] as $link) {
                $urls[$link['url']] = $words[LongtailWords::key($link['label'])] = true;
            }
        }
        foreach ($links as $link) {
            $word = LongtailWords::key($link['label']);
            if ($word === '' || isset($words[$word]) || isset($urls[$link['url']])) {
                continue;
            }
            $urls[$link['url']] = $words[$word] = true;
            $unique[] = $link;
        }
        if (!$unique) {
            return;
        }
        if (count($unique) > $limit) {
            $keep = max(1, (int)round(.7 * $limit));
            $tail = array_slice($unique, $keep, $limit);
            $seed .= $title . gmdate('Ymd', time() + 28800);
            usort($tail, static function ($a, $b) use ($seed) {
                return [crc32($seed . $a['url']), $a['url']] <=> [crc32($seed . $b['url']), $b['url']];
            });
            $unique = array_merge(array_slice($unique, 0, $keep), array_slice($tail, 0, $limit - $keep));
        }
        $blocks[] = ['title'=>$title, 'links'=>$unique, 'more'=>$more];
    }

    private static function group(array $rows, string $field): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[(int)$row[$field]][] = $row;
        }
        return $groups;
    }

    public function hub(string $kind): array
    {
        $blocks = [];
        $keywords = $kind === 'kw';
        $terms = $keywords ? self::group(model('VodLongtail')->active(), 'root_id') : [];
        if ($keywords && !$terms) {
            return [];
        }
        $tags = self::group(model('VodTagPage')->active(), 'category_id');
        $types = $keywords ? model('Type')->getCache('type_list') : [];
        $guest = $keywords && !empty($GLOBALS['config']['user']['status']) ? (model('Group')->getCache()[1] ?? []) : null;
        foreach (self::ROOTS as $root=>$name) {
            $links = self::tags($tags[$root] ?? []);
            if (!$keywords) {
                self::add($blocks, $name, $links, count($links), 'tag');
            } elseif ($root && !empty($terms[$root])) {
                $more = [];
                // 子类可看不代表游客能进入根频道。与 Base::check_user_popedom(..., 1) 一致。
                if (!empty($types[$root]['type_mid']) && ($guest === null || (!empty($guest['group_popedom'][$root][1])
                    && strpos(',' . ($guest['group_type'] ?? ''), ",$root,") !== false))) {
                    $type = $types[$root] + ['type'=>$types[$root], 'type_1'=>['type_id'=>0, 'type_en'=>'']];
                    $more = ['label'=>$name . '频道', 'url'=>mac_url_type($type)];
                }
                self::add($blocks, $name . '热搜', self::terms($terms[$root]), 12, 'kw', $more);
                self::add($blocks, $name . '片单', $links, 3, 'kw');
            }
        }
        return $blocks;
    }

    private function homeBlocks(): array
    {
        $blocks = $tagLinks = $kwLinks = [];
        $tags = self::group(model('VodTagPage')->active(), 'category_id');
        $terms = self::group(model('VodLongtail')->active(), 'root_id');
        foreach (self::ROOTS as $root=>$name) {
            $selected = [];
            self::add($selected, '精选片单', self::tags($tags[$root] ?? []), 2, 'home' . $root);
            $tagLinks = array_merge($tagLinks, $selected[0]['links'] ?? []);
            $selected = [];
            self::add($selected, '热门搜索', self::terms($terms[$root] ?? []), 3, 'home' . $root);
            $kwLinks = array_merge($kwLinks, $selected[0]['links'] ?? []);
        }
        self::add($blocks, '精选片单', $tagLinks, 8, 'home', self::hubLink('tag'));
        self::add($blocks, '热门搜索', $kwLinks, 12, 'home', self::hubLink('kw'));
        return $blocks;
    }

    /** 首屏片单按样本交集排序。只补读入围影片的类别及筛选字段，不拉取播放串。 */
    private static function channelTags(array $tags, array $types, array $filters): array
    {
        $ids = [];
        foreach ($tags as $tag) {
            $ids += array_fill_keys($tag['ids'], true);
        }
        if (!$ids) {
            return [];
        }
        $hits = [];
        foreach (array_chunk(array_keys($ids), 100) as $batch) {
            $rows = Db::name('Vod')->field('vod_id,vod_class,vod_area,vod_year,vod_lang')
                ->where('type_id', 'in', $types)->where('vod_id', 'in', $batch)->select();
            $hits += array_fill_keys(array_column(self::filtered($rows, $filters), 'vod_id'), true);
        }
        foreach ($tags as $id=>$tag) {
            $tags[$id]['ids'] = array_filter($tag['ids'], static function ($vodId) use ($hits) {
                return isset($hits[$vodId]);
            });
            if (!$tags[$id]['ids']) {
                unset($tags[$id]);
            }
        }
        return self::byCount($tags);
    }

    private static function byCount(array $tags): array
    {
        uasort($tags, static function ($a, $b) {
            return [count($b['ids']), $b['priority'], $a['tag_id']] <=> [count($a['ids']), $a['priority'], $b['tag_id']];
        });
        return $tags;
    }

    private static function filtered(array $rows, array $filters): array
    {
        return array_filter($rows, static function ($row) use ($filters) {
            foreach (['area','year','class','lang'] as $field) {
                $value = $filters[$field] ?? '';
                if (!is_scalar($value)) {
                    return false;
                }
                if ($value !== '' && !in_array((string)$value, array_map('trim',
                    preg_split('~[,，、;；/／|]+~u', (string)$row['vod_' . $field])), true)) {
                    return false;
                }
            }
            return true;
        });
    }

    private function channel(string $slot, array $context): array
    {
        $id = (int)$context['type_id'];
        $types = model('Type')->getCache('type_list');
        if (!$id || !isset($types[$id])) {
            return [];
        }
        $tree = [$id=>true];
        do {
            $before = count($tree);
            foreach ($types as $node) {
                if (isset($tree[$node['type_pid']])) {
                    $tree[$node['type_id']] = true;
                }
            }
        } while (count($tree) > $before);
        $tree = array_keys($tree);
        $filters = array_intersect_key($context['filters'] ?? [], array_flip(['area','year','class','lang','page']));
        $limit = $slot === 'type' ? 8 : 6;
        $seed = $slot . $id . json_encode($filters);
        $blocks = [];
        // 筛选页复用当前页返回的作品，深页的片单交集不能由热门首屏替代。
        $ids = array_filter(array_map('intval', $context['ids'] ?? []));
        if (isset($context['ids']) && !$ids) {
            return [];
        }
        $model = model('VodTagPage');
        $tags = self::channelTags($ids ? $model->forVideos($ids) : $model->active(), $tree, $filters);
        $terms = self::filtered(model('VodLongtail')->active([], $ids, $tree), $filters);
        self::add($blocks, '相关片单', self::tags($tags), $limit, $seed, self::hubLink('tag'));
        self::add($blocks, '相关热搜', self::terms($terms), $limit, $seed, self::hubLink('kw'));
        return $blocks;
    }

    private function search(array $context): array
    {
        $model = model('VodTagPage');
        $words = model('VodLongtail');
        $blocks = $tags = $terms = [];
        $empty = !empty($context['empty']);
        $limit = $empty ? 6 : 4;
        $ids = array_filter(array_map('intval', $context['ids'] ?? []));
        $word = LongtailWords::key(mb_substr((string)($context['word'] ?? ''), 0, 96, 'UTF-8'));
        if (!$empty && $ids) {
            $tags = self::byCount($model->forVideos($ids));
            $terms = $words->active([], $ids);
        } elseif ($empty && $word !== '') {
            $tag = $model->byWord($word);
            $terms = $words->byWord($word);
            if ($tag) {
                $tags = [$tag];
                if (!empty($tag['ids'])) {
                    $terms = array_merge($terms, $words->active([], $tag['ids']));
                }
            } elseif ($terms) {
                $tags = $model->forVideos(array_column($terms, 'vod_id'));
            }
        }
        $seed = 'search' . sha1($word);
        self::add($blocks, '相关标签', self::tags($tags), $limit, $seed);
        self::add($blocks, '相关热搜', self::terms($terms), $limit, $seed);
        if (!$blocks && $empty) {
            $links = [];
            if ($this->hasTag()) $links[] = self::hubLink('tag');
            if ($this->hasKw()) $links[] = self::hubLink('kw');
            self::add($blocks, '换个方式找片', $links, 2, $seed);
        }
        return $blocks;
    }

    private function film(string $slot, array $context): array
    {
        $id = (int)$context['vod_id'];
        $type = (int)$context['type_id'];
        if (!$id || !$type) {
            return [];
        }
        $blocks = $own = [];
        $seed = $slot . $id;
        $model = model('VodTagPage');
        $hits = $model->forVod($id);
        self::add($blocks, '本片标签', self::tags($hits), $slot === 'play' ? 3 : 4, $seed);
        if ($slot === 'detail') {
            foreach ($context['own'] ?? [] as $label=>$url) {
                if (preg_match('~/kw/([a-f0-9]{40})\.html$~D', $url, $m) && $url === VodLongtail::url($m[1])) {
                    $own[] = compact('label', 'url');
                }
            }
        } else {
            $words = model('VodLongtail');
            $terms = $words->active([], [$id]);
            $own = self::terms(array_filter($terms, static function ($row) use ($id, $context) {
                return (int)$row['vod_id'] === $id && $row['slug'] !== ($context['exclude_slug'] ?? '');
            }), true);
        }
        self::add($blocks, '本片其他看点', $own, $slot === 'detail' ? 3 : 2, $seed);
        if ($slot === 'kw') {
            $other = array_filter($words->active(), static function ($row) use ($id) {
                return (int)$row['vod_id'] !== $id;
            });
            $near = [];
            if ($hits && $other) {
                $matched = $model->forVideos(array_unique(array_column($other, 'vod_id')));
                foreach (array_intersect_key($matched, $hits) as $tag) {
                    $near += array_fill_keys($tag['ids'], true);
                }
            }
            $first = $second = [];
            foreach ($other as $row) {
                if (isset($near[$row['vod_id']])) {
                    $first[] = $row;
                } elseif ((int)$row['type_id'] === $type) {
                    $second[] = $row;
                }
            }
            if (count(self::terms(array_merge($first, $second))) < 6) {
                // 全站热门内同标签和同类作品不足时，只向本类补查。
                foreach ($words->active([], [], [$type]) as $row) {
                    if ((int)$row['vod_id'] !== $id) {
                        $second[] = $row;
                    }
                }
            }
            self::add($blocks, '同类热搜', self::terms(array_merge($first, $second)), 6, $seed);
        } else {
            $others = array_diff_key($model->active(), $hits);
            $similar = self::channelTags($others, [$type], []);
            self::add($blocks, '相似题材', self::tags($similar), $slot === 'play' ? 1 : 2, $seed);
        }
        return $blocks;
    }

    private function playlist(array $context): array
    {
        $id = (int)$context['tag']['tag_id'];
        $ids = array_fill_keys($context['ids'], true);
        $model = model('VodTagPage');
        // 深页成员可能不在全站热门中。先查本页，再从活动版本匹配的热门作品中补位。
        $words = model('VodLongtail');
        $first = $ids ? $words->active([], array_keys($ids)) : [];
        $terms = $words->active();
        $members = $terms ? $model->forVideos(array_unique(array_column($terms, 'vod_id'))) : [];
        $other = array_fill_keys($members[$id]['ids'] ?? [], true);
        $second = $blocks = [];
        foreach ($terms as $term) {
            if (!isset($ids[$term['vod_id']]) && isset($other[$term['vod_id']])) {
                $second[] = $term;
            }
        }
        $tags = $ids ? $model->forVideos(array_keys($ids)) : [];
        unset($tags[$id]);
        foreach ($tags as $key=>$tag) {
            $union = max(1, count($ids) + $tag['valid_count'] - count($tag['ids']));
            if (count($tag['ids']) / $union >= .85) {
                unset($tags[$key]);
            }
        }
        $seed = 'tag' . $id . '/' . (int)($context['page'] ?? 1);
        self::add($blocks, '相关片单', self::tags(self::byCount($tags)), 6, $seed);
        self::add($blocks, '片单热搜', self::terms(array_merge($first, $second)), 8, $seed);
        return $blocks;
    }

    public function blocks(string $slot, array $context = []): array
    {
        if (!$this->enabled()) {
            return [];
        }
        try {
            switch ($slot) {
                case 'home': return $this->homeBlocks();
                case 'show':
                case 'type': return $this->channel($slot, $context);
                case 'search': return $this->search($context);
                case 'detail':
                case 'play':
                case 'kw': return $this->film($slot, $context);
                case 'tag': return $this->playlist($context);
            }
        } catch (\Throwable $e) {
            error_log('Video recommendations unavailable: ' . get_class($e));
        }
        return [];
    }
}
