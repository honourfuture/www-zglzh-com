<?php
use Zglzh\Metadata\Store;
use Zglzh\Metadata\TagCandidates;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_PATH', dirname(__DIR__) . '/application/');
require dirname(__DIR__) . '/thinkphp/base.php';
restore_exception_handler();
think\Loader::addNamespace('app', APP_PATH);
require __DIR__ . '/metadata/Store.php';
require __DIR__ . '/metadata/TagCandidates.php';
date_default_timezone_set('Asia/Shanghai');

try {
    $files = array_slice($argv, 1);
    $validate = ($files[0] ?? '') === '--validate';
    if ($validate) {
        array_shift($files);
    }
    if (!$files) {
        throw new InvalidArgumentException('php scripts/preview-video-tags.php [--validate] candidates.json [more.json]');
    }
    $tags = TagCandidates::read($files);
    if ($validate) {
        echo Store::json(['validated'=>count($tags)]), PHP_EOL;
        exit(0);
    }
    $config = require APP_PATH . 'database.php';
    $store = new Store($config, true, 'preview-tags', true, 'tags');
    $result = TagCandidates::scan($store, $tags, time());
    echo Store::json($result), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, ($e instanceof PDOException ? '数据库预检失败 SQLSTATE ' . $e->getCode() : $e->getMessage()) . PHP_EOL);
    exit(1);
}
