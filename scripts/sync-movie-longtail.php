<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/metadata/LongtailCommand.php';
exit(\Zglzh\Metadata\LongtailCommand::main($argv));
