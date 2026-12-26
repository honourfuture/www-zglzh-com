<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/sources/SourceCommand.php';
exit(\Zglzh\Sources\SourceCommand::main('collect', $argv));
