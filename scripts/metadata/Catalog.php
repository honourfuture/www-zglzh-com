<?php
namespace Zglzh\Metadata;

use RuntimeException;

// 仅表示单条作品缺少必要字段，不包括请求失败、响应结构错误或详情 ID 不符。
final class IncompleteTmdbItem extends RuntimeException {}

final class Catalog
{
    private $api;
    private const MIN_VOTES = 20;
    private const REGIONS = ['CN'=>'中国大陆','HK'=>'中国香港','TW'=>'中国台湾','US'=>'美国','JP'=>'日本',
        'KR'=>'韩国','GB'=>'英国','FR'=>'法国','DE'=>'德国','IN'=>'印度','TH'=>'泰国','CA'=>'加拿大',
        'IT'=>'意大利','ES'=>'西班牙','AU'=>'澳大利亚','RU'=>'俄罗斯','SG'=>'新加坡'];
    private const LANGUAGES = ['zh'=>'汉语普通话','cn'=>'粤语','en'=>'英语','ja'=>'日语','ko'=>'韩语','fr'=>'法语',
        'de'=>'德语','es'=>'西班牙语','hi'=>'印地语','th'=>'泰语','it'=>'意大利语','ru'=>'俄语'];

    public function __construct(Api $api)
    {
        $this->api = $api;
    }

    public function backdrop(string $path): string
    {
        return $this->api->backdrop($path);
    }

    private static function text($value): string
    {
        $value = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // 安装版的影片表是三字节 utf8，禁止将外部 HTML 带入海螺直出字段。
        return trim(preg_replace('/[\x00-\x1f\x7f<>\x{10000}-\x{10ffff}]+/u', ' ', strip_tags($value)));
    }

    private static function names(array $cast, string $key): array
    {
        return array_values(array_unique(array_filter(array_map([self::class, 'text'], array_column($cast, $key)))));
    }

    private static function positiveInt($value): int
    {
        if (!is_int($value) && !is_string($value)) {
            return 0;
        }
        $id = (int)$value;
        return $id > 0 && (string)$id === (string)$value ? $id : 0;
    }

    private static function title($value): string
    {
        $title = is_string($value) ? self::text($value) : '';
        return preg_match('/\S/u', $title) ? $title : '';
    }

    private static function normalize(array $data, string $kind, bool $allowOriginal = false): array
    {
        $tv = $kind === 'tv';
        $id = self::positiveInt($data['id'] ?? null);
        $key = $tv ? 'name' : 'title';
        $title = self::title($data[$key] ?? '');
        $original = self::title($data["original_$key"] ?? '');
        if ($allowOriginal && $title === '') {
            $title = $original;
        }
        if (!$id || $title === '') {
            throw new IncompleteTmdbItem('TMDB 返回不完整的作品标识或片名');
        }
        $cast = $data['credits']['cast'] ?? [];
        $directors = array_filter($data['credits']['crew'] ?? [], function ($row) {
            return ($row['job'] ?? '') === 'Director';
        });
        $lang = $data['original_language'] ?? '';
        $areas = $data['origin_country'] ?? array_column($data['production_countries'] ?? [], 'iso_3166_1');
        $actors = self::names($cast, 'name');
        return [
            'source'=>'tmdb', 'id'=>$id, 'media_type'=>$kind,
            'title'=>$title, 'original_title'=>$original,
            'year'=>(int)substr($data[$tv ? 'first_air_date' : 'release_date'] ?? '', 0, 4),
            'actors'=>array_unique(array_merge($actors, self::names($cast, 'original_name'))),
            'cast'=>array_slice($actors, 0, 12), 'directors'=>self::names($directors, 'name'),
            'genres'=>$data['genre_ids'] ?? array_column($data['genres'] ?? [], 'id'),
            'score'=>$data['vote_average'] ?? null,
            'votes'=>isset($data['vote_count']) ? (int)filter_var($data['vote_count'], FILTER_VALIDATE_INT) : null,
            'backdrop_path'=>is_string($data['backdrop_path'] ?? null) ? $data['backdrop_path'] : '',
            'overview'=>self::text($data['overview'] ?? ''), 'lang'=>self::LANGUAGES[$lang] ?? '',
            'area'=>self::REGIONS[$areas[0] ?? ''] ?? '',
            'chinese'=>in_array($lang, ['zh','cn'], true) || array_intersect($areas, ['CN','HK','TW']),
        ];
    }

