#!/usr/bin/env bash
# Adopt the reviewed December 2026 snapshot or fast-forward an adopted site.
set -eu

fail() { echo "$*" >&2; exit 1; }
cd "$(git rev-parse --show-toplevel)"
git_dir=$(cd "$(git rev-parse --git-dir)" && pwd)
lock="$git_dir/adopt-master.lock"
mkdir "$lock" || fail '部署正在执行或上次部署意外中断，请核对后重试。'
trap 'rmdir "$lock"' EXIT
base=1caa8b47882a2a3e68cb1a3aefe513da730b747b
first_merge=253b0f5553fab7978cf7295b81cb9d83b46f0e39
bootstrap=0cf6ace953c35db898dc3cc6f112361218f57a43
target=$(git rev-parse --verify 'refs/remotes/origin/master^{commit}')
git merge-base --is-ancestor "$bootstrap" "$target" || fail 'origin/master 不包含已审核的部署基准。'
if git cat-file -e "$target:admin.php" 2>/dev/null; then fail '发布版本仍含默认后台入口 admin.php。'; fi
git cat-file -e "$target:zglzh-backend.php" || fail '发布版本缺少站点后台入口。'
check_backend() {
    [ -f zglzh-backend.php ] || fail '请检查站点后台入口 zglzh-backend.php。'
    # Git removes the tracked default entry. Never overwrite an operator's local copy.
    if [ -e admin.php ] || [ -L admin.php ]; then
        fail '请核对并删除线上残留的 admin.php，同时删除宝塔中指向后台的 admin.php 重写。'
    fi
    echo '请确认宝塔伪静态已移除 admin.php 到 zglzh-backend.php 的重写，并禁止访问内部文件。'
}
current=$(git symbolic-ref -q HEAD) || fail '当前不是本地分支。'
head=$(git rev-parse HEAD)
git diff --cached --quiet HEAD -- || fail '暂存区有修改，请先核对。'
if [ "$current" = refs/heads/master ]; then
    git merge-base --is-ancestor "$first_merge" "$head" && git merge-base --is-ancestor "$head" "$target" ||
        fail '本地 master 不在可快进的部署历史上。'
else
    [ "$current" = refs/heads/online-compare-20261202 ] && [ "$head" = "$base" ] ||
        fail '当前分支或提交与已审核的线上快照不符。'
    if git show-ref --verify --quiet refs/heads/master; then
        fail '本地 master 已存在，请先核对其提交。'
    fi
fi

database=application/database.php
private=application/database.local.php
old_database=174136cae78171798bd1160920126c037df26456
reviewed_loader=e5e48984fe1811afe4ded7fce70877636437e1e9
migrate=0
if [ "$(git rev-parse "$head:$database")" != "$(git rev-parse "$target:$database")" ]; then
    [ "$(git rev-parse "$head:$database")" = "$old_database" ] &&
        [ "$(git rev-parse "$target:$database")" = "$reviewed_loader" ] ||
        fail '数据库加载器有未经审核的变更。'
    migrate=1
