#!/usr/bin/env bash
# 上线后发现改坏了，退回去（20261216）。在服务器项目根目录跑，要 root。
#
#   bash scripts/rollback.sh                    看最近 10 次上线记录（每次都有上线前的代码版本和数据库备份）
#   bash scripts/rollback.sh code <版本号>      把代码退回到那个版本并重启 PHP（数据库不动）
#   bash scripts/rollback.sh db <备份文件> --yes 把数据库换回那份备份（会先把现在的库另存一份）
#
# 一般只需要退代码。只有新代码把数据写坏了才需要退数据库 —— 退数据库会丢掉那之后录的所有单子，
# 先问清楚这段时间有没有人录过单。
#
# 🔴 退完代码后，仓库里那次改坏的提交还在：下次有人 bash deploy.sh 又会把它带回来。
#    所以退完要马上在仓库里把那次提交撤掉（git revert）再推上去。
set -euo pipefail

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$PROJECT_DIR"
BK_DIR="${XX_BACKUP_DIR:-/www/xingxuan-db-backup}"
DB_FILE="${XX_DB_PATH:-$PROJECT_DIR/backend/data/xingxuan.db}"
AS_WWW=""; id www >/dev/null 2>&1 && [ "$(id -u)" = "0" ] && AS_WWW="sudo -u www"

restart_php() {
    [ -n "${XX_NO_RESTART:-}" ] && return 0   # 测试时不碰正式的 PHP
    for svc in php-fpm php-fpm-84 php-fpm-83 php-fpm-82 php-fpm-81 php-fpm-80 php-fpm-74; do
        if systemctl restart "$svc" 2>/dev/null || /etc/init.d/"$svc" restart >/dev/null 2>&1; then echo "  ✓ $svc 已重启"; return; fi
    done
    echo "  ⚠ 没找到 php-fpm 服务，请在宝塔面板手动重启 PHP"
}

case "${1:-list}" in
list)
    echo "最近 10 次上线（上线前版本 -> 上线后版本）："
    tail -10 "$BK_DIR/deploy_history.log" 2>/dev/null || echo "  还没有记录"
    echo; echo "现在线上的代码版本：$(git rev-parse --short HEAD)"
    ;;
code)
    REV="${2:?用法：bash scripts/rollback.sh code <版本号>}"
    git cat-file -e "$REV^{commit}" 2>/dev/null || { echo "✗ 没有这个版本：$REV"; exit 1; }
    NOW="$(git rev-parse --short HEAD)"
    # 用 --keep 不用 --hard：服务器上有直接覆盖在代码目录里的上传文件（storage/brand 下的二维码、logo），
    # --hard 会把它们冲回仓库里的旧图。--keep 只动两个版本之间有差别的文件，本地改动原样保留；
    # 万一要动的文件正好被本地改过，它会直接报错不执行，不会弄坏东西。
    git reset -q --keep "$REV" || { echo "✗ 没退成：有本地改过的文件和这次回退冲突，什么都没动。把上面的报错发给老板"; exit 1; }
    chown -R www:www backend/data backend/storage 2>/dev/null || true
    restart_php
    echo "[$(date '+%F %T')] 回退代码 $NOW -> $(git rev-parse --short HEAD) | 来自: $(echo "${SSH_CLIENT:-本机}" | cut -d" " -f1)" >> "$BK_DIR/deploy_history.log" 2>/dev/null || true
    echo "✓ 代码已从 $NOW 退回到 $(git rev-parse --short HEAD)。数据库没动。"
    echo "🔴 记得马上在仓库里撤掉改坏的提交（git revert）并推送，否则下次上线又会带回来。"
    ;;
db)
    FILE="${2:?用法：bash scripts/rollback.sh db <备份文件> --yes}"
    [ -f "$FILE" ] || { echo "✗ 找不到备份文件：$FILE"; exit 1; }
    [ "${3:-}" = "--yes" ] || { echo "这会把数据库换回 $FILE，那之后录的单子都会丢。确认要做就在最后加 --yes"; exit 1; }
    TMP="$BK_DIR/.restore-$$.db"
    $AS_WWW sh -c "gunzip -c '$FILE' > '$TMP'"
    [ "$($AS_WWW sqlite3 "$TMP" 'PRAGMA integrity_check;' | head -1)" = "ok" ] || { echo "✗ 这份备份是坏的，没有动数据库"; rm -f "$TMP"; exit 1; }
    KEEP="$BK_DIR/before-restore-$(date +%Y%m%d-%H%M%S).db.gz"
    $AS_WWW sqlite3 "$DB_FILE" ".timeout 20000" ".backup '$BK_DIR/.cur-$$.db'"
    $AS_WWW sh -c "gzip -c '$BK_DIR/.cur-$$.db' > '$KEEP' && chmod 600 '$KEEP'"; rm -f "$BK_DIR/.cur-$$.db"
    $AS_WWW sqlite3 "$DB_FILE" ".timeout 20000" ".restore '$TMP'"
    rm -f "$TMP"
    restart_php
    echo "[$(date '+%F %T')] 回退数据库 <- $FILE（回退前的库存为 $KEEP） | 来自: $(echo "${SSH_CLIENT:-本机}" | cut -d" " -f1)" >> "$BK_DIR/deploy_history.log" 2>/dev/null || true
    echo "✓ 数据库已换回 $FILE"
    echo "  回退前的库另存在：$KEEP（退错了可以用它再退回来）"
    ;;
*)
    sed -n 2,12p "${BASH_SOURCE[0]}"
    ;;
esac
