<?php
/**
 * 成本与毛利核算测试（20261217）：php backend/tests/costing_test.php
 *
 * 守住四件事：
 *   一、算得对：毛利额 / 毛利率 / 整单合计（需求里的验收数字都在这）
 *   二、没填成本、报价为 0 不报错，不出 NaN / INF
 *   三、客户版拿不到成本：接口、客户版 Excel 里查不到任何成本、毛利的字样和数字
 *   四、只改成本不碰钱：售价、总额、发票号、订单金额都不动；老单子照常能打开
 *
 * 在临时数据库上跑，不碰正式数据。前端同一套算法的测试在 frontend/tests/costing.test.ts。
 */
if (PHP_SAPI !== 'cli') exit;
$db = sys_get_temp_dir() . '/xx_costing_test_' . getmypid() . '.db';
@unlink($db);
putenv("XX_DB_PATH={$db}");
$php = PHP_BINARY;
$cmdOf = fn (string $fn, array $input, int $uid) => 'XX_DB_PATH=' . escapeshellarg($db) . ' ' . escapeshellarg($php) . ' '
    . escapeshellarg(__DIR__ . '/_call.php') . ' ' . escapeshellarg($fn) . ' ' . escapeshellarg(json_encode($input, JSON_UNESCAPED_UNICODE)) . ' ' . $uid;
$call = function (string $fn, array $input, int $uid = 102) use ($cmdOf) {
    $out = (string) shell_exec($cmdOf($fn, $input, $uid) . ' 2>&1');
    $j = json_decode(trim(substr($out, (int) strpos($out, '{'))), true);
    return is_array($j) ? $j : ['success' => false, 'message' => 'RAW: ' . $out];
};
/** 调导出接口，把输出的文件存下来，返回路径 */
$download = function (string $fn, array $input, int $uid = 102) use ($cmdOf) {
    $path = tempnam(sys_get_temp_dir(), 'xx_costing_xlsx_');
    shell_exec($cmdOf($fn, $input, $uid) . ' > ' . escapeshellarg($path) . ' 2>/dev/null');
    return $path;
};

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../includes/helpers.php';
require __DIR__ . '/../includes/freight.php';
require __DIR__ . '/../includes/costing.php';
$d = Database::getInstance();
$d->initialize();
$pdo = $d->getConnection();

$fail = 0;
$ok = function (string $name, bool $cond, string $detail = '') use (&$fail) {
    echo ($cond ? '  ✓ ' : '  ✗ ') . $name . ($cond || $detail === '' ? '' : "  —— {$detail}") . "\n";
    if (!$cond) $fail++;
};
$near = fn ($a, $b) => $a !== null && abs((float) $a - (float) $b) < 0.0001;
/** 这个键在、而且值是 null（没算出数）。注意不能写 ($x ?? 0) === null —— ?? 会把 null 换掉 */
$isNull = fn ($arr, string $k) => is_array($arr) && array_key_exists($k, $arr) && $arr[$k] === null;
$L = fn (float $qty, $cost, float $sell, array $extra = []) => ['qty' => $qty, 'cost_price' => $cost, 'sell_price' => $sell] + $extra;

echo "一、算得对\n";
echo "1. 数量 100、成本 10,000、报价 11,000\n";
$a = costingLine($L(100, 10000, 11000));
$ok('报价金额 1,100,000', $near($a['quote_amount'], 1100000));
$ok('成本金额 1,000,000', $near($a['cost_amount'], 1000000));
$ok('毛利额 100,000', $near($a['profit'], 100000));
$ok('毛利率 9.09%', costingFmtPct($a['margin_pct']) === '9.09%', costingFmtPct($a['margin_pct']));

echo "2. 再加一行：数量 50、成本 20,000、报价 21,000\n";
$b = costingLine($L(50, 20000, 21000));
$ok('这一行毛利额 50,000', $near($b['profit'], 50000));
$ok('这一行毛利率 4.76%', costingFmtPct($b['margin_pct']) === '4.76%', costingFmtPct($b['margin_pct']));
$s = costingSummary([$a, $b]);
$ok('报价合计 2,150,000', $near($s['quote_total'], 2150000));
$ok('成本合计 2,000,000', $near($s['cost_total'], 2000000));
$ok('毛利额合计 150,000', $near($s['profit_total'], 150000));
$ok('整单毛利率 6.98%（毛利额合计 ÷ 报价合计）', costingFmtPct($s['margin_pct']) === '6.98%', costingFmtPct($s['margin_pct']));
$ok('不是各行毛利率的平均 6.93%', number_format(($a['margin_pct'] + $b['margin_pct']) / 2, 2) === '6.93' && costingFmtPct($s['margin_pct']) !== '6.93%');

