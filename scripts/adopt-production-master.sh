#!/usr/bin/env bash
# One-time adoption of the reviewed December 2026 production snapshot.
set -eu

fail() { echo "$*" >&2; exit 1; }
cd "$(git rev-parse --show-toplevel)"
git_dir=$(cd "$(git rev-parse --git-dir)" && pwd)
base=1caa8b47882a2a3e68cb1a3aefe513da730b747b
release=253b0f5553fab7978cf7295b81cb9d83b46f0e39
target=$(git rev-parse --verify 'refs/remotes/origin/master^{commit}')
git merge-base --is-ancestor "$release" "$target" || fail 'origin/master 不包含已审核的合并。'
changes=$(git diff --no-renames --name-only "$release" "$target")
while IFS= read -r path; do
    case "$path" in
        ''|docs/CHANGELOG.md|scripts/adopt-production-master.sh) ;;
        *) fail "origin/master 含有本次部署范围以外的改动：$path" ;;
    esac
done <<< "$changes"
current=$(git symbolic-ref -q HEAD) || fail '当前不是本地分支。'
if [ "$current" = refs/heads/master ]; then
    head=$(git rev-parse HEAD)
    [ "$head" = "$target" ] || [ "$head" = "$release" ] || fail '本地 master 不在已审核的提交上。'
    git merge --ff-only "$target"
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
    static/js/playerconfig.js static/js/tj.js template/conch/asset/admin/conchvip.php
)
tmp=$(mktemp -d "$git_dir/adopt-master.XXXXXXXX")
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

# The real index now records master, including the installer tracked there.
# This final index-only operation keeps the site's installer absent.
git read-tree "$target"
index_changed=1
git symbolic-ref HEAD refs/heads/master
git branch --set-upstream-to=origin/master master
echo "线上已切换到 master $(git rev-parse --short HEAD)"
