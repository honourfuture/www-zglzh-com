<?php
namespace Zglzh\Metadata;

use app\common\util\LongtailWords;

require_once __DIR__ . '/Matcher.php';

final class MovieKeywords
{
    public static function key(string $text): string
    {
        return LongtailWords::key($text);
    }

    public static function blocked(string $key): bool
    {
        return LongtailWords::blocked($key);
    }

    // 字段只取一个值。标题、别名和演员字段不能自行引入版本、价格或外链承诺。
    private static function field(string $raw, int $max = 32, bool $list = true): string
    {
        $text = LongtailWords::normalize($raw);
        if (preg_match('/^n\/a(?:[,、;|]|$)/iu', $text)) {
            return '';
        }
        $text = $list ? preg_split('/[,、;\/|]+/u', $text)[0] : str_replace(',', '', $text);
        $key = self::key($text);
        if (in_array($key, ['', '0', '无', '未知', '暂无', '不详', '内详', '待定', '佚名', 'null', 'unknown'], true)
            || mb_strlen($text, 'UTF-8') > $max || self::blocked($key)
            || preg_match('/[<>@#{}=\\\\]/u', $text) || preg_match('/免费|未删减|完整版|在线观[看赏]|下载/u', $key)) {
            return '';
        }
        return $text;
    }

    public static function title(string $raw): string
    {
        return self::field(Matcher::cleanTitle(mb_convert_kana($raw, 'as', 'UTF-8')), 80, false);
    }

    public static function videoTitle(string $raw, int $root): string
    {
        $raw = mb_convert_kana($raw, 'as', 'UTF-8');
        $title = self::title($raw);
        $season = $root === 1 ? 0 : Matcher::season($raw);
        if ($season < 0 || $title === '') {
            return '';
        }
        return $title . ($season ? '第' . $season . '季' : '');
    }

    /** 每个意图只给第一个有证据的问法。播出年份和地区只用明确资料。 */
    public static function videoTerms(array $vod, int $root, string $title, array $lines): array
    {
        $area = self::field($vod['vod_area'], 12);
        $genre = self::field($vod['vod_class'], 14);
        $year = preg_match('/^\d{4}$/D', $vod['vod_year']) && $vod['vod_year'] >= 1888 && $vod['vod_year'] <= date('Y')
            ? $vod['vod_year'] : '';
        $category = [1=>'电影', 2=>'电视剧', 3=>'综艺', 4=>'动漫'][$root];
        $intro = [1=>'剧情介绍', 2=>'剧情介绍', 3=>'节目简介', 4=>'故事简介'][$root];
        $watch = [1=>'播放线路', 2=>'选集', 3=>'往期节目', 4=>'选集'][$root];
        $info = [1=>'演员表', 2=>'多少集', 3=>'嘉宾名单', 4=>'故事简介'][$root];
        $choices = ['watch'=>[$title . $watch], 'info'=>array_unique([$title . $info, $title . $intro])];
        if ($area && $genre && ($year || $root > 2)) {
            $subject = preg_replace('/(电影|电视剧|综艺|动漫|片)$/u', '', $genre) . $category;
            $choices['combo'] = [($root < 3 ? $year : '') . $area . $subject . $title];
        }
        $terms = [];
        foreach ($choices as $intent=>$variants) {
            $weight = ['watch'=>99, 'info'=>96, 'combo'=>93][$intent];
            foreach ($variants as $keyword) {
                $term = compact('keyword','intent','weight') + ['source'=>'template'];
                if (mb_strlen($keyword, 'UTF-8') <= 96
                    && \app\common\model\VodLongtail::supported($term, $vod, $lines)) {
                    $terms[] = $term;
                    break;
                }
            }
        }
        return $terms;
    }

