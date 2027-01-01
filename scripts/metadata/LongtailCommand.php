<?php
namespace Zglzh\Metadata;

use RuntimeException;

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Rankings.php';
require_once __DIR__ . '/MovieSuggest.php';
require_once __DIR__ . '/CurrentMovies.php';
require_once __DIR__ . '/CurrentVideos.php';
require_once __DIR__ . '/LongtailPool.php';
require_once __DIR__ . '/MovieCoverage.php';
require_once __DIR__ . '/LongtailRefresh.php';

final class LongtailCommand
{
    private static function options(array $args): array
    {
        $rules = ['dry-run'=>'', 'rollback'=>'[0-9]{14}-[0-9a-f]{12}', 'refresh-only'=>'',
            'top'=>'(?:[6-9]|[1-9][0-9]|100)', 'per-movie'=>'(?:[1-36-9]|1[0-2])',
            'backfill-movies'=>'', 'sync-movies'=>'', 'batch-size'=>'(?:[1-9][0-9]{0,2}|1000)',
            'after-id'=>'(?:0|[1-9][0-9]{0,9})', 'max-movies'=>'[1-9][0-9]{0,8}'];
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
        if (isset($options['refresh-only']) && count($options) !== 1) {
            throw new RuntimeException('--refresh-only 需单独执行');
        }
        if (isset($options['backfill-movies'], $options['sync-movies']) || ($options['after-id'] ?? 0) > 4294967295) {
            throw new RuntimeException('电影同步模式冲突或游标超出范围');
        }
        return $options;
    }

