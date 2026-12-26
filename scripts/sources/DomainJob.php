<?php
namespace Zglzh\Sources;

use RuntimeException;
use Zglzh\Metadata\Store;

require_once __DIR__ . '/DomainRules.php';

final class DomainJob
{
    private const NOTICES = [
        'baofengzy' => ['baofengzy', 'https://bfzy.tv/index.php/macrep.html', 'https://bfzy3.tv/index.php/macrep.html'],
        'lzizy' => ['lzizy', 'https://cj.lziapi.com/index.php/macrep.html', 'https://lzzyapi.com/index.php/macrep.html'],
        'vod_play_url' => ['feifanzy', 'https://liuyan.ffzy3.tv/tihuan.txt'],
        'vod_pic' => ['feifanzy', 'https://liuyan.ffzy3.tv/pic1.txt'],
    ];

    /** 公告失败只降级对应来源。规则校验、链收敛和预演指纹检查均先于建表。 */
    public static function load(SourceClient $client, array $options, array &$report): DomainRules
    {
        $rows = DomainRules::builtin();
        $report['builtin'] = count($rows);
        $report['fallbacks'] = 0;
        $report['notices'] = [];
        if (!isset($options['offline'])) {
            foreach (self::NOTICES as $key => $notice) {
                [$source, $url] = $notice;
                $before = $client->attempts;
                try {
                    $parsed = $client->fetch($source, $url, static function ($body) use ($key, $source) {
                        return $source === 'feifanzy' ? DomainRules::feifan($key, $body) : DomainRules::macrep($source, $body);
                    }, array_slice($notice, 2));
                    $rows = array_merge($rows, $parsed);
                    $report['notices'][$url] = ['rules'=>count($parsed), 'host'=>$client->lastHost];
                } catch (RuntimeException $e) {
                    $report['notices'][$url] = ['fallback'=>'builtin', 'error'=>$e->getMessage()];
                    ++$report['fallbacks'];
                }
                $report['notices'][$url]['attempts'] = $client->attempts - $before;
            }
        }
        if (isset($options['rules-file'])) {
            $path = realpath($options['rules-file']);
            if (!$path || !is_file($path) || !is_readable($path) || filesize($path) > 1048576) {
                throw new RuntimeException('请指定可读取且不超过 1 MiB 的本地 JSON 规则文件');
            }
            $rows = array_merge($rows, DomainRules::fromJson(file_get_contents($path)));
        }
        $rules = new DomainRules($rows);
        $report['rules_sha256'] = hash('sha256', Store::json($rules->all()));
        if (isset($options['expect-rules']) && $report['rules_sha256'] !== $options['expect-rules']) {
            throw new RuntimeException('规则与预演不一致，请重新 --dry-run');
        }
        $report['rules'] = [];
        foreach ($rules->all() as $rule) {
            $report['rules'][] = $rule + ['rows'=>0, 'urls'=>0, 'sample'=>null];
        }
        return $rules;
    }

    public static function scan(Store $s, DomainRules $rules, SourceRefresh $refresh, array &$report): void
    {
        $last = 0;
        $report['scanned'] = 0;
        // 固定上界，按主键分批读取，不对每条规则重复全表 LIKE。
        $end = (int)$s->db->query("SELECT MAX(vod_id) FROM $s->vod")->fetchColumn();
        while ($last < $end) {
            $batch = $s->db->query("SELECT vod_id,vod_play_url,vod_pic,vod_down_url FROM $s->vod
                WHERE vod_id>$last AND vod_id<=$end ORDER BY vod_id LIMIT 100")->fetchAll();
            if (!$batch) {
                break;
            }
            foreach ($batch as $row) {
                ++$report['scanned'];
                $last = (int)$row['vod_id'];
                $values = $indices = [];
                foreach (DomainRules::FIELDS as $field) {
                    $result = $rules->replace($field, (string)$row[$field]);
                    if (!$result['hits']) {
                        continue;
                    }
                    $values[$field] = $result['value'];
                    foreach ($result['hits'] as $index => $hit) {
                        $indices[] = $index;
                        ++$report['rules'][$index]['rows'];
                        $report['rules'][$index]['urls'] += $hit['count'];
                        $report['rules'][$index]['sample'] = $report['rules'][$index]['sample'] ?? [
                            'vod_id'=>$last, 'before'=>$hit['before'], 'after'=>$hit['after'],
                        ];
                    }
                }
                if ($values && $s->change('domains', $last, $row, $values, [
                    'rules_sha256'=>$report['rules_sha256'], 'indices'=>$indices,
                ])) {
                    $refresh->changed($last);
                }
            }
        }
    }
}