echo "3. 数量 1、成本 9,000、报价 10,000\n";
$c = costingLine($L(1, 9000, 10000));
$ok('毛利额 1,000', $near($c['profit'], 1000));
$ok('毛利率 10.00%', costingFmtPct($c['margin_pct']) === '10.00%', costingFmtPct($c['margin_pct']));

echo "4. 低于成本：毛利是负数\n";
$n = costingLine($L(10, 12000, 11000));
$ok('毛利额 −10,000', $near($n['profit'], -10000));
$ok('毛利率 −9.09%', costingFmtPct($n['margin_pct']) === '-9.09%', costingFmtPct($n['margin_pct']));

echo "5. 内部保持原始精度，只在显示时取整\n";
$p = costingLine($L(3, 3333.3333, 5000.5));
$ok('成本金额内部是 9,999.9999，没有被取整', $near($p['cost_amount'], 9999.9999));
$ok('显示时印尼盾不带小数：10,000', costingFmtMoney($p['cost_amount'], 'IDR') === '10,000', costingFmtMoney($p['cost_amount'], 'IDR'));
$ok('人民币显示 2 位小数', costingFmtMoney(1234.5, 'CNY') === '1,234.50');

echo "\n二、没填成本 / 报价为 0 不报错\n";
echo "6. 成本为空\n";
foreach ([['空 null', null], ['空串', ''], ['0', 0]] as [$label, $v]) {
    $e = costingLine($L(5, $v, 1000));
    $ok("成本是{$label}：算作没填，不当 0 去算", $e['has_cost'] === false && $e['cost_amount'] === null && $e['profit'] === null && $e['margin_pct'] === null);
}
$e = costingLine($L(5, null, 1000));
$ok('显示「未填成本」', costingFmtMoney($e['cost_amount']) === '未填成本' && costingFmtPct($e['margin_pct'], $e['has_cost']) === '未填成本');
$s = costingSummary([$a, $e]);
$ok('整单有一行没填：成本合计 / 毛利都不出数', $s['complete'] === false && $s['missing_cost_lines'] === 1 && $s['cost_total'] === null && $s['profit_total'] === null && $s['margin_pct'] === null);
$ok('报价合计照常有数', $near($s['quote_total'], 1105000));

echo "7. 报价金额为 0\n";
$z = costingLine($L(5, 1000, 0));
$ok('毛利率是 null，显示「-」', $z['margin_pct'] === null && costingFmtPct($z['margin_pct'], $z['has_cost']) === '-');
$ok('毛利额照算 = −5,000', $near($z['profit'], -5000));
$z0 = costingLine($L(0, 1000, 1000));
$ok('数量为 0 也不报错', $z0['margin_pct'] === null && $near($z0['profit'], 0));
$s = costingSummary([$z, $z0]);
$ok('整单报价合计为 0：毛利率 null，不除以 0', $s['margin_pct'] === null && $near($s['profit_total'], -5000));
$s = costingSummary([]);
$ok('一行都没有：不报错', $s['complete'] === false && $s['margin_pct'] === null && $near($s['quote_total'], 0));
$all = json_encode([$a, $b, $c, $e, $z, $z0, costingSummary([$z]), costingSummary([])]);
$ok('结果里没有 NaN / INF', $all !== false && stripos($all, 'nan') === false && stripos($all, 'inf') === false);

echo "8. 系统自动填的「成本价 = 售价」不算真成本（历史导入 / 快速开票 / 散客报价）\n";
foreach (['imported', 'imported_batch', 'casual', 'direct'] as $t) {
    $ok("{$t}：成本价 = 售价 → 没填", costingHasCost($L(1, 5000, 5000), $t) === false);
}
$ok('这类单填上真实成本（和售价不同）→ 按真成本算', costingHasCost($L(1, 4200, 5000), 'imported') === true);
$ok('这类单里有供货来源的行 → 按真成本算', costingHasCost($L(1, 5000, 5000, ['source_supplier_quote_item_id' => 9]), 'imported') === true);
$ok('对比表生成的单，不加价（成本 = 售价）是真的零毛利', costingHasCost($L(1, 5000, 5000), 'none') === true && $near(costingLine($L(1, 5000, 5000), 'none')['profit'], 0));
$ok('类型可以是 JSON 串', costingQuoteType('{"type":"casual"}') === 'casual' && costingQuoteType(null) === '' && costingQuoteType(['type' => 'flat_pct']) === 'flat_pct');

