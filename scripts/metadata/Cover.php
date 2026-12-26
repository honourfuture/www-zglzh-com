<?php
declare(strict_types=1);

namespace Zglzh\Metadata;

final class Cover
{
    private const MAX_BYTES = 3145728;

    public static function eligible(array $vod): bool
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
        if (!$data || strlen($data) < 12288 || strlen($data) > self::MAX_BYTES) {
            return false;
        }
        $size = @getimagesizefromstring($data);
        if (!$size || min($size[0], $size[1]) < 360 || max($size[0], $size[1]) < 600
            || max($size[0], $size[1]) > min($size[0], $size[1]) * 2.5 || $size[0] * $size[1] > 8000000) {
            return false;
        }
        // 无 GD 时也检查结尾或容器长度，排除只有头部的截断图片。
        if (!(($size[2] === IMAGETYPE_JPEG && substr($data, -2) === "\xff\xd9")
            || ($size[2] === IMAGETYPE_PNG && substr($data, -8) === "IEND\xae\x42\x60\x82")
            || ($size[2] === IMAGETYPE_WEBP && unpack('V', substr($data, 4, 4))[1] + 8 === strlen($data)))) {
            return false;
        }
        if (!function_exists('imagecreatefromstring')) {
            return true;
        }
        $image = @imagecreatefromstring($data);
        if (!$image) {
            return false;
        }
        $colors = [];
        for ($x = 1; $x < 16; ++$x) {
            for ($y = 1; $y < 16; ++$y) {
                $colors[imagecolorat($image, intdiv($size[0] * $x, 16), intdiv($size[1] * $y, 16))] = true;
            }
        }
        return count($colors) >= 8;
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

    private static function remote(string $host, string $path): string
    {
        $hosts = array_map('trim', explode(',', strtolower((string)getenv('RANK_IMAGE_HOSTS'))));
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
