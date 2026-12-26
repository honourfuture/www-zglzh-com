<?php
declare(strict_types=1);

namespace Zglzh\Sources;

use RuntimeException;

/** 规则只描述主机迁移。协议、端口、路径和参数均保留影片库里的原值。 */
final class DomainRules
{
    public const FIELDS = ['vod_play_url', 'vod_pic', 'vod_down_url'];

    private $rules = [];
    private $index = [];

    public static function builtin(): array
    {
        $json = file_get_contents(__DIR__ . '/domain-history.json');
        if ($json === false) {
            throw new RuntimeException('无法读取内置域名规则');
        }
        return self::fromJson($json);
    }

    private static function decode(string $json): array
    {
        $json = trim(preg_replace('/^\xEF\xBB\xBF/', '', $json));
        $rows = json_decode($json, true, 32);
        if (!is_array($rows) || !$rows || $json[0] !== '[') {
            throw new RuntimeException('域名规则须为非空 JSON 数组');
        }
        return $rows;
    }

    public static function fromJson(string $json): array
    {
        return array_map([self::class, 'normalize'], self::decode($json));
    }

    private static function host($value): string
    {
        // 量子部分历史公告使用 https://host/，拒绝包含用户、端口、路径等的替换表达式。
        if (!is_string($value) || !preg_match('~^(?:https?://)?([a-z0-9.-]+\.[a-z][a-z0-9-]*)/?$~iD', trim($value), $match)
            || !filter_var($match[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new RuntimeException('域名规则的来源或目标不是合法主机名');
        }
        return strtolower($match[1]);
    }

    private static function normalize($row): array
    {
        if (!is_array($row) || !in_array($row['field'] ?? null, self::FIELDS, true)
            || !in_array($row['source'] ?? null, ['baofengzy', 'lzizy', 'feifanzy', 'guangsuzy', 'local'], true)) {
            throw new RuntimeException('域名规则包含未知站点或非白名单字段');
        }
        return [
            'source'=>$row['source'], 'field'=>$row['field'],
            'from'=>self::host($row['from'] ?? null), 'to'=>self::host($row['to'] ?? null),
        ];
    }

    public static function macrep(string $source, string $html): array
    {
        if (!in_array($source, ['baofengzy', 'lzizy'], true)
            || !preg_match('~(?:^|\s)data-rep-data\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $html, $match)) {
            throw new RuntimeException('未找到暴风或量子公告 data-rep-data');
        }
        $notices = self::decode(html_entity_decode($match[2] ?? $match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        // 官网倒序发布。以时间和公告 ID 排序，后续同字段、同主机的新规则覆盖旧规则。
        usort($notices, static function ($a, $b) {
            return [$a['time'] ?? 0, $a['id'] ?? 0] <=> [$b['time'] ?? 0, $b['id'] ?? 0];
        });
        $rows = [];
        foreach ($notices as $notice) {
            if (!is_array($notice['rules'] ?? null)) {
                throw new RuntimeException('公告缺少 rules 数组');
            }
            foreach ($notice['rules'] as $rule) {
                if (($rule['executable'] ?? true) !== true || !is_array($rule['fields'] ?? null)) {
                    continue;
                }
                foreach ($rule['fields'] as $column) {
                    if (!in_array($column['table'] ?? null, ['vod', 'mac_vod'], true)
                        || !in_array($column['field'] ?? null, self::FIELDS, true)) {
                        continue;
                    }
                    // applied 指上游已执行。replacement 是上游当前目标，published_target 可能已失效。
                    $rows[] = self::normalize([
                        'source'=>$source, 'field'=>$column['field'],
                        'from'=>$rule['original'] ?? $notice['original'] ?? null, 'to'=>$rule['replacement'] ?? null,
                    ]);
                }
            }
        }
        if (!$rows) {
            throw new RuntimeException('公告中没有可用的影片域名规则');
        }
        return $rows;
    }

    public static function feifan(string $field, string $text): array
    {
        if (!in_array($field, ['vod_play_url', 'vod_pic'], true)) {
            throw new RuntimeException('非凡公告仅支持播放和封面');
        }
        // 只读历史记录中的配对，避免把不同 CMS 的教程、联系人或其他链接串在一起。
        $label = $field === 'vod_pic' ? '图片?(?:地址|域名)' : '播放(?:域名|地址)';
        $host = '((?:https?://)?[a-z0-9.-]+\.[a-z][a-z0-9-]*/?)';
        $pattern = '~(?:原' . $label . '[:：]?|^\h*)\h*' . $host
            . '\h*(?:(?:更换|替换)[为成]?|→|->|=>)\h*' . $host . '(?![a-z0-9.@:/_-])~imu';
        $rows = [];
        if (preg_match_all($pattern, $text, $pairs, PREG_SET_ORDER)) {
            foreach ($pairs as $pair) {
                $rows[] = self::normalize([
                    'source'=>'feifanzy', 'field'=>$field, 'from'=>$pair[1], 'to'=>$pair[2],
                ]);
            }
        } elseif (preg_match('~被替换内容\s*' . $host . '\s*替换为内容\s*' . $host . '\s*$~im', $text, $pair)) {
            $rows[] = self::normalize([
                'source'=>'feifanzy', 'field'=>$field, 'from'=>$pair[1], 'to'=>$pair[2],
            ]);
        }
        if (!$rows) {
            throw new RuntimeException('非凡公告中没有可用的域名规则');
        }
        return $rows;
    }

    /** 按内置、在线、本地顺序合并，再按字段收敛。对循环规则整批拒绝，避免多次运行来回切换。 */
    public function __construct(array $rows)
    {
        foreach ($rows as $row) {
            $rule = self::normalize($row);
            $id = $this->index[$rule['field']][$rule['from']] ?? count($this->rules);
            $this->index[$rule['field']][$rule['from']] = $id;
            $this->rules[$id] = $rule;
        }
        foreach ($this->rules as $id=>$rule) {
            $to = $rule['to'];
            $seen = [$rule['from']=>true];
            while (isset($this->index[$rule['field']][$to])) {
                if (isset($seen[$to])) {
                    throw new RuntimeException("域名规则存在循环 {$rule['field']} $to");
                }
                $seen[$to] = true;
                $to = $this->rules[$this->index[$rule['field']][$to]]['to'];
            }
            $this->rules[$id]['to'] = $to;
        }
    }

    public function all(): array
    {
        return $this->rules;
    }

    /** hits 按 all() 中的规则索引聚合，同一字段的多集只提供一对样本。 */
    public function replace(string $field, string $value): array
    {
        if (!in_array($field, self::FIELDS, true)) {
            throw new RuntimeException('拒绝替换非白名单字段');
        }
        $hits = [];
        if (isset($this->index[$field]) && stripos($value, 'http') !== false) {
            // MacCMS 每集是 [标题$]URL[$线路]，集间 #，线路间 $$$。封面只识别开头的 URL。
            // 无标题时，外域 URL 路径或参数中的 $ 不能被当作标题分隔符。
            $prefix = $field === 'vod_pic' ? '^' : '(?:^|[#\r\n]|\$\$\$)(?:(?![^#$\r\n]*//)[^#$\r\n]*\$(?!\$\$))?';
            $boundary = $field === 'vod_pic' ? '[/?#]' : '[/?#\r\n]|\$\$\$|\$[a-z0-9_-]+(?=#|\$\$\$|$)';
            $pattern = '~' . $prefix . '[ \t]*\K(https?://)([a-z0-9.-]+)(:[0-9]{1,5})?'
                . '(?=' . $boundary . '|[ \t]*$)(/[^?#$\s]*)?~iD';
            $value = preg_replace_callback($pattern, function ($match) use ($field, &$hits) {
                $id = $this->index[$field][strtolower($match[2])] ?? null;
                $port = $match[3] ?? '';
                if ($id === null || ($port !== '' && (int)substr($port, 1) > 65535)) {
                    return $match[0];
                }
                $path = $match[4] ?? '';
                $target = $match[1] . $this->rules[$id]['to'] . $port;
                if (!isset($hits[$id])) {
                    // 预览不输出 URL 查询参数和签名，过长或非 ASCII 路径省略。
                    $sample = preg_match('~^[\x21-\x7e]{0,160}$~D', $path) ? $path : '/…';
                    $hits[$id] = [
                        'before'=>$match[1] . $match[2] . $port . $sample,
                        'after'=>$target . $sample, 'count'=>0,
                    ];
                }
                ++$hits[$id]['count'];
                return $target . $path;
            }, $value);
            if ($value === null) {
                throw new RuntimeException('影片 URL 匹配失败');
            }
        }
        return ['value'=>$value, 'hits'=>$hits];
    }
}
