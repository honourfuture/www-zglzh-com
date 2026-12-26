# 3　数据库、发布流程与 ThinkPHP 5 路由

[回总览](README.md) · [完整 MySQL DDL](../sql/2026-12-27-video-tags.sql) · [临时表回归](../../scripts/tests/video-tag-ddl.php)

## 3.1　新增与修改文件

| 本次已提供 | 用途 |
|---|---|
| `docs/seo-video-landing/*.md`、`*.json`、`docs/sql/2026-12-27-video-tags.sql` | 方案、审核契约、20＋50 条原始批次、DDL、验证记录 |
| [VodLongtail.php](../../application/common/model/VodLongtail.php) | 唯一前台既有模型改动。公开 `canPublish`，从 `publicTypes` 提取原判定 `filterPublicTypes` 供 CLI 传入游客组，原调用行为不变 |
| [MovieKeywords.php](../../scripts/metadata/MovieKeywords.php) | 公开既有 `blocked` 方法，复用原站点、采集和扩展屏蔽词 |
| [preview-video-tags.php](../../scripts/preview-video-tags.php)、[TagCandidates.php](../../scripts/metadata/TagCandidates.php) | 仅限 CLI，输入验证、只读片库预检、作品计数、批内相似度 |
| [VideoTagRules.php](../../application/common/util/VideoTagRules.php) | 分类树、发布约束、分词及规则匹配，可在批处理和访问时调用 |
| [VideoLanding.php](../../application/common/util/VideoLanding.php) | 路由数组、路径校验、状态决策、分页、视图数据与 JSON-LD，尚未挂到前台 |
| `template/conch/html/{tag,kw,module,rss}/` | [第 4 章完整模板清单](04-conch.md)，未替换现有展示位 |
| [video-tags.php](../../scripts/tests/video-tags.php)、[video-tag-ddl.php](../../scripts/tests/video-tag-ddl.php) | 纯离线模板与规则回归、本机临时表回归 |

| 正式接线时拟增或修改，以下尚未部署 | 责任边界 |
|---|---|
| 新增 `scripts/sync-video-tags.php`、`scripts/metadata/TagPool.php`、`scripts/deploy/run-sync-video-tags.sh` | 导入预检结果、审核与版本发布、过期、回滚。沿用站外环境和互斥锁 |
| 新增 `application/common/model/VodTagPage.php`、`SeoLinks.php` | 活动版本分页、反查、实时验证、批量区块与 XML 清单 |
| 新增 `application/index/controller/Tag.php`，修改 `application/index/controller/Kw.php` | 仅前台响应，两个广场和标签页，旧 40 位 slug 原流程保留 |
| 修改 `application/common/behavior/Init.php`、`application/common/controller/All.php` | 前缀路由与缓存键。不要把规则写到后台会重建的 `application/route.php` |
| 修改 `scripts/metadata/LongtailCommand.php`、`CurrentMovies.php`、`MovieKeywords.php`、`LongtailPool.php`，新增同目录 `CurrentVideos.php` | 统一四类配额，保留旧电影生成器与同步入口 |
| 修改 `application/common/model/VodLongtail.php`、`LongtailRecommendations.php` | 解除固定条数、按类别选词、资料承诺复查与推荐 |
| 修改 `scripts/metadata/LongtailRefresh.php`、`scripts/sources/SourceRefresh.php`、`template/conch/html/` 现有页面和三份 XML、`robots.txt` | 详见[第 5 章](05-kw-rollout.md)。生产配置、凭据、采集断点与静态首页不纳入代码提交 |

## 3.2　读写模型

DDL 按本机 MySQL 5.7.26 验证。三张表均为 InnoDB，页面使用原生 JSON 字段。生产部署前核对精确版本、权限、实际前缀和已有结构，先备份。`CREATE TABLE IF NOT EXISTS` 不会修复旧表结构，DDL 与发布事务分开执行。

