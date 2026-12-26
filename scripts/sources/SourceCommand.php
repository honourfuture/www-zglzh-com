<?php
namespace Zglzh\Sources;

use RuntimeException;
use Throwable;
use Zglzh\Metadata\Store;

require_once __DIR__ . '/../metadata/Store.php';
require_once __DIR__ . '/SourceClient.php';
require_once __DIR__ . '/SourceRefresh.php';

final class SourceCommand
{
    private static function options(string $purpose, array $args): array
    {
        $spec = ['refresh-only'=>''] + ($purpose === 'domains' ? [
            'dry-run'=>'', 'check-only'=>'', 'offline'=>'', 'rules-file'=>'[^\x00\r\n]+',
            'expect-rules'=>'[a-f0-9]{64}', 'rollback'=>'[0-9]{14}-[a-f0-9]{12}',
        ] : ['check-sources'=>'', 'hours'=>'[1-9][0-9]{0,2}', 'source'=>'[a-z]+(?:,[a-z]+)*']);
        $options = [];
        while ($args) {
            $arg = array_shift($args);
            [$key, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, null);
            if (substr($arg, 0, 2) !== '--' || !isset($spec[$key]) || isset($options[$key])) {
                throw new RuntimeException('未知或重复选项，请查看 --help');
            }
            if ($spec[$key] !== '' && $value === null) {
                $value = array_shift($args);
            }
            if ($spec[$key] === '' ? $value !== null :
                (substr((string)$value, 0, 2) === '--' || !preg_match("~^{$spec[$key]}$~D", (string)$value))) {
                throw new RuntimeException("选项 --$key 的值无效");
            }
            $options[$key] = $value ?? true;
        }
        if (isset($options['refresh-only']) && count($options) !== 1) {
            throw new RuntimeException('--refresh-only 须单独执行');
        }
        if (isset($options['rollback']) && array_diff(array_keys($options), ['dry-run', 'rollback'])) {
            throw new RuntimeException('--rollback 只可与 --dry-run 组合');
        }
        if (isset($options['check-sources'], $options['hours']) || ($options['hours'] ?? 0) > 720) {
            throw new RuntimeException('采集限 1–720 小时，--check-sources 固定 24 小时');
        }
        if (isset($options['source'])) {
            $list = explode(',', $options['source']);
            if (array_diff($list, Collector::SOURCES) || count($list) !== count(array_unique($list))) {
                throw new RuntimeException('未知或重复的 cjflag');
            }
            $options['source'] = $list;
        }
        return $options;
    }

    private static function save(Store $s, array $report): void
    {
        $path = $s->directory . $s->batch . '.' . $report['job'] . '.json';
        $line = Store::json($report) . "\n";
        if (file_put_contents($path . '.tmp', $line, LOCK_EX) !== strlen($line) || !rename($path . '.tmp', $path)) {
            throw new RuntimeException('无法保存站外批次摘要');
        }
    }

    private static function failure(array &$report, Throwable $e): void
    {
        ++$report['errors'];
        if ($e instanceof \PDOException) {
            $message = '数据库操作失败 SQLSTATE ' . $e->getCode();
        } elseif (get_class($e) === RuntimeException::class) {
            $message = $e->getMessage();
        } else {
            $message = get_class($e) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
        }
        $report['error'] = isset($report['error']) ? $report['error'] . '，' . $message : $message;
    }

    public static function run(string $purpose, array $args, ?SourceClient $client = null, ?callable $refresh = null): array
    {
        $start = microtime(true);
        $s = $queue = null;
        $report = ['job'=>$purpose, 'batch_id'=>date('YmdHis') . '-' . bin2hex(random_bytes(6)),
            'errors'=>0, 'conflicts'=>0, 'changes'=>0, 'refresh_pending'=>false];
        try {
            if ($purpose === 'domains') {
                require_once __DIR__ . '/DomainJob.php';
            } elseif ($purpose === 'collect') {
                require_once __DIR__ . '/VodImporter.php';
            } else {
                throw new RuntimeException('未知任务');
            }
            $options = self::options($purpose, $args);
            $dry = isset($options['dry-run']) || isset($options['check-only']) || isset($options['check-sources']);
            $report['dry_run'] = $dry;
            $report['options'] = $options;
            $client = $client ?? new SourceClient();
            if ($purpose === 'domains' && !isset($options['rollback']) && !isset($options['refresh-only'])) {
                $rules = DomainJob::load($client, $options, $report);
            }
            $config = require dirname(__DIR__, 2) . '/application/database.php';
            $s = new Store($config, $dry, $report['batch_id'], true, $purpose);
            $report['state_dir'] = $s->directory;
            if (!$dry) {
                // 先落盘批号和本次实际规则，即使 MyISAM 更新中断，也可以按批撤销。
                self::save($s, ['status'=>'running'] + $report);
            }
            $queue = new SourceRefresh($s, $purpose);
            if (isset($options['rollback'])) {
                $s->rollback($options['rollback'], [$queue, 'changed']);
            } elseif (isset($rules)) {
                DomainJob::scan($s, $rules, $queue, $report);
            } elseif (!isset($options['refresh-only'])) {
                $importer = new VodImporter();
                $collector = new Collector($client);
                $result = $collector->run($options['source'] ?? Collector::SOURCES, (int)($options['hours'] ?? 24),
                    $dry, [$importer, 'bindings'], static function ($source, $rows) use ($importer, $queue) {
                        return $importer->import($source, $rows, [$queue, 'changed']);
                    });
                $report = $result + $report;
            }
        } catch (Throwable $e) {
            self::failure($report, $e);
        }
        if ($queue) {
            $report['changes'] = $purpose === 'domains' ? $s->changes : $queue->count();
            $report['conflicts'] = $s->conflicts;
            try {
                $report += $queue->flush($refresh);
            } catch (Throwable $e) {
                $report['refresh_pending'] = true;
                self::failure($report, $e);
            }
        }
        $report['elapsed_ms'] = (int)round(1000 * (microtime(true) - $start));
        $report['exit_code'] = $report['errors'] ? 1 : ($report['conflicts'] ? 2 : 0);
        if (!empty($report['fallbacks']) && isset($options['check-only']) && !$report['exit_code']) {
            $report['exit_code'] = 3;
        }
        if ($queue && !$s->dry) {
            try {
                self::save($s, ['status'=>'finished'] + $report);
            } catch (Throwable $e) {
                self::failure($report, $e);
                $report['exit_code'] = 1;
            }
        }
        return $report;
    }

    public static function main(string $purpose, array $argv): int
    {
        $args = array_slice($argv, 1);
        if ($args === ['--help']) {
            echo $purpose === 'domains'
                ? "php scripts/replace-source-domains.php [--dry-run | --check-only] [--offline] [--rules-file=FILE] [--expect-rules=SHA256]\n"
                    . "php scripts/replace-source-domains.php --rollback=BATCH_ID [--dry-run]\n"
                : "php scripts/sync-vod-collect.php [--check-sources | --hours=24] [--source=baofengzy,feifanzy,lzizy,guangsuzy]\n";
            echo "无参数会正式执行。--refresh-only 单独执行，仅重试待刷新影片。\n";
            return 0;
        }
        umask(0077);
        date_default_timezone_set('Asia/Shanghai');
        $report = self::run($purpose, $args);
        echo Store::json($report) . PHP_EOL;
        return $report['exit_code'];
    }
}
