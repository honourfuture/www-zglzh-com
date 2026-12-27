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

    public function __construct(float $rate, ?callable $transport = null)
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
            if (!self::validBase($base) || preg_match('/[\r\n]/', $this->token[$source])) {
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

    private static function validBase(string $base): bool
    {
        return filter_var($base, FILTER_VALIDATE_URL) && parse_url($base, PHP_URL_SCHEME) === 'https'
            && !preg_match('/[\\\\?#]/', $base) && parse_url($base, PHP_URL_USER) === null;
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
        if (isset($options[CURLOPT_MAXFILESIZE])) {
            // 分块响应可能没有 Content-Length，接收时仍要限制内存用量。
            $limit = $options[CURLOPT_MAXFILESIZE];
            $buffer = '';
            $options[CURLOPT_WRITEFUNCTION] = static function ($curl, $chunk) use (&$buffer, $limit) {
                if (strlen($buffer) + strlen($chunk) > $limit) {
                    return 0;
                }
                $buffer .= $chunk;
                return strlen($chunk);
            };
        }
        if (!curl_setopt_array($curl, $options)) {
            throw new RuntimeException('cURL 选项设置失败');
        }
        $body = curl_exec($curl);
        $code = $body === false ? 0 : curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($curl);
        $mime = (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
        curl_close($curl);
        return [$code, $buffer ?? $body, $retry, $errno, $mime];
    }

    private function send(string $source, array $options): array
    {
        $options += [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'Zglzh-Metadata/1.0', CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true,
        ];
        if ($source === 'tmdb') {
            $options[CURLOPT_IPRESOLVE] = $this->resolve;
            $options[CURLOPT_PROXY] = $this->proxy;
            if ($this->proxy !== '') {
                $options[CURLOPT_NOPROXY] = '';
            }
        }
        $wait = $this->next[$source] - microtime(true);
        if ($wait > 0) {
            usleep((int)ceil($wait * 1e6));
        }
        $this->next[$source] = microtime(true) + max(1 / $this->rate, $source === 'douban' ? 2 : 0);
        return $this->transport ? ($this->transport)($options) : self::transfer($options);
    }

    public function backdrop(string $path): string
    {
        $base = rtrim(getenv('TMDB_IMAGE_BASE_URL') ?: 'https://image.tmdb.org/t/p', '/');
        if (!self::validBase($base)) {
            throw new RuntimeException('TMDB_IMAGE_BASE_URL 需要可信 HTTPS 基址，不可携带凭据、查询串或锚点');
        }
        if (!preg_match('~^/[a-z0-9_-]{1,160}\.(?:jpe?g|png|webp)$~iD', $path)) {
            throw new RuntimeException('TMDB 横图路径无效');
        }
        // 图片域名与 API 可分别代理。只共享限速、代理和 IP 配置，不传鉴权或查询参数。
        $response = $this->send('tmdb', [
            CURLOPT_URL => $base . '/w1280' . $path, CURLOPT_HTTPHEADER => ['Accept: image/jpeg,image/png,image/webp'],
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 10, CURLOPT_MAXFILESIZE => Cover::MAX_BYTES,
        ]);
        [$status, $body, , $errno] = $response;
        if ($status !== 200 || $errno) {
            throw new RuntimeException("TMDB 横图请求失败 HTTP $status cURL $errno");
        }
        if (!is_string($body) || $body === '' || strlen($body) > Cover::MAX_BYTES
            || (isset($response[4]) && !preg_match('~^image/(?:jpeg|png|webp)(?:;|$)~i', $response[4]))) {
            throw new RuntimeException('TMDB 横图响应大小或类型无效');
        }
        return $body;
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
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 25, CURLOPT_ENCODING => '',
        ];
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            [$status, $body, $retry, $errno] = $this->send($source, $options);
            if ($status === 200 && !$errno) {
                $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                if ($source === 'tmdb') {
                    // 空响应不能与下方允许的详情 404 混淆。
                    if ($json === []) {
                        throw new RuntimeException("TMDB $path 响应为空");
                    }
                    // 关联解码会把 {} 和 [] 都转成 []，仅在空列表时复核原始类型。
                    if (($json['results'] ?? null) === [] || ($json['credits']['cast'] ?? null) === []) {
                        $object = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
                        if (is_object($object->results ?? null) || is_object($object->credits->cast ?? null)) {
                            throw new RuntimeException("TMDB $path 列表格式异常");
                        }
                    }
                }
                if (is_array($json) && ($json['success'] ?? true) !== false) {
                    return $json;
                }
            }
            if ($status === 404 && !$errno && ($source === 'douban' && strpos($path, '/subject/') === 0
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
