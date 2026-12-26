<?php
declare(strict_types=1);

namespace Zglzh\Metadata;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/metadata/Cover.php';

// 仅在本测试进程的命名空间内替换 DNS、网络，不连接外部图床。
function gethostbynamel($host) { return $GLOBALS['ips']; }
function curl_init($url) { ++$GLOBALS['requests']; $GLOBALS['coverUrl'] = $url; return $url; }
function curl_setopt_array($handle, $options) { $GLOBALS['options'] = $options; return true; }
function curl_exec($handle) {
    $payload = $GLOBALS['payload'];
    return $GLOBALS['options'][CURLOPT_WRITEFUNCTION]($handle, $payload) === strlen($payload);
}
function curl_getinfo($handle, $key) { return $GLOBALS['info'][$key]; }
function curl_close($handle) {}

$root = dirname(__DIR__, 2);
$file = 'upload/cover-test-' . bin2hex(random_bytes(8)) . '.png';
$path = $root . '/' . $file;
$payload = file_get_contents($root . '/template/conch/asset/img/1.png');
$checked = $requests = 0;
$ips = ['8.8.8.8'];
$info = [CURLINFO_PRIMARY_IP => $ips[0], CURLINFO_RESPONSE_CODE => 200, CURLINFO_CONTENT_TYPE => 'image/png'];
putenv('RANK_IMAGE_HOSTS=other.example, img.example');

function checkCover(string $pic, bool $expected, string $slide = ''): void
{
    if (Cover::eligible(['vod_pic' => $pic, 'vod_pic_slide' => $slide]) !== $expected) {
        throw new \RuntimeException("封面判定错误 $pic $slide");
    }
    ++$GLOBALS['checked'];
}

try {
    // 与真实 w1280 请求使用同一个入口。大竖图即使够海报门槛也不能作为新横图保存。
    if (function_exists('imagejpeg')) {
        foreach ([[1280,720,true], [720,1280,false], [439,552,false], [270,401,false], [1280,400,false]] as [$w,$h,$valid]) {
            $fixture = imagecreatetruecolor($w, $h);
            for ($x = 0; $x < $w; ++$x) {
                imageline($fixture, $x, 0, $x, $h-1, ($x * 123457) & 0xffffff);
            }
            ob_start();
            imagejpeg($fixture, null, 90);
            $jpeg = ob_get_clean();
            $result = null;
            try {
                $result = Cover::backdrop($jpeg, true);
            } catch (\RuntimeException $e) {
                if ($valid || strpos($e->getMessage(), '不合格') === false) {
                    throw $e;
                }
            }
            if (strlen($jpeg) < 12288 || ($valid ? substr($result, -4) !== '.jpg' : $result !== null)) {
                throw new \RuntimeException("横图方向、尺寸或格式校验错误 $w x $h");
            }
            ++$checked;
        }
    }
    file_put_contents($path, $payload);
    checkCover($file, true);
    checkCover('/' . $file, true);
    checkCover('upload/missing.jpg', true, $file);
    checkCover($file, false, 'upload/missing.jpg');
    file_put_contents($path, substr($payload, 0, -32));
    checkCover($file, false);
    file_put_contents($path, str_repeat('A', 20000));
    checkCover($file, false);
    copy($root . '/template/conch/asset/img/logo_white.png', $path);
    checkCover($file, false);
    foreach (['', 'upload/../template/conch/asset/img/1.png', 'file://' . $path, 'http://img.example/a.jpg',
        'https://img.example:80/a', 'https://img.example/placeholder.png', 'https://img.example.evil.com/a',
        'https://img.example@evil.com/a', 'https://127.0.0.1/a', 'https://[::1]/a'] as $invalid) {
        checkCover($invalid, false);
    }
    $url = 'https://img.example/cover.png';
    foreach (['127.0.0.1','0.0.0.0','10.0.0.1','100.64.1.1','172.16.2.1','192.168.2.1','169.254.169.254',
        '192.0.2.1','198.18.1.1','224.1.1.1','::1'] as $invalid) {
        $ips = ['8.8.8.8', $invalid];
        checkCover($url, false);
    }
    if ($requests !== 0) {
        throw new \RuntimeException('未通过白名单或 IP 校验就发起了连接');
    }
    $ips = ['8.8.8.8'];
    checkCover($url, true);
    if ($options[CURLOPT_RESOLVE] !== ['img.example:443:8.8.8.8'] || $options[CURLOPT_PROXY] !== ''
        || $options[CURLOPT_FOLLOWLOCATION] || !$options[CURLOPT_SSL_VERIFYPEER] || $options[CURLOPT_SSL_VERIFYHOST] !== 2) {
        throw new \RuntimeException('未正确锁定图床网络请求');
    }
    $expected = 'upload/vod/poster-' . hash('sha256', $payload) . '.png';
    $poster = $root . '/' . $expected;
    $existed = file_exists($poster);
    if (Cover::poster($url, ['other.example']) !== ''
        || Cover::poster('http://img.example/cover.png', ['img.example']) !== $expected
        || $coverUrl !== $url || file_get_contents($poster) !== $payload) {
        throw new \RuntimeException('海报白名单、HTTPS 或本地化写入失败');
    }
    ++$checked;
    $info[CURLINFO_RESPONSE_CODE] = 302;
    checkCover($url, false);
    $info[CURLINFO_RESPONSE_CODE] = 200;
    $info[CURLINFO_CONTENT_TYPE] = 'text/html';
    checkCover($url, false);
    $info[CURLINFO_CONTENT_TYPE] = 'image/png';
    $payload = str_repeat('A', 3145729);
    checkCover($url, false);
    echo "Cover OK ($checked)\n";
} finally {
    if (is_file($path)) {
        unlink($path);
    }
    if (isset($poster, $existed) && !$existed && is_file($poster)) {
        unlink($poster);
    }
}
