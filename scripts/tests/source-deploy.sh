#!/usr/bin/env bash
# 只在空的临时目录内操作，绝不运行真实 crontab 或正式 PHP。
set -euo pipefail
cd "$(dirname "$0")/../.."
export sandbox
sandbox=$(mktemp -d)
[[ -d $sandbox && $sandbox == /* && $sandbox != / ]]
trap 'rm -f -- "$sandbox"/{bin/*,private/*,site/scripts/deploy/*,cron,stub.err}; rmdir "$sandbox"/{bin,private,site/scripts/deploy,site/scripts,site/runtime,site} "$sandbox"' EXIT
mkdir -p "$sandbox"/{bin,site/scripts/deploy,site/runtime}
for path in scripts/deploy/{install-collect.sh,run-collect-sources.sh,run-replace-domains.sh,collect.env.example,collect.crontab}; do
    bash -n "$path"
    sed -e "s|/www/wwwroot/www.zglzh.com|$sandbox/site|g" -e "s|/www/private/zglzh|$sandbox/private|g" \
        -e "s|/www/server/php/74/bin/php|$sandbox/bin/php|g" "$path" >"$sandbox/site/$path"
done
cat >"$sandbox/bin/crontab" <<'SH'
#!/usr/bin/env bash
if [[ $1 == -l ]]; then cat "$sandbox/cron"; else cp "$1" "$sandbox/cron"; fi
SH
cat >"$sandbox/bin/flock" <<'SH'
#!/usr/bin/env bash
[[ $* == '-n 9' && -z ${SIMULATE_LOCK:-} ]]
SH
cat >"$sandbox/bin/php" <<'SH'
#!/usr/bin/env bash
echo "$COLLECT_IP_VERSION $*"
exit "${SIMULATE_RC:-0}"
SH
if [[ $OSTYPE == msys* ]]; then
    # Git Bash 的 install 无法设置 Unix 权限，Windows 只验证复制和目录逻辑。
    cat >"$sandbox/bin/install" <<'SH'
#!/usr/bin/env bash
if [[ $1 == -d ]]; then mkdir -p "$4"; else shift 2; cp "$@"; fi
SH
fi
chmod +x "$sandbox"/bin/*
export PATH="$sandbox/bin:$PATH"
[[ $(command -v crontab) == "$sandbox/bin/crontab" ]]
job="$sandbox/site/scripts/deploy/install-collect.sh"
marker="$sandbox/site/runtime/collect-sources.cli"
echo '35 */6 * * * keep-other-job' >"$sandbox/cron"
bash "$job"
echo 'export COLLECT_IP_VERSION=auto' >>"$sandbox/private/collect.env"
bash "$job"
[[ ! -e $marker && $(wc -l <"$sandbox/cron") -eq 1 ]]
[[ $("$sandbox/private/run-collect-sources.sh" --hours=168) == 'auto scripts/sync-vod-collect.php --hours=168' ]]
[[ $("$sandbox/private/run-replace-domains.sh" --dry-run) == 'auto scripts/replace-source-domains.php --dry-run' ]]
if SIMULATE_LOCK=busy "$sandbox/private/run-collect-sources.sh" 2>"$sandbox/stub.err"; then exit 1; fi
grep -q 'sources_lock_failed' "$sandbox/stub.err"
SIMULATE_RC=2 "$sandbox/private/run-replace-domains.sh" 2>"$sandbox/stub.err" && exit 1 || [[ $? == 2 ]]
grep -q '"alert":true' "$sandbox/stub.err"
bash "$job" --enable-cron
bash "$job" --enable-cron
[[ -e $marker && $(wc -l <"$sandbox/cron") -eq 6 ]]
bash "$job" --disable-cron
[[ ! -e $marker && $(cat "$sandbox/cron") == '35 */6 * * * keep-other-job' ]]
echo '# BEGIN zglzh-sources' >>"$sandbox/cron"
if bash "$job" --enable-cron; then exit 1; fi
[[ ! -e $marker && $(wc -l <"$sandbox/cron") -eq 2 ]]
echo '站外安装、互斥、报警、接管与撤销通过'
