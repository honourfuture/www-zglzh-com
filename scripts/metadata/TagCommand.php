<?php
namespace Zglzh\Metadata;

use RuntimeException;

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/TagPool.php';
require_once __DIR__ . '/LongtailRefresh.php';

final class TagCommand
{
    private const P1 = [
        'hongkong-action-movies','mainland-mystery-dramas','music-variety-shows','mainland-fantasy-animation',
        'korean-crime-films','british-crime-series','keep-running-variety','japan-sports-anime',
    ];

    private static function options(array $args): array
    {
        $rules = ['publish'=>'', 'dry-run'=>'', 'refresh-only'=>'', 'rollback'=>'[0-9]{14}-[0-9a-f]{12}',
            'limit'=>'(?:[1-9][0-9]?|100)', 'input'=>'(?!-).+', 'sha256'=>'[0-9a-f]{64}'];
        $options = [];
        while ($args) {
            $arg = array_shift($args);
            [$name, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, null);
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
        if (isset($options['publish'], $options['dry-run'])
            || (isset($options['rollback']) && array_diff(array_keys($options), ['rollback','dry-run']))
            || (isset($options['refresh-only']) && count($options) !== 1)) {
            throw new RuntimeException('模式冲突，回滚仅可与 --dry-run 组合，--refresh-only 须单独执行');
        }
        if (!isset($options['input']) && (int)($options['limit'] ?? 0) > count(self::P1)) {
            throw new RuntimeException('内置 P1 最多 8 页，扩容须指定站外 --input 并按预览摘要发布');
        }
        return $options;
    }

    private static function input(array $options, int $limit): array
    {
        $root = dirname(__DIR__, 2);
        if (isset($options['input'])) {
            $file = $options['input'];
            if (!preg_match('~^(?:/[^/]|[a-zA-Z]:[/\\\\])~D', $file) || !is_file($file)
                || stripos(realpath($file), realpath($root) . DIRECTORY_SEPARATOR) === 0 || filesize($file) > 2097152) {
                throw new RuntimeException('仅接受站外本地 JSON 绝对路径，最多 2 MiB');
            }
            $digests = [];
            $tags = TagCandidates::read([$file], $digests);
            $digest = $digests[$file];
            if (isset($options['publish']) && empty($options['sha256'])) {
                throw new RuntimeException('自定义文件须先预览，再以 --sha256=审核摘要 发布');
            }
        } else {
            $dir = "$root/docs/seo-video-landing";
            $examples = TagCandidates::read(["$dir/examples-20.json", "$dir/extra-50.json"]);
            $tags = [];
            foreach (array_slice(self::P1, 0, $limit) as $slug) {
                $tags[$slug] = $examples[$slug];
            }
            $digest = hash('sha256', Store::json($tags));
        }
        if (isset($options['sha256']) && !hash_equals($digest, $options['sha256'])) {
            throw new RuntimeException('审核摘要与本次输入不符');
        }
        return [$tags, $digest];
    }

    public static function run(array $argv, ?callable $refresh = null): array
    {
        $start = microtime(true);
        $s = null;
        $summary = ['batch_id'=>date('YmdHis') . '-' . bin2hex(random_bytes(6)), 'errors'=>0, 'changes'=>0,
            'conflicts'=>0, 'reviews'=>0, 'committed'=>false, 'refresh_pending'=>false];
        try {
            $options = self::options(array_slice($argv, 1));
            $rollback = $options['rollback'] ?? null;
            $force = isset($options['refresh-only']);
            $publish = !$force && !$rollback;
            $dry = isset($options['dry-run']) || ($publish && !isset($options['publish']));
            $summary['dry_run'] = $dry;
            if ($publish) {
                $limit = $summary['limit'] = (int)($options['limit'] ?? 4);
                [$tags, $summary['input_sha256']] = self::input($options, $limit);
            }
            $config = require dirname(__DIR__, 2) . '/application/database.php';
            $s = new Store($config, $dry, $summary['batch_id'], true, $publish ? 'tags' : 'existing');
            if (!$force) {
                $pool = new TagPool($s, $publish);
                if ($rollback) {
                    $summary['rollback'] = $rollback;
                    $summary += $pool->rollback($rollback);
                } else {
                    $summary += $pool->publish($tags, $limit, time(), $summary['input_sha256']);
                }
                $summary['committed'] = !$dry && $s->changes > 0;
            }
            if (!$dry && !$s->conflicts) {
                $summary['refresh_pending'] = true;
                $summary += TagPool::refresh($s, $force, $refresh ?? [LongtailRefresh::class, 'refresh']);
                $summary['refresh_pending'] = false;
            }
        } catch (\Throwable $e) {
            ++$summary['errors'];
            $summary['error'] = $e instanceof \PDOException ? '数据库操作失败 SQLSTATE ' . $e->getCode() : $e->getMessage();
        }
        if ($s) {
            $summary['changes'] = $s->changes;
            $summary['conflicts'] = $s->conflicts;
            $summary['reviews'] = $s->reviews;
        }
        $summary['elapsed_ms'] = (int)round(1000 * (microtime(true) - $start));
        $summary['exit_code'] = $summary['errors'] ? 1 : ($summary['conflicts'] ? 2 : 0);
        echo Store::json($summary) . PHP_EOL;
        return $summary;
    }
}
