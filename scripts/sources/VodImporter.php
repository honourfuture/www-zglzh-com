<?php
namespace Zglzh\Sources;

use RuntimeException;
use think\Db;
use Zglzh\Metadata\Cover;
use Zglzh\Metadata\CurrentMovies;

require_once __DIR__ . '/Collector.php';
require_once dirname(__DIR__) . '/metadata/Cover.php';
require_once dirname(__DIR__) . '/metadata/CurrentMovies.php';

/** CLI 仅引导模型层，逐条使用现有入库、查重、补线与评分保护逻辑。 */
final class VodImporter
{
    private const IMAGE_HOSTS = 'p.bfp261211.com,p.lzp261224.com,web.feifeiacc.vip,img.guangsuimage.com';
    private const FIELDS = [
        'type_name', 'vod_name', 'vod_sub', 'vod_tag', 'vod_class', 'vod_actor', 'vod_director',
        'vod_writer', 'vod_blurb', 'vod_remarks', 'vod_pubdate', 'vod_total', 'vod_serial', 'vod_area',
        'vod_lang', 'vod_year', 'vod_version', 'vod_state', 'vod_isend', 'vod_duration', 'vod_douban_id',
        'vod_content', 'vod_tv', 'vod_weekday',
    ];

    private $bind;
    private $players;
    private $types;
    private $movieIds;
    private $hosts;
    private $failures = [];

    public function __construct()
    {
        if (!defined('THINK_VERSION')) {
            $root = dirname(__DIR__, 2);
            define('APP_PATH', $root . '/application/');
            define('MAC_PATH', '/');
            require $root . '/thinkphp/base.php';
            require THINK_PATH . 'helper.php';
            require_once APP_PATH . 'common.php';
            \think\Loader::addNamespace('app', APP_PATH);
            \think\Lang::load(APP_PATH . 'lang/zh-cn.php');
            request()->module('common');
        }
        $db = require APP_PATH . 'database.php';
        config('database', $db);
        $cms = require APP_PATH . 'extra/maccms.php';
        // mac_get_tag 每条都请求第三方，可能额外阻塞 30 秒。只调整本进程内存。
        $cms['collect']['vod']['tag'] = 0;
        $GLOBALS['config'] = $cms;
        config('maccms', $cms);
        $this->bind = require APP_PATH . 'extra/bind.php';
        $this->players = require APP_PATH . 'extra/vodplayer.php';
        config('vodplayer', $this->players);
        config('voddowner', []);
        $hosts = getenv('COLLECT_IMAGE_HOSTS');
        $this->hosts = array_map('trim', explode(',', strtolower($hosts === false ? self::IMAGE_HOSTS : $hosts)));
    }

    public function bindings(string $source): array
    {
        $player = Collector::PLAYERS[$source] ?? '';
        if (($this->players[$player]['status'] ?? 0) != 1) {
            throw new RuntimeException('缺少启用的资源站播放器');
        }
        if ($this->types === null) {
            // 不触发 Type::getCache 的写回，--check-sources 只读数据库。
            $rows = Db::name('type')->field('type_id,type_pid,type_name')
                ->where(['type_status'=>1, 'type_mid'=>1])->select();
            $this->movieIds = CurrentMovies::movieTypeIds($rows);
            $this->types = array_column($rows, null, 'type_id');
        }
        $map = [];
        foreach ($this->bind as $key=>$id) {
            if (strpos($key, $source . '_') === 0 && in_array((int)$id, $this->movieIds, true)) {
                $map[(int)substr($key, strlen($source) + 1)] = (int)$id;
            }
        }
        if (!$map) {
            throw new RuntimeException('本站未绑定启用的电影分类');
        }
        return $map;
    }

    private static function normalize(array $row, int $type, string $player): ?array
    {
        $url = Collector::playUrl($row, $player);
        if (!$url || !is_string($row['vod_name'] ?? null)) {
            return null;
        }
        // 只接收描述性字段，排除上游的模板、跳转、权限、锁定、统计及下载组。
        $data = [];
        foreach (self::FIELDS as $field) {
            $value = $row[$field] ?? '';
            $text = is_scalar($value) ? html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
            $data[$field] = trim(preg_replace('/[\x00-\x1f\x7f<>\x{10000}-\x{10ffff}]+/u', ' ', strip_tags($text)));
        }
        if ($data['vod_name'] === '') {
            return null;
        }
        $pic = $row['vod_pic'] ?? '';
        if (!is_string($pic) || strlen($pic) > 1024
            || !preg_match('~^https?://[a-z0-9.-]+\.[a-z]{2,}/[^<>"\'\\\\\x00-\x20\x7f]+$~iD', $pic)) {
            $pic = '';
        }
        return $data + [
            'type_id'=>$type, 'vod_pic'=>$pic, 'vod_play_from'=>$player, 'vod_play_url'=>$url,
            'vod_play_server'=>'no', 'vod_play_note'=>'', 'vod_lock'=>0, 'vod_stint_play'=>0,
            'vod_stint_down'=>0, 'vod_down_from'=>'', 'vod_down_url'=>'', 'vod_down_server'=>'',
            'vod_down_note'=>'', 'vod_plot_name'=>'', 'vod_plot_detail'=>'',
        ];
    }

    private function poster(string $url): string
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if (!$host || !in_array($host, $this->hosts, true) || ($this->failures[$host] ?? 0) >= 3) {
            return $url;
        }
        try {
            $path = Cover::poster($url, $this->hosts);
        } catch (RuntimeException $e) {
            $path = '';
        }
        // 图床不可达时避免每条影片重复等待超时，保留外链以便后续巡检。
        $this->failures[$host] = $path ? 0 : ($this->failures[$host] ?? 0) + 1;
        return $path ?: $url;
    }

    public function import(string $source, array $rows, callable $onChange): array
    {
        $this->bindings($source);
        $stats = ['inserted'=>0, 'updated'=>0, 'skipped'=>0, 'unbound'=>0, 'invalid'=>0, 'poster_fallback'=>0];
        $hooks = [
            'types'=>$this->types,
            'onChange'=>static function (int $id, string $action) use (&$stats, $onChange) {
                ++$stats[$action];
                $onChange($id);
            },
            'cover'=>function (string $url) use (&$stats) {
                $path = $this->poster($url);
                if ($url !== '' && $url === $path) {
                    ++$stats['poster_fallback'];
                }
                return $path;
            },
        ];
        $param = ['sync_pic_opt'=>0, 'filter'=>0, 'opt'=>0];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_scalar($row['type_id'] ?? null) || !ctype_digit((string)$row['type_id'])) {
                ++$stats['invalid'];
                continue;
            }
            $type = (int)($this->bind[$source . '_' . $row['type_id']] ?? 0);
            if (!isset($this->types[$type])) {
                ++$stats['unbound'];
                continue;
            }
            $vod = self::normalize($row, $type, Collector::PLAYERS[$source]);
            if (!$vod) {
                ++$stats['invalid'];
                continue;
            }
            $before = $stats['inserted'] + $stats['updated'];
            // show=0 处理第一条即返回，不进入 API 的断点清理、分页递归和 die。
            model('Collect')->vod_data($param, ['data'=>[$vod]], 0, $hooks);
            if ($before === $stats['inserted'] + $stats['updated']) {
                ++$stats['skipped'];
            }
        }
        return $stats;
    }
}