    public static function generate(array $vod, array $suggestions = []): array
    {
        $name = self::title($vod['vod_name'] ?? '');
        if ($name === '') {
            return [];
        }
        $actor = self::field($vod['vod_actor'] ?? '');
        $director = self::field($vod['vod_director'] ?? '');
        $alias = self::field($vod['vod_sub'] ?? '', 50);
        $area = self::field($vod['vod_area'] ?? '', 12);
        $genre = self::field($vod['vod_class'] ?? '', 10) ?: self::field($vod['type_name'] ?? '', 10);
        $genre = preg_replace('/(?:电影|片)$/u', '', $genre);
        $year = trim((string)($vod['vod_year'] ?? ''));
        if (!preg_match('/^\d{4}$/D', $year) || $year < 1888 || $year > date('Y')) {
            $year = '';
        }

        // 外部词只在完整片名和可用事实均吻合时更换同一意图的问法，绝不照搬响应正文。
        $suggested = [];
        foreach (array_slice($suggestions, 0, 20) as $value) {
            if (is_string($value) && strlen($value) <= 512) {
                $suggested[self::key($value)] = true;
            }
        }
        $words = [];
        $add = static function (string $keyword, string $intent, int $weight, array $variants = []) use (&$words, $suggested) {
            $source = 'template';
            foreach ($variants as $variant) {
                $variantKey = self::key($variant);
                if (isset($suggested[$variantKey]) && !self::blocked($variantKey)) {
                    $keyword = $variant;
                    $source = 'suggest';
                    $weight = max(90, $weight);
                    break;
                }
            }
            $key = self::key($keyword);
            if (!isset($words[$key]) && mb_strlen($keyword, 'UTF-8') <= 96 && !self::blocked($key)) {
                $words[$key] = compact('keyword', 'intent', 'source', 'weight');
            }
        };

        $add($name . '在线观看', 'watch', 99, [$name . '在线播放', $name . '在哪里看']);
        if (!empty($vod['has_content']) || trim(strip_tags($vod['vod_content'] ?? '')) !== '') {
            $add($name . '剧情介绍', 'info', 97, [$name . '剧情简介', $name . '讲的是什么']);
        }
        if ($year . $area . $genre !== '') {
            $add($year . $area . $genre . '电影' . $name, 'combo', 95);
        }
        $add('类似' . $name . '的电影', 'info', 93, [$name . '同类型电影']);
        if ($actor !== '') {
            $add($name . '演员表', 'info', 91, [$name . '主演是谁', $name . '演员名单']);
        }
        $douban = (float)($vod['vod_douban_score'] ?? 0);
        $tmdb = (float)($vod['tmdb_score'] ?? 0);
        if ($douban > 0 && $douban <= 10) {
            $add($name . '豆瓣评分', 'info', 89, [$name . '豆瓣评分多少']);
        } elseif ($tmdb > 0 && $tmdb <= 10) {
            $add($name . '评分', 'info', 89, [$name . '评分多少']);
        }
        // HD、正片、零积分本身均不能证明是完整、未删减或免费版本。
        $remark = LongtailWords::normalize($vod['vod_remarks'] ?? '');
        $complete = in_array($remark, ['完整版', '高清完整版', 'HD完整版'], true);
        if ($actor !== '') {
            $add($actor . '主演的《' . $name . '》' . ($complete ? '完整版' : ''), 'combo', 87);
        }
        if (in_array($remark, ['高清完整版', 'HD完整版'], true)) {
            $add($name . '高清完整版', 'watch', 85);
        } elseif (in_array($remark, ['未删减版', '未删减'], true)) {
            $add($name . '未删减版在线看', 'watch', 85);
        } elseif (in_array($remark, ['免费', '免费观看'], true)
            && (string)($vod['vod_points'] ?? '') === '0' && (string)($vod['vod_points_play'] ?? '') === '0') {
            $add($name . '免费观看', 'watch', 85);
        }
        if ($director !== '') {
            $add($director . '执导的《' . $name . '》', 'combo', 82, [$name . '导演是谁']);
        }
        if ($year !== '' || self::field($vod['vod_pubdate'] ?? '') !== '') {
            $add($name . '上映时间', 'info', 80, [$name . '什么时候上映']);
        }
        if ($alias !== '' && self::key($alias) !== self::key($name)) {
            $add($name . '又名' . $alias, 'combo', 78);
        }
        if ($genre !== '') {
            $add($name . '是什么类型的电影', 'info', 76);
        }
        $add($name . '电影资料', 'info', 73);
        $add($name . '播放线路', 'watch', 70);
        usort($words, static function ($a, $b) {
            return $b['weight'] <=> $a['weight'] ?: strcmp($a['keyword'], $b['keyword']);
        });
        return array_slice($words, 0, 12);
    }
}
