<?php
namespace Zglzh\Metadata;

use RuntimeException;

final class LongtailRefresh
{
    public static function refresh(?callable $selectKeys = null, bool $rebuild = true): array
    {
        $root = dirname(__DIR__, 2);
        $config = require $root . '/application/extra/maccms.php';
        if (!isset($config['app']['cache_type'], $config['view']['index'])) {
            throw new RuntimeException('无法读取站点缓存及首页模式');
        }
        $deleted = 0;
        if ($config['app']['cache_type'] === 'redis') {
            // Init.php 从 MacCMS 覆盖连接参数，Redis 驱动的 select 和 prefix 仍来自 ThinkPHP。
            foreach (['DS'=>DIRECTORY_SEPARATOR, 'EXT'=>'.php', 'THINK_PATH'=>"$root/thinkphp/",
                'CACHE_PATH'=>"$root/runtime/cache/", 'LOG_PATH'=>"$root/runtime/log/"] as $name=>$value) {
                if (!defined($name)) {
                    define($name, $value);
                }
            }
            $framework = require $root . '/application/config.php';
            $deleted = self::clearRedis($config['app'], $framework['cache'], $selectKeys);
        }
        $static = $rebuild && (int)$config['view']['index'] === 2;
        if ($static) {
            self::rebuild($root . '/index.html');
        }
        return ['redis_deleted'=>$deleted, 'index_rebuilt'=>$static];
    }

    private static function clearRedis(array $app, array $cache, ?callable $selectKeys): int
    {
        if (!extension_loaded('redis')) {
            throw new RuntimeException('请启用 PHP CLI 的 redis 扩展');
        }
        $redis = new \Redis();
        $password = (string)($app['cache_password'] ?? '');
        if (!$redis->connect($app['cache_host'], (int)$app['cache_port'], 3)
            || !$redis->setOption(\Redis::OPT_READ_TIMEOUT, 5)
            || ($password !== '' && !$redis->auth($password))
            || (!empty($cache['select']) && !$redis->select((int)$cache['select']))) {
            throw new RuntimeException('Redis 连接、认证或选库失败');
        }
        return self::purge($redis, (string)($app['cache_flag'] ?? ''), $cache['prefix'] ?? '', $selectKeys);
    }

    public static function purge($redis, string $flag, string $prefix, ?callable $selectKeys = null): int
    {
        if (!preg_match('/^[a-zA-Z0-9_.-]+$/D', $flag)) {
            throw new RuntimeException('cache_flag 为空或包含非法字符，拒绝清缓存');
        }
        // 列表和详情数据键只有站点标识。整页键额外限定主站和移动站的 Host。
        $tag = preg_quote($flag, '~');
        $pattern = '~^' . preg_quote($prefix, '~') . '(?:' . $tag . '_(?:[a-f0-9]{32}$|vod_detail_[0-9]*_[^&]*$|seo_links_[0-9]+_[a-f0-9]{32}$)'
            . '|(?i:(?:(?:www|m)\.)?zglzh\.com)(?::[0-9]+)?_[01]_' . $tag
            . '_(?:index/index|vod/(?:index|type|show|detail|play|search)|kw/(?:index|hub)|tag/(?:index|detail)|rss/(?:index|baidu|google))_)~D';
        $cursor = '0';
        $deleted = 0;
        do {
            // 取原始游标，空页需继续扫描，错误不能当作完成。
            $page = $redis->rawCommand('SCAN', $cursor, 'MATCH', '*' . $flag . '_*', 'COUNT', '500');
            if (!isset($page[0], $page[1]) || !ctype_digit((string)$page[0]) || !is_array($page[1])) {
                throw new RuntimeException('Redis SCAN 失败');
            }
            $cursor = (string)$page[0];
            $matches = $selectKeys ? $selectKeys($page[1], $flag, $prefix) : preg_grep($pattern, $page[1]);
            foreach (array_chunk($matches, 100) as $keys) {
                $count = $redis->rawCommand('DEL', ...$keys);
                if (!is_int($count)) {
                    throw new RuntimeException('Redis DEL 失败');
                }
                $deleted += $count;
            }
        } while ($cursor !== '0');
        return $deleted;
    }

    public static function rebuild(string $index, callable $transport = null): void
    {
        $options = [
            CURLOPT_URL=>'https://www.zglzh.com/api.php/timming/index?name=bb&enforce=1',
            // 直连本机 Nginx，保留站点域名用于 Host、SNI 与证书校验。
            CURLOPT_RESOLVE=>['www.zglzh.com:443:127.0.0.1'], CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,
            CURLOPT_PROXY=>'', CURLOPT_NOPROXY=>'*',
            CURLOPT_USERAGENT=>'Zglzh-Scheduler/1.0', CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>90, CURLOPT_MAXFILESIZE=>65536,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_SSL_VERIFYPEER=>true,
        ];
        $start = time();
        if ($transport) {
            [$status,$body,$error] = $transport($options) + [2=>''];
        } else {
            $curl = curl_init();
            if (!curl_setopt_array($curl, $options)) {
                throw new RuntimeException('静态首页请求配置失败');
            }
            $body = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $error = curl_error($curl);
            curl_close($curl);
        }
        // bb 被关闭也可能返回 200，且 Make::index() 写入失败仍会输出链接。
        clearstatcache(true, $index);
        if ($status !== 200 || !$body || strpos($body, 'href="/index.html"') === false
            || !is_file($index) || !filesize($index) || filemtime($index) < $start) {
            $message = "静态首页重建未确认，HTTP {$status}";
            if ($error !== '') {
                // 只保留简短单行原因，省略路径、凭据、URL 及响应正文。
                $reason = preg_split('~[^\x20-\x7e]|\S*[/\\\\@=?]|\b(?:authorization|cookie|bearer|token|password)\b~i',
                    $error, 2)[0];
                $message .= '，cURL ' . (trim(substr($reason, 0, 160)) ?: '传输失败');
            }
            throw new RuntimeException($message . '，请核对 bb 任务、WAF 与 index.html');
        }
        // 任务成功页并不能证明落盘的是当前版本。合法空池和手动退回旧模块都允许。
        $html = file_get_contents($index);
        if (!$html || !preg_match('~data-seo-home="(p1|legacy)"~', $html, $mode)
            || stripos($html, '</html>') === false) {
            throw new RuntimeException('静态首页缺少完整的海螺首页标识，请检查编译模板及写入结果');
        }
        if ($mode[1] === 'p1') {
            foreach (['tag','kw'] as $kind) {
                if (preg_match('~href="(/[^"]*?/' . $kind . '/|/' . $kind . '/)[a-z0-9-]+\.html"~', $html, $match)
                    && strpos($html, 'href="' . $match[1] . '"') === false) {
                    throw new RuntimeException("静态首页存在 $kind 详情但缺少广场入口");
                }
            }
        }
    }
}
