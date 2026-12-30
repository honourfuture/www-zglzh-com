<?php
namespace app\common\model;

use think\Cache;
use think\exception\HttpException;

/** 独立于 CMS 的开关，按站点复用现有缓存驱动。互斥范围是共享 runtime 的 PHP 进程。 */
final class VodListCache
{
    const GRACE = 15;
    const SHOW_WORKERS = 8;

    public static function remember(string $key, int $ttl, callable $loader)
    {
        if ($ttl <= 0) {
            return $loader();
        }

        // 文件驱动不会主动删除过期文件。限制槽数及大小，碰撞只允许替换，不能返回其他筛选结果。
        $id = hash('sha256', $key);
        $bucket = hexdec(substr($id, 0, 4));
        if (strpos($key, 'count:') === 0) {
            $slot = 'count-' . ($bucket % 512);
        } elseif (preg_match('/^stats:(all|vodToday|adminTypes)\b/', $key, $stats)) {
            $slot = 'stats-' . $stats[1];
        } else {
            $slot = 'list-' . ($bucket % 2048);
        }
        // 沿用采集、榜单刷新程序能识别的站点前缀与 32 位摘要。
        $name = ($GLOBALS['config']['app']['cache_flag'] ?? '') . '_' . md5('vod-list-v1-' . $slot);
        $entry = self::read($name, $id);
        if ($entry && $entry['until'] > time()) {
            return $entry['data'];
        }

        // 锁文件不随请求删除，避免排队者与新到进程各自持有不同 inode 的锁。
        $lock = @fopen(RUNTIME_PATH . 'vod-lock-' . $slot . '.php', 'c');
        try {
            $deadline = microtime(true) + 2;
            while (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                if ($entry && $entry['until'] + self::GRACE > time()) {
                    return $entry['data'];
                }
                if (!$lock || microtime(true) >= $deadline) {
                    throw new HttpException(503, '列表刷新中，请稍后重试', null,
                        ['Retry-After' => '3', 'Cache-Control' => 'no-store']);
                }
                usleep(10000);
            }

            // 其他进程可能已完成重建。文件驱动用 filemtime 判定过期，需清除进程内状态。
            clearstatcache();
            $entry = self::read($name, $id);
            if ($entry && $entry['until'] > time()) {
                return $entry['data'];
            }
            // 不同筛选组合不会争用同一把锁。额外限制同时冷查的组合数，不阻塞缓存命中。
            $worker = strpos($key, 'show:') === 0 ? self::showWorker($bucket) : null;
            try {
                $value = $loader();
            } finally {
                if ($worker) {
                    fclose($worker);
                }
            }
            self::write($name, $id, $ttl, $value);
            return $value;
        } finally {
            if ($lock) {
                fclose($lock);
            }
        }
    }

    private static function showWorker($bucket)
    {
        for ($i = 0; $i < self::SHOW_WORKERS; ++$i) {
            $slot = ($bucket + $i) % self::SHOW_WORKERS;
            $lock = @fopen(RUNTIME_PATH . 'vod-show-' . $slot . '.php', 'c');
            if ($lock && flock($lock, LOCK_EX | LOCK_NB)) {
                return $lock;
            }
            if ($lock) {
                fclose($lock);
            }
        }
        throw new HttpException(503, '筛选繁忙，请稍后重试', null,
            ['Retry-After' => '3', 'Cache-Control' => 'no-store']);
    }

    private static function read($name, $id)
    {
        try {
            $entry = Cache::get($name);
            if (($entry['id'] ?? '') !== $id || !isset($entry['until'])
                || $entry['until'] + self::GRACE <= time() || !array_key_exists('data', $entry)) {
                return null;
            }
            if (!empty($entry['compressed'])) {
                $entry['data'] = unserialize(gzuncompress($entry['data'], 4194304), ['allowed_classes' => false]);
            }
            return $entry;
        } catch (\Throwable $e) {
            // 文件驱动写入中的短读、驱动不可用均按未命中处理，仍须先加锁。
            return null;
        }
    }

    private static function write($name, $id, $ttl, $value)
    {
        try {
            $raw = serialize($value);
            if (strlen($raw) > 4194304) {
                return;
            }
            $compressed = strlen($raw) > 8192 && function_exists('gzcompress');
            $data = $compressed ? gzcompress($raw, 1) : $value;
            if (($compressed && $data === false) || strlen($compressed ? $data : $raw) > 131072) {
                return;
            }
            $entry = ['id' => $id, 'until' => time() + $ttl, 'compressed' => $compressed, 'data' => $data];
            if (!Cache::set($name, $entry, $ttl + self::GRACE)) {
                error_log('Vod list cache write failed');
            }
        } catch (\Throwable $e) {
            error_log('Vod list cache write failed: ' . get_class($e));
        }
    }
}
