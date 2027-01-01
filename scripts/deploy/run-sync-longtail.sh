#!/usr/bin/env bash
# 复制到 /www/private/zglzh/，按站点任务用户安装。在 longtail.env 启用 MOVIES 增量。
set -euo pipefail
umask 077
private=/www/private/zglzh
preview=0
for arg in "$@"; do
    if [[ $arg == --dry-run || $arg == --help ]]; then
        preview=1
    fi
done
if (( !preview )); then
    exec >>"$private/sync-longtail.log" 2>&1
fi

# 只读锁定已安装的脚本，预览不创建锁文件、不写日志。
exec 9<"$private/run-sync-longtail.sh"
if ! flock -n 9; then
    echo '{"errors":1,"error":"longtail_lock_failed"}' >&2
    exit 1
fi
cd /www/wwwroot/www.zglzh.com
source "$private/longtail.env"
exec /www/server/php/74/bin/php scripts/sync-movie-longtail.php "$@"
