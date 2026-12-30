<?php
/**
 * 按含税价报的单，全流程金额测试（20261230）：php backend/tests/price_basis_test.php
 *
 * 起因：跟单报的是含税价，客户按「含税单价 × 数量 + 含税运费」算；系统先 ÷ 1.11 再 × 1.11、运费又凑整，合计对不上。
 * 这里照着那种单子的结构（4 行板材 + 几车运费，数字是编的）从建商机一直走到开票、改单、追加，每一步客户要付的钱都必须一盾不差。
 * 前端同一套在 frontend/tests/priceBasis.test.ts。
 */
if (PHP_SAPI !== 'cli') exit;
$db = sys_get_temp_dir() . '/xx_basis_' . getmypid() . '.db';
@unlink($db);
putenv("XX_DB_PATH={$db}");
$php = PHP_BINARY;
$raw = function (string $fn, array $input, int $uid = 101) use ($php, $db): string {
    return (string) shell_exec('XX_DB_PATH=' . escapeshellarg($db) . ' ' . escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/_call.php') . ' '
        . escapeshellarg($fn) . ' ' . escapeshellarg(json_encode($input, JSON_UNESCAPED_UNICODE)) . ' ' . $uid . ' 2>&1');
};
$call = function (string $fn, array $input, int $uid = 101) use ($raw) {
    $out = $raw($fn, $input, $uid);
    $j = json_decode(trim(substr($out, (int) strpos($out, '{'))), true);
    return is_array($j) ? $j : ['success' => false, 'message' => 'RAW: ' . $out];
};

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../includes/helpers.php';
require __DIR__ . '/../includes/freight.php';
require __DIR__ . '/../includes/money_audit.php';
require __DIR__ . '/../includes/costing.php';
$d = Database::getInstance();
$d->initialize();
$pdo = $d->getConnection();

$fail = 0;
$ok = function (string $name, bool $cond, string $detail = '') use (&$fail) {
    echo ($cond ? '  ✓ ' : '  ✗ ') . $name . ($cond || $detail === '' ? '' : "  —— {$detail}") . "\n";
    if (!$cond) $fail++;
};
$q = fn (int $id) => $pdo->query("SELECT * FROM customer_quotes WHERE id = {$id}")->fetch();
$items = fn (int $id) => $pdo->query("SELECT * FROM customer_quote_items WHERE quote_id = {$id} ORDER BY id")->fetchAll();
$order = fn (int $qid) => $pdo->query("SELECT * FROM orders WHERE quote_id = {$qid}")->fetch();
/** 客户一共要付的（和 _orderGrossOf 一样） */
$gross = fn (int $id) => round((float) $q($id)['total'] * (1 + (float) $q($id)['tax_rate']));
$shown = fn (int $id, string $col) => array_map(fn ($it) => priceShown((float) $it[$col], priceFactor($q($id))), $items($id));
$clean = function (string $where, int $id) use ($pdo, $ok) {
    $bad = array_filter(moneyAudit($pdo, $id), fn ($i) => $i['code'] !== 'invoice_stale');
    $ok("{$where}：对账没有问题", !$bad, implode('；', array_column($bad, 'message')));
};

$pdo->exec("INSERT INTO users (id, username, password_hash, name, role) VALUES (101, 'admin_t', 'x', '管理员', 'admin'), (102, 'sales_t', 'x', '销售', 'sales')");
$pdo->exec("INSERT INTO customers (id, name) VALUES (1, '测试客户')");
$pdo->exec("INSERT INTO suppliers (id, code, name) VALUES (1, '1001', '测试供应商')");
$GOODS = 242750000;
$FREIGHT = 18400000;

