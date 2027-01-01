# 星河影视 P1 上线与回退清单

> 本清单用于原 P1 小池。电影全量覆盖、新域名补刷和超过 8 页的标签审核请按 [MOVIES 上线与验收手册](../movie-coverage.md) 执行。

本清单供生产变更窗口使用，未在本次开发中执行。设计基线为 `83a97cf`，首次接线为 `473019d`。部署时包含本次复核修复，特别是 `SeoFeed.php` 与对应的海螺模板。上线前先看[隔离验证记录](validation.md)、[审核与回滚语义](03-backend.md)和[各展示位配额](05-kw-rollout.md)。记录发布提交、输入摘要、标签批号、长尾批号与执行时间。

## 1　部署前检查

- [ ] 由站点任务用户执行。核对域名、项目根、PHP 路径与版本、时区、PHP CLI 和 FPM 的 PDO MySQL、mbstring、cURL、Redis、证书及播放器配置。确认数据库是目标库，表前缀与站点一致。备份现有词池、审计、标签表（若有）、站外任务和原首页。确认可恢复，暂停旧版同步和自动扩量，避免重复部署。
- [ ] 发布版本库中的代码、模板、SQL 和审核后的候选 JSON。保留线上私有设置、采集状态和现有静态页面，禁止直接覆盖整个站点根目录。阻止 HTTP 读取 `scripts/`、`docs/` 及站外环境文件。确认 `/tag/`、`/kw/` 通过现有入口，后台的 `application/route.php` 保持不动。清理编译模板、重建路由缓存并按需重载 OPcache。
- [ ] 任务脚本默认使用下列路径。使用站点用户安装，已有环境文件只做差异核对，不覆盖。核对 `VOD_STATE_DIR` 在 Web 根之外、权限为 0700。两份任务脚本写操作输出分别追加到同目录下的 `sync-video-tags.log` 和 `sync-longtail.log`，限制读取权限并配置轮转。

```bash
set -euo pipefail
cd /www/wwwroot/www.zglzh.com
private=/www/private/zglzh
php=/www/server/php/74/bin/php
install -d -m 0700 "$private" "$private/metadata"
install -m 0700 scripts/deploy/run-sync-{video-tags,longtail}.sh "$private/"
for name in video-tags longtail; do
    test -e "$private/$name.env" || install -m 0600 "scripts/deploy/$name.env.example" "$private/$name.env"
done
tags="$private/run-sync-video-tags.sh"
words="$private/run-sync-longtail.sh"
"$tags" --help
"$words" --help
"$php" scripts/preview-video-tags.php --validate docs/seo-video-landing/examples-20.json docs/seo-video-landing/extra-50.json
```

- [ ] 在站外 `longtail.env` 明确启用以下三行。原有 96 条合格电影词先保留。初次同步如检测到最近七天已有新增，按剩余额度执行。若确认本周暂停新增，将周上限改为 0。切回模板与切回词池是独立操作。

```bash
export LONGTAIL_PROFILE=P1
export LONGTAIL_WEEKLY_LIMIT=24
export LONGTAIL_SUGGEST_ENABLED=0
```

## 2　预演、建表与实写

- [ ] 第 1 周先预览 4 张标签，核对四根分类、公开游客权限、启用线路、匹配数量、合并建议、审核原因和 `input_sha256`。同时预览长尾的基线统计，留存旧电影地址。两项 dry-run 都不建表、不发布、不刷缓存。

```bash
"$tags" --dry-run --limit=4
"$words" --dry-run
```

