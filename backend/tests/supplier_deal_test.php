<?php
/**
 * 供应商成交测试（20261224）：php backend/tests/supplier_deal_test.php
 *
 * 守住：
 *   一、户名归一：标点 / PT / 空格不影响；被银行截断的长户名认得回来；短名字不乱认
 *   二、金额：付出去的减掉退回来的；同一份流水再导一次不会重复；不算供应商的户名不进来
 *   三、一单怎么算：定金 + 尾款合一单；顶到银行单笔上限拆成几笔的合一单；月结按明细拆开；最大的一单取得对
 *   四、客户直付工厂的单也算，一单几家的按货款比例分
 *   五、自动对单：一盾不差、而且只有一张单对得上才填；供应商对不上的不填
 *   六、历史价：没录真实成本（成本 = 售价）的不算，除非付款证明了就是这个价；付款认出了真正的供应商就用它
 *   七、权限：默认只有管理员；给供应商看的导出不带客户、单号
 *   八、不改订单、报价、收款的任何数据
 *
 * 在临时数据库上跑，不碰正式数据。户名、金额、货全是编的。
 */
if (PHP_SAPI !== 'cli') exit;
$db = sys_get_temp_dir() . '/xx_supplier_deal_test_' . getmypid() . '.db';
@unlink($db);
putenv("XX_DB_PATH={$db}");
$php = PHP_BINARY;
$raw = function (string $fn, array $input, int $uid = 401, int $branch = 0) use ($db, $php) {
    $cmd = 'XX_DB_PATH=' . escapeshellarg($db) . ($branch ? " XX_BRANCH={$branch}" : '') . ' ' . escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/_call.php') . ' '
        . escapeshellarg($fn) . ' ' . escapeshellarg(json_encode($input, JSON_UNESCAPED_UNICODE)) . ' ' . $uid;
    return (string) shell_exec($cmd . ' 2>/dev/null');
};
$call = function (string $fn, array $input, int $uid = 401, int $branch = 0) use ($raw) {
    $out = $raw($fn, $input, $uid, $branch);
    $j = json_decode(trim(substr($out, (int) strpos($out, '{'))), true);
    return is_array($j) ? $j : ['success' => false, 'message' => 'RAW: ' . $out];
};

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../includes/helpers.php';
foreach (glob(__DIR__ . '/../includes/*.php') as $f) require_once $f;
require_once __DIR__ . '/../api/handlers/supplier_deal.php';
$d = Database::getInstance();
$d->initialize();
$pdo = $d->getConnection();

$fail = 0;
$ok = function (string $name, bool $cond, $detail = '') use (&$fail) {
    echo ($cond ? '  ✓ ' : '  ✗ ') . $name . ($cond || $detail === '' ? '' : '  —— ' . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE))) . "\n";
    if (!$cond) $fail++;
};
$near = fn ($a, $b) => $a !== null && abs((float) $a - (float) $b) < 0.5;
$row = function (array $r, string $name) {
    foreach ($r['rows'] ?? [] as $x) if ($x['name'] === $name) return $x;
    return null;
};