echo "1. 建商机：选「填含税价」，指定供应商也填含税成本\n";
$r = $call('handle_createInquiry', ['customer_id' => 1, 'title' => '板材', 'tax_rate' => 0.11, 'tax_included' => 0, 'price_incl_tax' => 1, 'items' => [
    ['product_name' => '板材 A', 'qty' => 2800, 'unit' => '张'], ['product_name' => '板材 B', 'qty' => 1500, 'unit' => '张'],
    ['product_name' => '板材 C', 'qty' => 400, 'unit' => '张'], ['product_name' => '板材 D', 'qty' => 400, 'unit' => '张'],
]]);
$iid = (int) ($r['id'] ?? 0);
$ok('建好了，记下是按含税价填', $iid > 0 && (int) $pdo->query("SELECT price_incl_tax FROM inquiries WHERE id = {$iid}")->fetchColumn() === 1, $r['message'] ?? '');
$ii = array_map('intval', $pdo->query("SELECT id FROM inquiry_items WHERE inquiry_id = {$iid} ORDER BY line_no")->fetchAll(PDO::FETCH_COLUMN));
$costs = [36500, 51000, 64500, 76500];
$sup = ['inquiry_id' => $iid, 'supplier_id' => 1, 'items' => array_map(fn ($id, $c) => ['inquiry_item_id' => $id, 'supplier_price' => $c], $ii, $costs)];
$r = $call('handle_assignSupplierToItems', $sup);
$ok('没说明是含税还是不含税 → 不让存，提示刷新', empty($r['success']) && str_contains($r['message'] ?? '', '含税价'), json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('没有存进去半截', (int) $pdo->query('SELECT COUNT(*) FROM supplier_quote_items')->fetchColumn() === 0);
$r = $call('handle_assignSupplierToItems', $sup + ['price_incl_tax' => 1]);
$ok('带上口径就能存', !empty($r['success']), $r['message'] ?? '');
$sp = array_map('floatval', $pdo->query('SELECT supplier_price FROM supplier_quote_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$ok('供应商价入库是不含税的，换回来还是 36,500 / 51,000 / 64,500 / 76,500', abs($sp[0] - 36500 / 1.11) < 1e-6 && array_map(fn ($v) => priceShown($v, 1.11), $sp) == array_map('floatval', $costs), json_encode($sp));
$src = array_map('intval', $pdo->query('SELECT id FROM supplier_quote_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$cmp = $call('handle_compareInquiry', ['id' => $iid]);
$ok('报价页拿得到口径和税率', ($cmp['price_incl_tax'] ?? null) === 1 && abs(($cmp['tax_rate'] ?? 0) - 0.11) < 1e-9);

echo "2. 生成报价：每张加 1,500，运费 18,400,000 单独列一行 → 客户付 261,150,000\n";
$build = ['inquiry_id' => $iid, 'markup' => ['type' => 'per_item_fixed', 'payload' => array_fill_keys($ii, 1500)],
    'items' => array_map(fn ($id, $s, $c) => ['inquiry_item_id' => $id, 'source_supplier_quote_item_id' => $s, 'cost_price' => $c], $ii, $src, $costs),
    'freight_mode' => 'separate', 'freight_amount' => $FREIGHT, 'confirm_overwrite' => 1];
$r = $call('handle_buildCustomerQuote', $build);
$ok('没带口径 → 不让生成', empty($r['success']) && (int) $pdo->query('SELECT COUNT(*) FROM customer_quotes')->fetchColumn() === 0);
$r = $call('handle_buildCustomerQuote', $build + ['price_incl_tax' => 1]);
$qid = (int) ($r['id'] ?? 0);
$ok('生成成功，返回含税总额 261,150,000', !empty($r['success']) && (float) $r['gross_total'] === (float) ($GOODS + $FREIGHT), json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('客户要付的 = 242,750,000 + 18,400,000', $gross($qid) === (float) ($GOODS + $FREIGHT), (string) $gross($qid));
$ok('单价就是报的 38,000 / 52,500 / 66,000 / 78,000', $shown($qid, 'sell_price') == [38000.0, 52500.0, 66000.0, 78000.0], json_encode($shown($qid, 'sell_price')));
$ok('入库总额是不含税的 235,270,270.27', abs((float) $q($qid)['total'] - 235270270.27) < 0.001, (string) $q($qid)['total']);
$clean('单独列一行', $qid);
$c = quoteCosting($pdo, $qid);
$ok('毛利按不含税算：(38,000 − 36,500) ÷ 1.11 × 2,800 + …', abs($c['summary']['profit_total'] - 1500 / 1.11 * 5100) < 0.01, (string) $c['summary']['profit_total']);

echo "3. 运费改成「加进单价」：总价一盾不变，单价是整百\n";
$r = $call('handle_updateQuoteFreight', ['quote_id' => $qid, 'freight_mode' => 'in_price', 'freight_amount' => $FREIGHT]);
$ok('没带口径 → 不让改', empty($r['success']));
$r = $call('handle_updateQuoteFreight', ['quote_id' => $qid, 'freight_mode' => 'in_price', 'freight_amount' => $FREIGHT, 'price_incl_tax' => 1]);
$ok('改成功', !empty($r['success']) && (float) $r['gross_after'] === (float) ($GOODS + $FREIGHT), json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('含运费单价 40,900 / 56,500 / 70,900 / 83,800', $shown($qid, 'price_with_freight') == [40900.0, 56500.0, 70900.0, 83800.0], json_encode($shown($qid, 'price_with_freight')));
$sum = array_sum(array_map(fn ($it) => amountShown((float) $it['line_total'], 1.11), $items($qid)));
$ok('各行金额相加 = 261,150,000', $sum === (float) ($GOODS + $FREIGHT), (string) $sum);
$clean('加进单价', $qid);

echo "4. 开单、开全额发票、收款\n";
$r = $call('handle_setDealStatus', ['quote_id' => $qid, 'status' => 'won', 'tax_rate' => 0.11]);
$ok('开单成功', !empty($r['success']), $r['message'] ?? '');
$r = $call('handle_issueInvoice', ['id' => $qid, 'payment_channel' => 'company']);
$ok('开票成功', !empty($r['success']), $r['message'] ?? '');
$o = $call('handle_getOrder', ['id' => (int) $order($qid)['id']]);
$ok('订单应收 = 261,150,000', (float) ($o['order']['gross_total'] ?? 0) === (float) ($GOODS + $FREIGHT) && (float) ($o['order']['payable_total'] ?? 0) === (float) ($GOODS + $FREIGHT), json_encode($o['order']['gross_total'] ?? null));
$ok('按开票金额算出来客户要付的也是 261,150,000', round((float) $q($qid)['invoice_amount'] * 1.11) === (float) ($GOODS + $FREIGHT), (string) $q($qid)['invoice_amount']);
$clean('开票后', $qid);
$inv = $q($qid)['invoice_no'];

echo "5. 只改成本：填含税成本，发票不作废\n";
$rows = array_map(fn ($it) => ['inquiry_item_id' => (int) $it['inquiry_item_id'], 'product_name' => $it['product_name'], 'spec' => $it['spec'], 'unit' => $it['unit'], 'qty' => (float) $it['qty'],
    'cost_price' => priceShown((float) $it['cost_price'], 1.11), 'sell_price' => priceShown((float) $it['sell_price'], 1.11), 'brand_display' => $it['brand_display'], 'model_display' => $it['model_display'],
    'show_brand' => (int) $it['show_brand'], 'lead_time' => $it['lead_time'], 'remark' => $it['remark']], $items($qid));
$edit = ['quote_id' => $qid, 'items' => $rows, 'freight_mode' => 'in_price', 'freight_amount' => $FREIGHT];
$r = $call('handle_updateQuoteItems', $edit + ['price_incl_tax' => 1]);
$ok('什么都没改就保存：认得出没有改动', !empty($r['cost_only']) && (int) $r['changed'] === 0, json_encode($r, JSON_UNESCAPED_UNICODE));
$edit['items'][0]['cost_price'] = 36000;
$r = $call('handle_updateQuoteItems', $edit);
$ok('旧页面（没带口径）→ 不让存', empty($r['success']) && str_contains($r['message'] ?? '', '刷新'));
$r = $call('handle_updateQuoteItems', $edit + ['price_incl_tax' => 1]);
$ok('只改了 1 行成本', !empty($r['cost_only']) && (int) $r['changed'] === 1, json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('发票号没变、总额没变', $q($qid)['invoice_no'] === $inv && $gross($qid) === (float) ($GOODS + $FREIGHT));
$ok('成本入库是不含税的 36,000 ÷ 1.11', abs((float) $items($qid)[0]['cost_price'] - 36000 / 1.11) < 1e-6);
$r = $call('handle_saveQuoteCosts', ['quote_id' => $qid, 'costs' => [['item_id' => (int) $items($qid)[1]['id'], 'cost_price' => 50500]], 'price_incl_tax' => 1]);
$ok('「内部核算」里填含税成本也一样', !empty($r['success']) && abs((float) $items($qid)[1]['cost_price'] - 50500 / 1.11) < 1e-6, json_encode($r, JSON_UNESCAPED_UNICODE));

echo "6. 改数量：总额跟着客户的算法走，旧发票作废\n";
$edit['items'][1]['cost_price'] = 50500;
$edit['items'][3]['qty'] = 380;
$r = $call('handle_updateQuoteItems', $edit + ['price_incl_tax' => 1, 'reason' => '少 20 张']);
$want = $GOODS - 20 * 78000 + $FREIGHT;
$ok('客户要付的 = ' . number_format($want), !empty($r['success']) && $gross($qid) === (float) $want && (float) $r['gross_after'] === (float) $want, json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('旧发票作废、订单金额同步', $r['invoice_voided'] === $inv && abs((float) $order($qid)['total_amount'] - (float) $q($qid)['total']) < 0.001);
$clean('改数量后', $qid);

echo "7. 追加物料：含税价 12,500 × 40\n";
$pdo->exec("UPDATE customer_quotes SET status = 'sent' WHERE id = {$qid}");
$r = $call('handle_appendQuoteItems', ['quote_id' => $qid, 'items' => [['product_name' => '螺丝', 'qty' => 40, 'unit' => '盒', 'sell_price' => 12500, 'cost_price' => 11000]], 'price_incl_tax' => 1], 102);
$ok('追加成功', !empty($r['success']), $r['message'] ?? '');
$ok('客户要付的多了正好 500,000', $gross($qid) === (float) ($want + 500000), (string) $gross($qid));
$call('handle_reviewQuoteAppend', ['quote_id' => $qid, 'decision' => 'approve']);
$clean('追加后', $qid);

echo "8. 给客户的出口：报价单 Excel、合同、进度页\n";
$cv = $call('handle_getCustomerQuote', ['id' => $qid, 'view' => 'customer']);
$ok('打印页拿得到口径', (int) ($cv['data']['price_incl_tax'] ?? 0) === 1);
$x = $raw('handle_exportQuoteExcel', ['quote_id' => $qid]);
$ok('报价单 Excel 能导出', substr($x, 0, 2) === 'PK', substr($x, 0, 200));
$tmp = sys_get_temp_dir() . '/xx_basis_' . getmypid() . '.xlsx';
file_put_contents($tmp, $x);
$zip = new ZipArchive();
$sheet = $zip->open($tmp) === true ? $zip->getFromName('xl/worksheets/sheet1.xml') . $zip->getFromName('xl/sharedStrings.xml') : '';
$ok('Excel 里是含税单价和含税合计，并写明其中多少是税', str_contains($sheet, '含税') && str_contains($sheet, (string) ($want + 500000)) && str_contains($sheet, '其中 税额'), substr($sheet, 0, 300));
@unlink($tmp);
$r = $call('handle_createContract', ['order_id' => (int) $order($qid)['id']]);
$ct = $pdo->query('SELECT * FROM contracts ORDER BY id DESC LIMIT 1')->fetch() ?: [];
$ok('合同写的总金额就是客户要付的', str_contains(json_encode($ct, JSON_UNESCAPED_UNICODE) . json_encode($r, JSON_UNESCAPED_UNICODE), number_format($want + 500000)), json_encode($r, JSON_UNESCAPED_UNICODE));

echo "9. 老单子（÷ 1.11 填的不含税价）换成含税价：101,400,014 → 101,400,000\n";
$pdo->exec("INSERT INTO inquiries (id, no, customer_id, title, status, created_by, owner_id, tax_included, tax_rate, currency) VALUES (50, 'T-INQ50', 1, '老单子', 'quoted', 102, 102, 0, 0.11, 'IDR')");
$pdo->exec("INSERT INTO inquiry_items (id, inquiry_id, line_no, product_name, qty, unit) VALUES (501, 50, 1, '板材 A', 2600, '张')");
$pdo->exec("INSERT INTO customer_quotes (id, no, inquiry_id, customer_id, status, total, tax_included, tax_rate, currency, freight_algo) VALUES (50, 'T-Q50', 50, 1, 'draft', 91351364, 0, 0.11, 'IDR', 3)");
$pdo->exec("INSERT INTO customer_quote_items (quote_id, inquiry_item_id, product_name, unit, qty, cost_price, sell_price, price_with_freight, line_total) VALUES (50, 501, '板材 A', '张', 2600, 33783.78, 35135.14, 35135.14, 91351364)");
$ok('不动它就一个数都不变', $gross(50) === 101400014.0 && !moneyAudit($pdo, 50));
$one = ['inquiry_item_id' => 501, 'product_name' => '板材 A', 'unit' => '张', 'qty' => 2600, 'show_brand' => (int) $items(50)[0]['show_brand']];
$r = $call('handle_updateQuoteItems', ['quote_id' => 50, 'items' => [$one + ['cost_price' => 33783.78, 'sell_price' => 35135.14]], 'freight_mode' => 'collect']);
$ok('旧页面照旧能用（没带口径 = 不含税）', !empty($r['cost_only']) && (int) $q(50)['price_incl_tax'] === 0, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $call('handle_updateQuoteItems', ['quote_id' => 50, 'items' => [$one + ['cost_price' => 37500, 'sell_price' => 39000]], 'freight_mode' => 'collect', 'price_incl_tax' => 1]);
$ok('换成含税价 39,000：客户付 101,400,000', !empty($r['success']) && empty($r['cost_only']) && $gross(50) === 101400000.0, json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('商机也跟着记成含税价', (int) $pdo->query('SELECT price_incl_tax FROM inquiries WHERE id = 50')->fetchColumn() === 1);
$clean('换口径后', 50);
$bad = array_filter(moneyAudit($pdo), fn ($i) => $i['quote_id'] === 50);
$pdo->exec('UPDATE customer_quotes SET total = total + 2 WHERE id = 50');
$ok('含税单差 2 盾就报（以前 1 盾容差是按不含税算的）', count(moneyAudit($pdo, 50)) > 0 && !$bad);
$pdo->exec('UPDATE customer_quotes SET total = total - 2 WHERE id = 50');

echo "10. 报价页上换口径：数字不变 / 换算\n";
$pdo->exec("INSERT INTO inquiries (id, no, customer_id, title, status, created_by, owner_id, tax_included, tax_rate, currency, freight_mode, freight_amount) VALUES (60, 'T-INQ60', 1, '换口径', 'quoted', 102, 102, 0, 0.11, 'IDR', 'in_price', 500000)");
$pdo->exec("INSERT INTO inquiry_items (id, inquiry_id, line_no, product_name, qty, unit) VALUES (601, 60, 1, '水泥', 100, '包')");
$call('handle_assignSupplierToItems', ['inquiry_id' => 60, 'supplier_id' => 1, 'items' => [['inquiry_item_id' => 601, 'supplier_price' => 55500]]]);
$price = fn () => (float) $pdo->query('SELECT supplier_price FROM supplier_quote_items WHERE inquiry_item_id = 601')->fetchColumn();
$r = $call('handle_setInquiryPriceBasis', ['inquiry_id' => 60, 'price_incl_tax' => 1, 'how' => 'keep']);
$ok('数字不变：55,500 其实是含税价 → 入库变成 50,000', !empty($r['success']) && abs($price() - 50000) < 1e-6 && (int) $r['changed_prices'] === 1, json_encode($r, JSON_UNESCAPED_UNICODE) . $price());
$ok('运费也一起按含税重新换算', abs((float) $pdo->query('SELECT freight_amount FROM inquiries WHERE id = 60')->fetchColumn() - 500000 / 1.11) < 1e-6);
$r = $call('handle_setInquiryPriceBasis', ['inquiry_id' => 60, 'price_incl_tax' => 0, 'how' => 'convert']);
$ok('换算：价格本身不变，库里一个数都不动', !empty($r['success']) && abs($price() - 50000) < 1e-6 && (int) $pdo->query('SELECT price_incl_tax FROM inquiries WHERE id = 60')->fetchColumn() === 0);
$pdo->exec('UPDATE inquiries SET tax_rate = 0 WHERE id = 60');
$r = $call('handle_setInquiryPriceBasis', ['inquiry_id' => 60, 'price_incl_tax' => 1, 'how' => 'convert']);
$ok('不加 PPN 的商机不能选含税价', empty($r['success']));

echo "11. 去掉 PPN 再加回来：含税总额原样回来\n";
$before = $gross($qid);
$pdo->exec("UPDATE customer_quotes SET tax_rate = 0 WHERE id = {$qid}");
$clean('去掉 PPN', $qid);
$pdo->exec("UPDATE customer_quotes SET tax_rate = 0.11 WHERE id = {$qid}");
$ok('加回来还是那个数', $gross($qid) === $before);

@unlink($db);
@unlink($db . '-wal');
@unlink($db . '-shm');
echo $fail ? "\n✗ {$fail} 项失败\n" : "\n✓ 全部通过\n";
exit($fail ? 1 : 0);