- [ ] 建表可交给首次发布。标签发布器持 `Store` 同库同前缀锁，按实际前缀执行[标签 DDL](../sql/2026-12-27-video-tags.sql)与审计建表。长尾实写复用[原长尾 DDL](../sql/2026-12-26-movie-longtail.sql)。建表在 DML 事务外，已有结构不会自动修补。若由 DBA 预建，先按配置替换两个文件中的 `mac_`，核对页、映射、别名、词池和审计均为 InnoDB，保留已有主键、唯一键及三套排名索引。首次执行仍需核对 `CREATE TABLE IF NOT EXISTS` 的权限。
- [ ] 确认首批候选和预览一致再执行。可用 `--sha256=审核摘要` 固定默认输入。自定义稿须使用同一份站外 `--input=/绝对路径.json` 加摘要发布。记录日志中的真实批号，核对 `errors=0`、`conflicts=0`、`refresh_pending=false`。先发布标签，重新预览长尾以排除标签主词和别名，再确认长尾写入。**长尾命令不带参数即实写**，不能与旧的电影数量参数混用。

```bash
# 从本次同参数预演的 JSON 复制 input_sha256，设置 TAG_INPUT_SHA256
"$tags" --publish --limit=4 --sha256="${TAG_INPUT_SHA256:?}"
tail -n 1 "$private/sync-video-tags.log"
"$words" --dry-run
# 人工确认 counts、budget、expired、reviews 后执行
"$words"
tail -n 1 "$private/sync-longtail.log"
```

- [ ] 第 2 周复核质量与入口后，标签改为 `--dry-run --limit=8`，审核后再 `--publish --limit=8`。上限包含已启用页，降低数字不会撤页。长尾以 96 / 18 / 12 / 18 为上限，缺证据时允许少于 144。不得逐频道运行四次全池同步。“国产在更剧集”排除在 P1 之外。

## 3　验收与调度

- [ ] 下列 GET 检查仅在生产窗口运行。先从广场选择实际有数据、超过 24 部的 slug 和真实旧词路径，替换下方示例。检查 `/tag/` 与 `/kw/` 为 200，默认页和第 2 页 canonical 自指、各有一个 H1 与可解析 JSON-LD。评分和最新排序为 200 且 noindex，canonical 不带参数，点击下一页保留排序。首屏显式页号 301，超界和无效 slug 404、noindex、no-store。核对旧词路径、详情、选集和原播放权限。

```bash
site=https://www.zglzh.com
slug=hongkong-action-movies
for path in /tag/ /kw/ "/tag/$slug.html" "/tag/$slug-1.html" "/tag/$slug-2.html" \
    "/tag/$slug.html?sort=score" "/tag/$slug.html?sort=new" "/tag/$slug-21.html" /tag/invalid_01.html; do
    curl -sS --max-time 20 -o /dev/null -D - "$site$path" | grep -Ei '^(HTTP/|location:|x-robots-tag:|cache-control:)'
done
curl -fsS "$site/tag/$slug-2.html" | grep -Eo '<(h1|link rel="canonical"|script type="application/ld\+json")[^>]*>'
for feed in baidu google index; do
    curl -fsS "$site/rss/$feed.xml" | xmllint --nonet --noout -
done
curl -fsS "$site/robots.txt" | grep -E '^(Sitemap|Disallow):'
```

- [ ] 在允许访问生产的验收窗口，检查三份 XML 各自的页面地址。下段只读取本站页面，限速且不跟随跳转。按每份清单检查重复和响应状态，另抽查响应头、canonical、播放页与海报。若已有同名静态 XML，核对实际响应来自哪个入口，按站点现有流程重新生成。

```bash
for feed in baidu google index; do
    curl -fsS --max-time 30 "$site/rss/$feed.xml" |
    "$php" -r '
        $xml = simplexml_load_string(stream_get_contents(STDIN), "SimpleXMLElement", LIBXML_NONET);
        if (!$xml) exit(1);
        $seen = [];
        $paths = $xml->xpath("/rss/channel/item/link | /*[local-name()=\"urlset\"]/*[local-name()=\"url\"]/*[local-name()=\"loc\"] | //*[local-name()=\"player_loc\"]");
        if (!$paths) exit(1);
        foreach ($paths as $node) {
            $url = (string)$node;
            if (!preg_match("~^https://www[.]zglzh[.]com/[^?#\\s]+$~D", $url) || isset($seen[$url])) {
                fwrite(STDERR, "请检查重复地址或非规范 URL $url\n");
                exit(1);
            }
            $seen[$url] = true;
            echo $url, PHP_EOL;
        }' |
    while IFS= read -r url; do
        status=$(curl -sS -o /dev/null --max-time 20 -w '%{http_code}' "$url")
        [[ "$status" == 200 ]] || { printf '%s %s\n' "$status" "$url" >&2; exit 1; }
        sleep 1
    done
done
```

