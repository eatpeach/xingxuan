<?php
/**
 * 报价 → 开单 → 开票 → 改明细 → 重开 → 部分开票 → 改运费 → 追加物料 全流程金额测试
 * （20261113，INV20261110001 少开事故之后加的：同样的错误必须在上线前就被测出来）
 *
 * 在临时数据库上跑，不碰正式数据：php backend/tests/invoice_flow_test.php
 * 部署脚本 deploy.sh 会在上线前自动跑，失败就不上线。
 */
if (PHP_SAPI !== 'cli') exit;
$db = sys_get_temp_dir() . '/xx_test_' . getmypid() . '.db';
@unlink($db);
putenv("XX_DB_PATH={$db}");
$php = PHP_BINARY;
$call = function (string $fn, array $input, int $uid = 101) use ($php, $db) {
    $cmd = 'XX_DB_PATH=' . escapeshellarg($db) . ' ' . escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/_call.php') . ' '
        . escapeshellarg($fn) . ' ' . escapeshellarg(json_encode($input, JSON_UNESCAPED_UNICODE)) . ' ' . $uid . ' 2>&1';
    $out = (string) shell_exec($cmd);
    $j = json_decode(trim(substr($out, (int) strpos($out, '{'))), true);
    return is_array($j) ? $j : ['success' => false, 'message' => 'RAW: ' . $out];
};

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../includes/helpers.php';
require __DIR__ . '/../includes/freight.php';
require __DIR__ . '/../includes/money_audit.php';
$d = Database::getInstance();
$d->initialize();
$pdo = $d->getConnection();

$fail = 0;
$ok = function (string $name, bool $cond, string $detail = '') use (&$fail) {
    echo ($cond ? '  ✓ ' : '  ✗ ') . $name . ($cond || $detail === '' ? '' : "  —— {$detail}") . "\n";
    if (!$cond) $fail++;
};
$q = fn () => $pdo->query("SELECT * FROM customer_quotes WHERE id = 1")->fetch();
$order = fn () => $pdo->query("SELECT * FROM orders WHERE quote_id = 1")->fetch();
$audit = fn () => moneyAudit($pdo, 1);

// ---- 准备数据：管理员 1、销售 2、客户、商机、报价单（喷涂机 1 × 4,300,000）
$pdo->exec("INSERT INTO users (id, username, password_hash, name, role) VALUES (101, 'admin_t', 'x', '管理员', 'admin'), (102, 'sales_t', 'x', '销售', 'sales')");
$pdo->exec("INSERT INTO customers (id, name) VALUES (1, '测试客户')");
$pdo->exec("INSERT INTO inquiries (id, no, customer_id, title, status, created_by, owner_id, tax_included, tax_rate, currency) VALUES (1, 'T-INQ1', 1, '喷涂机', 'quoted', 102, 102, 0, 0.11, 'IDR')");
$pdo->exec("INSERT INTO inquiry_items (id, inquiry_id, line_no, product_name, qty) VALUES (1, 1, 1, '喷涂机', 1)");
$pdo->exec("INSERT INTO customer_quotes (id, no, inquiry_id, customer_id, status, total, tax_included, tax_rate, currency) VALUES (1, 'T-Q1', 1, 1, 'draft', 4300000, 0, 0.11, 'IDR')");
$pdo->exec("INSERT INTO customer_quote_items (quote_id, inquiry_item_id, product_name, unit, qty, cost_price, sell_price) VALUES (1, 1, '喷涂机', '套', 1, 4000000, 4300000)");
quoteApplyFreight($pdo, 1);

echo "1. 首次开票（全额）\n";
$r = $call('handle_issueInvoice', ['id' => 1, 'payment_channel' => 'company']);
$ok('开票成功', !empty($r['success']), $r['message'] ?? '');
$ok('开票金额 = 4,300,000', abs((float) $q()['invoice_amount'] - 4300000) < 1, (string) $q()['invoice_amount']);

echo "2. 开单\n";
$r = $call('handle_setDealStatus', ['quote_id' => 1, 'status' => 'won']);
$ok('开单成功', !empty($r['success']), $r['message'] ?? '');
$ok('订单金额 = 4,300,000', abs((float) $order()['total_amount'] - 4300000) < 1);