echo "9. 存量「价内含税」的单先换算成不含税\n";
$t = costingLine($L(1, 9000, 11100), '', costingTaxDivisor(1, 0.11));
$ok('含税价 11,100 ÷ 1.11 = 10,000，毛利 1,000，毛利率 10.00%', $near($t['unit_price'], 10000) && $near($t['profit'], 1000) && costingFmtPct($t['margin_pct']) === '10.00%');
$ok('税另加 / 不涉税的单不换算', costingTaxDivisor(0, 0.11) === 1.0 && costingTaxDivisor(1, 0) === 1.0);

// ================= 下面走真实接口 =================
$pdo->exec("INSERT INTO users (id, username, password_hash, name, role) VALUES (101, 'admin_t', 'x', '管理员', 'admin'), (102, 'sales_t', 'x', '销售', 'sales')");
$pdo->exec("INSERT INTO customers (id, name, company) VALUES (1, '测试客户', '测试客户公司')");
$mkQuote = function (int $id, string $strategy, array $rows, array $extra = []) use ($pdo) {
    $pdo->exec("INSERT INTO inquiries (id, no, customer_id, title, status, created_by, owner_id, tax_included, tax_rate, currency) VALUES ({$id}, 'T-INQ{$id}', 1, '测试', 'quoted', 102, 102, 0, 0.11, 'IDR')");
    $cols = ['id' => $id, 'no' => "T-Q{$id}", 'inquiry_id' => $id, 'customer_id' => 1, 'status' => 'sent', 'total' => 0, 'tax_included' => 0, 'tax_rate' => 0.11,
        'currency' => 'IDR', 'markup_strategy' => $strategy] + $extra;
    $pdo->prepare('INSERT INTO customer_quotes (' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($cols));
    $ins = $pdo->prepare("INSERT INTO customer_quote_items (quote_id, inquiry_item_id, product_name, spec, unit, qty, cost_price, sell_price, markup_amount) VALUES (?, ?, ?, ?, '件', ?, ?, ?, ?)");
    foreach ($rows as $i => [$name, $qty, $cost, $sell]) {
        $iiid = $id * 100 + $i;
        $pdo->exec("INSERT INTO inquiry_items (id, inquiry_id, line_no, product_name, qty) VALUES ({$iiid}, {$id}, " . ($i + 1) . ", '{$name}', {$qty})");
        $ins->execute([$id, $iiid, $name, '规格' . ($i + 1), $qty, $cost, $sell, $cost === null ? null : $sell - $cost]);
    }
    quoteApplyFreight($pdo, $id);
};
$quoteRow = fn (int $id) => $pdo->query("SELECT * FROM customer_quotes WHERE id = {$id}")->fetch();

echo "\n三、客户版拿不到成本\n";
// 报价单 1：验收用的两行。报价单 2：成本用一眼认得出的数，方便在客户版里搜
$mkQuote(1, '{"type":"flat_pct","value":10}', [['钢管', 100, 10000, 11000], ['电缆', 50, 20000, 21000]]);
$mkQuote(2, '{"type":"converted_from_supplier","markup_pct":12,"supplier":"某某供应商"}', [['焊条', 3, 7771, 9990], ['手套', 7, 33391, 40000]]);
// 报价单 2 上的成本和毛利：单价 7771 / 33391，成本金额 23313 / 233737，毛利 6657 / 46263，合计 257050 / 52920
$secrets = ['7771', '33391', '23313', '233737', '6657', '46263', '257050', '52920', '某某供应商'];
$words = ['成本', '毛利', '利润', '加价', '供应商', 'cost', 'profit', 'margin', 'markup', 'supplier'];

