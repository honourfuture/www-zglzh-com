<?php
namespace Zglzh\Metadata;

use RuntimeException;

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Api.php';
require_once __DIR__ . '/Catalog.php';
require_once __DIR__ . '/Matcher.php';
require_once __DIR__ . '/Proofread.php';
require_once __DIR__ . '/Rankings.php';
require_once __DIR__ . '/Cover.php';

final class Command
{
    private static function options(array $args, bool $charts): array
    {
        $rules = [
            'dry-run'=>'', 'rollback'=>'[0-9]{14}-[0-9a-f]{12}', 'rate'=>'(?:0\.[1-9]|[1-9]|10)',
        ] + ($charts ? ['pages'=>'(?:[1-9]|10)', 'cleanup-only'=>'', 'check-api'=>'', 'allow-empty-slides'=>''] : [
            'scope'=>'(?:hot|recent|all)', 'limit'=>'[1-9][0-9]{0,6}', 'resume'=>'[0-9]{14}-[0-9a-f]{12}',
        ]);
        $options = [];
        while ($args) {
            $arg = array_shift($args);
            [$name,$value] = array_pad(explode('=', substr($arg, 2), 2), 2, null);
            if (substr($arg, 0, 2) !== '--' || !isset($rules[$name]) || isset($options[$name])) {
                throw new RuntimeException('选项未知或重复，请用 --help 查看用法');
            }
            $rule = $rules[$name];
            if ($rule && $value === null) {
                $value = array_shift($args);
            }
            if ($rule ? !preg_match("/^$rule$/D", (string)$value) : $value !== null) {
                throw new RuntimeException("选项 --$name 的值无效");
            }
            $options[$name] = $rule ? $value : true;
        }
        if (isset($options['rollback']) && array_diff(array_keys($options), ['rollback','dry-run'])) {
            throw new RuntimeException('回滚只能与 --dry-run 组合');
        }
        if (isset($options['check-api']) && count($options) !== 1) {
            throw new RuntimeException('--check-api 需单独执行');
        }
        if (isset($options['cleanup-only'], $options['allow-empty-slides'])) {
            throw new RuntimeException('--allow-empty-slides 只能用于同步热榜');
        }
        return $options;
    }

    public static function run(array $argv, bool $charts, ?callable $transport = null): array
    {
        $options = self::options(array_slice($argv, 1), $charts);
        $api = isset($options['rollback']) || isset($options['cleanup-only']) ? null
            : new Api((float)($options['rate'] ?? 2), $transport);
        if (isset($options['check-api'])) {
            $data = $api->request('/trending/movie/week');
            if (empty($data['results'][0]['id']) || empty($data['results'][0]['title'])) {
                throw new RuntimeException('TMDB 电影周榜缺少有效结果，请核对反代路径和响应格式');
            }
            $summary = ['tmdb'=>'ok', 'results'=>count($data['results']), 'conflicts'=>0];
            echo Store::json($summary) . PHP_EOL;
            return $summary;
        }
        $batch = $options['resume'] ?? date('YmdHis') . '-' . bin2hex(random_bytes(6));
        $config = require dirname(__DIR__, 2) . '/application/database.php';
        $s = new Store($config, isset($options['dry-run']), $batch, $charts && isset($options['dry-run']));
        echo Store::json(['batch_id'=>$batch, 'dry_run'=>$s->dry, 'database'=>$config['database'], 'state_dir'=>$s->directory]) . PHP_EOL;
        $stats = [];
        if (isset($options['rollback'])) {
            $s->rollback($options['rollback']);
        } elseif ($charts) {
            $ranking = new Rankings($s);
            $stats = $api ? $ranking->sync(new Catalog($api), (int)($options['pages'] ?? 2), isset($options['allow-empty-slides']))
                : ['cleaned'=>$ranking->clean()];
        } else {
            $job = new Proofread($s, new Catalog($api));
            $stats = $job->run($options['scope'] ?? '', (int)($options['limit'] ?? 100), isset($options['resume']));
        }
        $summary = ['batch_id'=>$batch, 'changes'=>$s->changes, 'reviews'=>$s->reviews, 'conflicts'=>$s->conflicts] + $stats;
        echo Store::json($summary) . PHP_EOL;
        return $summary;
    }

    public static function main(array $argv, bool $charts): int
    {
        if (in_array('--help', $argv, true)) {
            if ($charts) {
                echo 'php ' . basename($argv[0]) . " --check-api\n";
            }
            echo 'php ' . basename($argv[0]) . ($charts ? ' [--pages=2] [--allow-empty-slides | --cleanup-only]' :
                ' [--scope=hot|recent|all] [--limit=100] [--resume=BATCH_ID]') .
                " [--rate=2] [--dry-run]\nphp " . basename($argv[0]) . " --rollback=BATCH_ID [--dry-run]\n";
            if ($charts) {
                echo "无合格轮播时默认保留原 9 级，--allow-empty-slides 允许下架全部未锁定的旧轮播。\n";
            }
            return 0;
        }
        try {
            umask(0077);
            $stats = self::run($argv, $charts);
            return $stats['conflicts'] ? 2 : 0;
        } catch (\Throwable $e) {
            fwrite(STDERR, '失败 ' . $e->getMessage() . PHP_EOL);
            return 1;
        }
    }
}
