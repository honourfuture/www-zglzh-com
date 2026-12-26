#!/usr/bin/env bash
# 用原站点任务用户执行。首次只装站外文件，通过实测后再接管四站。
set -euo pipefail
umask 077
cd /www/wwwroot/www.zglzh.com
private=/www/private/zglzh
if (( $# == 0 )); then
    command -v flock >/dev/null
    test -x /www/server/php/74/bin/php
    test -d "$private" || install -d -m 700 "$private"
    install -m 700 scripts/deploy/run-{collect-sources,replace-domains}.sh "$private/"
    if [[ ! -e "$private/collect.env" ]]; then
        install -m 600 scripts/deploy/collect.env.example "$private/collect.env"
    fi
    bash -n "$private/collect.env"
    echo "已安装站外脚本，保留既有配置和调度。"
    exit 0
fi
if [[ $# != 1 || ( $1 != --enable-cron && $1 != --disable-cron ) ]]; then
    echo "用法: bash scripts/deploy/install-collect.sh [--enable-cron | --disable-cron]" >&2
    exit 1
fi
test -x "$private/run-collect-sources.sh"
test -x "$private/run-replace-domains.sh"
test -r "$private/collect.env"
test -w runtime
command -v crontab >/dev/null
export LC_ALL=C
backup=$(mktemp "$private/crontab-backup.XXXXXXXX")
next=$(mktemp "$private/crontab-new.XXXXXXXX")
trap 'rm -f -- "$next" "$next.err"' EXIT
if ! crontab -l >"$backup" 2>"$next.err"; then
    if ! grep -q '^no crontab for ' "$next.err"; then
        cat "$next.err" >&2
        exit 1
    fi
fi
# 保留其它任务。标记残缺或出现重复区段时停止，避免截断用户原有的 crontab。
awk '
    /^# BEGIN zglzh-sources$/ { if (seen++) exit 1; inside=1; next }
    /^# END zglzh-sources$/ { if (!inside) exit 1; inside=0; next }
    !inside { print }
    END { if (inside) exit 1 }
' "$backup" >"$next"
if [[ $1 == --enable-cron ]]; then
    cat scripts/deploy/collect.crontab >>"$next"
fi
crontab "$next"
echo "原 crontab 备份 $backup"
if [[ $1 == --enable-cron ]]; then
    touch runtime/collect-sources.cli
else
    rm -f -- runtime/collect-sources.cli
fi