echo "3. 加东西：明细改成 9,490,000（事故复现）\n";
$items = [
    ['inquiry_item_id' => 1, 'product_name' => '喷涂机', 'unit' => '套', 'qty' => 1, 'cost_price' => 4000000, 'sell_price' => 4700000],
    ['product_name' => '喷杆', 'unit' => '根', 'qty' => 2, 'sell_price' => 330000],
    ['product_name' => '炮钉枪', 'unit' => '把', 'qty' => 6, 'sell_price' => 180000],
    ['product_name' => '炮钉', 'unit' => '盒', 'qty' => 50, 'sell_price' => 61000],
];
$r = $call('handle_updateQuoteItems', ['quote_id' => 1, 'items' => $items, 'reason' => '加上炮钉枪和炮钉']);
$ok('管理员改明细成功', !empty($r['success']), $r['message'] ?? '');
$ok('报价总额 = 9,490,000', abs((float) $q()['total'] - 9490000) < 1, (string) $q()['total']);
$ok('订单金额同步 = 9,490,000', abs((float) $order()['total_amount'] - 9490000) < 1);
$ok('旧发票已作废', $q()['invoice_no'] === '');
$ok('作废后开票金额已清空（事故根源）', $q()['invoice_amount'] === null, var_export($q()['invoice_amount'], true));

echo "3b. 商机详情的明细跟着报价单同步\n";
$inqItems = fn () => $pdo->query("SELECT product_name, qty FROM inquiry_items WHERE inquiry_id = 1 ORDER BY line_no")->fetchAll(PDO::FETCH_ASSOC);
$ok('商机明细变成 4 行', count($inqItems()) === 4, json_encode($inqItems(), JSON_UNESCAPED_UNICODE));
$ok('新增的炮钉在商机明细里，数量 50', ($inqItems()[3]['product_name'] ?? '') === '炮钉' && abs((float) $inqItems()[3]['qty'] - 50) < 0.001);
$ok('原有的喷涂机还是原来那一行（id=1，供应商报价关联不断）', (int) $pdo->query("SELECT id FROM inquiry_items WHERE inquiry_id = 1 AND product_name = '喷涂机'")->fetchColumn() === 1);
$orphan = (int) $pdo->query("SELECT COUNT(*) FROM customer_quote_items q WHERE quote_id = 1 AND NOT EXISTS (SELECT 1 FROM inquiry_items i WHERE i.id = q.inquiry_item_id)")->fetchColumn();
$ok('每个报价行都对应一行商机明细', $orphan === 0);
// 删掉喷杆、炮钉枪数量改成 8
$items2 = [$items[0], ['inquiry_item_id' => (int) $pdo->query("SELECT inquiry_item_id FROM customer_quote_items WHERE quote_id = 1 AND product_name = '炮钉枪'")->fetchColumn(), 'product_name' => '炮钉枪', 'unit' => '把', 'qty' => 8, 'sell_price' => 180000], $items[3] + ['inquiry_item_id' => (int) $pdo->query("SELECT inquiry_item_id FROM customer_quote_items WHERE quote_id = 1 AND product_name = '炮钉'")->fetchColumn()]];
$call('handle_updateQuoteItems', ['quote_id' => 1, 'items' => $items2, 'reason' => '客户不要喷杆了']);
$names = array_column($inqItems(), 'product_name');
$ok('删掉的喷杆从商机明细里去掉了', !in_array('喷杆', $names, true) && count($names) === 3, implode(',', $names));
$ok('炮钉枪数量同步成 8', abs((float) $pdo->query("SELECT qty FROM inquiry_items WHERE inquiry_id = 1 AND product_name = '炮钉枪'")->fetchColumn() - 8) < 0.001);
// 还原成 4 行，后面的用例金额不变
$call('handle_updateQuoteItems', ['quote_id' => 1, 'items' => $items, 'reason' => '还原']);
$ok('还原后报价总额 9,490,000', abs((float) $q()['total'] - 9490000) < 1, (string) $q()['total']);

echo "4. 重开发票：不传金额必须是新的全额\n";
$r = $call('handle_issueInvoice', ['id' => 1, 'payment_channel' => 'company']);
$ok('重开成功', !empty($r['success']), $r['message'] ?? '');
$ok('开票金额 = 9,490,000（不是旧的 4,300,000）', abs((float) $q()['invoice_amount'] - 9490000) < 1, (string) $q()['invoice_amount']);
$ok('不是部分开票', (int) $q()['invoice_partial'] === 0);
$ok('对账 0 异常', count($audit()) === 0, json_encode($audit(), JSON_UNESCAPED_UNICODE));

echo "5. 事故状态必须被对账发现\n";
$pdo->exec("UPDATE customer_quotes SET invoice_amount = 4300000, invoice_partial = 0 WHERE id = 1");
$codes = array_column($audit(), 'code');
$ok('对账报出「部分开票未确认」', in_array('invoice_partial_unconfirmed', $codes, true), implode(',', $codes));
$pdo->exec("UPDATE customer_quotes SET invoice_amount = 9490000 WHERE id = 1");

