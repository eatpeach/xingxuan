<?php
/**
 * 周报测试（20261218）：php backend/tests/weekly_report_test.php
 *
 * 守住：
 *   一、统计周的边界：周五 20:00 雅加达 = 库里 21:00 北京时间；20:59 算这周，21:00 算下周
 *   二、业绩只算确认到账的单；毛利只算有真实成本的单（没填成本、成本=售价的单单独列出来，不当 0 算）；我方承担的运费从毛利里扣
 *   三、谁的客户：进线转化来的算进线负责人，其余算客户负责人
 *   四、销售只看自己的；接口只读，不改任何数据
 *
 * 在临时数据库上跑，不碰正式数据。
 */
if (PHP_SAPI !== 'cli') exit;
$db = sys_get_temp_dir() . '/xx_weekly_test_' . getmypid() . '.db';
@unlink($db);
putenv("XX_DB_PATH={$db}");
$php = PHP_BINARY;
$call = function (string $fn, array $input, int $uid = 301) use ($db, $php) {
    $cmd = 'XX_DB_PATH=' . escapeshellarg($db) . ' ' . escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/_call.php') . ' '
        . escapeshellarg($fn) . ' ' . escapeshellarg(json_encode($input, JSON_UNESCAPED_UNICODE)) . ' ' . $uid;
    $out = (string) shell_exec($cmd . ' 2>&1');
    $j = json_decode(trim(substr($out, (int) strpos($out, '{'))), true);
    return is_array($j) ? $j : ['success' => false, 'message' => 'RAW: ' . $out];
};

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../includes/helpers.php';
require __DIR__ . '/../includes/costing.php';
require __DIR__ . '/../api/handlers/weekly_report.php';
$d = Database::getInstance();
$d->initialize();
$pdo = $d->getConnection();

$fail = 0;
$ok = function (string $name, bool $cond, string $detail = '') use (&$fail) {
    echo ($cond ? '  ✓ ' : '  ✗ ') . $name . ($cond || $detail === '' ? '' : "  —— {$detail}") . "\n";
    if (!$cond) $fail++;
};
$near = fn ($a, $b) => $a !== null && abs((float) $a - (float) $b) < 0.01;

echo "一、统计周的边界\n";
$w = weeklyWindow('2026-12-18');
$ok('周五 12-18 那一周：12-11 21:00 → 12-18 21:00（北京时间）', $w['start'] === '2026-12-11 21:00:00' && $w['end'] === '2026-12-18 21:00:00', json_encode($w));
$ok('传周三也落到它那周的周五', weeklyWindow('2026-12-16')['friday'] === '2026-12-18');
$ok('周四晚上打开 = 本周五截止', weeklyWindow(null, strtotime('2026-12-17 23:30:00'))['friday'] === '2026-12-18');
$ok('周五 20:59（北京）还是本周', weeklyWindow(null, strtotime('2026-12-18 20:59:00'))['friday'] === '2026-12-18');
$ok('周五 21:00（北京，= 雅加达 20:00）开始算下周', weeklyWindow(null, strtotime('2026-12-18 21:00:00'))['friday'] === '2026-12-25');
$ok('周六打开 = 下周五截止', weeklyWindow(null, strtotime('2026-12-19 10:00:00'))['friday'] === '2026-12-25');