fi
if git cat-file -e "$target:$private" 2>/dev/null; then fail '发布版本包含站点私有数据库配置。'; fi
protected=(
    index.html wap_index.html map.html install.php
    application/database.php application/extra/bind.php application/extra/cjfaves.php
    application/extra/cjuser.php application/extra/conchvip.php application/extra/domain.php
    application/extra/maccms.php application/extra/timming.php application/extra/vodplayer.php
    static/js/playerconfig.js static/js/tj.js template/conch/asset/admin/conchvip.php
)
tmp=$(mktemp -d "$git_dir/adopt-master.XXXXXXXX")
trap 'rm -rf -- "$tmp"; rmdir "$lock"' EXIT
check_new_paths() {
    local path parent
    git diff --no-renames --name-only -z --diff-filter=A "$1" "$2" > "$tmp/added"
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
}
# Refuse any changed production-owned entry after the audited bootstrap.
# --no-renames checks both the source and destination of a rename.
guard_from=$bootstrap
if [ "$current" = refs/heads/master ]; then guard_from=$head; fi
git diff --no-renames --name-only -z "$guard_from" "$target" > "$tmp/changed"
while IFS= read -r -d '' path; do
    if [ "$migrate" -eq 1 ] && [ "$path" = "$database" ]; then continue; fi
    case "$path" in
        application/database.local.php|application/database.local.php/*)
            fail '提交改动涉及站点私有数据库配置。' ;;
        runtime|runtime/*|upload|upload/*|.well-known|.well-known/*|application/data/backup|application/data/backup/*|backup|backup/*|backups|backups/*|*.tar.gz)
            fail "提交改动涉及线上数据：$path" ;;
    esac
    for item in "${protected[@]}"; do
        case "$path" in
            "$item"|"$item"/*) fail "提交改动涉及线上专用文件：$path" ;;
        esac
    done
done < "$tmp/changed"
if [ "$current" = refs/heads/master ] && [ "$migrate" -eq 0 ]; then
    check_new_paths "$head" "$target"
    git -c core.fileMode=false merge --ff-only "$target"
    git branch --set-upstream-to=origin/master master
    check_backend
    echo "master 已部署 $(git rev-parse --short HEAD)"
    exit 0
fi
# Keep both deployment paths on the protected-tree path for the single
# reviewed database migration. The real database file never enters an index.
start=$head
new_ref=0
db_tmp=
applied=0
index_changed=0
cleanup() {
    rc=$?
    trap - EXIT
    if [ "$rc" -ne 0 ] && [ "$(git rev-parse HEAD)" = "$start" ]; then
        if [ -n "$db_tmp" ] && [ -f "$db_tmp/previous.php" ] &&
                [ ! -e "$db_tmp/loader.php" ]; then
            mv -fT -- "$db_tmp/previous.php" "$database" ||
                echo '数据库配置回退失败，完整原件仍保存在私有配置文件中。' >&2
        fi
        if [ "$applied" -eq 1 ]; then
            GIT_INDEX_FILE="$tmp/deploy-index" git -c core.fileMode=false update-index -q --refresh || true
            GIT_INDEX_FILE="$tmp/deploy-index" git -c core.fileMode=false read-tree -m -u "$deploy_tree" "$start" ||
                echo '工作区回退失败，请保留现场并核对 git status。' >&2
        fi
        if [ "$index_changed" -eq 1 ]; then git read-tree "$start"; fi
        if [ "$new_ref" -eq 1 ]; then git update-ref -d refs/heads/master "$target"; fi
    fi
    if [ -n "$db_tmp" ]; then rm -rf -- "$db_tmp"; fi
    rmdir "$lock"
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
git reset -q "$start" -- "${protected[@]}"
deploy_tree=$(git write-tree)
unset GIT_INDEX_FILE

check_new_paths "$start" "$deploy_tree"

cp "$git_dir/index" "$tmp/deploy-index"
GIT_INDEX_FILE="$tmp/deploy-index" git -c core.fileMode=false update-index -q --refresh
GIT_INDEX_FILE="$tmp/deploy-index" git -c core.fileMode=false read-tree -n -m -u "$start" "$deploy_tree"
if [ "$migrate" -eq 1 ]; then
    [ ! -L application ] && [ -f "$database" ] && [ ! -L "$database" ] ||
        fail '当前数据库配置不属于可迁移的普通文件。'
    db_tmp=$(mktemp -d application/.deploy-db.XXXXXXXX)
    git cat-file blob "$reviewed_loader" > "$db_tmp/loader.php"
    chmod 644 "$db_tmp/loader.php"
    if cmp -s "$db_tmp/loader.php" "$database"; then
        # A retry can find the reviewed loader already installed.
        [ -f "$private" ] && [ ! -L "$private" ] ||
            fail '已安装加载器，但缺少有效的私有配置。'
    else
        # Refuse to relocate custom loader scripts. Accept the two literal
        # array forms used by the CMS distribution and its installer.
        grep -Eq '^[[:space:]]*return[[:space:]]*(\[|array[[:space:]]*\()' "$database" ||
            fail '旧数据库配置格式需要人工核对。'
        if [ -e "$private" ] || [ -L "$private" ]; then
            [ -f "$private" ] && [ ! -L "$private" ] && cmp -s "$database" "$private" ||
                fail '现有私有配置与当前数据库配置不同，已保留原文件。'
        else
            # Same-directory hard link retains the PHP worker's access and
            # publishes all bytes atomically without overwriting a private file.
            ln -T -- "$database" "$private" || fail '无法保全原配置，请核对私有文件权限。'
        fi
    fi
fi
if [ "$current" != refs/heads/master ]; then
    git update-ref refs/heads/master "$target" ''
    new_ref=1
fi
GIT_INDEX_FILE="$tmp/deploy-index" git -c core.fileMode=false read-tree -m -u "$start" "$deploy_tree"
applied=1

# The real index now records master, including the installer tracked there.
# This final index-only operation keeps the site's installer absent.
git read-tree "$target"
index_changed=1
if [ "$migrate" -eq 1 ] && ! cmp -s "$db_tmp/loader.php" "$database"; then
    cmp -s "$private" "$database" || fail '迁移期间数据库配置发生变化。'
    ln -T -- "$database" "$db_tmp/previous.php"
    mv -fT -- "$db_tmp/loader.php" "$database"
fi
if [ "$current" = refs/heads/master ]; then
    git update-ref refs/heads/master "$target" "$start"
else
    git symbolic-ref HEAD refs/heads/master
fi
git branch --set-upstream-to=origin/master master
check_backend
echo "线上已切换到 master $(git rev-parse --short HEAD)"
