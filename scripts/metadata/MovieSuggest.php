<?php
namespace Zglzh\Metadata;

use RuntimeException;

require_once __DIR__ . '/MovieKeywords.php';

/** 只向站方配置的 HTTPS 网关提交片名。单次同步共用一个实例，失败后本轮停止外部请求。 */
final class MovieSuggest
{
    private const MAX_BYTES = 32768;
    private $transport;
    private $disabled = false;
    private $next = 0;
    private $requests = 0;

    public function __construct(callable $transport = null)
    {
        $this->transport = $transport;
    }

    private static function transfer(array $options): array
    {
        $curl = curl_init();
        $buffer = '';
        // 没有 Content-Length 的分块响应也受限。
        $options[CURLOPT_WRITEFUNCTION] = static function ($curl, $chunk) use (&$buffer) {
            if (strlen($buffer) + strlen($chunk) > self::MAX_BYTES) {
                return 0;
            }
            $buffer .= $chunk;
            return strlen($chunk);
        };
        try {
            if (!curl_setopt_array($curl, $options) || !curl_exec($curl)) {
                throw new RuntimeException('Suggest 请求失败 cURL ' . curl_errno($curl));
            }
            return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $buffer];
        } finally {
            curl_close($curl);
        }
    }

    public function fetch(string $title): array
    {
        // 同名版本很多、去重后不足六词时，也不能无限请求。
        if ($this->disabled || $this->requests >= 20 || getenv('LONGTAIL_SUGGEST_ENABLED') !== '1') {
            return [];
        }
        $name = MovieKeywords::title($title);
        if ($name === '') {
            return [];
        }
        $this->disabled = true;
        $url = trim((string)getenv('LONGTAIL_SUGGEST_URL'));
        if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || preg_match('/[\\\\?#]/', $url) || parse_url($url, PHP_URL_USER) !== null) {
            throw new RuntimeException('Suggest 需可信 HTTPS 地址，不可携带凭据、查询串或锚点');
        }
        $wait = $this->next - microtime(true);
        if ($wait > 0) {
            usleep((int)ceil($wait * 1e6));
        }
        ++$this->requests;
        $this->next = microtime(true) + 1;
        $options = [
            CURLOPT_URL => $url . '?q=' . rawurlencode($name), CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'Zglzh-Longtail/1.0', CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_TIMEOUT => 3, CURLOPT_MAXFILESIZE => self::MAX_BYTES,
        ];
        [$status, $body] = $this->transport ? ($this->transport)($options) : self::transfer($options);
        if ($status !== 200 || !is_string($body) || strlen($body) > self::MAX_BYTES) {
            throw new RuntimeException('Suggest 响应异常 HTTP ' . (int)$status);
        }
        $json = json_decode($body, false, 8);
        if (!is_array($json->suggestions ?? null)
            || count(array_filter($json->suggestions, 'is_string')) !== count($json->suggestions)) {
            throw new RuntimeException('Suggest 响应格式异常');
        }
        $this->disabled = false;
        return array_slice($json->suggestions, 0, 20);
    }
}
