<?php
namespace Zglzh\Sources;

use RuntimeException;

/** 公告与采集共用网络策略。只从站外配置读取代理，错误中不输出 URL、正文或代理凭据。 */
final class SourceClient
{
    private const MAX_BYTES = 8388608;
    private $transport;
    private $preferred = [];
    public $attempts = 0;
    public $lastHost;
    public $lastFailures = [];

    public function __construct(callable $transport = null)
    {
        $this->transport = $transport;
    }

    private static function setting(string $source, string $name, string $default): string
    {
        $local = getenv('COLLECT_' . strtoupper($source) . '_' . $name);
        $global = getenv('COLLECT_' . $name);
        // 显式导出空的分站代理表示直连，不能被全局代理覆盖。
        return trim($local !== false ? $local : ($global !== false ? $global : $default));
    }

    private static function number(string $source, string $name, int $default, int $min, int $max): int
    {
        $value = self::setting($source, $name, (string)$default);
        if (!ctype_digit($value) || $value < $min || $value > $max) {
            throw new RuntimeException("$source 的 $name 需为 $min 至 $max 的整数");
        }
        return (int)$value;
    }

    private static function options(string $source): array
    {
        $proxy = self::setting($source, 'PROXY', '');
        if ($proxy !== '' && (!filter_var($proxy, FILTER_VALIDATE_URL)
            || !in_array(parse_url($proxy, PHP_URL_SCHEME), ['http','https','socks5','socks5h'], true)
            || !parse_url($proxy, PHP_URL_HOST) || trim((string)parse_url($proxy, PHP_URL_PATH), '/') !== ''
            || preg_match('~[?#\\\\]~', $proxy))) {
            throw new RuntimeException("$source 代理必须是 HTTP(S) 或 SOCKS5(H) 代理地址");
        }
        $versions = ['4'=>CURL_IPRESOLVE_V4, '6'=>CURL_IPRESOLVE_V6, 'auto'=>CURL_IPRESOLVE_WHATEVER];
        $version = self::setting($source, 'IP_VERSION', '4');
        if (!isset($versions[$version])) {
            throw new RuntimeException("$source 的 IP_VERSION 只允许 4、6 或 auto");
        }
        $connect = self::number($source, 'CONNECT_TIMEOUT', 4, 1, 30);
        return [
            CURLOPT_PROXY=>$proxy, CURLOPT_NOPROXY=>$proxy === '' ? '*' : '',
            CURLOPT_IPRESOLVE=>$versions[$version], CURLOPT_CONNECTTIMEOUT=>$connect,
            CURLOPT_TIMEOUT=>self::number($source, 'TIMEOUT', 15, $connect, 120),
            CURLOPT_USERAGENT=>'Zglzh-Collector/1.0', CURLOPT_ENCODING=>'',
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_MAXFILESIZE=>self::MAX_BYTES,
        ];
    }

