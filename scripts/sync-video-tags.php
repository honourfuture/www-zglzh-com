<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (array_slice($argv, 1) === ['--help']) {
    echo "php scripts/sync-video-tags.php [--dry-run | --publish] [--limit=4] [--input=/path/to/tags.json] [--sha256=HASH]\n"
        . "php scripts/sync-video-tags.php --rollback=BATCH [--dry-run]\n"
        . "php scripts/sync-video-tags.php --refresh-only\n"
        . "默认只读预览首批 4 页，P1 上限 8 页。站外稿可指定 --limit=1–100（全站启用上限），实写须提供预览的 input_sha256。\n";
    exit;
}
umask(0077);
date_default_timezone_set('Asia/Shanghai');
require __DIR__ . '/metadata/TagCommand.php';
exit(\Zglzh\Metadata\TagCommand::run($argv)['exit_code']);