    public static function run(array $argv, callable $transport = null, callable $refresh = null): array
    {
        $start = microtime(true);
        $now = (int)$start;
        $s = $movies = null;
        $summary = ['batch_id'=>date('YmdHis', $now) . '-' . bin2hex(random_bytes(6)), 'errors'=>0,
            'scanned'=>0, 'inserted'=>0, 'updated'=>0, 'expired'=>0, 'deleted'=>0, 'changes'=>0,
            'conflicts'=>0, 'reviews'=>0, 'committed'=>false, 'refresh_pending'=>false];
        try {
            $options = self::options(array_slice($argv, 1));
            $rollback = $options['rollback'] ?? null;
            $force = isset($options['refresh-only']);
            $profile = strtoupper(trim((string)getenv('LONGTAIL_PROFILE')));
            $weekly = (string)getenv('LONGTAIL_WEEKLY_LIMIT');
            $coverage = !$rollback && !$force && ($profile === 'MOVIES' || isset($options['backfill-movies']) || isset($options['sync-movies']));
            if (!$rollback && !$force) {
                if (!in_array($profile, ['', 'P1', 'MOVIES'], true)) {
                    throw new RuntimeException('LONGTAIL_PROFILE 仅支持留空、P1 或 MOVIES');
                }
                if ($coverage) {
                    $env = (string)getenv('LONGTAIL_PER_MOVIE');
                    $perMovie = $options['per-movie'] ?? ($env === '' ? '1' : $env);
                    if (isset($options['top']) || !preg_match('/^[1-3]$/D', $perMovie)) {
                        throw new RuntimeException('电影覆盖不接受 --top，--per-movie 或 LONGTAIL_PER_MOVIE 须为 1–3');
                    }
                } elseif (isset($options['batch-size']) || isset($options['after-id']) || isset($options['max-movies'])
                    || (int)($options['per-movie'] ?? 6) < 6) {
                    throw new RuntimeException('分批和 1–3 词仅限电影覆盖模式');
                } elseif ($profile && (isset($options['top']) || isset($options['per-movie']))) {
                    throw new RuntimeException('P1 固定使用四类配额，不能组合 --top 或 --per-movie');
                } elseif ($profile && $weekly !== '' && !ctype_digit($weekly)) {
                    throw new RuntimeException('LONGTAIL_WEEKLY_LIMIT 必须为非负整数');
                }
            }
            $config = require dirname(__DIR__, 2) . '/application/database.php';
            $publish = !$rollback && !$force;
            $s = new Store($config, isset($options['dry-run']), $summary['batch_id'], true, $publish ? 'metadata' : 'existing');
            $summary['dry_run'] = $s->dry;
            echo Store::json(['batch_id'=>$s->batch, 'dry_run'=>$s->dry, 'database'=>$config['database'],
                'state_dir'=>$s->directory, 'rollback'=>$rollback]) . PHP_EOL;
            if ($coverage) {
                $sync = new MovieCoverage($s, new LongtailPool($s), $now, (int)$perMovie);
                $sync->run($options, $summary);
                if ($summary['missing']) {
                    $s->conflicts += $summary['missing'];
                }
            } elseif (!$force) {
                $table = new LongtailPool($s, $publish);
                $pool = [];
                if (!$rollback) {
                    $previous = $table->previous();
                    if ($profile === 'P1') {
                        $movies = new CurrentVideos($s, $now);
                        $budget = $weekly === '' ? array_sum(CurrentVideos::QUOTAS)
                            : max(0, (int)$weekly - $table->additionsThisWeek());
                        $pool = $movies->pool($table, $previous, $budget);
                        $summary += ['profile'=>'P1', 'counts'=>$movies->counts, 'budget'=>$budget];
                    } else {
                        $movies = new CurrentMovies($s, new MovieSuggest($transport), $now);
                        $table->guardMovies($movies->typeIds());
                        $pool = $movies->pool((int)($options['top'] ?? 96), (int)($options['per-movie'] ?? 8),
                            $previous, $table->reservedKeys());
                    }
                    $movies->checkMovies();
                    $summary['selected'] = count(array_unique(array_column($pool, 'vod_id')));
                }
                $summary = $table->change($pool, $now, $rollback) + $summary;
                $summary['changes'] = $s->changes;
                $summary['committed'] = !$s->dry && $s->changes > 0;
            }
            if (!$s->dry && (!$s->conflicts || $coverage)) {
                $summary['refresh_pending'] = true;
                if (($coverage || $profile === 'MOVIES') && !$refresh) {
                    $refresh = static function () { return LongtailRefresh::refresh([LongtailRefresh::class, 'movieKeys']); };
                }
                $summary += LongtailPool::refresh($s, $force, $refresh ?? [LongtailRefresh::class, 'refresh']);
                $summary['refresh_pending'] = false;
            }
        } catch (\Throwable $e) {
            ++$summary['errors'];
            $summary['error'] = $e instanceof \PDOException ? '数据库操作失败 SQLSTATE ' . $e->getCode() : $e->getMessage();
        }
        if ($movies) {
            $summary['scanned'] = $movies->scanned;
            $summary['errors'] += $movies->errors;
        }
        if ($s) {
            $summary['conflicts'] = $s->conflicts;
            $summary['reviews'] = $s->reviews;
        }
        $summary['elapsed_ms'] = (int)round(1000 * (microtime(true) - $start));
        $summary['exit_code'] = isset($summary['error']) ? 1 : ($summary['conflicts'] ? 2 : 0);
        echo Store::json($summary) . PHP_EOL;
        return $summary;
    }

    public static function main(array $argv): int
    {
        if (array_slice($argv, 1) === ['--help']) {
            echo "php scripts/sync-movie-longtail.php --backfill-movies [--batch-size=500] [--max-movies=N] [--after-id=0] [--per-movie=1] [--dry-run]\n"
                . "php scripts/sync-movie-longtail.php --sync-movies [同上分批选项] [--dry-run]\n"
                . "LONGTAIL_PROFILE=MOVIES 默认增量，--backfill-movies 强制复核存量，LONGTAIL_PER_MOVIE=1–3。每页独立提交，按 last_vod_id 续跑。\n"
                . "php scripts/sync-movie-longtail.php [--top=96] [--per-movie=8] [--dry-run]\n"
                . "php scripts/sync-movie-longtail.php --rollback=BATCH_ID [--dry-run]\n"
                . "php scripts/sync-movie-longtail.php --refresh-only\n"
                . "默认电影模式全站 6–100 个词，每片 6–12 个，保护人工词。启用非电影词后禁止旧模式覆盖。\n"
                . "LONGTAIL_PROFILE=P1 启用电影/电视剧/综艺/动漫 96/18/12/18 四类上限，不能与旧配额混用。\n"
                . "LONGTAIL_WEEKLY_LIMIT 只限制 P1 近七天新增，电影覆盖模式忽略此项。\n";
            return 0;
        }
        umask(0077);
        date_default_timezone_set('Asia/Shanghai');
        return self::run($argv)['exit_code'];
    }
}
