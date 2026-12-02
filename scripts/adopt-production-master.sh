#!/usr/bin/env bash
# One-time adoption of the reviewed December 2026 production snapshot.
set -eu

fail() { echo "$*" >&2; exit 1; }
cd "$(git rev-parse --show-toplevel)"
git_dir=$(cd "$(git rev-parse --git-dir)" && pwd)
base=1caa8b47882a2a3e68cb1a3aefe513da730b747b
target=$(git rev-parse --verify 'refs/remotes/origin/master^{commit}')
[ "$(git rev-parse --verify "$target^2")" = "$base" ] || fail 'origin/master 不是本次审核的合并，请停止部署。'
current=$(git symbolic-ref -q HEAD) || fail '当前不是本地分支。'
if [ "$current" = refs/heads/master ] && [ "$(git rev-parse HEAD)" = "$target" ]; then
    git branch --set-upstream-to=origin/master master
    echo 'master 已部署。'
    exit 0
fi
[ "$current" = refs/heads/online-compare-20261202 ] && [ "$(git rev-parse HEAD)" = "$base" ] ||
    fail '当前分支或提交与已审核的线上快照不符。'
if git show-ref --verify --quiet refs/heads/master; then
    fail '本地 master 已存在，请先核对其提交。'
fi
git diff --cached --quiet HEAD -- || fail '暂存区有修改，请先核对。'

protected=(
    index.html wap_index.html map.html install.php
    application/database.php application/extra/bind.php application/extra/cjfaves.php
    application/extra/cjuser.php application/extra/conchvip.php application/extra/domain.php
    application/extra/maccms.php application/extra/timming.php application/extra/vodplayer.php
    static/js/playerconfig.js template/conch/asset/admin/conchvip.php
)
tmp=$(mktemp -d "$git_dir/adopt-master.XXXXXXXX")
stats_js=static/js/tj.js
# Hard links in the private directory pin the exact inode during inspection
# and chmod/chown. A symlink is linked physically and then rejected.
link_stats_file() {
    if [ -L static ] || [ -L static/js ]; then return 1; fi
    ln -P -- "$stats_js" "$1" &&
        [ ! -L "$1" ] && [ -f "$1" ]
}
restore_stats_permissions() {
    local live_ref="$tmp/current-js" ownership mode
    rm -f -- "$live_ref" || return 1
    link_stats_file "$live_ref" || return 1
    ownership=$(stat -c '%u:%g' -- "$live_ref") || return 1
    if [ "$ownership" != "$stats_owner" ]; then
        chown -- "$stats_owner" "$live_ref" || return 1
    fi
    mode=$(stat -c '%a' -- "$live_ref") || return 1
    if [ "$mode" != "$stats_mode" ]; then chmod -- "$stats_mode" "$live_ref" || return 1; fi
}
new_ref=0
applied=0
index_changed=0
cleanup() {
    rc=$?
    trap - EXIT
    if [ "$rc" -ne 0 ] && [ "$(git symbolic-ref -q HEAD || true)" = "$current" ]; then
        if [ "$applied" -eq 1 ]; then
            GIT_INDEX_FILE="$tmp/deploy-index" git -c core.fileMode=false read-tree -m -u "$deploy_tree" "$base" ||
                echo '工作区回退失败，请保留现场并核对 git status。' >&2
            restore_stats_permissions || echo '统计脚本权限回退失败，请核对文件属主和权限。' >&2
        fi
        if [ "$index_changed" -eq 1 ]; then git read-tree "$base"; fi
        if [ "$new_ref" -eq 1 ]; then git update-ref -d refs/heads/master "$target"; fi
    fi
    rm -rf -- "$tmp"
    exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
link_stats_file "$tmp/original-js" || fail "无法安全读取 $stats_js 的权限，请先核对文件和目录。"
stats_owner=$(stat -c '%u:%g' -- "$tmp/original-js")
stats_mode=$(stat -c '%a' -- "$tmp/original-js")

# Build a tree for the worktree update only. Protected entries match the
# snapshot on both sides, so Git never writes their live contents.
export GIT_INDEX_FILE="$tmp/tree-index"
git read-tree "$target"
git reset -q "$base" -- "${protected[@]}"
deploy_tree=$(git write-tree)
unset GIT_INDEX_FILE

git diff --no-renames --name-only -z --diff-filter=A "$base" "$deploy_tree" > "$tmp/added"
while IFS= read -r -d '' path; do
    if [ -e "$path" ] || [ -L "$path" ]; then fail "线上已有同名文件，请先核对：$path"; fi
    parent=$path
    while [[ "$parent" == */* ]]; do
        parent=${parent%/*}
        if [ -L "$parent" ] || { [ -e "$parent" ] && [ ! -d "$parent" ]; }; then
            fail "上级路径阻碍部署，请先核对：$parent"
        fi
    done
done < "$tmp/added"

cp "$git_dir/index" "$tmp/deploy-index"
GIT_INDEX_FILE="$tmp/deploy-index" git -c core.fileMode=false read-tree -n -m -u "$base" "$deploy_tree"
git update-ref refs/heads/master "$target" ''
new_ref=1
GIT_INDEX_FILE="$tmp/deploy-index" git -c core.fileMode=false read-tree -m -u "$base" "$deploy_tree"
applied=1
restore_stats_permissions || fail "未能恢复 $stats_js 的原属主和权限，正在回退。"

# The real index now records master, including the installer tracked there.
# This final index-only operation keeps the site's installer absent.
git read-tree "$target"
index_changed=1
git symbolic-ref HEAD refs/heads/master
git branch --set-upstream-to=origin/master master
echo "线上已切换到 master $(git rev-parse --short HEAD)"