// ---------- 造数据 ----------
$pdo->exec("INSERT INTO users (id, username, password_hash, name, role, branch_id) VALUES
    (301, 'adm_w', 'x', '管理员W', 'admin', 1), (302, 'xr_w', 'x', '曦冉W', 'sales', 1),
    (303, 'mjh_w', 'x', '马俊豪W', 'sales', 1), (304, 'zj_w', 'x', '周洁W', 'sales', 1)");
// 客户 1：曦冉的进线转化来的，客户负责人是马俊豪 → 算曦冉的
// 客户 2：老客户，负责人周洁；客户 3：负责人马俊豪
$pdo->exec("INSERT INTO customers (id, name, short_name, owner_id, branch_id) VALUES
    (1, '林总公司', '林总', 303, 1), (2, '徐总公司', '徐总', 304, 1), (3, '沈总公司', '沈总', 303, 1)");
$pdo->exec("INSERT INTO leads (id, lead_date, name, source, level, owner_id, status, converted_customer_id, created_at) VALUES
    (1, '2026-11-20', '林总', 'douyin', 'precise', 302, 'won', 1, '2026-11-20 10:00:00')");

$qid = 0;
/** 一张报价单 + 订单。$lines: [[qty, cost, sell], ...] */
$mk = function (int $cust, array $lines, string $confirmedAt = null, string $freightMode = 'collect', float $freight = 0, string $status = 'in_progress') use ($pdo, &$qid) {
    $qid++;
    $pdo->exec("INSERT INTO inquiries (id, no, customer_id, title, status) VALUES ({$qid}, 'W-INQ{$qid}', {$cust}, '测试{$qid}', 'won')");
    $total = 0;
    foreach ($lines as $l) $total += $l[0] * $l[2];
    $pdo->prepare("INSERT INTO customer_quotes (id, no, inquiry_id, customer_id, status, markup_strategy, total, freight_mode, freight_amount, tax_included, tax_rate)
        VALUES (?, ?, ?, ?, 'sent', '{\"type\":\"none\"}', ?, ?, ?, 0, 0.11)")->execute([$qid, "W-Q{$qid}", $qid, $cust, $total, $freightMode, $freight]);
    foreach ($lines as $i => $l) {
        $iid = $qid * 10 + $i;
        $pdo->exec("INSERT INTO inquiry_items (id, inquiry_id, line_no, product_name, qty) VALUES ({$iid}, {$qid}, {$i}, '货{$i}', {$l[0]})");
        $pdo->prepare("INSERT INTO customer_quote_items (quote_id, inquiry_item_id, product_name, qty, cost_price, sell_price, source_supplier_quote_item_id) VALUES (?, ?, ?, ?, ?, ?, 1)")
            ->execute([$qid, $iid, "货{$i}", $l[0], $l[1], $l[2]]);
    }
    $pdo->prepare("INSERT INTO orders (id, no, quote_id, customer_id, status, total_amount, currency, deal_confirmed_at, created_at)
        VALUES (?, ?, ?, ?, ?, ?, 'IDR', ?, '2026-12-10 10:00:00')")->execute([$qid, "W-SO{$qid}", $qid, $cust, $status, $total, $confirmedAt]);
    return $qid;
};
// 本周（12-11 21:00 → 12-18 21:00）
$a = $mk(1, [[100, 10000, 11000]], '2026-12-18 20:59:59');                 // 曦冉：毛利 100,000，最后一秒
$b = $mk(2, [[10, 100000, 100000]], '2026-12-15 10:00:00');                // 周洁：成本=售价 → 不算毛利
$c = $mk(3, [[5, 0, 200000]], '2026-12-12 09:00:00');                      // 马俊豪：没填成本
$e = $mk(3, [[10, 50000, 60000]], '2026-12-11 21:00:00', 'absorb', 30000); // 马俊豪：毛利 100,000 − 运费 30,000，第一秒
// 不算本周的
$mk(1, [[1, 1000, 2000]], '2026-12-11 20:59:59');                          // 上周最后一秒
$mk(1, [[1, 1000, 2000]], '2026-12-18 21:00:00');                          // 下周第一秒
$pend = $mk(2, [[3, 1000, 9000000]], null);                                // 已开单未到账
$mk(2, [[1, 1000, 5000]], '2026-12-14 12:00:00', 'collect', 0, 'cancelled'); // 取消的单不算

// 进线：本周 2 条（曦冉 1、马俊豪 1），上周 1 条
$pdo->exec("INSERT INTO leads (lead_date, name, source, level, owner_id, status, created_at) VALUES
    ('2026-12-15', '新客A', 'douyin', 'precise', 302, 'new', '2026-12-15 11:00:00'),
    ('2026-12-18', '新客B', 'shipinhao', 'normal', 303, 'new', '2026-12-18 20:30:00'),
    ('2026-12-18', '新客C', 'shipinhao', 'normal', 303, 'new', '2026-12-18 21:30:00'),
    ('2026-12-10', '旧客D', 'douyin', 'normal', 302, 'new', '2026-12-20 09:00:00')");

$countRows = fn () => implode(',', array_map(fn ($t) => (int) $pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn(),
    ['orders', 'customer_quotes', 'customer_quote_items', 'leads', 'lead_steps', 'customers', 'op_logs']));
$before = $countRows();
$sumBefore = (string) $pdo->query("SELECT SUM(cost_price) || '|' || SUM(sell_price) FROM customer_quote_items")->fetchColumn();

echo "二、业绩和毛利\n";
$r = $call('handle_weeklyReport', ['week_end' => '2026-12-18']);
$ok('接口成功', !empty($r['success']), $r['message'] ?? '');
$D = $r['data'] ?? [];
$nos = array_column($D['deals'] ?? [], 'no');
$ok('本周到账 4 单（含 20:59:59 和 21:00:00 两个边界）', count($nos) === 4 && in_array("W-SO{$a}", $nos) && in_array("W-SO{$e}", $nos), json_encode($nos));
$T = $D['totals'][0] ?? [];
$ok('到账金额 = 1,100,000 + 1,000,000 + 1,000,000 + 600,000', $near($T['amount'] ?? null, 3700000), (string) ($T['amount'] ?? ''));
$ok('毛利只算有真实成本的 2 单：100,000 + (100,000 − 30,000)', $near($T['profit'] ?? null, 170000) && ($T['profit_orders'] ?? 0) === 2, json_encode($T));
$ok('毛利率 = 170,000 ÷ (1,100,000 + 600,000)', $near($T['margin_pct'] ?? null, 170000 / 1700000 * 100), (string) ($T['margin_pct'] ?? ''));
$ok('没算毛利的 2 单', ($T['no_profit_orders'] ?? 0) === 2);
$states = [];
foreach ($D['deals'] ?? [] as $x) $states[$x['no']] = $x['profit_state'];
$ok('成本=售价 的单标出来', ($states["W-SO{$b}"] ?? '') === 'cost_eq_sell', json_encode($states));
$ok('没填成本的单标出来', ($states["W-SO{$c}"] ?? '') === 'missing_cost');
$ok('要补成本的清单里正好这 2 单', count($D['need_cost'] ?? []) === 2);
$ok('已开单未到账的单在催款清单里', in_array("W-SO{$pend}", array_column($D['pending'] ?? [], 'no')));
$ok('取消的单哪都不算', !in_array('W-SO8', $nos));

echo "三、谁的客户\n";
$own = [];
foreach ($D['deals'] ?? [] as $x) $own[$x['no']] = $x['owner'];
$ok('进线转化来的客户算进线负责人（曦冉），不算客户负责人（马俊豪）', ($own["W-SO{$a}"] ?? '') === '曦冉W', json_encode($own, JSON_UNESCAPED_UNICODE));
$ok('老客户算客户负责人', ($own["W-SO{$b}"] ?? '') === '周洁W' && ($own["W-SO{$c}"] ?? '') === '马俊豪W');

echo "四、进线\n";
$ln = array_column($D['leads'] ?? [], 'name');
$ok('本周进线 2 条：周五 20:30 雅加达前录的算，21:30（北京）录的算下周', count($ln) === 2 && in_array('新客B', $ln) && !in_array('新客C', $ln), json_encode($ln, JSON_UNESCAPED_UNICODE));
$ok('补录的老进线按进线日期算（不算本周）', !in_array('旧客D', $ln));
$tr = $D['trend'] ?? [];
$ok('走势 8 周，最后一周是本周', count($tr) === 8 && end($tr)['friday'] === '2026-12-18');
$ok('走势里本周 4 单、上周 1 单', (end($tr)['orders'] ?? 0) === 4 && ($tr[6]['orders'] ?? 0) === 1, json_encode(array_slice($tr, 6)));

echo "五、权限和只读\n";
$s = $call('handle_weeklyReport', ['week_end' => '2026-12-18'], 303);
$sn = array_column($s['data']['deals'] ?? [], 'no');
$ok('销售马俊豪只看到自己名下客户的单（客户 1、3）', count($sn) === 3 && !in_array("W-SO{$b}", $sn), json_encode($sn));
$ok('销售马俊豪只看到自己的进线', array_column($s['data']['leads'] ?? [], 'name') === ['新客B']);
$ok('没传周 = 当前这一周，也能打开', !empty($call('handle_weeklyReport', [])['success']));
$ok('接口没新增 / 删除任何数据', $countRows() === $before, $before . ' → ' . $countRows());
$ok('接口没改任何成本 / 售价', (string) $pdo->query("SELECT SUM(cost_price) || '|' || SUM(sell_price) FROM customer_quote_items")->fetchColumn() === $sumBefore);

@unlink($db);
@unlink($db . '-wal');
@unlink($db . '-shm');
echo $fail ? "\n✗ {$fail} 项没通过\n" : "\n✓ 全部通过\n";
exit($fail ? 1 : 0);