echo "6. 部分开票必须确认\n";
$call('handle_updateQuoteItems', ['quote_id' => 1, 'items' => $items, 'reason' => '再保存一次']);
$r = $call('handle_issueInvoice', ['id' => 1, 'payment_channel' => 'company', 'invoice_amount' => 4745000]);
$ok('没确认的部分开票被拒绝', empty($r['success']), json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('被拒绝时没开出发票', $q()['invoice_no'] === '');
$r = $call('handle_issueInvoice', ['id' => 1, 'payment_channel' => 'company', 'invoice_amount' => 4745000, 'confirm_partial' => 1]);
$ok('确认后部分开票成功', !empty($r['success']), $r['message'] ?? '');
$ok('标记为部分开票', (int) $q()['invoice_partial'] === 1);
$ok('对账 0 异常', count($audit()) === 0, json_encode($audit(), JSON_UNESCAPED_UNICODE));

echo "7. 改运费：加进单价 1,000,000\n";
$r = $call('handle_updateQuoteFreight', ['quote_id' => 1, 'freight_mode' => 'in_price', 'freight_amount' => 1000000, 'reason' => '加运费']);
$ok('改运费成功', !empty($r['success']), $r['message'] ?? '');
// 20261221 起按算法 3：含运费单价凑整百，不少收运费，这单凑整多收 3,000
$ok('报价总额 = 9,490,000 + 运费 1,000,000 + 凑整 3,000 = 10,493,000', abs((float) $q()['total'] - 10493000) < 1, (string) $q()['total']);
$ok('订单金额同步', abs((float) $order()['total_amount'] - 10493000) < 1);
$sum = (float) $pdo->query("SELECT SUM(line_total) FROM customer_quote_items WHERE quote_id = 1")->fetchColumn();
$ok('各行含运费小计合计 = 总额', abs($sum - 10493000) < 1, (string) $sum);
$ok('重算后记下分摊算法版本 3', (int) $q()['freight_algo'] === 3, (string) $q()['freight_algo']);
$odd = (int) $pdo->query("SELECT COUNT(*) FROM customer_quote_items WHERE quote_id = 1 AND price_with_freight >= 10000 AND CAST(price_with_freight AS INTEGER) % 100 <> 0")->fetchColumn();
$ok('一万以上的含运费单价都凑到了整百', $odd === 0, (string) $odd);
$brokenRows = fn (int $qid) => (int) $pdo->query("SELECT COUNT(*) FROM customer_quote_items WHERE quote_id = {$qid} AND ABS(price_with_freight * qty - line_total) > 0.001")->fetchColumn();
$ok('每一行 含运费单价 × 数量 = 小计', $brokenRows(1) === 0);
$ok('旧发票作废、开票金额清空', $q()['invoice_no'] === '' && $q()['invoice_amount'] === null);
$r = $call('handle_issueInvoice', ['id' => 1, 'payment_channel' => 'company']);
$ok('重开金额 = 10,493,000', abs((float) $q()['invoice_amount'] - 10493000) < 1, (string) $q()['invoice_amount']);
$ok('对账 0 异常', count($audit()) === 0, json_encode($audit(), JSON_UNESCAPED_UNICODE));

echo "8. 锁定后销售只能追加物料\n";
$r = $call('handle_updateQuoteItems', ['quote_id' => 1, 'items' => $items, 'reason' => 'x'], 2);
$ok('销售直接改被拦', empty($r['success']));
$r = $call('handle_appendQuoteItems', ['quote_id' => 1, 'items' => [['product_name' => '角码', 'qty' => 100, 'sell_price' => 2500]]], 102);
$ok('销售追加成功', !empty($r['success']), $r['message'] ?? '');
$ok('进入待审批', $q()['status'] === 'to_review');
$ok('追加后发票作废、开票金额清空', $q()['invoice_no'] === '' && $q()['invoice_amount'] === null);
$r = $call('handle_reviewQuoteAppend', ['quote_id' => 1, 'decision' => 'approve']);
$ok('管理员审批通过', !empty($r['success']), $r['message'] ?? '');
$ok('追加 250,000 后重算：9,740,000 + 运费 1,000,000 + 凑整 500 = 10,740,500', abs((float) $q()['total'] - 10740500) < 1, (string) $q()['total']);
$ok('订单金额同步', abs((float) $order()['total_amount'] - 10740500) < 1);
$r = $call('handle_issueInvoice', ['id' => 1, 'payment_channel' => 'company']);
$ok('重开金额 = 10,740,500', abs((float) $q()['invoice_amount'] - 10740500) < 1, (string) $q()['invoice_amount']);
$ok('最终对账 0 异常', count($audit()) === 0, json_encode($audit(), JSON_UNESCAPED_UNICODE));

echo "9. 金额对不上时禁止开票\n";
$call('handle_updateQuoteItems', ['quote_id' => 1, 'items' => $items, 'reason' => '再改一次']);
$pdo->exec("UPDATE customer_quotes SET total = total - 100000 WHERE id = 1");
$r = $call('handle_issueInvoice', ['id' => 1, 'payment_channel' => 'company']);
$ok('报价总额和明细对不上时开票被拒绝', empty($r['success']), json_encode($r, JSON_UNESCAPED_UNICODE));

echo "9b. 运费分摊算法版本：老单子按老算法核对，重算后才升到现行算法\n";
// 模拟上线前做的老单子：明细是按算法 1 存的（尾差在金额最大那行的小计里），freight_algo 没写、用迁移给的默认值
$oldRows = [[200, 25000], [1, 1100000], [1, 590000], [25, 24000], [2, 40000], [500, 2700], [30, 5800], [60, 4600]];
$oldAlloc = freightAllocate(array_map(fn ($x) => ['qty' => $x[0], 'price' => $x[1]], $oldRows), 1300000, 'IDR', FREIGHT_ALGO_TAIL);
$pdo->exec("INSERT INTO inquiries (id, no, customer_id, title, status, created_by, owner_id, tax_included, tax_rate, currency) VALUES (2, 'T-INQ2', 1, '老单子', 'quoted', 102, 102, 0, 0.11, 'IDR')");
$pdo->exec("INSERT INTO customer_quotes (id, no, inquiry_id, customer_id, status, total, tax_included, tax_rate, currency, freight_mode, freight_amount) VALUES (2, 'T-Q2', 2, 1, 'sent', {$oldAlloc['total']}, 0, 0.11, 'IDR', 'in_price', 1300000)");
$insOld = $pdo->prepare("INSERT INTO customer_quote_items (quote_id, inquiry_item_id, product_name, unit, qty, cost_price, sell_price, freight_alloc, price_with_freight, line_total, freight_tail) VALUES (2, ?, ?, '件', ?, ?, ?, ?, ?, ?, ?)");
foreach ($oldRows as $i => $x) {
    $pdo->exec("INSERT INTO inquiry_items (id, inquiry_id, line_no, product_name, qty) VALUES (" . (200 + $i) . ", 2, " . ($i + 1) . ", '货品" . ($i + 1) . "', {$x[0]})");
    $l = $oldAlloc['lines'][$i];
    $insOld->execute([200 + $i, '货品' . ($i + 1), $x[0], $x[1], $x[1], $l['alloc'], $l['price_with_freight'], $l['subtotal'], $l['tail']]);
}
$q2 = fn () => $pdo->query("SELECT * FROM customer_quotes WHERE id = 2")->fetch();
$ok('老单子的算法版本默认是 1', (int) $q2()['freight_algo'] === 1, var_export($q2()['freight_algo'], true));
$ok('老单子确实有一行 单价 × 数量 ≠ 小计（尾差 -57 在第一行）', $brokenRows(2) === 1 && abs($oldAlloc['lines'][0]['tail'] + 57) < 0.001);
$ok('老单子对账 0 异常（按算法 1 核对，不误报）', count(moneyAudit($pdo, 2)) === 0, json_encode(moneyAudit($pdo, 2), JSON_UNESCAPED_UNICODE));
$pdo->exec("UPDATE customer_quotes SET freight_algo = 2 WHERE id = 2");
$ok('反证：同一张老单子要是按算法 2 核对，就会被误报「小计不一致」', in_array('line_total', array_column(moneyAudit($pdo, 2), 'code'), true));
$pdo->exec("UPDATE customer_quotes SET freight_algo = 1 WHERE id = 2");
quoteApplyFreight($pdo, 2);     // 改运费 / 改明细保存时都会走到这里
$ok('重算后升到现行的算法 3', (int) $q2()['freight_algo'] === 3);
$ok('重算后每一行 含运费单价 × 数量 = 小计', $brokenRows(2) === 0);
$ok('重算后总额 = 10,470,000 + 凑整 9,300 = 10,479,300（不少收）', abs((float) $q2()['total'] - 10479300) < 0.001, (string) $q2()['total']);
$sum2 = (float) $pdo->query("SELECT SUM(line_total) FROM customer_quote_items WHERE quote_id = 2")->fetchColumn();
$ok('重算后各行小计合计 = 总额', abs($sum2 - 10479300) < 0.001, (string) $sum2);
$fr2 = (float) $pdo->query("SELECT SUM(freight_alloc) FROM customer_quote_items WHERE quote_id = 2")->fetchColumn();
$ok('重算后各行运费合计 = 1,300,000 + 凑整 9,300', abs($fr2 - 1309300) < 0.001, (string) $fr2);
$ok('重算后对账 0 异常', count(moneyAudit($pdo, 2)) === 0, json_encode(moneyAudit($pdo, 2), JSON_UNESCAPED_UNICODE));

echo "10. 服务费板块：单独开票，不进建材的任何统计\n";
$ordersBefore = $pdo->query("SELECT COUNT(*) || '/' || COALESCE(SUM(total_amount), 0) FROM orders")->fetchColumn();
$quotesBefore = (int) $pdo->query("SELECT COUNT(*) FROM customer_quotes")->fetchColumn();
$r = $call('handle_saveServiceInvoice', ['customer_name' => 'PT Jasa Test', 'items' => [['product_name' => '服务费', 'qty' => 1, 'sell_price' => 10000000]],
    'has_tax' => 1, 'pph' => 1, 'payment_channel' => 'company', 'lang' => 'id']);
$ok('开具服务费成功', !empty($r['success']), $r['message'] ?? '');
$sid = (int) ($r['id'] ?? 0);
$svc = fn () => $pdo->query("SELECT * FROM service_invoices WHERE id = {$sid}")->fetch();
$ok('发票号是 SVC 前缀', str_starts_with((string) ($r['no'] ?? ''), 'SVC'), (string) ($r['no'] ?? ''));
$ok('小计 10,000,000、PPh 200,000', abs((float) $svc()['total'] - 10000000) < 1 && abs((float) $svc()['pph_amount'] - 200000) < 1);
$l = $call('handle_listServiceInvoices', []);
$ok('客户实付 = 10,000,000 + PPN 1,100,000 − PPh 200,000 = 10,900,000', abs((float) ($l['items'][0]['amount_due'] ?? 0) - 10900000) < 1, json_encode($l['items'][0]['amount_due'] ?? null));
$g = $call('handle_getServiceInvoice', ['id' => $sid, 'shape' => 'quote']);
$ok('打印页数据：发票号、金额、明细齐全', ($g['data']['invoice_no'] ?? '') === $r['no'] && abs((float) $g['data']['total'] - 10000000) < 1 && count($g['data']['items'] ?? []) === 1);
$r2 = $call('handle_saveServiceInvoice', ['customer_name' => 'PT Jasa Test', 'items' => [['product_name' => '服务费', 'qty' => 1, 'sell_price' => 0]], 'payment_channel' => 'company']);
$ok('没填单价被拒绝', empty($r2['success']));
$ok('确认到账', !empty($call('handle_confirmServicePaid', ['id' => $sid])['success']) && $svc()['status'] === 'paid');
$r3 = $call('handle_saveServiceInvoice', ['id' => $sid, 'customer_name' => 'X', 'items' => [['product_name' => 'a', 'qty' => 1, 'sell_price' => 1]], 'payment_channel' => 'company']);
$ok('已到账的不能改', empty($r3['success']));
$ok('撤销到账不填原因被拒绝', empty($call('handle_revokeServicePaid', ['id' => $sid, 'reason' => ''])['success']));
$ok('撤销到账', !empty($call('handle_revokeServicePaid', ['id' => $sid, 'reason' => '点错了'])['success']) && $svc()['status'] === 'issued');
$ok('作废', !empty($call('handle_voidServiceInvoice', ['id' => $sid, 'reason' => '开错了'])['success']) && $svc()['status'] === 'void');
$ok('建材订单一张没多、金额没变', $pdo->query("SELECT COUNT(*) || '/' || COALESCE(SUM(total_amount), 0) FROM orders")->fetchColumn() === $ordersBefore);
$ok('建材报价单一张没多', (int) $pdo->query("SELECT COUNT(*) FROM customer_quotes")->fetchColumn() === $quotesBefore);

@unlink($db);
@unlink($db . '-wal');
@unlink($db . '-shm');
echo $fail ? "\n✗ {$fail} 项失败\n" : "\n✓ 全部通过\n";
exit($fail ? 1 : 0);
