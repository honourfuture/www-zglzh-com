#!/usr/bin/env bash
set -euo pipefail
umask 077
private=/www/private/zglzh
# 只读打开同一站外文件，两种任务互斥，检查模式不创建锁文件。
exec 9<"$private/collect.env"
if ! flock -n 9; then
    echo '{"job":"collect","errors":1,"error":"sources_lock_failed"}' >&2
    exit 1
fi
cd /www/wwwroot/www.zglzh.com
source "$private/collect.env"
/www/server/php/74/bin/php scripts/sync-vod-collect.php "$@" || {
    rc=$?
    echo "{\"job\":\"collect\",\"alert\":true,\"exit_code\":$rc}" >&2
    exit "$rc"
}
