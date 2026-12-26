<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/metadata/Command.php';
exit(\Zglzh\Metadata\Command::main($argv, false));
