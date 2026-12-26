<?php
namespace Zglzh\Metadata;

use RuntimeException;

/** 鉴权和代理限定在各自的来源。异常只包含来源、路径与状态码。 */
final class Api
{
    private $base;
    private $token;
    private $key;
    private $proxy;
    private $resolve;
    private $next = ['tmdb' => 0, 'douban' => 0];
    private $rate;
    private $transport;

    public function __construct(float $rate, callable $transport = null)
    {
        $this->transport = $transport;
        $this->rate = $rate;
        $this->base = [
            'tmdb' => rtrim(getenv('TMDB_BASE_URL') ?: 'https://api.themoviedb.org/3', '/'),
            'douban' => rtrim((string)getenv('DOUBAN_BASE_URL'), '/'),
        ];
        $this->token = ['tmdb' => trim((string)getenv('TMDB_READ_ACCESS_TOKEN')),
            'douban' => trim((string)getenv('DOUBAN_ACCESS_TOKEN'))];
        $this->key = trim((string)getenv('TMDB_API_KEY'));
        if (!$this->token['tmdb'] && !$this->key) {
            throw new RuntimeException('请配置 TMDB_READ_ACCESS_TOKEN 或 TMDB_API_KEY');
        }
        foreach ($this->base as $source => $base) {
            if ($source === 'douban' && !$base) {
                continue;
            }
            if (!filter_var($base, FILTER_VALIDATE_URL) || parse_url($base, PHP_URL_SCHEME) !== 'https'
                || array_intersect(['user','pass','query','fragment'], array_keys(parse_url($base)))
                || preg_match('/[\r\n]/', $this->token[$source])) {
                throw new RuntimeException("$source 需要可信 HTTPS 基址，不可携带凭据、查询串或锚点");
            }
        }
        $this->proxy = (string)getenv('TMDB_PROXY');
        if ($this->proxy && (!in_array(parse_url($this->proxy, PHP_URL_SCHEME), ['http','https','socks5','socks5h'], true)
            || !parse_url($this->proxy, PHP_URL_HOST))) {
            throw new RuntimeException('TMDB_PROXY 需要 HTTP(S) 或 SOCKS5(H) 代理 URL');
        }
        $versions = ['4' => CURL_IPRESOLVE_V4, '6' => CURL_IPRESOLVE_V6, 'auto' => CURL_IPRESOLVE_WHATEVER];
        $ip = getenv('TMDB_IP_VERSION') ?: '4';
        if (!isset($versions[$ip])) {
            throw new RuntimeException('TMDB_IP_VERSION 只接受 4、6 或 auto');
        }
        $this->resolve = $versions[$ip];
    }

    public function doubanEnabled(): bool
    {
        return $this->base['douban'] !== '';
    }

    private static function transfer(array $options): array
    {
        $curl = curl_init();
        $retry = 0;
        $options[CURLOPT_HEADERFUNCTION] = static function ($curl, $line) use (&$retry) {
            if (stripos($line, 'Retry-After:') === 0) {
                $value = trim(substr($line, 12));
                $retry = ctype_digit($value) ? (int)$value : max(0, strtotime($value) - time());
            }
            return strlen($line);
        };
        if (!curl_setopt_array($curl, $options)) {
            throw new RuntimeException('cURL 选项设置失败');
        }
        $body = curl_exec($curl);
        $code = $body === false ? 0 : curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($curl);
        curl_close($curl);
        return [$code, $body, $retry, $errno];
    }

    public function request(string $path, array $params = [], string $source = 'tmdb'): array
    {
        $headers = ['Accept: application/json'];
        if ($source === 'tmdb') {
            $params['language'] = 'zh-CN';
            if (!$this->token['tmdb']) {
                $params['api_key'] = $this->key;
            }
        }
        if ($this->token[$source]) {
            $headers[] = 'Authorization: Bearer ' . $this->token[$source];
        }
        $options = [
            CURLOPT_URL => $this->base[$source] . $path . ($params ? '?' . http_build_query($params) : ''),
            CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 25, CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Zglzh-Metadata/1.0', CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true,
        ];
        if ($source === 'tmdb') {
            $options[CURLOPT_IPRESOLVE] = $this->resolve;
            $options[CURLOPT_PROXY] = $this->proxy;
            if ($this->proxy !== '') {
                $options[CURLOPT_NOPROXY] = '';
            }
        }
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            $wait = $this->next[$source] - microtime(true);
            if ($wait > 0) {
                usleep((int)ceil($wait * 1e6));
            }
            $this->next[$source] = microtime(true) + max(1 / $this->rate, $source === 'douban' ? 2 : 0);
            [$status, $body, $retry, $errno] = $this->transport
                ? ($this->transport)($options) : self::transfer($options);
            if ($status === 200) {
                $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($json) && ($json['success'] ?? true) !== false) {
                    return $json;
                }
            }
            if ($status === 404 && ($source === 'douban' && strpos($path, '/subject/') === 0
                || preg_match('~^/(movie|tv)/\d+(/season/\d+)?$~', $path))) {
                return [];
            }
            if (($status && $status !== 429 && $status < 500) || $retry > 120 || $attempt === 3) {
                throw new RuntimeException("$source $path 请求失败 HTTP $status cURL $errno Retry-After=$retry");
            }
            sleep(max($retry, (1 << $attempt) * ($source === 'douban' ? 4 : 1)));
        }
        throw new RuntimeException('请求重试耗尽');
    }
}
