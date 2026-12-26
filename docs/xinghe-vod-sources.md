# 星河运维手册 · 老片域名修复与四站采集

适用于 `www.zglzh.com` 从 `a338298` 快进升级。先修旧地址并抽查播放，再检查四站、补采和接管调度。拉取代码本身不会改影片、安装任务或关闭访客轮询。下列命令用 Bash 执行。

## 1. 备份、拉取、安装

先按原流程备份数据库、站点和 Crontab。`mac_vod` 可能使用 MyISAM，备份须覆盖非事务表。检查审计表和站外状态盘的可用空间。避开校对、热榜、长尾词和原采集写入时段。暂停旧外部采集请求，尤其是 `67.211.65.74` 的空 UA 请求。保留 Nginx 拦截规则。

原发布用户执行[保护生产配置的快进脚本](../scripts/adopt-production-master.sh)。遇到工作区冲突先停止核对，勿强制重置。

```bash
set -eo pipefail
cd /www/wwwroot/www.zglzh.com
git fetch origin refs/heads/master:refs/remotes/origin/master
git show origin/master:scripts/adopt-production-master.sh | bash
git log -1 --oneline
```

以下使用原热榜或长尾任务用户，须能读取数据库配置，写 `runtime`、`upload/vod`、`/www/private/zglzh`。核对数据库读写和创建审计表权限、CLI 的 CA 证书。若关闭 OPcache 时间戳检查，按原流程平滑重载 PHP-FPM。

```bash
cd /www/wwwroot/www.zglzh.com
bash scripts/deploy/install-collect.sh
P=/www/private/zglzh
PHP=/www/server/php/74/bin/php
D="$P/run-replace-domains.sh"
C="$P/run-collect-sources.sh"
"$PHP" -r 'foreach (["pdo_mysql","curl","mbstring","json","redis"] as $x) if (!extension_loaded($x)) {fwrite(STDERR,"缺少 $x\n"); exit(1);}'
"$PHP" -r '$c=require "application/extra/maccms.php"; $b=(require "application/extra/timming.php")["bb"]??[]; echo json_encode([$c["app"]["cache_type"],$c["app"]["cache_flag"],$c["view"]["index"],$b["status"]??0,$b["file"]??"",$b["param"]??""]),PHP_EOL;'
```

预期 Redis、站点独占的非空 `cache_flag`。静态首页 `view.index=2` 时确认 `bb` 已启用且为 `make`、`ac=index`。仓库样本与生产值不同。`bb` 仍由 CMS 更新自身运行时间。脚本不改生产任务定义、分类绑定和播放器。

[安装脚本](../scripts/deploy/install-collect.sh) 复制两个 0700 包装脚本，仅首次复制 [collect.env.example](../scripts/deploy/collect.env.example) 为站外 `collect.env`（0600）。已有配置保留，升级时核对差异。若数据库凭据由环境变量提供，在站外文件加载站点原有 `MACCMS_DB_*`。另开终端时重新设置上述四个 Shell 变量。

## 2. 老片先预演

```bash
opts=()
preview=$("$D" --dry-run "${opts[@]}")
printf '%s\n' "$preview"
sha=$(printf '%s\n' "$preview" | tail -n 1 | "$PHP" -r '$r=json_decode(stream_get_contents(STDIN),true); if (($r["exit_code"]??1)!==0) exit(1); echo $r["rules_sha256"];')
test "${#sha}" -eq 64
```

预演不建表、不改库、不创建站外批次、不清缓存。按主键每批 100 部扫描至启动时最大 ID。只检查 `vod_play_url`、`vod_pic`、`vod_down_url` 的 HTTP(S) 完整主机，保留协议、端口、路径、参数、线路与分集。片名、剧情、本地图片路径、其他子域与普通文本不变。覆盖全库，不按发布状态或采集锁筛选。