    // 仅用于相同类型、相同 TMDB ID 的列表与详情。分数和票数必须来自同一次响应。
    private static function withFallback(array $item, array $previous): array
    {
        if ($item['backdrop_path'] === '' && is_string($previous['backdrop_path'] ?? null)) {
            $item['backdrop_path'] = $previous['backdrop_path'];
        }
        if (!isset($item['score'], $item['votes']) && ($item['votes'] === null || $item['votes'] >= self::MIN_VOTES)
            && isset($previous['score'], $previous['votes'])) {
            $item['score'] = $previous['score'];
            $item['votes'] = $previous['votes'];
        }
        return $item;
    }

    private static function isList($value): bool
    {
        return is_array($value) && array_values($value) === $value;
    }

    private static function requireCast(array $data): void
    {
        $credits = $data['credits'] ?? [];
        if (!is_array($credits) || ($credits['success'] ?? true) === false || !self::isList($credits['cast'] ?? [])) {
            throw new RuntimeException('TMDB 详情演职员格式异常');
        }
        // 空演员列表有效，缺少字段时不能用搜索结果代替详情写库。
        if (!isset($credits['cast'])) {
            throw new IncompleteTmdbItem('TMDB 详情演职员数据缺失');
        }
    }

    public function detail(array $item, int $season = 0, bool $allowOriginal = false): array
    {
        if ($item['source'] === 'douban') {
            return $item;
        }
        $kind = $item['media_type'];
        $path = "/$kind/" . (int)$item['id'];
        $data = $this->api->request($path, ['append_to_response'=>'credits']);
        if (!$data) {
            return [];
        }
        if (self::positiveInt($data['id'] ?? null) !== (int)$item['id']) {
            throw new RuntimeException('TMDB 详情 ID 不符');
        }
        self::requireCast($data);
        $result = self::withFallback(self::normalize($data, $kind, $allowOriginal), $item);
        if ($kind === 'tv' && $season > 0) {
            $part = $this->api->request("$path/season/$season", ['append_to_response'=>'credits']);
            if ($part) {
                if (self::positiveInt($part['season_number'] ?? null) !== $season) {
                    throw new RuntimeException('TMDB 详情季号不符');
                }
                self::requireCast($part);
                // 季资料不可沿用整部剧的首播年、简介或评分。
                $result = self::normalize([
                    'id'=>$item['id'], 'name'=>$result['title'], 'original_name'=>$result['original_title'],
                    'genre_ids'=>$result['genres'], 'first_air_date'=>$part['air_date'] ?? '',
                    'original_language'=>$data['original_language'] ?? '', 'origin_country'=>$data['origin_country'] ?? [],
                ] + $part, 'tv');
                $result['season'] = $season;
            }
        }
        return $result;
    }

    private function listing(string $path, string $kind, array $params, bool $search = false): array
    {
        $rows = $this->api->request($path, $params);
        if (!self::isList($rows['results'] ?? null)) {
            throw new RuntimeException("TMDB $path 列表格式异常");
        }
        $list = [];
        foreach ($rows['results'] as $row) {
            if (!empty($row['adult'])) {
                continue;
            }
            try {
                $list[] = self::normalize(is_array($row) ? $row : [], $kind, $search);
            } catch (IncompleteTmdbItem $e) {
                // 热榜跳过条目会改变其余作品的名次，必须保留旧榜。
                if (!$search) {
                    throw $e;
                }
            }
        }
        return [$list, (int)($rows['total_pages'] ?? 1)];
    }

    private static function douban(array $item): array
    {
        if (empty($item['id']) || empty($item['title']) || empty($item['media_type']) || !isset($item['year'])) {
            throw new RuntimeException('豆瓣网关响应缺少身份字段');
        }
        // 网关仅提供补充资料，不能通过 source 或字段名改变写库范围。
        return array_replace(['score'=>0, 'votes'=>0, 'actors'=>[], 'genres'=>[], 'chinese'=>false],
                $item, ['source'=>'douban', 'cast'=>$item['actors'] ?? []]);
    }