    private static function request($curl, array $options): array
    {
        $body = '';
        // Content-Length 可能缺失，限制解压后的实际字节数。
        $options[CURLOPT_WRITEFUNCTION] = static function ($curl, $chunk) use (&$body) {
            if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        };
        if (!$curl || !curl_setopt_array($curl, $options)) {
            throw new RuntimeException('cURL 初始化失败');
        }
        curl_exec($curl);
        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body, curl_errno($curl),
            curl_getinfo($curl, CURLINFO_REDIRECT_URL)];
    }

    private function transfer(array $options): array
    {
        // 仅两个非凡 TXT 允许同站 HTTPS 跳转，cookie 只在这一次请求内有效。
        $notice = in_array($options[CURLOPT_URL], [
            'https://liuyan.ffzy3.tv/tihuan.txt', 'https://liuyan.ffzy3.tv/pic1.txt',
        ], true);
        if ($notice) {
            $options[CURLOPT_COOKIEFILE] = '';
        }
        $curl = $this->transport ? null : curl_init();
        $deadline = time() + $options[CURLOPT_TIMEOUT];
        try {
            for ($hop = 0; ; ++$hop) {
                $response = $this->transport ? ($this->transport)($options) : self::request($curl, $options);
                [$status, $body, $errno, $next] = $response + [2=>0, 3=>''];
                $left = $deadline - time();
                if (!$notice || $errno || $hop >= 2 || $left < 1 || !in_array($status, [301,302,303,307,308], true)
                    || !preg_match('~^https://liuyan\.ffzy3\.tv(?::443)?/[^\x00-\x20\\\\]*$~Di', (string)$next)) {
                    return [$status, $body, $errno];
                }
                // CURLINFO_REDIRECT_URL 已将站内相对地址解析为完整 URL。
                $options[CURLOPT_URL] = $next;
                $options[CURLOPT_TIMEOUT] = $left;
            }
        } finally {
            if ($curl) {
                curl_close($curl);
            }
        }
    }

    /** 采集备用地址只替换站点基址，保留原接口的路径、播放器、页码和时间窗口。 */
    public function api(string $source, string $url, callable $decode): array
    {
        $others = [];
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $bases = (string)getenv('COLLECT_' . strtoupper($source) . '_FALLBACKS');
        foreach (explode(',', $bases) as $base) {
            $base = trim($base);
            if ($base === '') {
                continue;
            }
            $base = strpos($base, '://') === false ? "$scheme://$base" : $base;
            if (!preg_match('~^https?://[a-z0-9.-]+(?::[0-9]+)?/?$~Di', $base)) {
                throw new RuntimeException("$source 备用域名不可带路径、凭据或查询串");
            }
            $others[] = rtrim($base, '/') . parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY);
        }
        return $this->fetch($source, $url, $decode, $others);
    }

    /** 解码及响应校验在重试内，入库在重试外，避免写入异常时重复提交整页。 */
    public function fetch(string $source, string $url, callable $decode, array $fallbacks = [])
    {
        $options = self::options($source);
        $urls = array_values(array_unique(array_merge([$url], $fallbacks)));
        if (count($urls) > 6) {
            throw new RuntimeException("$source 最多可配 5 个备用站点");
        }
        $schemes = parse_url($url, PHP_URL_SCHEME) === 'http' ? ['http','https'] : ['https'];
        foreach ($urls as $candidate) {
            if (!filter_var($candidate, FILTER_VALIDATE_URL) || parse_url($candidate, PHP_URL_USER) !== null
                || !in_array(parse_url($candidate, PHP_URL_SCHEME), $schemes, true) || preg_match('~[#\\\\]~', $candidate)) {
                throw new RuntimeException("$source 地址无效或尝试降级 HTTPS");
            }
        }
        $key = $source . '/' . explode('?', $url, 2)[0];
        $start = $this->preferred[$key] ?? 0;
        $limit = max(count($urls), 1 + self::number($source, 'RETRIES', 2, 0, 5));
        $this->lastFailures = [];
        for ($i = 0; $i < $limit; ++$i) {
            if ($i) {
                sleep(1 << ($i - 1));
            }
            $index = ($start + $i) % count($urls);
            $options[CURLOPT_URL] = $urls[$index];
            $this->lastHost = parse_url($urls[$index], PHP_URL_HOST);
            ++$this->attempts;
            try {
                [$status, $body, $errno] = $this->transfer($options);
            } catch (RuntimeException $e) {
                $this->lastFailures[] = $this->lastHost . ' 网络传输异常';
                continue;
            }
            $error = 'HTTP ' . (int)$status . ' cURL ' . (int)$errno;
            if ($status === 200 && !$errno && is_string($body) && $body !== '' && strlen($body) <= self::MAX_BYTES) {
                try {
                    $parsed = $decode($body);
                } catch (\Exception $e) {
                    $parsed = null;
                }
                if ($parsed !== false && $parsed !== null) {
                    $this->preferred[$key] = $index;
                    return $parsed;
                }
                $error .= ' 响应校验失败';
            }
            $this->lastFailures[] = $this->lastHost . ' ' . $error;
        }
        throw new RuntimeException($source . ' 拉取失败，' . implode('，', $this->lastFailures));
    }
}
