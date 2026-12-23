<?php
/**
 * 「修改报价单」里只改成本不作废发票（20261223）：php backend/tests/cost_only_edit_test.php
 *
 * 场景：当初售价、成本填成一样的，单子已经开了发票；后来知道了真实成本，想补进去算利润。
 * 要守住的事：
 *   1) 只改成本：发票号、开票金额、售价、含运费单价、总额、订单金额、分摊算法版本一个都不动；不用填原因；不算一次「修改」
 *   2) 成本真的存进去了，利润算得出来；操作日志记了一笔
 *   3) 什么都没改就保存：也不作废发票（以前会）
 *   4) 改了客户看得到的（数量 / 顺序）：照旧要填原因、照旧作废发票
 *   5) 完整修改不再把每行的货期清空
 * 在临时数据库上跑，不碰正式数据。
 */
if (PHP_SAPI !== 'cli') exit;
$db = sys_get_temp_dir() . '/xx_costonly_test_' . getmypid() . '.db';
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
$d = Database::getInstance();
$d->initialize();
$pdo = $d->getConnection();
$fail = 0;
$ok = function (string $name, bool $cond, string $detail = '') use (&$fail) {
    echo ($cond ? '  ✓ ' : '  ✗ ') . $name . ($cond || $detail === '' ? '' : "  —— {$detail}") . "\n";
    if (!$cond) $fail++;
};
$q = fn () => $pdo->query("SELECT * FROM customer_quotes WHERE id = 1")->fetch();
$items = fn () => $pdo->query("SELECT * FROM customer_quote_items WHERE quote_id = 1 ORDER BY id")->fetchAll();
$revs = fn () => (int) $pdo->query("SELECT COUNT(*) FROM quote_revisions WHERE quote_id = 1")->fetchColumn();

