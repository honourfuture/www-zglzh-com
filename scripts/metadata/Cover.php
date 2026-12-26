<?php
declare(strict_types=1);

namespace Zglzh\Metadata;

use RuntimeException;

final class Cover
{
    public const MAX_BYTES = 3145728;

    public static function eligible(array $vod, bool $landscape = false): bool
    {
        // 与海螺 module/banner.html 一致。非空的坏轮播图在前台不会回退到海报。
        $path = empty($vod['vod_pic_slide']) ? ($vod['vod_pic'] ?? '') : $vod['vod_pic_slide'];
        if (!$path || strlen($path) > 2048 || preg_match('/[\x00-\x20\x7f\\\\#]/', $path)
            || preg_match('~(?:^|[/._-])(?:load(?:ing)?|default|no[-_]?(?:pic|image)|placeholder|404)(?:[/._?-]|$)~i', rawurldecode($path))) {
            return false;
        }
        if (preg_match('~^/?upload/(?:[\w-]+/)*[\w.-]+\.(?:jpe?g|png|webp)$~iuD', $path)) {
            $base = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
            $file = realpath($base . ltrim($path, '/'));
            if (!$file || strpos($file, $base . 'upload' . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
                return false;
            }
            $data = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        } elseif (preg_match('~^https://([a-z0-9.-]+\.[a-z]{2,})(?::443)?(/.*)$~iD', $path, $parts)) {
            $data = self::remote(strtolower($parts[1]), $parts[2]);
        } else {
            return false;
        }
        return $data && self::format($data, $landscape) !== null;
    }

    private static function format(string $data, bool $landscape, bool $poster = false): ?string
    {
        if (strlen($data) < ($poster ? 4096 : 12288) || strlen($data) > self::MAX_BYTES) {
            return null;
        }
        $size = @getimagesizefromstring($data);
        if (!$size || ($landscape && $size[0] <= $size[1]) || min($size[0], $size[1]) < ($poster ? 160 : 360)
            || max($size[0], $size[1]) < ($poster ? 240 : 600)
            || max($size[0], $size[1]) > min($size[0], $size[1]) * 2.5 || $size[0] * $size[1] > 8000000) {
            return null;
        }
        // 无 GD 时也检查结尾或容器长度，排除只有头部的截断图片。
        if (!(($size[2] === IMAGETYPE_JPEG && substr($data, -2) === "\xff\xd9")
            || ($size[2] === IMAGETYPE_PNG && substr($data, -8) === "IEND\xae\x42\x60\x82")
            || ($size[2] === IMAGETYPE_WEBP && unpack('V', substr($data, 4, 4))[1] + 8 === strlen($data)))) {
            return null;
        }
        $extension = [IMAGETYPE_JPEG=>'jpg', IMAGETYPE_PNG=>'png', IMAGETYPE_WEBP=>'webp'][$size[2]];
        if (!function_exists('imagecreatefromstring')) {
            return $extension;
        }
        $image = @imagecreatefromstring($data);
        if (!$image) {
            return null;
        }
        $colors = [];
        for ($x = 1; $x < 16; ++$x) {
            for ($y = 1; $y < 16; ++$y) {
                $colors[imagecolorat($image, intdiv($size[0] * $x, 16), intdiv($size[1] * $y, 16))] = true;
            }
        }
        return count($colors) >= 8 ? $extension : null;
    }

    // 按内容命名，不使用外部文件名，也不覆盖原有海报或人工轮播。预览只校验并计算路径。
    public static function backdrop(string $data, bool $dry): string
    {
        $extension = self::format($data, true);
        if (!$extension) {
            throw new RuntimeException('TMDB 横图格式、完整性、尺寸或画质不合格');
        }
        return self::save($data, $extension, 'tmdb-', $dry);
    }

    // 资源站海报通常小于横图。只下载显式许可的图床，即使上游传入 http 也只尝试 HTTPS。
    public static function poster(string $url, array $hosts): string
    {
        if (preg_match('/[\x00-\x20\x7f\\\\#]/', $url)
            || !preg_match('~^https?://([a-z0-9.-]+\.[a-z]{2,})(/.*)$~iD', $url, $parts)) {
            return '';
        }
        $data = self::remote(strtolower($parts[1]), $parts[2], $hosts);
        $extension = self::format($data, false, true);
        return $extension ? self::save($data, $extension, 'poster-', false) : '';
    }

    private static function save(string $data, string $extension, string $prefix, bool $dry): string
    {
        $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'vod';
        if (realpath($dir) !== $dir || !is_dir($dir)) {
            throw new RuntimeException('请检查站内 upload/vod 目录，不允许符号链接');
        }
        $name = $prefix . hash('sha256', $data) . '.' . $extension;
        $relative = 'upload/vod/' . $name;
        $file = $dir . DIRECTORY_SEPARATOR . $name;
        if (is_link($file)) {
            throw new RuntimeException('不允许使用指向图片文件的符号链接');
        }
        if (file_exists($file)) {
            if (!is_file($file) || @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1) !== $data) {
                throw new RuntimeException('图片缓存文件冲突，请检查 upload/vod');
            }
            return $relative;
        }
        if (!is_writable($dir)) {
            throw new RuntimeException('upload/vod 不可写');
        }
        if ($dry) {
            return $relative;
        }
        // 同目录独占创建，应用站点属主、组和公开读权限后再原子发布。CLI 默认 umask 为 0077。
        $tmp = $dir . DIRECTORY_SEPARATOR . '.' . $prefix . bin2hex(random_bytes(12)) . '.tmp';
        $handle = @fopen($tmp, 'xb');
        if (!$handle) {
            throw new RuntimeException('无法创建图片临时文件');
        }
        try {
            $written = @fwrite($handle, $data) === strlen($data) && @fflush($handle);
            if (!@fclose($handle) || !$written) {
                throw new RuntimeException('写入图片失败');
            }
            if (DIRECTORY_SEPARATOR === '/') {
                $uid = fileowner($dir);
                $gid = filegroup($dir);
                if ($uid === false || $gid === false
                    || (fileowner($tmp) !== $uid && (!function_exists('chown') || !@chown($tmp, $uid)))
                    || (filegroup($tmp) !== $gid && (!function_exists('chgrp') || !@chgrp($tmp, $gid)))
                    || !function_exists('chmod') || !@chmod($tmp, 0644)) {
                    throw new RuntimeException('无法按 upload/vod 属主、组及 0644 权限保存图片');
                }
            }
            if (!@rename($tmp, $file)) {
                throw new RuntimeException('发布图片失败');
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        return $relative;
    }

    private static function publicIp(string $ip): bool
    {
        // PHP 7.4 的 NO_RES_RANGE 未覆盖共享地址、测试网和组播等特殊用途网段。
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        [$a, $b, $c] = array_map('intval', explode('.', $ip));
        return $a < 224 && !($a === 100 && $b >= 64 && $b <= 127)
            && !($a === 198 && ($b === 18 || $b === 19))
            && !in_array("$a.$b.$c", ['192.0.0', '192.0.2', '192.31.196', '192.52.193', '192.88.99',
                '192.175.48', '198.51.100', '203.0.113'], true) && $ip !== '168.63.129.16';
    }

    private static function remote(string $host, string $path, ?array $hosts = null): string
    {
        $hosts = $hosts ?? array_map('trim', explode(',', strtolower((string)getenv('RANK_IMAGE_HOSTS'))));
        if (!in_array($host, $hosts, true) || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return '';
        }
        $ips = @gethostbynamel($host);
        if (!$ips || array_filter($ips, [self::class, 'publicIp']) !== $ips) {
            return '';
        }
        // 不使用系统或 TMDB 代理，不允许跳转。将已校验的公网地址固定到本次 TLS 连接。
        $body = '';
        $curl = curl_init('https://' . $host . $path);
        $ok = $curl && curl_setopt_array($curl, [
            CURLOPT_RESOLVE => ["$host:443:{$ips[0]}"], CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 5, CURLOPT_MAXFILESIZE => self::MAX_BYTES,
            CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$body) {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]) && curl_exec($curl) && curl_getinfo($curl, CURLINFO_PRIMARY_IP) === $ips[0]
            && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200
            && preg_match('~^image/(?:jpeg|png|webp)(?:;|$)~i', (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE));
        if ($curl) {
            curl_close($curl);
        }
        return $ok ? $body : '';
    }
}