echo "10. 内部核算接口（登录的内部页面用）\n";
$r = $call('handle_getQuoteCosting', ['quote_id' => 1]);
$s = $r['data']['summary'] ?? [];
$ok('报价单 1：报价合计 2,150,000 / 成本合计 2,000,000 / 毛利 150,000', $near($s['quote_total'] ?? null, 2150000) && $near($s['cost_total'] ?? null, 2000000) && $near($s['profit_total'] ?? null, 150000), json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('整单毛利率 6.98%', costingFmtPct($s['margin_pct'] ?? null) === '6.98%');
$ok('逐行都有', count($r['data']['lines'] ?? []) === 2 && $near($r['data']['lines'][0]['profit'], 100000) && $near($r['data']['lines'][1]['profit'], 50000));
$ok('接口里没有「加价率」这一项', strpos(json_encode($r, JSON_UNESCAPED_UNICODE), '加价率') === false && stripos(json_encode($r), 'markup') === false);

echo "11. 报价单接口：打印导出页带 view=customer，服务端就把成本去掉\n";
$full = $call('handle_getCustomerQuote', ['id' => 2]);
$ok('不带 view（内部页面）：照旧有成本价', isset($full['data']['items'][0]['cost_price']) && $near($full['data']['items'][0]['cost_price'], 7771));
$cv = $call('handle_getCustomerQuote', ['id' => 2, 'view' => 'customer']);
$json = json_encode($cv, JSON_UNESCAPED_UNICODE);
$ok('客户版取到了', !empty($cv['success']) && count($cv['data']['items'] ?? []) === 2 && ($cv['data']['view'] ?? '') === 'customer');
$keys = [];
array_walk_recursive($cv, function ($v, $k) use (&$keys) { $keys[(string) $k] = 1; });
$walkKeys = function ($arr) use (&$walkKeys, &$keys) { foreach ((array) $arr as $k => $v) { $keys[(string) $k] = 1; if (is_array($v)) $walkKeys($v); } };
$walkKeys($cv);
$badKeys = array_values(array_filter(array_keys($keys), fn ($k) => preg_match('/cost|markup|profit|margin|supplier|costing/i', $k)));
$ok('客户版里没有任何带 cost / markup / profit / margin / supplier 的字段', $badKeys === [], implode(',', $badKeys));
$hit = array_values(array_filter($secrets, fn ($x) => strpos($json, $x) !== false));
$ok('客户版里搜不到任何成本、毛利的数字和供应商名', $hit === [], implode(',', $hit));
$ok('客户要看的都还在：品名 / 规格 / 数量 / 单位 / 单价 / 总额', ($cv['data']['items'][0]['product_name'] ?? '') === '焊条' && $near($cv['data']['items'][0]['sell_price'], 9990) && $near($cv['data']['total'], 309970));

echo "12. 客户版 Excel：只有 6 列，文件里搜不到成本毛利\n";
$xlsxParts = function (string $path): array {
    $z = new ZipArchive();
    if ($z->open($path) !== true) return [];
    $out = [];
    for ($i = 0; $i < $z->numFiles; $i++) { $n = $z->getNameIndex($i); $out[$n] = (string) $z->getFromIndex($i); }
    $z->close();
    return $out;
};
$f = $download('handle_exportQuoteExcel', ['quote_id' => 2]);
$parts = $xlsxParts($f);
@unlink($f);
$sheet = $parts['xl/worksheets/sheet1.xml'] ?? '';
$ok('导出成功，是个 xlsx', $sheet !== '', '没解出 sheet1');
$names = array_keys($parts);
sort($names);
$ok('文件里只有一张表，没有隐藏表 / 批注 / 文件属性',
    $names === ['[Content_Types].xml', '_rels/.rels', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/workbook.xml', 'xl/worksheets/sheet1.xml'], implode(' | ', $names));
$allXml = implode("\n", $parts);
$ok('没有公式、没有隐藏列 / 隐藏行 / 隐藏表', strpos($sheet, '<f>') === false && strpos($sheet, '<f ') === false && stripos($allXml, 'hidden') === false && stripos($allXml, 'state=') === false);
preg_match_all('/<t xml:space="preserve">([^<]*)<\/t>/u', $sheet, $m);
$texts = array_map(fn ($x) => html_entity_decode($x, ENT_QUOTES | ENT_XML1, 'UTF-8'), $m[1]);
$hdr = array_search('产品名称', $texts, true);
$ok('表头正好是这 6 列', $hdr !== false && array_slice($texts, $hdr, 6) === ['产品名称', '规格', '数量', '单位', '报价单价(Rp)', '报价金额(Rp)'], implode(' | ', array_slice($texts, (int) $hdr, 8)));
preg_match_all('/<c r="([A-Z]+)\d+"/', $sheet, $mc);
$ok('整张表最多用到 F 列', max(array_map('strlen', $mc[1])) === 1 && max($mc[1]) === 'F', implode(',', array_unique($mc[1])));
$hitW = array_values(array_filter($words, fn ($w) => stripos($allXml, $w) !== false));
$ok('整个文件里没有 成本 / 毛利 / 利润 / 加价 / 供应商 的字样', $hitW === [], implode(',', $hitW));
$hit = array_values(array_filter($secrets, fn ($x) => strpos($allXml, $x) !== false));
$ok('整个文件里搜不到任何成本、毛利的数字', $hit === [], implode(',', $hit));
$ok('客户的单价、金额、合计都在', strpos($sheet, '<v>9990</v>') !== false && strpos($sheet, '<v>29970</v>') !== false && strpos($sheet, '<v>280000</v>') !== false && strpos($sheet, '<v>309970</v>') !== false);

echo "13. 内部版 Excel：写明不要发给客户，带 4 列内部核算和合计\n";
$f = $download('handle_exportQuoteInternalExcel', ['quote_id' => 1]);
$parts = $xlsxParts($f);
@unlink($f);
$sheet = $parts['xl/worksheets/sheet1.xml'] ?? '';
preg_match_all('/<t xml:space="preserve">([^<]*)<\/t>/u', $sheet, $m);
$texts = array_map(fn ($x) => html_entity_decode($x, ENT_QUOTES | ENT_XML1, 'UTF-8'), $m[1]);
$ok('第一行写着「内部版（含成本），不要发给客户」', strpos((string) ($texts[0] ?? ''), '内部版（含成本），不要发给客户') !== false, (string) ($texts[0] ?? ''));
$ok('表名也标了内部版', strpos($parts['xl/workbook.xml'] ?? '', '内部版-不要发给客户') !== false);
$hdr = array_search('产品名称', $texts, true);
$ok('表头 = 客户版 6 列 + 供应商成本单价 / 成本金额 / 毛利额 / 毛利率',
    $hdr !== false && array_slice($texts, $hdr, 10) === ['产品名称', '规格', '数量', '单位', '报价单价(Rp)', '报价金额(Rp)', '供应商成本单价(Rp)', '成本金额(Rp)', '毛利额(Rp)', '毛利率'],
    implode(' | ', array_slice($texts, (int) $hdr, 10)));
$ok('逐行毛利率 9.09% / 4.76%，整单 6.98%', in_array('9.09%', $texts, true) && in_array('4.76%', $texts, true) && in_array('6.98%', $texts, true));
$ok('合计：报价 2,150,000 / 成本 2,000,000 / 毛利 150,000', strpos($sheet, '<v>2150000</v>') !== false && strpos($sheet, '<v>2000000</v>') !== false && strpos($sheet, '<v>150000</v>') !== false);
$ok('没有「加价率」', strpos(implode("\n", $parts), '加价率') === false);
$ok('没有 NaN / INF / #DIV', !preg_match('/NAN|INF|#DIV/i', preg_replace('/<[^>]+>/', ' ', $sheet)));

echo "14. 新接口都要登录，客户 / 供应商 / 没登录的人调不到\n";
$h = (string) file_get_contents(__DIR__ . '/../api/handler.php');
preg_match('/\$publicActions = \[(.*?)\];/s', $h, $pm);
preg_match('/\$vendorActions = \[(.*?)\];/s', $h, $vm);
$open = ($pm[1] ?? 'x') . ($vm[1] ?? 'x');
foreach (['getQuoteCosting', 'saveQuoteCosts', 'exportQuoteExcel', 'exportQuoteInternalExcel', 'getCustomerQuote', 'getOrder', 'listOrders'] as $act) {
    $ok("{$act} 不在公开 / 供应商门户的白名单里", strpos($open, "'{$act}'") === false && strpos($h, "case '{$act}'") !== false);
}
foreach (['public_quote.php', 'vendor_inquiry.php'] as $file) {
    $src = (string) file_get_contents(__DIR__ . '/../api/handlers/' . $file);
    $ok("对外接口 {$file} 里不碰成本、毛利字段", !preg_match('/cost_price|markup_amount|profit|costing|quoteCosting/i', $src));
}

echo "\n四、只改成本不碰钱；老单子照常能打开\n";
echo "15. 已开单、已开票（锁定）的报价单，销售补成本\n";
$mkQuote(3, '{"type":"flat_pct","value":10}', [['石膏板', 40, 0, 50000], ['龙骨', 200, 6000, 7500]]);
$pdo->exec("UPDATE customer_quotes SET status = 'confirmed', deal_status = 'won', invoice_no = 'INV-T-3', invoice_amount = total, invoice_issued_at = datetime('now','localtime') WHERE id = 3");
$pdo->exec("INSERT INTO orders (id, no, quote_id, customer_id, status, total_amount, currency) VALUES (3, 'T-SO3', 3, 1, 'pending_payment', " . (float) $quoteRow(3)['total'] . ", 'IDR')");
$before = $quoteRow(3);
$r = $call('handle_getQuoteCosting', ['quote_id' => 3]);
$ok('补之前：第一行没填成本，整单毛利不出数', ($r['data']['lines'][0]['has_cost'] ?? null) === false && $isNull($r['data']['summary'] ?? null, 'profit_total') && ($r['data']['summary']['missing_cost_lines'] ?? 0) === 1);
$itemIds = array_map('intval', array_column($pdo->query("SELECT id FROM customer_quote_items WHERE quote_id = 3 ORDER BY id")->fetchAll(), 'id'));
$r = $call('handle_saveQuoteCosts', ['quote_id' => 3, 'costs' => [['item_id' => $itemIds[0], 'cost_price' => 42000], ['item_id' => $itemIds[1], 'cost_price' => 6000]]]);
$ok('保存成功，只改了 1 行（另一行没变）', !empty($r['success']) && ($r['changed'] ?? 0) === 1, json_encode($r, JSON_UNESCAPED_UNICODE));
$s = $r['data']['summary'] ?? [];
$ok('补完：报价合计 3,500,000 / 成本合计 2,880,000 / 毛利 620,000 / 17.71%', $near($s['quote_total'] ?? null, 3500000) && $near($s['cost_total'] ?? null, 2880000) && $near($s['profit_total'] ?? null, 620000) && costingFmtPct($s['margin_pct'] ?? null) === '17.71%');
$after = $quoteRow(3);
$ok('报价总额没变', $near($after['total'], $before['total']));
$ok('发票号、开票金额没变（没有被作废）', $after['invoice_no'] === 'INV-T-3' && $near($after['invoice_amount'], $before['invoice_amount']) && empty($after['invoice_void_at']));
$ok('订单金额没变', $near($pdo->query("SELECT total_amount FROM orders WHERE id = 3")->fetchColumn(), $before['total']));
$ok('售价、数量、含运费小计都没变', (int) $pdo->query("SELECT COUNT(*) FROM customer_quote_items WHERE quote_id = 3 AND ((qty = 40 AND sell_price = 50000 AND line_total = 2000000) OR (qty = 200 AND sell_price = 7500 AND line_total = 1500000))")->fetchColumn() === 2);
$ok('markup_amount 跟着成本更新（售价 − 成本）', $near($pdo->query("SELECT markup_amount FROM customer_quote_items WHERE id = {$itemIds[0]}")->fetchColumn(), 8000));
$ok('操作日志里留了一条', (int) $pdo->query("SELECT COUNT(*) FROM op_logs WHERE entity = 'customer_quote' AND entity_id = 3 AND action = 'update_costs' AND user_id = 102")->fetchColumn() === 1);
$r = $call('handle_saveQuoteCosts', ['quote_id' => 3, 'costs' => [['item_id' => $itemIds[0], 'cost_price' => -1]]]);
$ok('成本填负数：拒绝', empty($r['success']));
$r = $call('handle_saveQuoteCosts', ['quote_id' => 3, 'costs' => [['item_id' => 1, 'cost_price' => 5]]]);
$ok('拿别的报价单的明细行来改：拒绝', empty($r['success']) && $near($pdo->query("SELECT cost_price FROM customer_quote_items WHERE id = 1")->fetchColumn(), 10000));
$r = $call('handle_saveQuoteCosts', ['quote_id' => 3, 'costs' => [['item_id' => $itemIds[0], 'cost_price' => '']]]);
$ok('把成本清空：回到「未填成本」，整单毛利不出数', !empty($r['success']) && ($r['data']['lines'][0]['has_cost'] ?? null) === false && $isNull($r['data']['summary'] ?? null, 'profit_total'));
$call('handle_saveQuoteCosts', ['quote_id' => 3, 'costs' => [['item_id' => $itemIds[0], 'cost_price' => 42000]]]);

echo "16. 订单列表 / 订单详情带整单毛利\n";
$r = $call('handle_listOrders', ['page' => 1, 'page_size' => 50]);
$o = null;
foreach (($r['items'] ?? []) as $x) if ((int) $x['id'] === 3) $o = $x;
$ok('订单列表：毛利额 620,000、毛利率 17.71%', $o && $near($o['costing']['profit_total'] ?? null, 620000) && costingFmtPct($o['costing']['margin_pct'] ?? null) === '17.71%', json_encode($o['costing'] ?? null));
$r = $call('handle_getOrder', ['id' => 3]);
$s = $r['costing']['summary'] ?? [];
$ok('订单详情：报价合计 / 成本合计 / 毛利额 / 毛利率', $near($s['quote_total'] ?? null, 3500000) && $near($s['cost_total'] ?? null, 2880000) && $near($s['profit_total'] ?? null, 620000) && costingFmtPct($s['margin_pct'] ?? null) === '17.71%');
// 订单里改数量、改价、增删明细走的是「修改报价单」，毛利实时按明细算，所以改完自动跟着变
$r = $call('handle_updateQuoteItems', ['quote_id' => 3, 'reason' => '客户加量', 'items' => [
    ['inquiry_item_id' => 300, 'product_name' => '石膏板', 'spec' => '规格1', 'unit' => '件', 'qty' => 50, 'cost_price' => 42000, 'sell_price' => 50000],
    ['inquiry_item_id' => 301, 'product_name' => '龙骨', 'spec' => '规格2', 'unit' => '件', 'qty' => 200, 'cost_price' => 6000, 'sell_price' => 8000],
    ['product_name' => '自攻钉', 'spec' => '', 'unit' => '盒', 'qty' => 10, 'cost_price' => 30000, 'sell_price' => 28000],
]], 101);
$ok('改数量 / 改价 / 加一行（管理员改锁定的单）', !empty($r['success']), $r['message'] ?? '');
$r = $call('handle_getOrder', ['id' => 3]);
$s = $r['costing']['summary'] ?? [];
// 50×50000 + 200×8000 + 10×28000 = 4,380,000；成本 50×42000 + 200×6000 + 10×30000 = 3,600,000
$ok('毛利跟着重算：报价 4,380,000 / 成本 3,600,000 / 毛利 780,000 / 17.81%', $near($s['quote_total'] ?? null, 4380000) && $near($s['cost_total'] ?? null, 3600000) && $near($s['profit_total'] ?? null, 780000) && costingFmtPct($s['margin_pct'] ?? null) === '17.81%', json_encode($s));
$neg = array_values(array_filter($r['costing']['lines'] ?? [], fn ($l) => $l['product_name'] === '自攻钉'));
$ok('低于成本的那行毛利是负的（−20,000）', $neg && $near($neg[0]['profit'], -20000));

echo "16b. 合同打印页（也是给客户的）：订单、报价单都走客户版\n";
$pdo->exec("UPDATE orders SET cost_amount = 3600001, supplier_name = '某某供应商', factory_rebate_amount = 780001 WHERE id = 3");
$r = $call('handle_createContract', ['order_id' => 3], 101);
$ct = $call('handle_getContract', ['id' => (int) ($r['id'] ?? 0)], 102);
$ok('合同能打开，货品清单在', !empty($ct['success']) && count($ct['data']['quote']['items'] ?? []) === 3, json_encode($ct['message'] ?? $r, JSON_UNESCAPED_UNICODE));
$keys = [];
$walkKeys($ct);
$badKeys = array_values(array_filter(array_keys($keys), fn ($k) => preg_match('/cost|markup|profit|margin|supplier|costing|rebate|commission/i', $k)));
$ok('合同接口里没有成本 / 毛利 / 供应商 / 返佣字段', $badKeys === [], implode(',', $badKeys));
$cj = json_encode($ct, JSON_UNESCAPED_UNICODE);
$hit = array_values(array_filter(['42000', '6000', '30000', '3600001', '780001', '某某供应商'], fn ($x) => strpos($cj, '"' . $x . '"') !== false || strpos($cj, ':' . $x . ',') !== false || strpos($cj, $x . '.0') !== false || ($x === '某某供应商' && strpos($cj, $x) !== false)));
$ok('合同接口里搜不到成本单价、成本合计、返佣金额、供应商名', $hit === [], implode(',', $hit));

echo "17. 运费加进单价：毛利按分摊前的货物单价算，客户版给的是含运费单价\n";
$mkQuote(4, '{"type":"flat_pct","value":10}', [['A', 100, 40000, 50000], ['B', 10, 400000, 500000]]);
$pdo->exec("UPDATE customer_quotes SET freight_mode = 'in_price', freight_amount = 1000000 WHERE id = 4");
quoteApplyFreight($pdo, 4);
$ok('报价总额含运费 = 11,000,000', $near($quoteRow(4)['total'], 11000000));
$r = $call('handle_getQuoteCosting', ['quote_id' => 4]);
$s = $r['data']['summary'] ?? [];
$ok('内部核算：报价合计 10,000,000（不含运费）/ 成本 8,000,000 / 毛利 2,000,000 / 20.00%', $near($s['quote_total'] ?? null, 10000000) && $near($s['cost_total'] ?? null, 8000000) && $near($s['profit_total'] ?? null, 2000000) && costingFmtPct($s['margin_pct'] ?? null) === '20.00%', json_encode($s));
$ok('逐行用的是分摊前的单价 50,000 / 500,000', $near($r['data']['lines'][0]['unit_price'] ?? null, 50000) && $near($r['data']['lines'][1]['unit_price'] ?? null, 500000));
$f = $download('handle_exportQuoteExcel', ['quote_id' => 4]);
$sheet = $xlsxParts($f)['xl/worksheets/sheet1.xml'] ?? '';
@unlink($f);
$ok('客户版 Excel：含运费单价 55,000 / 550,000，合计 11,000,000', strpos($sheet, '<v>55000</v>') !== false && strpos($sheet, '<v>550000</v>') !== false && strpos($sheet, '<v>11000000</v>') !== false);

echo "18. 老单子：没有成本的旧报价、旧订单照常能打开，成本显示未填\n";
$mkQuote(5, '{"type":"imported"}', [['历史货品', 1, 8800000, 8800000]]);              // 历史导入：系统自动写的 成本价 = 售价
$pdo->exec("INSERT INTO orders (id, no, quote_id, customer_id, status, total_amount, currency, cost_amount) VALUES (5, 'T-SO5', 5, 1, 'completed', 8800000, 'IDR', 0)");
$mkQuote(6, '', [['很老的单', 2, null, 1500]]);                                          // 成本列是 NULL、连类型都没有
$pdo->exec("INSERT INTO orders (id, no, quote_id, customer_id, status, total_amount, currency) VALUES (6, 'T-SO6', 6, 1, 'completed', 3000, 'IDR')");
foreach ([5 => '历史导入的单', 6 => '成本是空的老单'] as $id => $label) {
    $q = $call('handle_getCustomerQuote', ['id' => $id]);
    $cv = $call('handle_getCustomerQuote', ['id' => $id, 'view' => 'customer']);
    $o = $call('handle_getOrder', ['id' => $id]);
    $ok("{$label}：报价单（内部 / 客户版）和订单详情都能打开", !empty($q['success']) && !empty($cv['success']) && !empty($o['success']), json_encode([$q['message'] ?? '', $cv['message'] ?? '', $o['message'] ?? ''], JSON_UNESCAPED_UNICODE));
    $s = $o['costing']['summary'] ?? [];
    $ok("{$label}：成本未填，毛利不计算", ($s['complete'] ?? null) === false && $isNull($s, 'profit_total') && $isNull($s, 'cost_total') && $isNull($s, 'margin_pct') && ($o['costing']['lines'][0]['has_cost'] ?? null) === false);
}
$r = $call('handle_listOrders', ['page' => 1, 'page_size' => 50]);
$ok('订单列表照常列得出来（3 张），没填成本的单 costing 里毛利是 null', !empty($r['success']) && count($r['items'] ?? []) === 3
    && count(array_filter($r['items'], fn ($x) => in_array((int) $x['id'], [5, 6], true) && $isNull($x['costing'] ?? null, 'profit_total'))) === 2, (string) count($r['items'] ?? []));
$f = $download('handle_exportQuoteInternalExcel', ['quote_id' => 6]);
$sheet = $xlsxParts($f)['xl/worksheets/sheet1.xml'] ?? '';
@unlink($f);
$ok('老单导出内部版：显示「未填成本」，没有 NaN / INF / #DIV', strpos($sheet, '未填成本') !== false && !preg_match('/NAN|INF|#DIV/i', preg_replace('/<[^>]+>/', ' ', $sheet)));
$ok('没有批量改历史数据：老单的成本价还是原样', $near($pdo->query("SELECT cost_price FROM customer_quote_items WHERE quote_id = 5")->fetchColumn(), 8800000) && $pdo->query("SELECT cost_price FROM customer_quote_items WHERE quote_id = 6")->fetchColumn() === null);

@unlink($db);
@unlink($db . '-wal');
@unlink($db . '-shm');
echo $fail ? "\n✗ {$fail} 项失败\n" : "\n✓ 全部通过\n";
exit($fail ? 1 : 0);