| 表 | 关键设计 |
|---|---|
| `mac_vod_tag_page` | 一个 slug 一行。`status` 取 0 待审、1 启用、2 合并、3 下线。`redirect_tag_id` 只允许指向同意图启用页。`active_version` 选择唯一在用片单。`valid_count` 是最后一次复核值。`checked_at` 为检查时间，`updated_at` 为有实质变化的时间 |
| `mac_vod_tag_map` | 主键 `(tag_id,version,vod_id)`。三套 `(tag_id,version,rank)` 唯一索引存 1 至 N 的顺序，第 1 名为最优。反查索引 `(vod_id,tag_id,version)`。分类索引支持频道召回。保存全部有效映射供反查和集合去重，前台仅开放前 20 页 |
| `mac_vod_tag_alias` | 规范词 `word_key` 唯一，存所有主词和已审核别名。`is_primary` 标记展示主词。搜索查该表，别名不生成新 URL。页表 JSON 记录编辑稿，别名表记录已发布检索归属，切版在同一事务完成 |
| 既有 `mac_vod_audit` | `target='tag_page'`、`vod_id=0`，每个受影响的标签一条前后快照。包含文案、状态、别名、版本号与重定向。映射用不可变版本引用，避免把数万 ID 重复塞进审计 JSON。不得复用仅支持固定列的通用回滚 |

**三种排序口径。** 热度用最近一次成功任务的 `0.6 × rank_week + 0.4 × rank_popular`，无可靠榜单用有效周月点击；两者都缺时以更新时间和 ID 稳定兜底，不展示热度数字。评分按 `Vod::withPublicScores()` 的有效分降序，未知放最后。最新按不晚于当前时刻的 `vod_time` 降序，页面标“最新更新”。同分按 `vod_id` 升序，三种都先全量排序再分页。落库与重算不要依赖 MySQL 8 窗口函数。

```sql
-- slug 的状态与版本必须先查，不能先从整页缓存返回
SELECT tag_id, slug, status, active_version, valid_count, redirect_tag_id
FROM mac_vod_tag_page WHERE slug = ?;

-- 第 N 页，绑定起始名次 (N-1)*24+1，截止名次 N*24
SELECT vod_id, type_id, hot_rank
FROM mac_vod_tag_map
WHERE tag_id = ? AND version = ? AND hot_rank BETWEEN ? AND ?
ORDER BY hot_rank;

-- 同一作品命中的主标签。全量反查可去掉展示位的 LIMIT
SELECT p.tag_id, p.slug, p.tag_name, p.priority, m.hot_rank
FROM mac_vod_tag_map m
JOIN mac_vod_tag_page p ON p.tag_id=m.tag_id AND p.active_version=m.version
WHERE m.vod_id=? AND p.status=1 AND p.valid_count>=6
ORDER BY p.priority DESC, m.hot_rank, p.tag_id LIMIT 16;

-- 规范词或别名精确召回
SELECT p.tag_id, p.slug, p.tag_name
FROM mac_vod_tag_alias a JOIN mac_vod_tag_page p ON p.tag_id=a.tag_id
WHERE a.word_key=? AND p.status=1 AND p.valid_count>=6;

-- 同频道标签，priority 相同也有稳定顺序
SELECT tag_id, slug, tag_name FROM mac_vod_tag_page
WHERE status=1 AND category_id=? AND valid_count>=6
ORDER BY priority DESC, tag_id DESC LIMIT 16;
```

排序列只从 `['hot'=>'hot_rank','score'=>'score_rank','new'=>'new_rank']` 映射，所有值参数绑定。表前缀来自 `Store` 校验后的站点配置。对三种排序、反查和启用标签查询用生产规模的只读副本跑 `EXPLAIN`，关注选用索引、扫描行数与慢查询。三套顺序索引增加写入成本，保留实际回滚窗口所需的版本，按批回收孤立草稿。

## 3.3　批量发布与回滚设计

**现有可执行边界止于 `TagCandidates::scan()` 的统计输出。** 正式写入端与此扫描共享相同的匹配和去重逻辑，应让扫描器另向站外暂存区输出代表 `vod_id`、根/子类、作品键及排序证据。禁止从统计 JSON 反推映射。不要把下面拟议选项传给现有电影任务。