- [ ] 核对 XML 的新增 URL，广场与片单仅收录可索引首页，排除重定向、排序和别名。RSS 取近 7 天更新的标签和词。抽查首页、菜单、页脚、频道、筛选、搜索命中及空结果、详情、播放和同片链接，检查 PC、移动端与静态首页。空池隐藏组件。若 `view.index=2`，检查本机 HTTPS、证书、bb 任务、首页新修改时间、`data-seo-home="p1"` 以及应有入口。源站成功后再处理独立 WAP、站外 XML 或 CDN。
- [ ] 变更后检查审计。下列只读 SQL 用实际前缀替换 `mac_`。只有 `pending` 或 `undo_pending` 需补刷。标签与长尾按目标分别确认。记录旧页面命中率、动态响应 P95、HTTP 5xx 与 Redis 延时。

```sql
SELECT target,batch_id,state,COUNT(*) AS entries,MAX(entry_id) AS last_id
FROM mac_vod_audit WHERE vod_id=0 AND target IN ('tag_page','longtail')
GROUP BY target,batch_id,state ORDER BY last_id DESC LIMIT 20;
SELECT tag_id,slug,status,valid_count,active_version,review_reason FROM mac_vod_tag_page;
SELECT status,source,COUNT(*) FROM mac_vod_longtail GROUP BY status,source;
```

- [ ] 通过后再配置一份定时任务，错开现有采集与元数据任务。首周保留 4，次周审批后才改为 8。过渡期每次核对新增与刷新状态。以下为站点用户的 crontab 示例，宝塔已有同任务时更新原条目。

```cron
5 3 * * * /www/private/zglzh/run-sync-video-tags.sh --publish --limit=4
35 */6 * * * /www/private/zglzh/run-sync-longtail.sh
```

## 4　异常、补刷和撤回

- 退出码 1 时先看日志和审计。若已提交但刷新失败，修复 Redis、站点标识或静态化故障后，仅执行对应的 `"$tags" --refresh-only` 或 `"$words" --refresh-only`。不重发、不清空 Redis。补刷以刷新开始前的待办为界，不能替另一种任务确认。
- 展示异常可先将站点 PHP-FPM 环境设置为 `SEO_VIDEO_LANDING=0`，重载生效并清理编译缓存、补刷页面。旧 `module/movie-longtail`、搜索备用区和旧长尾推荐恢复，已发布的合法直达地址保留。此开关不撤销数据。静态生成由 Web 进程执行，单设 CLI 环境变量无效。
- 数据异常先暂停任务，保存现场。分别找最新未撤销的 `longtail` 与 `tag_page` 变更批次，按实际变更倒序逐个撤回。对每批先预演，核对无冲突再实写。退出码 2 必须停下比对批次与现场。先检查批次行数、前后快照、当前和历史映射名次，再检查标签别名、人工词与另一池的占用。保留原审计，禁止强行覆盖或改用通用元数据回滚。每次成功后重复验收。

```bash
# 先将对应审计批号赋给 WORD_BATCH、TAG_BATCH
"$words" --rollback="${WORD_BATCH:?}" --dry-run
"$words" --rollback="$WORD_BATCH"
"$tags" --rollback="${TAG_BATCH:?}" --dry-run
"$tags" --rollback="$TAG_BATCH"
```

[返回总览](README.md)
