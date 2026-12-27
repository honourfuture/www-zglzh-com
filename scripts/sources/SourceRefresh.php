<?php
namespace Zglzh\Sources;

use RuntimeException;
use Zglzh\Metadata\LongtailRefresh;
use Zglzh\Metadata\Store;

require_once __DIR__ . '/../metadata/LongtailRefresh.php';

/** 由 Store 的库级锁串行化。即使部分站点失败，已入库的影片也必须刷新。 */
final class SourceRefresh
{
    private $store;
    private $collect;
    private $file;
    private $changed = [];

    public function __construct(Store $store, string $purpose)
    {
        $this->store = $store;
        $this->collect = $purpose === 'collect';
        $this->file = $store->directory . $purpose . '.refresh-pending';
    }

    public function changed(int $id): void
    {
        if ($this->store->dry || isset($this->changed[$id])) {
            return;
        }
        $this->changed[$id] = true;
        $line = "$id\n";
        if (file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('写入待刷新影片失败，请检查站外目录');
        }
    }

    public function count(): int
    {
        return count($this->changed);
    }

    public function flush(?callable $refresh = null): array
    {
        if ($this->store->dry || (!$this->changed && !is_file($this->file))) {
            return [];
        }
        $s = $this->store;
        $old = file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!$old || preg_grep('/^[1-9][0-9]*$/D', $old, PREG_GREP_INVERT)) {
            throw new RuntimeException('无法读取待刷新影片列表');
        }
        $ids = $this->changed + array_fill_keys($old, true);
        $names = [];
        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            $rows = $s->db->query("SELECT vod_en FROM $s->vod WHERE vod_id IN (" . implode(',', $chunk) . ')');
            foreach ($rows as $row) {
                if ($row['vod_en'] !== '') {
                    $names[$row['vod_en']] = true;
                }
            }
        }
        $rewrite = (require dirname(__DIR__, 2) . '/application/extra/maccms.php')['rewrite'];
        $pages = $ids;
        if ((int)$rewrite['vod_id'] === 1) {
            $pages = $names;
        } elseif ((int)$rewrite['vod_id'] === 2) {
            require_once dirname(__DIR__, 2) . '/application/common.php';
            $pages = [];
            foreach ($ids as $id => $_) {
                $pages[mac_alphaID($id, false, $rewrite['encode_len'], $rewrite['encode_key'])] = true;
            }
        }
        $select = self::selector($ids, $names, $pages, $this->collect);
        $refresh = $refresh ?? [LongtailRefresh::class, 'refresh'];
        $result = $refresh($select, $this->collect);
        if (!unlink($this->file)) {
            throw new RuntimeException('未能移除待刷新标记');
        }
        return ['refreshed_vods'=>count($ids)] + $result;
    }

    /** Vod::infoData 的数据键与 All::pageCacheKey 的整页键分开匹配。 */
    public static function selector(array $ids, array $names, array $pages, bool $collect): callable
    {
        return static function (array $keys, string $flag, string $prefix) use ($ids, $names, $pages, $collect): array {
            $site = preg_quote($prefix . $flag . '_', '~');
            $host = preg_quote($prefix, '~') . '(?i:(?:(?:www|m)\.)?zglzh\.com)(?::[0-9]+)?_[01]_'
                . preg_quote($flag, '~') . '_';
            $matches = [];
            foreach ($keys as $key) {
                if (preg_match("~^{$site}vod_detail_([0-9]*)(?:_(.*))?$~D", $key, $m)) {
                    if (isset($ids[$m[1]]) || ($m[1] === '' && isset($names[$m[2] ?? '']))) {
                        $matches[] = $key;
                    }
                } elseif (preg_match("~^{$host}vod/(?:detail|ajax_detail|play|player|down|downer)_(?:[0-9]+_scores_)?(?:[^&]*&)*id=([^&]+)(?:&|$)~D", $key, $m)) {
                    if (isset($pages[urldecode($m[1])])) {
                        $matches[] = $key;
                    }
                } elseif ($collect && preg_match("~^(?:{$site}(?:[a-f0-9]{32}|data_count|seo_links_[0-9]+_[a-f0-9]{32})$|{$host}(?:index/index|vod/(?:index|type|show|search)|kw/(?:index|hub)|tag/(?:index|detail)|rss/(?:index|baidu|google))_)~D", $key)) {
                    // 采集改变排序和新片列表。站内列表数据只有 32 位摘要，不能从键反推影片。
                    $matches[] = $key;
                }
            }
            return $matches;
        };
    }
}