1. 拟定新命令默认 `--dry-run`。`--input` 只读站外受信任 JSON，`--apply` 需指定审核通过的批次摘要，`--rollback` 指定历史批号，`--refresh-only` 仅重试刷新。显式区分局部导入和全量重算。导入 20 条后再导入 50 条，前一批仍保留。未出现在一次输入里的旧标签不得自动过期。
2. 先取得 `Store` 的库与前缀锁，再检查任务版本、审核摘要、表引擎和基线。对命中的相同作品优先留资料可信、源有效且已有稳定链接的版本，最后按 ID 打破平局。排除审核拒绝的映射，再重算去重数、交集和三个排名。基于实际作品键执行去重，所有候选与已启用集合一起比较。原有页面改稿若未获批准，不得覆盖线上文案；若旧页本身失去可见资格，立即停止展示。
3. 新标签先以 `status=0,active_version=0` 预留。低于 6、缺根、意图冲突和内容疑似复写均写 `review_reason`。高重合且同意图的标签自动提出合并，审核时锁定主目标。将等价主词及别名移到胜者，记录落败者状态 2、目标 ID 和来源。禁自环、链跳、跨意图跳转和多个标签同时持有同义词。
4. 每个版本单调分配 `MAX(version)+1`，持同一同步锁，不能通过 `active_version+1` 重用已回滚版本。先批量写非活动映射，每次 200–500 行。核对三种名次从 1 连续到 N，无重复影片。输入文案、条件、别名、状态、目标、代表 ID 及三种顺序规范化后计算 `content_hash`，相同结果不切换、不新建回滚批次。时间戳不参与摘要。
5. MacCMS 主表可能是 MyISAM。提交前重新读取被选影片的可见性、权限、来源和匹配字段，变化则中止并重算。按 `tag_id` 固定顺序锁页表及相关别名行，核对旧版本与摘要。在一个 InnoDB 事务内更新页面完整元数据、别名归属、映射指针和审计。主表随时可能再变，因此前台仍需复查。
6. 提交后将清单生成、缓存失效与静态首页刷新视为可重试任务。`pending → applied`，撤回为 `undo_pending → undone`。中途失败保留旧清单和待办，下一轮零变更也重试。入口必须先按当前状态核验。只有确认成功的批次才能更新对应审计行，不能顺手确认别的任务。
7. 回滚逐行比对当前快照与被撤回的 `after_json`，含目标与别名所有权。若发生后续变更，拒绝覆盖，按新到旧处理。重验原映射仍可用后恢复原状态和活动版本，再走同一刷新流程。新增页保留 slug 墓碑。建议至少保留 30 天内可回滚版本及当前、上一个活动版本，审计仍引用的版本禁止清理。

下列是 `TagPool` 的事务示意，方法名表示待实现接口。`stage` 和 `recheck` 在持同步锁、未开始行锁事务时执行。所有合并涉及的标签在同一事务完成。

```php
$plan = $pool->plan($input, $activePages, $approvedDigest);
if (!$store->dry && $plan->changed()) {
    $pool->stage($plan);
    $pool->recheck($plan);
    $store->db->beginTransaction();
    try {
        $before = $pool->lockAndCompare($plan);
        $pool->switchPagesAndAliases($plan);
        $pool->audit($store->batch, 'tag_page', $before, $plan, 'pending');
        $store->db->commit();
    } catch (\Throwable $e) {
        if ($store->db->inTransaction()) {
            $store->db->rollBack();
        }
        throw $e;
    }
}
if (!$store->dry) {
    $pool->retryPendingRefresh();
}
```

## 3.4　前缀路由与控制器

将 [Init.php](../../application/common/behavior/Init.php) 当前 `$keywordRoute` 区段替换为以下内容。部署时仍需保留后面的 `pathinfo_depr`、缓存初始化和域名逻辑。可对新前缀另加站点灰度开关，关闭时继续执行旧 kw 分支。

```php
$rules = ENTRANCE === 'index'
    ? \app\common\util\VideoLanding::routes(request()->pathinfo()) : [];
if ($rules) {
    \think\Route::import($rules);
}
config('url_route_on', !empty($rules) || $config['rewrite']['route_status']);
```

[实际规则数组](../../application/common/util/VideoLanding.php) 中 `kw$`、`kw/<slug>$` 都交 `kw/index`，`tag$`、`tag/<token>$` 都交 `tag/index`。TP 剥离扩展名再匹配，变量名避开后台 `__pattern__.tag`。现有 `nginx.htaccess` 将非文件请求交 `index.php?s=…`，不要建立实体 `/tag/` 或 `/kw/` 目录。若存在旧 `runtime/route.php`，部署时备份后重建路由和模板缓存。保留 `_empty()`，不信任操作名、`?slug=` 或 `?page=`。

以下为 `application/index/controller/Tag.php` 接线骨架。依赖拟增的 `VodTagPage` 和 `SeoLinks`。先实现两模型再注册。`fetch()` 用于首期避免旧缓存串页，接好第 5 章缓存键与失效后再打开默认排序整页缓存。