查看 `scanned`、`changes` 和 `rules[]`。`rows` 是命中影片数，`urls` 是地址次数，`sample` 含影片 ID 和前后样本，省略查询串。同片命中多条规则只计一次 `changes`。对照此前星河抽样核查，数量会随数据变化。

| 暴风旧主机 | 目标主机 | 此前条数 |
| --- | --- | ---: |
| `p.bvvvvvvv7f.com` | `p.bfedge7eu261208.com` | 2,933 |
| `fengbao12.com` | `baofeng12.com` | 1,040 |
| `s1.fengbao9.com` | `v.baofeng9.com` | 955 |
| `c1.ddbbffcdn.com` | `c1.bfedge3eu261208.com` | 650 |
| `p.bvvvvvvvvv1f.com` | `p.bfedge1eu261208.com` | 215 |
| `v.baofeng10.com` | `v.fengbao10.com` | 13 |

另核对量子 `vip.lz-cdn8.com`、`vip1.lz-cdn8.com` → `lzcdnv8.com`，非凡 `svip.feifei-play.com` → `setup.ffzy-ting.com`、`pic.feifeixiang.com` → `web.feifeiacc.vip`。`pic=1` 本地化后封面命中少属正常。

按[内置历史](../scripts/sources/domain-history.json)、在线公告、本地 JSON 的顺序叠加。同一字段和旧主机以后者为准，`source` 标注来源。多段迁移收敛到终点，循环在建表前报错。`notices` 记录实际主机、尝试次数或失败原因。`fallbacks>0` 表示部分公告降级，仍可用已知规则。完全离线时将 `opts=()` 改为 `opts=(--offline)` 重新预演。需补充光速等规则时，在站外建立如下 JSON，用 `opts=(--rules-file="$P/rules.json")`，可合并 `--offline`。示例主机仅演示格式，使用前换成已核实的迁移对。

```json
[
  {"source":"guangsuzy","field":"vod_play_url","from":"old.example","to":"new.example"},
  {"source":"local","field":"vod_pic","from":"old-pic.example","to":"new-pic.example"}
]
```

## 3. 核对样本后正式替换

```bash
set -o pipefail
"$D" "${opts[@]}" --expect-rules="$sha" | tee "$P/domain-apply-$(date +%Y%m%d-%H%M%S).json"
"$D" --dry-run "${opts[@]}" --expect-rules="$sha"
```

`--expect-rules` 锁定预演指纹，规则变动会停止。记录**正式输出**的 `batch_id`。复扫预期 `changes=0`，有并发编辑或新增数据时核对剩余条目。按 `sample.vod_id` 抽查 `/show/<id>.html` 和实际播放页，切换来源，确认清单、媒体分片、封面可加载。域名迁移不保证每个上游文件仍存在。静态详情和外部 CDN 另按原流程刷新。

* 复用 `<prefix>vod_audit`，每部影片先存 `prepared`，再按字段原值二进制比较写入，成功为 `applied`，冲突为 `skipped`。审计包含完整播放串，限制数据库和备份访问。批次在 `VOD_STATE_DIR/<库标识>/<batch_id>.domains.json`，默认根目录 `/www/private/zglzh/metadata`。进程退出后仍为 `running` 时核查中断。`*.review.jsonl` 记录冲突。
* Redis 逐页 SCAN，限定前缀、站点标识、主站及移动站 Host，按影片 ID 和别名定位数据与详情、播放、下载页。保留未命中影片详情及采集断点。域名替换和回滚不触发 `bb`。
* 回滚按逆序核对现值，跳过已还原记录。人工修改或后来补线导致受影响字段与审计不符时记冲突，保留现值。不能跨任务回滚校对或热榜。需要撤销时先停调度，依次执行预演和实退。

```bash
read -r -p '输入正式替换批号 ' batch
"$D" --rollback="$batch" --dry-run
# 核对冲突后再执行下一行
"$D" --rollback="$batch"
```

## 4. 验证四站网络和电影绑定