// 两行货，售价 = 成本（当初不知道成本），运费 1,000,000 加进单价，存的是老的算法 2
$pdo->exec("INSERT INTO users (id, username, password_hash, name, role) VALUES (101, 'admin_t', 'x', '管理员', 'admin'), (102, 'sales_t', 'x', '销售', 'sales')");
$pdo->exec("INSERT INTO customers (id, name) VALUES (1, '测试客户')");
$pdo->exec("INSERT INTO inquiries (id, no, customer_id, title, status, created_by, owner_id, tax_included, tax_rate, currency) VALUES (1, 'T-INQ1', 1, '电缆', 'quoted', 102, 102, 0, 0.11, 'IDR')");
$pdo->exec("INSERT INTO inquiry_items (id, inquiry_id, line_no, product_name, qty) VALUES (1, 1, 1, '电缆', 200), (2, 1, 2, '安全帽', 25)");
$rows = [['qty' => 200, 'price' => 25000], ['qty' => 25, 'price' => 24000]];
$a = freightAllocate($rows, 1000000, 'IDR', FREIGHT_ALGO_NUDGE);
$pdo->prepare("INSERT INTO customer_quotes (id, no, inquiry_id, customer_id, status, total, tax_included, tax_rate, currency, freight_mode, freight_amount, freight_algo)
    VALUES (1, 'T-Q1', 1, 1, 'sent', ?, 0, 0.11, 'IDR', 'in_price', 1000000, 2)")->execute([$a['total']]);
$pdo->exec("INSERT INTO customer_quote_items (quote_id, inquiry_item_id, product_name, spec, unit, qty, cost_price, sell_price, lead_time) VALUES
    (1, 1, '电缆', 'YJV 4x95', '米', 200, 25000, 25000, '现货'), (1, 2, '安全帽', 'ABS', '顶', 25, 24000, 24000, '3 天')");
foreach ($items() as $i => $it) {
    $pdo->prepare("UPDATE customer_quote_items SET price_with_freight = ?, line_total = ?, freight_alloc = ?, freight_tail = 0 WHERE id = ?")
        ->execute([$a['lines'][$i]['price_with_freight'], $a['lines'][$i]['subtotal'], $a['lines'][$i]['alloc'], $it['id']]);
}
$r = $call('handle_issueInvoice', ['id' => 1, 'payment_channel' => 'company']);
$ok('准备：开出发票', !empty($r['success']) && $q()['invoice_no'] !== '', json_encode($r, JSON_UNESCAPED_UNICODE));
$call('handle_setDealStatus', ['quote_id' => 1, 'status' => 'won']);
$before = $q();
$itBefore = $items();
$payload = fn (array $its, array $override = []) => array_map(fn ($it, $i) => array_merge([
    'inquiry_item_id' => (int) $it['inquiry_item_id'], 'product_name' => $it['product_name'], 'spec' => $it['spec'], 'unit' => $it['unit'],
    'qty' => (float) $it['qty'], 'cost_price' => (float) $it['cost_price'], 'sell_price' => (float) $it['sell_price'],
    'brand_display' => $it['brand_display'] ?? '', 'model_display' => $it['model_display'] ?? '', 'show_brand' => (int) ($it['show_brand'] ?? 1),
    'lead_time' => $it['lead_time'] ?? '', 'remark' => $it['remark'] ?? '',
], $override[$i] ?? []), $its, array_keys($its));

echo "1. 已开票的单，只把成本改成真实成本（不填原因）\n";
$r = $call('handle_updateQuoteItems', ['quote_id' => 1, 'items' => $payload($itBefore, [0 => ['cost_price' => 21500], 1 => ['cost_price' => 18000]]),
    'freight_mode' => 'in_price', 'freight_amount' => 1000000, 'reason' => '']);
$after = $q();
$itAfter = $items();
$ok('保存成功，标明是只改成本、改了 2 行', !empty($r['success']) && !empty($r['cost_only']) && (int) $r['changed'] === 2, json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('发票没作废：发票号、开票金额、开票时间都没变', $after['invoice_no'] === $before['invoice_no'] && $after['invoice_amount'] == $before['invoice_amount']
    && $after['invoice_issued_at'] === $before['invoice_issued_at'] && empty($after['invoice_void_at']), $after['invoice_no'] . ' / ' . $after['invoice_void_at']);
$ok('总额、分摊算法版本没变（不会悄悄换成新的分摊规则）', $after['total'] == $before['total'] && (int) $after['freight_algo'] === 2);
$same = true;
foreach ($itAfter as $i => $it) {
    foreach (['sell_price', 'price_with_freight', 'line_total', 'qty', 'product_name', 'lead_time'] as $k) if ((string) $it[$k] !== (string) $itBefore[$i][$k]) $same = false;
}
$ok('每行售价、含运费单价、小计、数量、品名、货期都没变', $same);
$ok('成本存进去了', (float) $itAfter[0]['cost_price'] === 21500.0 && (float) $itAfter[1]['cost_price'] === 18000.0);
$ok('不算一次「修改报价单」（修改历史没多一条）', $revs() === 0);
$ok('操作日志记了改成本', (int) $pdo->query("SELECT COUNT(*) FROM op_logs WHERE entity_id = 1 AND action = 'update_costs'")->fetchColumn() === 1);
$c = $call('handle_getQuoteCosting', ['quote_id' => 1]);
$s = $c['data']['summary'] ?? [];
$ok('利润算得出来：毛利 = (25,000−21,500)×200 + (24,000−18,000)×25 = 850,000', !empty($s['complete']) && abs((float) $s['profit_total'] - 850000) < 0.01, json_encode($s));

echo "2. 什么都没改就点保存\n";
$r = $call('handle_updateQuoteItems', ['quote_id' => 1, 'items' => $payload($items()), 'freight_mode' => 'in_price', 'freight_amount' => 1000000]);
$ok('成功，改了 0 行，发票还在（以前会被作废）', !empty($r['cost_only']) && (int) $r['changed'] === 0 && $q()['invoice_no'] === $before['invoice_no'], json_encode($r, JSON_UNESCAPED_UNICODE));

echo "3. 销售账号改不了已锁定的单（和以前一样）\n";
$r = $call('handle_updateQuoteItems', ['quote_id' => 1, 'items' => $payload($items(), [0 => ['cost_price' => 1]]), 'freight_mode' => 'in_price', 'freight_amount' => 1000000], 102);
$ok('被拒绝，成本没动', empty($r['success']) && (float) $items()[0]['cost_price'] === 21500.0, json_encode($r, JSON_UNESCAPED_UNICODE));

echo "4. 改了客户看得到的内容：照旧是正式修改\n";
$r = $call('handle_updateQuoteItems', ['quote_id' => 1, 'items' => array_reverse($payload($items())), 'freight_mode' => 'in_price', 'freight_amount' => 1000000, 'reason' => '']);
$ok('只是把两行换了个顺序：也算改了，不填原因被拒绝', empty($r['success']) && $q()['invoice_no'] === $before['invoice_no']);
$r = $call('handle_updateQuoteItems', ['quote_id' => 1, 'items' => $payload($items(), [0 => ['qty' => 210]]), 'freight_mode' => 'in_price', 'freight_amount' => 1000000, 'reason' => '']);
$ok('改了数量、没填原因：被拒绝，发票还在', empty($r['success']) && $q()['invoice_no'] === $before['invoice_no']);
$r = $call('handle_updateQuoteItems', ['quote_id' => 1, 'items' => $payload($items(), [0 => ['qty' => 210]]), 'freight_mode' => 'in_price', 'freight_amount' => 1000000, 'reason' => '客户加了 10 米']);
$ok('改了数量、填了原因：保存，原发票作废', !empty($r['success']) && empty($r['cost_only']) && $r['invoice_voided'] === $before['invoice_no'] && $q()['invoice_no'] === '', json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('算一次修改（修改历史 +1）', $revs() === 1);
$ok('成本跟着留下来了', (float) $items()[0]['cost_price'] === 21500.0 && (float) $items()[1]['cost_price'] === 18000.0);
$ok('货期没被清空（以前改一次报价单每行货期就没了）', $items()[0]['lead_time'] === '现货' && $items()[1]['lead_time'] === '3 天', json_encode(array_column($items(), 'lead_time'), JSON_UNESCAPED_UNICODE));

@unlink($db);
@unlink($db . '-wal');
@unlink($db . '-shm');
echo $fail ? "\n✗ {$fail} 项失败\n" : "\n✓ 全部通过\n";
exit($fail ? 1 : 0);
