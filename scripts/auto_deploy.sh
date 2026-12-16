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
NEW="$(git rev-parse --short origin/main 2>/dev/null)" || exit 0
OLD="$(git rev-parse --short HEAD)"
[ "$NEW" = "$OLD" ] && exit 0
# 服务器上的版本比仓库新 / 分叉了（比如刚用 rollback.sh 退过代码）：不自动动它，等人处理
git merge-base --is-ancestor HEAD origin/main 2>/dev/null || {
    [ "$(cat "$FAILED" 2>/dev/null)" = "$NEW" ] || echo "[$(date '+%F %T')] 跳过 $NEW：线上版本 $OLD 不是它的上一版（刚回退过？），不自动上线" >> "$LOG"
    echo "$NEW" > "$FAILED"; exit 0; }
[ "$(cat "$FAILED" 2>/dev/null)" = "$NEW" ] && exit 0

echo "[$(date '+%F %T')] 发现新版本 $OLD -> $NEW（$(git log --format='%an: %s' -1 origin/main | cut -c1-80)），开始上线" >> "$LOG"
if bash deploy.sh > "$BK_DIR/.auto_deploy_last.out" 2>&1; then
    rm -f "$FAILED"
    echo "[$(date '+%F %T')] ✓ 已上线 $(git rev-parse --short HEAD)" >> "$LOG"
else
    echo "$NEW" > "$FAILED"
    echo "[$(date '+%F %T')] ✗ $NEW 上线失败，线上仍是 $(git rev-parse --short HEAD)。原因：" >> "$LOG"
    grep -E '✗|error|Error|fatal' "$BK_DIR/.auto_deploy_last.out" | head -5 | sed 's/^/    /' >> "$LOG"
fi