    public function lookup(array $vod): array
    {
        $name = Matcher::cleanTitle($vod['vod_name']);
        $season = Matcher::season($vod['vod_name']);
        $db = null;
        if (!$name || $season < 0) {
            return [Matcher::match($vod, []), null];
        }
        if ($vod['vod_douban_id'] && $this->api->doubanEnabled()) {
            $entry = $this->api->request('/subject/' . (int)$vod['vod_douban_id'], [], 'douban');
            if ($entry) {
                $check = Matcher::match($vod, [self::douban($entry)]);
                if (!$check['candidate']) {
                    $check['reason'] = 'douban_' . $check['reason'];
                    return [$check, null];
                }
                $db = $check['candidate'];
            }
        }
        $media = Matcher::mediaType($vod);
        $candidates = [];
        foreach ($media ? [$media] : ['movie','tv'] as $kind) {
            [$list, $pages] = $this->listing("/search/$kind", $kind, ['query'=>$name, 'include_adult'=>'false'], true);
            if ($pages > 1) {
                // 首屏不能排除未取回的同名版本。
                $match = Matcher::match($vod, $list);
                $match['candidate'] = null;
                $match['reason'] = 'multiple_search_pages';
                return [$match, $db];
            }
            foreach ($list as $item) {
                $probe = Matcher::match($vod, [$item]);
                if ($probe['reason'] === 'title_mismatch' || ($season === 0 && $probe['reason'] === 'year_mismatch')) {
                    $candidates[] = $item;
                    continue;
                }
                try {
                    $detail = $this->detail($item, $season, true);
                    if ($detail) {
                        $candidates[] = $detail;
                        continue;
                    }
                    $probe['reason'] = 'missing_details';
                } catch (IncompleteTmdbItem $e) {
                    $probe['reason'] = 'incomplete_upstream';
                }
                // 缺少关键证据时，不能改用同名的其他版本或豆瓣候选。
                $probe['candidate'] = null;
                return [$probe, $db];
            }
        }
        $match = Matcher::match($vod, $candidates);
        if ($db && $match['candidate'] && ($db['year'] != $match['candidate']['year']
            || $db['media_type'] !== $match['candidate']['media_type'])) {
            $match['candidate'] = null;
            $match['reason'] = 'source_version_conflict';
        } elseif ($db && !$match['candidate'] && !$candidates) {
            $match = Matcher::match($vod, [$db]);
        }
        return [$match, $db];
    }

    public static function score(array $item): float
    {
        $score = $item['score'];
        return is_numeric($score) && $score > 0 && $score <= 10 && ($item['source'] === 'douban' || $item['votes'] >= self::MIN_VOTES)
            ? round((float)$score, 1) : 0;
    }

    public static function fields(array $vod, array $item, ?array $db): array
    {
        $values = ['vod_year'=>(string)$item['year']];
        $overview = self::text(($item['overview'] ?? '') ?: ($db['overview'] ?? ''));
        $fields = [
            'vod_area'=>[$item['area'] ?? '',20], 'vod_lang'=>[$item['lang'] ?? '',10],
            'vod_actor'=>[implode(',', $item['cast'] ?: ($db['cast'] ?? [])),255],
            'vod_director'=>[implode(',', ($item['directors'] ?? []) ?: ($db['directors'] ?? [])),255],
            'vod_blurb'=>[$overview,255], 'vod_content'=>[$overview,20000],
        ];
        foreach ($fields as $key => [$raw, $limit]) {
            $value = self::text($raw);
            if ($value !== '' && preg_match('/^(?:0|未知|暂无|不详|内详|无|暂无简介|null|unknown)?$/iuD', self::text($vod[$key]))) {
                $values[$key] = mb_substr($value, 0, $limit, 'UTF-8');
            }
        }
        if ($db && self::score($db)) {
            $values['vod_douban_score'] = number_format(self::score($db), 1, '.', '');
        }
        $score = (float)($values['vod_douban_score'] ?? $vod['vod_douban_score']);
        if ($score <= 0 || $score > 10) {
            $score = self::score($item);
        }
        if ($score) {
            $values['vod_score'] = number_format($score, 1, '.', '');
        }
        return $values;
    }

    public function charts(int $pages): array
    {
        $charts = [];
        foreach (['movie','tv'] as $kind) {
            foreach (['week'=>"/trending/$kind/week", 'popular'=>"/$kind/popular"] as $chart => $path) {
                // Trending 没有公开的分页参数。Popular 翻页时同一影片只取首次名次。
                $limit = $chart === 'week' ? 1 : $pages;
                for ($page = 1; $page <= $limit; ++$page) {
                    [$list, $totalPages] = $this->listing($path, $kind, $chart === 'week' ? [] : ['page'=>$page]);
                    if (!$list) {
                        throw new RuntimeException("TMDB $path 榜单为空，保留旧榜");
                    }
                    foreach ($list as $index => $item) {
                        $key = "$kind:" . $item['id'];
                        $charts[$key]['item'] = self::withFallback($item, $charts[$key]['item'] ?? []);
                        $charts[$key][$chart] = $charts[$key][$chart] ?? (($page - 1) * 20 + $index + 1);
                    }
                    if ($page >= $totalPages) {
                        break;
                    }
                }
            }
        }
        if ($this->api->doubanEnabled()) {
            $hot = $this->api->request('/hot', [], 'douban');
            if (empty($hot['results'])) {
                throw new RuntimeException('豆瓣热门榜缺失，保留旧榜');
            }
            foreach (array_values($hot['results']) as $index => $item) {
                $charts['douban:' . (int)$item['id']] = ['item'=>self::douban($item), 'week'=>$index + 1];
            }
        }
        return $charts;
    }
}
