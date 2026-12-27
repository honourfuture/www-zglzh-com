#!/usr/bin/env bash
# 安装到 /www/private/zglzh/。默认只读预览，定时任务须显式传 --publish。
set -euo pipefail
umask 077
private=/www/private/zglzh
write=0
for arg in "$@"; do
    case "$arg" in
        --publish|--rollback|--rollback=*|--refresh-only) write=1 ;;
        --dry-run|--help) write=0; break ;;
    esac
done
if (( write )); then
    exec >>"$private/sync-video-tags.log" 2>&1
fi
exec 9<"$private/run-sync-video-tags.sh"
if ! flock -n 9; then
    echo '{"errors":1,"error":"video_tag_lock_failed"}' >&2
    exit 1
fi
cd /www/wwwroot/www.zglzh.com
source "$private/video-tags.env"
exec /www/server/php/74/bin/php scripts/sync-video-tags.php "$@"
