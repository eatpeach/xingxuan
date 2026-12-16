#!/usr/bin/env bash
# 自动上线（20261216）：代码推到 GitHub 的 main，服务器一分钟内自己上线。
#
# 为什么：现在有第二位成员用自己的 Claude 改系统。让每个人都拿服务器 root 权限既麻烦又危险，
#         改成「只要能往仓库推代码，就能上线」，服务器权限不用再发给任何人。
# 怎么跑：root 的 crontab 每分钟一次
#   * * * * * cd /www/wwwroot/www.xingxuan.cc && bash scripts/auto_deploy.sh
# 做什么：看 GitHub 上有没有新提交 → 有就跑 deploy.sh（它自己会先跑测试、备份数据库、记上线历史）。
# 某个版本上线失败（比如测试没过）：记下来不再反复重试，等下一次新提交。日志在备份目录的 auto_deploy.log。
# 停用：把 crontab 里那一行删掉即可，手动 bash deploy.sh 照常能用。
set -uo pipefail

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$PROJECT_DIR"
BK_DIR="${XX_BACKUP_DIR:-/www/xingxuan-db-backup}"
LOG="$BK_DIR/auto_deploy.log"
FAILED="$BK_DIR/.auto_deploy_failed_rev"

# 同一时间只跑一个（上一次还没跑完就跳过）
exec 9>"/tmp/xingxuan-auto-deploy.lock"
flock -n 9 || exit 0

git fetch -q origin 2>/dev/null || exit 0          # GitHub 偶尔连不上，下一分钟再试

# ---- 受信任成员的改动（20261216）----
# 老板记不得仓库所在 GitHub 账号的网页登录方式，没法在网页上把同事加成协作者。
# 变通：同事把仓库 fork 到自己账号，改完推到自己 fork 的 main；服务器每分钟来看一眼，
# 只要他的 main 是「在我们最新 main 的基础上往前加了提交」（能直接接上、没有分叉），就替他推进正式仓库，
# 接着走下面正常的自动上线（先测试、先备份）。分叉了（他没先同步最新代码）就不动，记日志等他同步后再推。
# 信任名单不在仓库里（公开仓库不写人名）：备份目录下的 trusted_forks.txt，一行一个 fork 地址，# 开头是注释。
# 取消某人的权限：删掉他那一行。
TRUSTED="$BK_DIR/trusted_forks.txt"
if [ -f "$TRUSTED" ]; then
    while IFS= read -r url; do
        url="$(echo "$url" | sed 's/#.*//' | tr -d '[:space:]')"
        [ -n "$url" ] || continue
        echo "$url" | grep -Eq '^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(\.git)?$' || continue
        git fetch -q "$url" main 2>/dev/null || continue
        THEIRS="$(git rev-parse FETCH_HEAD 2>/dev/null)" || continue
        git merge-base --is-ancestor "$THEIRS" origin/main 2>/dev/null && continue      # 没有新东西
        SEEN="$BK_DIR/.fork_seen_$(echo "$url" | md5sum | cut -c1-12)"
        if git merge-base --is-ancestor origin/main "$THEIRS" 2>/dev/null; then
            if git push -q origin "$THEIRS:refs/heads/main" 2>/dev/null; then
                echo "[$(date '+%F %T')] 收下 $url 的改动 $(git rev-parse --short "$THEIRS")（$(git log --format='%an: %s' -1 "$THEIRS" | cut -c1-80)）" >> "$LOG"
                git fetch -q origin 2>/dev/null || true
            fi
        elif [ "$(cat "$SEEN" 2>/dev/null)" != "$THEIRS" ]; then
            echo "[$(date '+%F %T')] 没收 $url 的 $(git rev-parse --short "$THEIRS")：它不是在最新代码上改的（要先同步上游 main 再推）" >> "$LOG"
            echo "$THEIRS" > "$SEEN"
        fi
    done < "$TRUSTED"
fi
NEW="$(git rev-parse --short origin/main 2>/dev/null)" || exit 0
OLD="$(git rev-parse --short HEAD)"
[ "$NEW" = "$OLD" ] && exit 0
# 服务器上的版本比仓库新 / 分叉了（比如刚用 rollback.sh 退过代码）：不自动动它，等人处理
git merge-base --is-ancestor HEAD origin/main 2>/dev/null || {
    [ "$(cat "$FAILED" 2>/dev/null)" = "$NEW" ] || echo "[$(date '+%F %T')] 跳过 $NEW：线上版本 $OLD 不是它的上一版（刚回退过？），不自动上线" >> "$LOG"
    echo "$NEW" > "$FAILED"; exit 0; }
[ "$(cat "$FAILED" 2>/dev/null)" = "$NEW" ] && exit 0

echo "[$(date '+%F %T')] 发现新版本 $OLD -> $NEW（$(git log --format='%an: %s' -1 origin/main | cut -c1-80)），开始上线" >> "$LOG"
# 9>&- ：别把锁文件的句柄传给 deploy.sh。它会重启 PHP-FPM / nginx，这些常驻进程一旦继承了句柄，
# 锁就永远不放，之后每分钟的检查都会以为「上一次还没跑完」而跳过（20261216 第一次上线后就卡在这）
if bash deploy.sh 9>&- > "$BK_DIR/.auto_deploy_last.out" 2>&1; then
    rm -f "$FAILED"
    echo "[$(date '+%F %T')] ✓ 已上线 $(git rev-parse --short HEAD)" >> "$LOG"
else
    echo "$NEW" > "$FAILED"
    echo "[$(date '+%F %T')] ✗ $NEW 上线失败，线上仍是 $(git rev-parse --short HEAD)。原因：" >> "$LOG"
    grep -E '✗|error|Error|fatal' "$BK_DIR/.auto_deploy_last.out" | head -5 | sed 's/^/    /' >> "$LOG"
fi
# 自检记录：20261216 连续两次自动上线验证通过（第 2 次）