```bash
"$C" --check-sources
```

检查各 `sources.<cjflag>` 的 `ok`、`host`、`elapsed_ms`、`attempts`、`network_failures`、`total`、`movie_bindings`。仅读近 24 小时第一页，`total` 是上游所有分类更新量，`movie_bindings` 是上游分类 ID 到本地启用电影分类 ID 的映射。同步核对播放器状态。默认以“电影”为根分类，可与长尾任务共用 `LONGTAIL_MOVIE_TYPE_ID`。零更新可以正常返回，持续为零要排查。错误页、异常分页和缺少本站有效播放组的非空页会重试。主站失败但备用成功时仍显示失败明细。

| 站点和播放器 | 首选采集接口 | 公告和备用说明 |
| --- | --- | --- |
| 暴风 `baofengzy` · `bfzym3u8` | [pbs.bfzyapi.com](https://pbs.bfzyapi.com/api.php/provide/vod/at/json/) | [macrep](https://bfzy.tv/index.php/macrep.html) 备用 `bfzy3.tv`。[采集帮助](https://bfzy.tv/index.php/help.html?home=) |
| 非凡 `feifanzy` · `ffm3u8` | [cj.ffzyapi.com](http://cj.ffzyapi.com/api.php/provide/vod/from/ffm3u8/at/json/) | [播放](https://liuyan.ffzy3.tv/tihuan.txt)、[图片](https://liuyan.ffzy3.tv/pic1.txt)，仅这两个 TXT 允许最多两次同站 HTTPS 跳转。[采集帮助](https://cj.ffzyapi.com/help/) |
| 量子 `lzizy` · `lzm3u8` | [cj.lziapi.com](https://cj.lziapi.com/api.php/provide/vod/from/lzm3u8/at/json/) | [macrep](https://cj.lziapi.com/index.php/macrep.html) 备用 `lzzyapi.com`。[采集帮助](https://cj.lziapi.com/index.php/help.html) |
| 光速 `guangsuzy` · `gsm3u8` | [api.guangsuapi.com](https://api.guangsuapi.com/api.php/provide/vod/from/gsm3u8/at/json/) | [帮助](https://www.guangsuzy.com/help)，暂无独立公告页，按需使用 `--rules-file` |

网络不通时只调整站外 `collect.env`，使用可信代理、有效证书和核实过的备用主机。重新执行探测，无需改线上 PHP。

* `COLLECT_PROXY` 为公告和采集共用默认值。`COLLECT_BAOFENGZY_PROXY`、`COLLECT_FEIFANZY_PROXY`、`COLLECT_LZIZY_PROXY`、`COLLECT_GUANGSUZY_PROXY` 单站覆盖，显式空串强制直连。模板默认直连，光速单独置空，其他三站可按需使用 HTTP(S) 或 SOCKS5(H) 代理。
* 模板设置 `COLLECT_IP_VERSION=4`（也支持 6、auto），连接 7 秒、单次总超时 18 秒、`COLLECT_RETRIES=2`。均支持加站名覆盖。每页最多尝试 `max(主备地址数, 1+重试数)` 次，按 1、2、4、8、16 秒退避。备用成功后本轮后续页优先复用。`COLLECT_<大写站名>_FALLBACKS` 最多五个逗号分隔的采集基址，保留原路径，禁止 HTTPS 降级。非凡首选接口按上游清单使用 HTTP，传输完整性受网络环境影响。
* 两个包装脚本对同一 `collect.env` 只读加 `flock -n`，并与元数据工具共用数据库锁，冲突时本轮退出。检查校对、热榜和长尾词时段，避开长时间补采。

## 5. 首次补齐最近七天

```bash
"$C" --hours=168 --source=baofengzy,feifanzy,lzizy
"$C" --hours=24 --source=guangsuzy
```

也可用 `"$C" --hours=168` 执行四站七天补采。默认 24 小时，可选 1–720 小时。逐站翻页，单站失败会继续下一站，结束后汇总并非零退出。按 `stage`、`failed_page` 和 `error` 定位，重跑失败站与原时间窗，必要时为流逝时间加余量。检查新增 `inserted`、更新 `updated`、跳过 `skipped`、未绑定 `unbound`、无效 `invalid`、外链回退 `poster_fallback`。`changes` 按本轮实际变更的影片 ID 去重。**补采没有域名批次回滚**，恢复需使用上线前数据库备份。

* 入库覆盖各站已绑定且启用的全部视频分类。按原查重、锁定、`uprule` 和播放器配置补线，保留 `f006f0a` 的评分、人气与人工校对保护。CLI 关闭逐条第三方自动打标签。`pic=1` 时仅对可信图床做限时 HTTPS 直连本地化，不走代理。图床连续失败 3 次后本轮保留外链。`COLLECT_IMAGE_HOSTS` 可覆盖图床白名单。
* 采集变动后除定向清影片键，还清本站聚合页及不含影片 ID 的列表摘要键。静态首页沿用 `bb`，以合法 UA 和 `www.zglzh.com:443:127.0.0.1` 回环，校验证书及首页落盘时间。确认 `refresh_pending=false`，静态模式有变动时还应为 `index_rebuilt=true`。若刷新失败，修复 Redis、WAF、证书、`bb` 或文件权限后，用原任务的 `"$C" --refresh-only` 或 `"$D" --refresh-only` 补偿。后续同类正式轮次也会重试。
* 下列只读 SQL 可在补采前后各跑一次，按实际表前缀、电影根 ID 调整。保存初次查询的影片 ID 再逐片比对，避免新增电影改变分母。`h=168` 指上游近七天发生更新的数据，未更新、版本不同或上游没有的影片可能仍只有一路。

```sql
SELECT vod_id, vod_name, vod_play_from
FROM mac_vod
WHERE (type_id_1=1 OR type_id=1) AND vod_time_add>=UNIX_TIMESTAMP()-7*86400
  AND vod_play_from='gsm3u8'
ORDER BY vod_id;
```

## 6. 接管 Crontab、观察与撤销

确认四站探测、补采和首页均正常后执行。停掉旧外部采集请求，不要同时按名称触发同一站。安装器备份**当前任务用户**的 Crontab，仅替换带 `zglzh-sources` 标记的区段。发现残缺标记会停止。时间按服务器本地时区。

```bash
cd /www/wwwroot/www.zglzh.com
bash scripts/deploy/install-collect.sh --enable-cron
crontab -l
test -f runtime/collect-sources.cli
```

[调度模板](../scripts/deploy/collect.crontab) 每小时第 12 分回看 3 小时，每周一 03:47 回看 168 小时，每天 05:49 只读巡检公告。与长尾词的 `35 */6 * * *` 分开。若现有任务冲突，在任务用户的 Crontab 调整时间，再次启用会恢复模板。接管标记存在时，未指定 `name` 的访客轮询跳过四站视频任务，保留 `bb`、其他来源、非视频及按名称触发。清空整个 `runtime` 后须复核标记。

```bash
tail -n 2 "$P/collect.log" "$P/collect-week.log" "$P/domain-check.log"
stat /www/wwwroot/www.zglzh.com/index.html
```

日志在首次执行后产生，按需轮转。让宝塔或现有监控接收 stderr 并检查退出码。`0` 为完成，`1` 为任务或单站失败，`2` 为替换或回滚冲突，`3` 为巡检时公告降级。`--check-only` 不写入，监控 `changes>0` 时按第 2、3 节审核并执行增量。采集批次在站外 `<batch_id>.collect.json`。撤销接管时执行下列命令，恢复原被动轮询，保留环境、审计和其他任务。

```bash
cd /www/wwwroot/www.zglzh.com
bash scripts/deploy/install-collect.sh --disable-cron
crontab -l
```
