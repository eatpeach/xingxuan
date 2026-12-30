#!/usr/bin/env bash
# 星选建材 一键部署脚本（在服务器项目根目录跑：bash deploy.sh）
# 前端 dist 已经随仓库一起推过来，无需服务器再 npm install / build

set -e

# 整个脚本包在 main() 里：bash 是边读边执行的，git pull 把 deploy.sh 自己换掉时，
# 不包起来会从新文件的半中间接着跑，出什么事都不奇怪。包起来 = 先整个读进内存再执行。
main() {

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$PROJECT_DIR"

echo "[0/6] 上线前自动测试（在临时目录跑新代码，不碰正式库；不通过就不上线）..."
git fetch -q origin
TEST_DIR="$(mktemp -d)"
git archive "$(git rev-parse --abbrev-ref --symbolic-full-name @{u} 2>/dev/null || echo origin/main)" backend | tar -x -C "$TEST_DIR"
mkdir -p "$TEST_DIR/backend/data"
if [ -f "$TEST_DIR/backend/tests/freight_alloc_test.php" ]; then
    php "$TEST_DIR/backend/tests/freight_alloc_test.php" > "$TEST_DIR/t1.log" 2>&1 || { cat "$TEST_DIR/t1.log"; echo "  ✗ 运费分摊测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    php "$TEST_DIR/backend/tests/invoice_flow_test.php" > "$TEST_DIR/t2.log" 2>&1 || { cat "$TEST_DIR/t2.log"; echo "  ✗ 报价 / 开票金额测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    # 分公司隔离（20261217）：可登记税票的账号只读看全公司，别的分公司的数据一律改不了
    if [ -f "$TEST_DIR/backend/tests/branch_read_all_test.php" ]; then
        php "$TEST_DIR/backend/tests/branch_read_all_test.php" > "$TEST_DIR/t3.log" 2>&1 || { cat "$TEST_DIR/t3.log"; echo "  ✗ 分公司隔离测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    fi
    # 成本与毛利核算（20261217）：算得对；客户版接口和客户版 Excel 里查不到成本毛利；只改成本不动售价 / 发票 / 订单金额
    if [ -f "$TEST_DIR/backend/tests/costing_test.php" ]; then
        php "$TEST_DIR/backend/tests/costing_test.php" > "$TEST_DIR/t4.log" 2>&1 || { cat "$TEST_DIR/t4.log"; echo "  ✗ 成本毛利测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    fi
    # 周报（20261218）：周五 20:00 雅加达截止的边界、毛利只算有真实成本的单、销售只看自己的、接口只读
    if [ -f "$TEST_DIR/backend/tests/weekly_report_test.php" ]; then
        php "$TEST_DIR/backend/tests/weekly_report_test.php" > "$TEST_DIR/t5.log" 2>&1 || { cat "$TEST_DIR/t5.log"; echo "  ✗ 周报测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    fi
    # 客户进度页 + 发货跟踪（20261218）：客户链接里查不到成本 / 供应商 / 内部备注；3 公里内不给位置；不碰报价、订单、收款
    if [ -f "$TEST_DIR/backend/tests/track_test.php" ]; then
        php "$TEST_DIR/backend/tests/track_test.php" > "$TEST_DIR/t6.log" 2>&1 || { cat "$TEST_DIR/t6.log"; echo "  ✗ 客户进度页测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    fi
    # 只改成本不作废发票（20261223）
    if [ -f "$TEST_DIR/backend/tests/cost_only_edit_test.php" ]; then
        php "$TEST_DIR/backend/tests/cost_only_edit_test.php" > "$TEST_DIR/t9.log" 2>&1 || { cat "$TEST_DIR/t9.log"; echo "  ✗ 只改成本测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    fi
    # 供应商成交（20261224）：金额扣退款、重复导入不重复算、最大一单取得对、默认只有管理员能看、给供应商的导出不带客户
    if [ -f "$TEST_DIR/backend/tests/supplier_deal_test.php" ]; then
        php "$TEST_DIR/backend/tests/supplier_deal_test.php" > "$TEST_DIR/t10.log" 2>&1 || { cat "$TEST_DIR/t10.log"; echo "  ✗ 供应商成交测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    fi
    # 确认到账分对公 / 对私 / 人民币（20261224）：先付私账的照样算当周业绩、对公到了不重复算；提醒和税票清单跟着走；客户看不到
    if [ -f "$TEST_DIR/backend/tests/deal_pay_via_test.php" ]; then
        php "$TEST_DIR/backend/tests/deal_pay_via_test.php" > "$TEST_DIR/t11.log" 2>&1 || { cat "$TEST_DIR/t11.log"; echo "  ✗ 确认到账付款方式测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    fi
    # 按含税价报的单（20261230）：客户要付的 = 含税单价 × 数量 + 含税运费，从建商机到开票、改单、追加，一盾都不能差
    if [ -f "$TEST_DIR/backend/tests/price_basis_test.php" ]; then
        php "$TEST_DIR/backend/tests/price_basis_test.php" > "$TEST_DIR/t12.log" 2>&1 || { cat "$TEST_DIR/t12.log"; echo "  ✗ 含税价测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    fi
    # 发票条款默认值（20261219）：交货地默认送货到客户指定地址；改默认之前开出去的发票不跟着变
    if [ -f "$TEST_DIR/backend/tests/ai_read_test.php" ]; then
        php "$TEST_DIR/backend/tests/ai_read_test.php" > "$TEST_DIR/t13.log" 2>&1 || { cat "$TEST_DIR/t13.log"; echo "  ✗ AI 识别测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    fi
    if [ -f "$TEST_DIR/backend/tests/doc_terms_test.php" ]; then
        php "$TEST_DIR/backend/tests/doc_terms_test.php" > "$TEST_DIR/t8.log" 2>&1 || { cat "$TEST_DIR/t8.log"; echo "  ✗ 发票条款测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    fi
    if [ -f "$TEST_DIR/backend/tests/lead_sheet_test.php" ]; then
        php "$TEST_DIR/backend/tests/lead_sheet_test.php" > "$TEST_DIR/t7.log" 2>&1 || { cat "$TEST_DIR/t7.log"; echo "  ✗ 进线表格测试没通过，已停止上线"; rm -rf "$TEST_DIR"; exit 1; }
    fi
    echo "  ✓ 测试全部通过"
fi
rm -rf "$TEST_DIR"

# 上线前自动备份（20261216，老板要求：现在不止一个人能改系统，谁上线之前都必须先留一份能退回去的）
#   数据库：整库备份到网站目录之外，文件名带上线前的代码版本号，保留 90 天
#   代码：本来就在 git 里，这里把「从哪个版本上到哪个版本、谁提交的」记进 deploy_history.log
# 备份失败就不上线。退回去的办法：bash scripts/rollback.sh
echo "[备份] 上线前自动备份..."
BK_DIR="${XX_BACKUP_DIR:-/www/xingxuan-db-backup}"
DB_FILE="${XX_DB_PATH:-$PROJECT_DIR/backend/data/xingxuan.db}"
OLD_REV="$(git rev-parse --short HEAD)"
NEW_REV="$(git rev-parse --short '@{u}' 2>/dev/null || echo '?')"
BK_OUT="(无)"
if [ -f "$DB_FILE" ]; then
    STAMP="$(date +%Y%m%d-%H%M%S)"
    BK_TMP="$BK_DIR/.predeploy-$STAMP.db"
    BK_OUT="$BK_DIR/predeploy-$STAMP-$OLD_REV.db.gz"
    # 必须用 www 身份：root 去读会把 -wal/-shm 变成 root 的，网站就写不了库了
    AS_WWW=""; id www >/dev/null 2>&1 && [ "$(id -u)" = "0" ] && AS_WWW="sudo -u www"
    $AS_WWW mkdir -p "$BK_DIR"
    $AS_WWW sqlite3 "$DB_FILE" ".timeout 20000" ".backup '$BK_TMP'" \
        || { echo "  ✗ 数据库备份失败，已停止上线（代码没动）"; rm -f "$BK_TMP"; exit 1; }
    [ "$($AS_WWW sqlite3 "$BK_TMP" 'PRAGMA integrity_check;' | head -1)" = "ok" ] \
        || { echo "  ✗ 备份校验没通过，已停止上线（代码没动）"; rm -f "$BK_TMP"; exit 1; }
    $AS_WWW sh -c "gzip -c '$BK_TMP' > '$BK_OUT' && chmod 600 '$BK_OUT'" && rm -f "$BK_TMP"
    find "$BK_DIR" -name 'predeploy-*.db.gz' -mtime +90 -delete 2>/dev/null || true
    echo "  ✓ 数据库已备份：$BK_OUT"
else
    echo "  - 没找到数据库文件，跳过备份（不是正式环境？）"
fi
AUTHORS="$(git log --format='%an' "$OLD_REV..@{u}" 2>/dev/null | sort -u | paste -sd, - || true)"
echo "[$(date '+%F %T')] $OLD_REV -> $NEW_REV | 提交人: ${AUTHORS:-无新提交} | 来自: $(echo "${SSH_CLIENT:-本机}" | cut -d" " -f1) | 备份: $BK_OUT" >> "$BK_DIR/deploy_history.log" 2>/dev/null || true
echo "  ✓ 代码版本 $OLD_REV → $NEW_REV 已记入 deploy_history.log"

echo "[1/6] git pull 拉最新代码..."
git pull --ff-only

echo "[2/6] 检查前端 dist 是否就位..."
if [ ! -f "frontend/dist/index.html" ]; then
    echo "  ✗ frontend/dist/index.html 不存在！"
    echo "  说明本地忘记 npm run build 后再 push。"
    echo "  本地执行：cd frontend && npm run build && cd .. && git add frontend/dist && git commit -m 'build dist' && git push"
    exit 1
fi
echo "  ✓ dist OK"

echo "[3/6] 同步内置横幅图到 storage（幂等，图变了才有效果）..."
if [ -f "scripts/data-fixes/seed_shelf_banners.php" ]; then
    php scripts/data-fixes/seed_shelf_banners.php --apply
else
    echo "  - 跳过：脚本不存在"
fi

echo "[4/6] 修正后端写权限（SQLite + 上传目录）..."
chown -R www:www backend/data backend/storage 2>/dev/null || true
chmod -R 775 backend/data backend/storage
echo "  ✓ www 用户可写"

echo "[5/6] 重载 nginx..."
nginx -t && (systemctl reload nginx || /etc/init.d/nginx reload)
echo "  ✓ nginx reloaded"

echo "[6/6] 重启 PHP-FPM（清 OPcache，防止旧 handler.php 报『未知 action』）..."
RESTARTED=0
for svc in php-fpm php-fpm-84 php-fpm-83 php-fpm-82 php-fpm-81 php-fpm-80 php-fpm-74; do
    if systemctl restart "$svc" 2>/dev/null || /etc/init.d/"$svc" restart >/dev/null 2>&1; then
        echo "  ✓ $svc restarted"
        RESTARTED=1
        break
    fi
done
[ "$RESTARTED" = "1" ] || echo "  ⚠ 未找到 php-fpm 服务，请在宝塔面板手动重启 PHP"

echo ""
echo "部署完成。访问：https://$(grep -m1 server_name /www/server/panel/vhost/nginx/*.conf 2>/dev/null | head -1 | awk '{print $2}' | tr -d ';' || echo 'your-domain')"

}
main "$@"; exit