// ---------- 造数据 ----------
$pdo->exec("INSERT INTO users (id, username, password_hash, name, role, branch_id) VALUES
    (401, 'adm_s', 'x', '管理员S', 'admin', 1), (402, 'sal_s', 'x', '销售S', 'sales', 1), (403, 'fin_s', 'x', '财务S', 'finance', 1)");
$pdo->exec("INSERT INTO suppliers (id, code, name, category) VALUES
    (11, '9911', '编的钢厂', '钢材、方管'), (12, '9912', '物资供应-某总', '全部'), (13, '9913', '编的瓷砖', '瓷砖'), (15, '9915', '编的管道', '管道')");
$pdo->exec("INSERT INTO customers (id, code, name, short_name, branch_id) VALUES (1, '10991', '甲客户公司', '甲总', 1), (2, '10992', '乙客户公司', '乙总', 2)");
$pdo->exec("INSERT INTO inquiries (id, no, customer_id, created_at) VALUES (1,'XQ1',1,'2026-08-20'), (2,'XQ2',1,'2026-10-01'), (3,'XQ3',2,'2026-10-02'), (4,'XQ4',1,'2026-10-03'), (5,'XQ5',1,'2026-11-01'),
    (6,'XQ6',1,'2026-11-01'), (7,'XQ7',1,'2026-11-01'), (8,'XQ8',1,'2026-11-18'), (9,'XQ9',1,'2026-12-08 09:00:00'), (10,'XQ10',1,'2026-12-08 09:00:00')");
$pdo->exec("INSERT INTO dispatches (id, inquiry_id, supplier_id, token) VALUES (1,1,11,'t1'), (2,1,12,'t2'), (3,1,13,'t3'), (4,1,15,'t4')");
$pdo->exec("INSERT INTO supplier_quotes (id, no, dispatch_id, supplier_id, inquiry_id) VALUES (1,'SQ1',1,11,1), (2,'SQ2',2,12,1), (3,'SQ3',3,13,1), (4,'SQ4',4,15,1)");
$pdo->exec("INSERT INTO supplier_quote_items (id, quote_id, inquiry_item_id) VALUES (1,1,1), (2,2,1), (3,3,1), (4,4,1)");
$quote = function (int $id, string $no, int $cust, string $at, array $items, string $chan = '', bool $won = true) use ($pdo) {
    $sum = array_sum(array_map(fn ($i) => $i[3] * $i[5], $items));
    $pdo->prepare("INSERT INTO customer_quotes (id, no, inquiry_id, customer_id, status, total, currency, tax_rate, tax_included, payment_channel, markup_strategy) VALUES (?,?,?,?,'sent',?,'IDR',0.11,0,?,'{\"type\":\"none\"}')")
        ->execute([$id, $no, $id, $cust, $sum, $chan]);
    foreach ($items as [$name, $spec, $unit, $qty, $cost, $sell, $src]) {
        $pdo->prepare("INSERT INTO customer_quote_items (quote_id, inquiry_item_id, source_supplier_quote_item_id, product_name, spec, unit, qty, cost_price, sell_price) VALUES (?,1,?,?,?,?,?,?,?)")
            ->execute([$id, $src, $name, $spec, $unit, $qty, $cost, $sell]);
    }
    $pdo->prepare("INSERT INTO orders (id, no, quote_id, customer_id, status, total_amount, currency, deal_confirmed_at, created_at) VALUES (?,?,?,?,'in_progress',?,'IDR',?,?)")
        ->execute([$id, 'SO' . $id, $id, $cust, $sum, $won ? $at : null, $at]);
};
// 1：电缆 30% + 70% 付；2：安全帽，记在万能供应商名下，真成本；3：三宝垄客户的水泵；4：客户直付工厂，两家；5、6：成本凑巧一样；7：没录真实成本 + 返点供应商
$quote(1, 'BJ1', 1, '2026-09-01 10:00:00', [['电缆', '4x95', '米', 1000, 100000, 110000, 1]]);
$quote(2, 'BJ2', 1, '2026-10-05 10:00:00', [['安全帽', 'ABS 黄色', '个', 500, 21350, 24000, 2], ['反光马甲', '橙色', '件', 200, 9870, 12000, 2]]);
$quote(3, 'SMBJ3', 2, '2026-10-06 10:00:00', [['水泵', '3寸', '台', 3, 4120000, 4500000, 2]]);
$quote(4, 'BJ4', 1, '2026-10-08 10:00:00', [['方管', '40x40', '根', 100, 900000, 900000, 1], ['瓷砖', '60x60', '片', 1000, 100000, 100000, 3]], 'factory');
$quote(5, 'BJ5', 1, '2026-11-02 10:00:00', [['手套', '线', '双', 100, 5555, 6000, 2]]);
$quote(6, 'BJ6', 1, '2026-11-03 10:00:00', [['口罩', 'N95', '个', 100, 5555, 6200, 2]]);
$quote(8, 'BJ8', 1, '2026-11-20 10:00:00', [['角钢', '50x50', '根', 30, 210000, 230000, 1], ['槽钢', '100', '根', 12, 640000, 700000, 1]]);
$quote(7, 'BJ7', 1, '2026-11-05 10:00:00', [['安全帽', 'ABS 白色', '个', 10, 25000, 25000, 2], ['PPR 管', '25', '根', 40, 31000, 31000, 4]]);
// 9：付款比建商机还早的不算；10：很整的数，只认写明是这家的
$quote(9, 'BJ9', 1, '2026-12-10 10:00:00', [['护目镜', '透明', '副', 100, 7777, 9000, 2]]);
$quote(10, 'BJ10', 1, '2026-12-10 10:00:00', [['雨衣', '', '件', 10, 30000, 50000, 2], ['扁钢', '30x3', '根', 10, 52000, 60000, 1]]);
$watch = ['customer_quotes', 'customer_quote_items', 'orders', 'payments', 'supplier_quotes', 'supplier_quote_items', 'suppliers', 'customers', 'inquiries', 'commissions'];
$snap = fn () => md5(json_encode(array_map(fn ($t) => $pdo->query("SELECT * FROM {$t} ORDER BY id")->fetchAll(), $watch)));
$before = $snap();

echo "一、户名归一\n";
$ok('标点、空格、PT 的位置不影响', sdPayeeNorm('PT. Contoh  Baja, Tbk') === sdPayeeNorm('CONTOH BAJA,PT'));
$P = [['name' => 'CONTOH BAJA INTERNATIONA', 'norm' => sdPayeeNorm('CONTOH BAJA INTERNATIONA')], ['name' => 'CONTOH', 'norm' => 'CONTOH']];
$ok('被银行截断的长户名认得回来', (_sdFindPayee($P, 'CONTOH BAJA INTERNATIONAL TRADING PT')['name'] ?? '') === 'CONTOH BAJA INTERNATIONA');
$ok('短名字不按开头乱认', _sdFindPayee($P, 'CONTOH LAIN SEKALI') === null);
$ok('开头像、后面不一样的不是同一家', _sdFindPayee($P, 'CONTOH BAJA INDONESIA TRADE') === null);

echo "二、导入和金额\n";
$payees = [
    ['name' => 'KABEL CONTOH INDONESIA PT', 'kind' => 'supplier', 'supplier_code' => '9911', 'category' => '电缆', 'main_goods' => '电缆'],
    ['name' => 'KABEL CONTOH DUA', 'kind' => 'supplier', 'supplier_code' => '9911'],
    ['name' => 'SAFETY CONTOH', 'kind' => 'supplier', 'title' => '劳保厂', 'category' => '劳保', 'main_goods' => '安全帽', 'via_agent' => 1],
    ['name' => 'JARING CONTOH', 'kind' => 'supplier', 'title' => '安全网厂', 'category' => '安全网'],
    ['name' => 'PIPA CONTOH', 'kind' => 'supplier', 'supplier_code' => '9915', 'rebate' => '返点 3%'],
    ['name' => 'TOKO BULANAN', 'kind' => 'supplier', 'title' => '月结店', 'category' => '五金', 'settle' => 'monthly'],
    ['name' => 'TIDAK KENAL', 'kind' => 'supplier'],
    ['name' => 'BUDI KARYAWAN', 'kind' => 'staff'],
];
$R = fn (string $name, string $at, float $amt, array $x = []) => ['name' => $name, 'at' => $at, 'amount' => $amt] + $x;
$rows = [
    $R('KABEL CONTOH INDONESIA PT', '2026-09-02 10:00:00', 33300000, ['quote_no' => 'BJ1', 'goods' => '电缆']),
    $R('KABEL CONTOH DUA', '2026-09-20 10:00:00', 77700000, ['quote_no' => 'BJ1', 'goods' => '电缆']),
    $R('JARING CONTOH', '2026-10-10 09:00:00', 240000000, ['deal_no' => 'NET1', 'goods' => '安全网']),
    $R('JARING CONTOH', '2026-10-10 09:00:00', 240000000, ['deal_no' => 'NET1', 'goods' => '安全网']),
    $R('JARING CONTOH', '2026-10-12 09:00:00', -240000000, ['deal_no' => 'NET1', 'note' => '多转的退回来']),
    $R('SAFETY CONTOH', '2026-10-07 11:00:00', round(500 * 21350 * 1.11, 2)),
    $R('SAFETY CONTOH', '2026-12-01 11:00:00', 250000000),
    $R('SAFETY CONTOH', '2026-12-01 11:05:00', 30000000),
    $R('SAFETY CONTOH', '2026-12-02 11:05:00', 5000000),
    $R('TOKO BULANAN', '2026-12-10 08:00:00', 90000000, ['parts' => [['date' => '2026-11-05', 'no' => 'M-1', 'goods' => '角磨机', 'amount' => 60000000], ['date' => '2026-11-20', 'no' => 'M-2', 'goods' => '电钻', 'amount' => 25000000]]]),
    $R('TOKO BULANAN', '2026-10-10 08:00:00', 120000000),
    $R('TIDAK KENAL', '2026-11-11 08:00:00', 7000000),
    $R('BUDI KARYAWAN', '2026-11-11 08:00:00', 3000000),
    $R('SIAPA INI', '2026-11-11 08:00:00', 9000000),
];
$r = $call('handle_importSupplierPayments', ['payees' => $payees, 'rows' => $rows, 'file_from' => '2026-08-01', 'file_to' => '2026-12-15']);
$ok('导入：12 笔进来，员工和没认过的 2 笔跳过', ($r['inserted'] ?? 0) === 12 && $r['skipped'] === 2 && $r['refunds'] === 1 && $r['bad'] === 0, $r);
$ok('同一秒付两笔一样的，两笔都在', (int) $pdo->query("SELECT COUNT(*) FROM supplier_payments WHERE amount = 240000000")->fetchColumn() === 2);
$o = $call('handle_supplierDeals', []);
$paidAll = 33300000 + 77700000 + 240000000 + 500 * 21350 * 1.11 + 285000000 + 90000000 + 120000000 + 7000000;
$ok('总额 = 付的 − 退的 + 客户直付工厂', $near($o['total'] ?? null, $paidAll + 190000000 * 1.11), $o['total'] ?? $o);
$n1 = $pdo->query("SELECT COUNT(*), SUM(amount) FROM supplier_payments")->fetch(PDO::FETCH_NUM);
$r2 = $call('handle_importSupplierPayments', ['rows' => $rows, 'file_from' => '2026-08-01', 'file_to' => '2026-12-15']);
$n2 = $pdo->query("SELECT COUNT(*), SUM(amount) FROM supplier_payments")->fetch(PDO::FETCH_NUM);
$ok('同一份再导一次：一笔都不多', ($r2['inserted'] ?? -1) === 0 && $r2['duplicated'] === 12 && $n1 == $n2, $r2);
$ok('员工的金额没进库', (int) $pdo->query("SELECT COUNT(*) FROM supplier_payments m JOIN supplier_payees p ON p.id = m.payee_id WHERE p.kind != 'supplier'")->fetchColumn() === 0);
$ok('数据范围记下来了', ($o['data_from'] ?? '') === '2026-08-01' && $o['data_to'] === '2026-12-15');
$bad = $call('handle_importSupplierPayments', ['rows' => [$R('TIDAK KENAL', '2026-11-12 08:00:00', 1000000), $R('TIDAK KENAL', '2026-11-12 08:00:01', 2000000, ['quote_no' => 'BJ-NO-SUCH'])]]);
$ok('对的单不存在：整批不写，不会写一半', empty($bad['success']) && $pdo->query("SELECT COUNT(*) FROM supplier_payments")->fetchColumn() == $n1[0], $bad);

echo "三、一单怎么算、最大的一单\n";
$k = $row($o, '编的钢厂');
$ok('两个收款户名对到同一家供应商，合成一行', $k && count($k['bank_names']) === 2 && $near($k['amount'] - $k['factory_amount'], 111000000), $k);
$ok('定金 + 尾款合成一单：1.11 亿的电缆', $k && $near($k['biggest']['amount'], 111000000) && $k['biggest']['goods'] === '电缆' && $k['biggest']['quote_no'] === 'BJ1' && count($k['biggest']['pays']) === 2, $k['biggest'] ?? null);
$j = $row($o, '安全网厂');
$ok('多转一次又退回来：最大一单是 2.4 亿，不是 4.8 亿', $j && $near($j['biggest']['amount'], 240000000) && $near($j['refund'], 240000000) && $j['pay_count'] === 2, $j);
$s = $row($o, '劳保厂');
$ok('顶到单笔上限拆成两笔：同一天的合成一单 2.8 亿，第二天的不算进去', $s && $near($s['biggest']['amount'], 280000000) && $s['biggest']['goods'] === '', $s['biggest'] ?? null);
$m = $row($o, '月结店');
$ok('月结：最大一单看里面的明细（角磨机 6000 万），不是整笔付款', $m && $near($m['biggest']['amount'], 60000000) && $m['biggest']['goods'] === '角磨机' && $m['biggest']['source_no'] === 'M-1', $m['biggest'] ?? null);
$dm = $call('handle_supplierDealDetail', ['key' => $m['key']]);
$ok('月结拆完单剩下的差额单独一行，总数不变', $near($dm['total'] ?? null, 210000000) && (bool) array_filter($dm['deals'], fn ($x) => !empty($x['rest']) && $near($x['amount'], 5000000)), $dm['total'] ?? $dm);
$ok('每月金额按钱付出去的那天算', $near(array_column($dm['monthly'], 'amount', 'month')['2026-12'] ?? null, 90000000) && $near(array_column($dm['monthly'], 'amount', 'month')['2026-10'] ?? null, 120000000), $dm['monthly'] ?? null);
$u = $row($o, 'TIDAK KENAL');
$ok('认不出的标出来', $u && $u['unknown'] === true && $row($o, '劳保厂')['unknown'] === false);
$ok('「什么都能找」的那家找来的供应商，标得出来', $s['via_agent'] === true && ($o['agent_label'] ?? '') === '某总');
$sept = $call('handle_supplierDeals', ['from' => '2026-09-01', 'to' => '2026-09-30']);
$ok('只看 9 月：只有电缆那两笔', count($sept['rows'] ?? []) === 1 && $near($sept['total'], 111000000), $sept['rows'] ?? $sept);

echo "四、客户直付工厂\n";
$t = $row($o, '编的瓷砖');
$ok('一单两家按货款比例分：方管 9000 万、瓷砖 1 亿，各加 11%', $near($k['factory_amount'], 99900000) && $t && $near($t['factory_amount'], 111000000) && $near($t['amount'], 111000000), [$k['factory_amount'] ?? null, $t]);
$ok('没有收款公司的供应商，品类用系统里填的第一样', $t && $t['category'] === '瓷砖' && $t['biggest']['factory'] === true && $t['biggest']['goods'] === '瓷砖');

echo "五、自动对单\n";
$a = $pdo->query("SELECT m.quote_no, m.goods, m.link_mode FROM supplier_payments m JOIN supplier_payees p ON p.id = m.payee_id WHERE p.title = '劳保厂' AND m.paid_at LIKE '2026-10-07%'")->fetch();
$ok('成本 ×1.11 一盾不差：对上 BJ2 的安全帽', $a && $a['quote_no'] === 'BJ2' && $a['goods'] === '安全帽' && $a['link_mode'] === 'auto', $a);
$call('handle_importSupplierPayments', ['rows' => [$R('SAFETY CONTOH', '2026-11-04 10:00:00', 616605)]]);
$b = $pdo->query("SELECT quote_no FROM supplier_payments WHERE amount = 616605")->fetchColumn();
$ok('两张单金额一样：不猜，留空', $b === '', $b);
$two = (30 * 210000 + 12 * 640000) * 1.11;
$call('handle_importSupplierPayments', ['rows' => [$R('KABEL CONTOH DUA', '2026-11-21 12:00:00', $two), $R('KABEL CONTOH DUA', '2026-11-22 12:00:00', $two), $R('SAFETY CONTOH', '2026-10-09 10:00:00', 3 * 4120000)]]);
$got = $pdo->query("SELECT quote_no, goods FROM supplier_payments WHERE ABS(amount - {$two}) < 1 ORDER BY paid_at")->fetchAll();
$ok('同一张单同一家的合计也认', count($got) === 2 && $got[0]['quote_no'] === 'BJ8' && $got[0]['goods'] === '角钢、槽钢', $got);
$ok('同一批货又付了一次一样的钱：第二笔不自动填，留给人看', count($got) === 2 && $got[1]['quote_no'] === '', $got);
$pump = $pdo->query("SELECT quote_no, branch_id FROM supplier_payments WHERE amount = 12360000")->fetch();
$ok('不收税的（正好等于成本）也认；对到三宝垄客户的单就算三宝垄', $pump && $pump['quote_no'] === 'SMBJ3' && (int) $pump['branch_id'] === 2, $pump);
$call('handle_importSupplierPayments', ['rows' => [$R('PIPA CONTOH', '2026-09-03 12:00:00', 111000000)]]);
$ok('金额对得上、但那一行写明是别家供应商的：不填', $pdo->query("SELECT m.quote_no FROM supplier_payments m JOIN supplier_payees p ON p.id = m.payee_id WHERE p.name = 'PIPA CONTOH'")->fetchColumn() === '');
$call('handle_importSupplierPayments', ['rows' => [$R('SAFETY CONTOH', '2026-12-04 10:00:00', 863247), $R('SAFETY CONTOH', '2026-12-09 10:00:00', 863247),
    $R('SAFETY CONTOH', '2026-12-11 10:00:00', 300000), $R('KABEL CONTOH DUA', '2026-12-11 10:00:00', 520000)]]);
$q9 = $pdo->query("SELECT quote_no FROM supplier_payments WHERE amount = 863247 ORDER BY paid_at")->fetchAll(PDO::FETCH_COLUMN);
$ok('钱付出去的时候商机还没建：不是这一单；建了以后付的才对上', $q9 === ['', 'BJ9'], $q9);
$ok('30 万这种很整的数：没写明是这家供应商的，不填', $pdo->query("SELECT quote_no FROM supplier_payments WHERE amount = 300000")->fetchColumn() === '');
$ok('数字也整，但那一行写明就是这家的：填', $pdo->query("SELECT quote_no FROM supplier_payments WHERE amount = 520000")->fetchColumn() === 'BJ10');
$sm = $call('handle_supplierDeals', [], 401, 2);
$ok('切到三宝垄：只剩水泵那一单', count($sm['rows'] ?? []) === 1 && $near($sm['total'], 12360000), $sm['rows'] ?? $sm);

echo "六、历史价\n";
$h = $call('handle_supplierPriceHistory', ['q' => '安全帽']);
$ok('安全帽：查到 BJ2 那次 21,350，供应商写真正收钱的劳保厂', count($h['lines'] ?? []) === 1 && $near($h['lines'][0]['unit_price'], 21350) && $h['lines'][0]['supplier'] === '劳保厂', $h['lines'] ?? $h);
$ok('成本 = 售价的（没录真实成本）不当进货价', !array_filter($h['lines'], fn ($x) => $x['quote_no'] === 'BJ7'));
$ok('成本 = 售价的货，付款还没对上：不算', ($call('handle_supplierPriceHistory', ['q' => 'ppr'])['total'] ?? -1) === 0);
$call('handle_importSupplierPayments', ['rows' => [$R('PIPA CONTOH', '2026-11-06 09:00:00', 40 * 31000 * 1.11)]]);
$h2 = $call('handle_supplierPriceHistory', ['q' => 'ppr 25']);
$ok('返点供应商按卖价拿货：付款一盾不差、写明就是这家的，才算进货价；几个词都要有', count($h2['lines'] ?? []) === 1 && $near($h2['lines'][0]['unit_price'], 31000) && $h2['lines'][0]['supplier'] === '编的管道', $h2['lines'] ?? $h2);
$h3 = $call('handle_supplierPriceHistory', ['q' => '%']);
$ok('输百分号不会把所有货都列出来', ($h3['total'] ?? -1) === 0, $h3['total'] ?? $h3);
$sid = (int) $pdo->query("SELECT id FROM supplier_payments WHERE quote_no = 'BJ2' AND goods = '安全帽'")->fetchColumn();
$call('handle_importSupplierPayments', ['lines' => [['name' => 'TOKO BULANAN', 'date' => '2026-11-05', 'product_name' => '角磨机', 'spec' => '100mm', 'unit' => '台', 'qty' => 10, 'unit_price' => 540000, 'source_no' => 'M-1'],
    ['name' => 'TOKO BULANAN', 'date' => '2026-11-20', 'product_name' => '角磨机', 'spec' => '100mm', 'unit' => '台', 'qty' => 5, 'unit_price' => 520000, 'source_no' => 'M-2']]]);
$dm = $call('handle_supplierDealDetail', ['key' => $m['key']]);
$g = $dm['goods'][0] ?? null;
$call('handle_importSupplierPayments', ['rows' => [$R('KABEL CONTOH DUA', '2026-11-25 08:00:00', 90000000, ['parts' => [['date' => '2026-11-02', 'no' => 'BJ5', 'goods' => '手套', 'amount' => 50000000], ['no' => 'LAIN-1', 'goods' => '别的', 'amount' => 40000000]]])]]);
$dk = $call('handle_supplierDealDetail', ['key' => $k['key']]);
$sp = array_values(array_filter($dk['deals'] ?? [], fn ($x) => !empty($x['split'])));
$ok('一笔付两张单：各算各的；写的是我们的报价单号就带出客户', count($sp) === 2 && $sp[0]['goods'] . $sp[1]['goods'] !== '' && in_array('甲总 10991', array_column($sp, 'customer'), true) && in_array('LAIN-1', array_column($sp, 'source_no'), true), $sp);
$ok('买过的货：两次合成一行，看得出从 54 万降到 52 万', $g && $g['times'] === 2 && $near($g['first_price'], 540000) && $near($g['last_price'], 520000) && $near($g['min_price'], 520000) && $near($g['qty'], 15), $g);

echo "七、权限和导出\n";
$ok('销售看不到', ($call('handle_supplierDeals', [], 402)['success'] ?? null) === false);
$ok('财务默认也看不到', ($call('handle_supplierPriceHistory', ['q' => '安全帽'], 403)['success'] ?? null) === false);
$pdo->prepare("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('role_permissions', ?)")->execute([json_encode(['finance' => ['finance', 'supplier_deals'], 'sales' => ['dashboard']])]);
$ok('在权限管理里勾上的角色能看', ($call('handle_supplierDeals', [], 403)['success'] ?? null) === true);
$ok('勾上了也不能导入、不能改', ($call('handle_importSupplierPayments', ['rows' => $rows], 403)['success'] ?? null) === false && ($call('handle_saveSupplierPayment', ['id' => $sid, 'goods' => 'x'], 403)['success'] ?? null) === false);
$ok('没勾的角色还是看不到', ($call('handle_supplierDeals', [], 402)['success'] ?? null) === false);
$sheet = function (string $bin): string {
    $f = tempnam(sys_get_temp_dir(), 'sdx');
    file_put_contents($f, $bin);
    $z = new ZipArchive();
    $xml = $z->open($f) === true ? (string) $z->getFromName('xl/worksheets/sheet1.xml') : '';
    @unlink($f);
    return $xml;
};
$x1 = $sheet($raw('handle_exportSupplierDeals', ['key' => $s['key'], 'view' => 'supplier']));
$x2 = $sheet($raw('handle_exportSupplierDeals', ['key' => $s['key']]));
$ok('给供应商看的导出：有货、有金额，没有客户、没有我们的单号', str_contains($x1, '安全帽') && str_contains($x1, '21350') && !str_contains($x1, '甲总') && !str_contains($x1, 'BJ2') && !str_contains($x1, '24000'), substr(strip_tags($x1), 0, 300));
$ok('自己看的导出：带客户和单号', str_contains($x2, '甲总') && str_contains($x2, 'BJ2'));
$x3 = $sheet($raw('handle_exportSupplierDeals', []));
$ok('总表能导出，家数对', str_contains($x3, '合计 7 家') && str_contains($x3, '编的钢厂'), substr(strip_tags($x3), -200));
$x4 = $sheet($raw('handle_exportSupplierDeals', ['from' => '2026-01-01', 'to' => '2026-12-31']));
$ok('选「今年」但流水 8 月才开始：标题写 8 月到最后一天，不写全年', str_contains($x4, '2026-08-01 到 2026-12-15') && !str_contains($x4, '2026-01-01'), substr(strip_tags($x4), 0, 120));

echo "八、手工改、撤销\n";
$ok('对到不存在的单：报错', ($call('handle_saveSupplierPayment', ['id' => $sid, 'quote_no' => 'BJ999'])['success'] ?? null) === false);
$call('handle_saveSupplierPayment', ['id' => $sid, 'quote_no' => 'bj7', 'goods' => '安全帽白色']);
$now = $pdo->query("SELECT quote_no, goods, link_mode FROM supplier_payments WHERE id = {$sid}")->fetch();
$ok('手工改对的单（小写也认）', $now['quote_no'] === 'BJ7' && $now['goods'] === '安全帽白色' && $now['link_mode'] === 'manual', $now);
$ok('原来按错的单记的单价作废', (int) $pdo->query("SELECT COUNT(*) FROM supplier_purchase_lines WHERE payment_id = {$sid}")->fetchColumn() === 0);
$call('handle_importSupplierPayments', ['rows' => [$R('SAFETY CONTOH', '2026-10-07 11:00:00', round(500 * 21350 * 1.11, 2), ['quote_no' => 'BJ2'])]]);
$ok('手工改过的，再导入也不会被盖掉', $pdo->query("SELECT quote_no FROM supplier_payments WHERE id = {$sid}")->fetchColumn() === 'BJ7');
$cnt = (int) $pdo->query("SELECT COUNT(*) FROM supplier_payments")->fetchColumn();
$w = $call('handle_importSupplierPayments', ['rows' => [$R('TIDAK KENAL', '2026-12-20 08:00:00', 1234000)]]);
$un = $call('handle_undoSupplierImport', ['batch_no' => $w['batch_no'] ?? '']);
$ok('撤销一次导入：只去掉那一次的', ($un['removed'] ?? 0) === 1 && (int) $pdo->query("SELECT COUNT(*) FROM supplier_payments")->fetchColumn() === $cnt, $un);
$ok('撤销不存在的那次：报错', ($call('handle_undoSupplierImport', ['batch_no' => ''])['success'] ?? null) === false);
$uid = (int) $pdo->query("SELECT id FROM supplier_payees WHERE name = 'TIDAK KENAL'")->fetchColumn();
$sv = $call('handle_saveSupplierPayee', ['id' => $uid, 'kind' => 'customer']);
$ok('改成「退给客户」：它的付款从系统里去掉', ($sv['removed'] ?? 0) === 1 && $row($call('handle_supplierDeals', []), 'TIDAK KENAL') === null, $sv);
$pdo->exec("INSERT INTO supplier_payees (name, norm, kind) VALUES ('X', 'X', 'supplier')");
$ok('类型乱填：不收', ($call('handle_saveSupplierPayee', ['id' => $uid, 'kind' => 'hack'])['success'] ?? null) === false);

echo "九、别的数据一个字没动\n";
$ok('订单、报价、收款、供应商、客户和开始时一模一样', $snap() === $before);

@unlink($db); @unlink($db . '-wal'); @unlink($db . '-shm');
echo $fail ? "\n✗ {$fail} 项没通过\n" : "\n全部通过\n";
exit($fail ? 1 : 0);
