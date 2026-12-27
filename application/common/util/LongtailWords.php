<?php
namespace app\common\util;

/** CLI 和前台共享规范词及屏蔽词，站点额外禁词可在同步后即时生效。 */
final class LongtailWords
{
    // 保留续集序号、年份和“导演剪辑版”等标识。季号只从检索词移除，匹配时另行核对。
    private const SUFFIX = '~[\s._\-·：:]*[【（\[(]?\s*(?:'
        . '第\s*([零〇一二两三四五六七八九十0-9]{1,3})\s*季|(?<![a-z])s(?:eason)?\s*([0-9]{1,3})'
        . '|全集|完结|国语|粤语|普通话|国粤双语|中英双字|中字|中文字幕|超清|高清|蓝光'
        . '|(?<![a-z])(?:hd|bd|tc|4k|720p|1080p|2160p))'
        . '(?:版)?\s*[】）\])]?\s*$~iu';

    public static function parseTitle(string $name): array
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

    public static function normalize(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = mb_convert_kana($text, 'asKV', 'UTF-8');
        $text = preg_replace('/[\p{Cf}《》]+/u', '', strtr($text, ['・'=>'·', '•'=>'·', '—'=>'-']));
        $text = preg_replace('/[\s\p{Z}\p{C}]+/u', ' ', $text);
        // 中文采集数据常夹有多余空格。保留英文姓名、片名及缩写中的单词间隔。
        return preg_replace('/(?<![\p{Latin}0-9.]) | (?![\p{Latin}0-9])/u', '', $text);
    }

    public static function key(string $text): string
    {
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', self::normalize($text)), 'UTF-8');
    }

    public static function blocked(string $key): bool
    {
        static $site, $extra, $words;
        if (!isset($site)) {
            $config = $GLOBALS['config'] ?? (require dirname(__DIR__, 2) . '/extra/maccms.php');
            $site = implode(',', [
                $config['app']['filter_words'] ?? '', $config['collect']['vod']['filter'] ?? '',
                '色情,成人视频,裸聊,博彩,赌场,下注,破解,盗版,网盘,磁力,种子下载,加微信,加群,xxx,sex,http,www',
            ]);
        }
        if ($extra !== getenv('LONGTAIL_BLOCK_WORDS')) {
            $extra = getenv('LONGTAIL_BLOCK_WORDS');
            $words = array_map([self::class, 'key'], preg_split('/[,，、;；\r\n]+/u', $site . ',' . $extra));
        }
        foreach ($words as $word) {
            if ($word !== '' && strpos($key, $word) !== false) {
                return true;
            }
        }
        return false;
    }
}
