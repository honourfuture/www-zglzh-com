<?php
declare(strict_types=1);

namespace Zglzh\Metadata;

final class Matcher
{
    // 保留续集序号、年份和“导演剪辑版”等标识。季号只从检索词移除，匹配时另行核对。
    private const SUFFIX = '~[\s._\-·：:]*[【（\[(]?\s*(?:'
        . '第\s*([零〇一二两三四五六七八九十0-9]{1,3})\s*季|(?<![a-z])s(?:eason)?\s*([0-9]{1,3})'
        . '|全集|完结|国语|粤语|普通话|国粤双语|中英双字|中字|中文字幕|超清|高清|蓝光'
        . '|(?<![a-z])(?:hd|bd|tc|4k|720p|1080p|2160p))'
        . '(?:版)?\s*[】）\])]?\s*$~iu';

    public static function cleanTitle(string $name): string
    {
        return self::parseTitle($name)[0];
    }

    public static function season(string $name): int
    {
        return self::parseTitle($name)[1];
    }

    public static function titleKey(string $name): string
    {
        return self::key(self::cleanTitle($name));
    }

    private static function parseTitle(string $name): array
    {
        $title = trim(html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $season = 0;
        while (preg_match(self::SUFFIX, $title, $match)) {
            if (isset($match[1])) {
                $digits = strtr($match[1] ?: ($match[2] ?? ''), [
                    '零'=>'0', '〇'=>'0', '一'=>'1', '二'=>'2', '两'=>'2', '三'=>'3', '四'=>'4',
                    '五'=>'5', '六'=>'6', '七'=>'7', '八'=>'8', '九'=>'9',
                ]);
                $parts = explode('十', $digits);
                $number = count($parts) === 1 ? (int)$digits : (int)($parts[0] ?: 1) * 10 + (int)$parts[1];
                // 零季、合并季或无法解释的标记不能当作未标季号处理。
                $season = ($season !== 0 || !$number || count($parts) > 2) ? -1 : $number;
            }
            $title = trim(substr($title, 0, -strlen($match[0])));
        }
        return [$title, $season];
    }

    public static function mediaType(array $vod): string
    {
        $types = ($vod['type_name'] ?? '') . ' ' . ($vod['parent_name'] ?? '');
        if (preg_match('/解说|预告|花絮|剪辑/u', $types)) {
            return '';
        }
        if (preg_match('/综艺|真人秀|脱口秀|连续剧|电视剧|剧集|短剧|[台韩日美泰英港欧]剧|国产剧|欧美剧|海外剧|港台剧|日韩剧|陆剧/u', $types)) {
            return 'tv';
        }
        if (preg_match('/电影|动作片|剧情片|喜剧片|爱情片|科幻片|恐怖片|战争片|悬疑片|犯罪片/u', $types)) {
            return 'movie';
        }
        return '';
    }

    private static function key(string $value): string
    {
        return mb_strtolower(preg_replace('/[\s\p{Z}·•.：:_\-《》]+/u', '', $value), 'UTF-8');
    }

    private static function actors(string $cast): array
    {
        $names = [];
        foreach (preg_split('/[,，、;；\/／|]+/u', str_ireplace('N/A', '', $cast)) as $name) {
            $key = self::key($name);
            if ($key !== '' && !in_array($key, ['0', '无', '未知', '暂无', '不详', '内详', '佚名', '待定', 'null', 'unknown'], true)) {
                $names[$key] = true;
            }
        }
        return $names;
    }

    private static function year($raw): int
    {
        $value = trim((string)$raw);
        return preg_match('/^[0-9]{4}$/D', $value) && (int)$value >= 1888 && (int)$value <= (int)date('Y') + 2
            ? (int)$value : 0;
    }

    public static function match(array $vod, array $candidates): array
    {
        [$title, $season] = self::parseTitle($vod['vod_name'] ?? '');
        $key = self::key($title);
        $media = self::mediaType($vod);
        $types = ($vod['type_name'] ?? '') . ' ' . ($vod['parent_name'] ?? '');
        $animation = preg_match('/动漫|动画|番剧/u', $types);
        $variety = preg_match('/综艺|真人秀|脱口秀/u', $types);
        $cast = self::actors((string)($vod['vod_actor'] ?? ''));
        $year = self::year($vod['vod_year'] ?? '');
        $doubanId = (int)($vod['vod_douban_id'] ?? 0);
        $versions = $alternatives = [];
        $best = ['candidate' => null, 'reason' => 'no_candidates', 'confidence' => -1];

        foreach ($candidates as $candidate) {
            $source = (string)($candidate['source'] ?? '');
            $id = (int)($candidate['id'] ?? 0);
            $kind = $candidate['media_type'] ?? '';
            $date = self::year($candidate['year'] ?? '');
            [$name, $titleSeason] = self::parseTitle($candidate['title'] ?? '');
            $candidateSeason = (int)($candidate['season'] ?? 0) ?: $titleSeason;
            $genres = $candidate['genres'] ?? [];
            $pinned = $source === 'douban' && $doubanId > 0 && $doubanId === $id;
            $score = 0;
            $overlap = 0;
            if ($id <= 0 || (string)$id !== (string)$candidate['id'] || !in_array($source, ['tmdb', 'douban'], true)) {
                $reason = 'invalid_identity';
            } elseif ($key === '' || ($key !== self::key($name) && $key !== self::key($candidate['original_title'] ?? ''))) {
                $reason = 'title_mismatch';
            } elseif ($source === 'douban' && $doubanId > 0 && !$pinned) {
                $reason = 'douban_id_mismatch';
            } elseif (!in_array($kind, ['movie', 'tv'], true) || ($media && $media !== $kind)
                || preg_match('/解说|预告|花絮|剪辑/u', $types)) {
                $reason = 'media_mismatch';
            } elseif ($season < 0 || $season !== $candidateSeason || ($season && $kind !== 'tv')
                || ($titleSeason && $titleSeason !== $candidateSeason)) {
                $reason = 'season_mismatch';
            } elseif (($animation && !in_array(16, $genres)) || ($variety && !array_intersect([10764, 10767], $genres))) {
                $reason = 'genre_mismatch';
            } elseif ($year && $date && abs($year - $date) > 1) {
                $reason = 'year_mismatch';
            } else {
                // 同名、同媒介、日期无法区分的版本均计入歧义判断，不能用演员排序强取第一条。
                $versions[$source . ':' . $kind . ':' . $id] = true;
                $actors = self::actors(implode(',', $candidate['actors'] ?? []));
                $overlap = count(array_intersect_key($cast, $actors));
                // 同名、同类、同年可达 90。年份相邻须另有演员或豆瓣 ID 佐证，
                // 年份缺失则须至少两名演员重合或直接核对豆瓣 ID。
                $score = 50 + (($media || $animation) ? 15 : 0) + ($pinned ? 30 : 0);
                $score += $year && $date ? ($year === $date ? 25 : 10) : 0;
                $score += $overlap > 1 ? 25 : ($overlap ? 15 : 0);
                if (!$date) {
                    $reason = 'missing_source_year';
                } elseif ($cast && $actors && !$overlap) {
                    $reason = 'cast_mismatch';
                } elseif ($score < 90 || (mb_strlen($key, 'UTF-8') < 2 && !$overlap && !$pinned)) {
                    $reason = 'insufficient_evidence';
                } else {
                    $reason = 'matched';
                }
                $score = min($reason === 'matched' ? 100 : 89, $score);
            }
            $alternatives[] = [
                'source' => $source, 'id' => $id, 'title' => $candidate['title'] ?? '', 'year' => $date,
                'media_type' => $kind, 'season' => $candidateSeason, 'actor_overlap' => $overlap,
                'confidence' => $score, 'reason' => $reason,
            ];
            if ($score > $best['confidence']) {
                $best = ['candidate' => $reason === 'matched' ? $candidate : null, 'reason' => $reason, 'confidence' => $score];
            }
        }
        if (count($versions) > 1) {
            $best['candidate'] = null;
            $best['reason'] = 'ambiguous_versions';
        }
        $best['confidence'] = max(0, $best['confidence']);
        $best['alternatives'] = $alternatives;
        return $best;
    }
}
