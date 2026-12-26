#!/usr/bin/env bash
set -euo pipefail
umask 077
private=/www/private/zglzh
exec 9<"$private/collect.env"
if ! flock -n 9; then
    echo '{"job":"domains","errors":1,"error":"sources_lock_failed"}' >&2
    exit 1
fi
cd /www/wwwroot/www.zglzh.com
source "$private/collect.env"
/www/server/php/74/bin/php scripts/replace-source-domains.php "$@" || {
    rc=$?
    echo "{\"job\":\"domains\",\"alert\":true,\"exit_code\":$rc}" >&2
    exit "$rc"
}