```php
<?php
namespace app\index\controller;

use app\common\util\VideoLanding;
use think\Response;

class Tag extends Base
{
    public function _empty()
    {
        return $this->index();
    }

    public function index()
    {
        $route = VideoLanding::parse(request()->pathinfo(), $_GET['sort'] ?? 'hot');
        if (!$route || ($route['hub'] ?? 'tag') !== 'tag') {
            return $this->missing();
        }
        $tags = model('VodTagPage');
        if (isset($route['hub'])) {
            $blocks = $tags->hubBlocks();
            if (!$blocks) {
                return $this->missing();
            }
            if ($route['normalize']) {
                return Response::create('', 'html', 301, ['Location'=>$route['path'], 'Cache-Control'=>'no-store']);
            }
            $this->assign(VideoLanding::hub('tag', $blocks) + ['hasKw'=>$tags->hasKwHub()]);
            return Response::create($this->fetch('tag/index'), 'html', 200);
        }

        $data = $tags->resolve($route);
        $decision = VideoLanding::decision($route, $data['tag'], $data['replacement']);
        if ($decision['status'] === 404) {
            return $this->missing();
        }
        if ($decision['status'] === 301) {
            return Response::create('', 'html', 301, $decision['headers']);
        }
        if (!$data['films']) {
            return $this->missing();
        }
        $blocks = model('SeoLinks')->blocks('tag', $data['context']);
        $this->assign(VideoLanding::detail($data['tag'], $data['films'], $route['page'],
            (int)$data['tag']['valid_count'], $route['sort'], $blocks));
        return Response::create($this->fetch('tag/detail'), 'html', 200, $decision['headers']);
    }

    private function missing()
    {
        return Response::create('<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>未找到片单</title>'
            . '<h1>未找到片单</h1><a href="/">返回首页</a></html>', 'html', 404,
            ['X-Robots-Tag'=>'noindex', 'Cache-Control'=>'no-store']);
    }
}
```

**`VodTagPage::resolve` 契约。** 返回 `tag, replacement, films, context` 四键。无记录时前两项为 null，后两项为空数组。明确缺表时按未开启处理。连接失败、超时或映射不一致由异常层返回 503、`Retry-After` 和 `no-store` 并告警。禁止吞掉全部异常转为 404。

- 从 `Db::name('VodTagPage')` 精确查 slug，读出活动版本。解码 JSON 字段。合并或下线只查直接目标。只允许经批准的等价目标、可公开、有效数达标且无后续跳转。不存在等价替代的永久下线返回 404。`-1.html` 仅在原对象有效时 301 到首页。超出站点上限 20 或实际页数均 404。
- 使用批量主键查和游客、播放器快照复核活跃映射，按 `VideoTagRules` 同样的条件核验。首期优先检查当前页和能证明至少 6 部且每根均有作品的候选。若有资料变动、脏版本或失效记录，先重算受影响标签并刷新有效数与顺序，重算期间返回临时不可用；不能在两个页号之间随意补位导致作品重复。定时全量对账覆盖绕过事件的变更。
- 每页最多 24 部，最多开放前 480 个位置。用分页前排好的 rank 范围查 ID，批量查影片、恢复顺序，按分类缓存补 `type/type_1`。用 `mac_url_vod_detail` 构建相对站内地址，评分再经 `Vod::withPublicScores`。只传 `vod_name,vod_year,vod_pic,url,display_score,score_source` 给卡片。`context` 放 tag_id、活动版本、根、页号、当前页影片 ID。不可向模板暴露播放地址。
- 热搜总览在 [Kw::index](../../application/index/controller/Kw.php) 原正则之前仅分支处理 `pathinfo()` 严格等于 `kw` 或 `kw/`。调用 `VideoLanding::parse`、`model('SeoLinks')->kwHubBlocks()`。有内容时 `/kw` 301 到 `/kw/`，`/kw/` 用 `VideoLanding::hub('kw',$blocks) + ['hasTag'=>…]` 渲染 `kw/hub`。空广场不放入口，直接请求走原 `notFound()`。其他路径原封不动走 40 位旧逻辑与 `_empty()`，不能将无效 slug 兜底到广场。

[下一章：海螺模板和挂载组件](04-conch.md)
