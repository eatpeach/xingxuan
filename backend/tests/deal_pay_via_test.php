<?php
/**
 * 确认到账分 对公 / 对私 / 人民币 的测试（20261224）：php backend/tests/deal_pay_via_test.php
 *
 * 守住：
 *   一、确认到账必须选钱是怎么付的；客户直付工厂的不用选
 *   二、先付私账 / 人民币的照样算当周的业绩和毛利；对公的钱后来到了，不会再算一次
 *   三、提醒：催客户对公转账 → 对公到了催开税票 → 税票开了才消失；不用补的、撤销成交的不在里面
 *   四、税票清单跟着走：等对公 / 未开 / 无需开票；老单的规则不变
 *   五、权限：负责人、管理员、财务能改，别人不能；销售只看得到自己的
 *   六、给客户看的合同、进度页里查不到这些
 *   七、只动这几个字段，订单金额、报价、收款、确认到账的时间一概不变
 *
 * 在临时数据库上跑，不碰正式数据。客户、金额全是编的。
 */
if (PHP_SAPI !== 'cli') exit;
$db = sys_get_temp_dir() . '/xx_pay_via_test_' . getmypid() . '.db';
@unlink($db);
putenv("XX_DB_PATH={$db}");
$php = PHP_BINARY;
$call = function (string $fn, array $input, int $uid = 501, int $branch = 0) use ($db, $php) {
    $cmd = 'XX_DB_PATH=' . escapeshellarg($db) . ($branch ? " XX_BRANCH={$branch}" : '') . ' ' . escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/_call.php') . ' '
        . escapeshellarg($fn) . ' ' . escapeshellarg(json_encode($input, JSON_UNESCAPED_UNICODE)) . ' ' . $uid;
    $out = (string) shell_exec($cmd . ' 2>&1');
    $j = json_decode(trim(substr($out, (int) strpos($out, '{'))), true);
    return is_array($j) ? $j : ['success' => false, 'message' => 'RAW: ' . $out];
};

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../includes/helpers.php';
foreach (glob(__DIR__ . '/../includes/*.php') as $f) require_once $f;
$d = Database::getInstance();
$d->initialize();
$pdo = $d->getConnection();

$fail = 0;
$ok = function (string $name, bool $cond, $detail = '') use (&$fail) {
    echo ($cond ? '  ✓ ' : '  ✗ ') . $name . ($cond || $detail === '' ? '' : '  —— ' . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE))) . "\n";
    if (!$cond) $fail++;
};
$near = fn ($a, $b) => $a !== null && abs((float) $a - (float) $b) < 0.5;

// ---------- 造数据 ----------
// 501 管理员；502 雅加达销售甲；503 雅加达销售乙；504 雅加达财务（销售角色 + 可登记税票）；505 三宝垄销售
$pdo->exec("INSERT INTO users (id, username, password_hash, name, role, branch_id, can_tax_invoice) VALUES
    (501, 'adm_p', 'x', '管理员P', 'admin', 1, 0), (502, 'sa_p', 'x', '销售甲', 'sales', 1, 0), (503, 'sb_p', 'x', '销售乙', 'sales', 1, 0),
    (504, 'tax_p', 'x', '开票的', 'sales', 1, 1), (505, 'smg_p', 'x', '三宝垄销售', 'sales', 2, 0)");
$pdo->exec("INSERT INTO customers (id, code, name, short_name, owner_id, branch_id) VALUES
    (1, '10991', '甲公司', '甲总', 502, 1), (2, '10992', '乙公司', '乙总', 503, 1), (3, '10993', '丙公司', '丙总', 505, 2)");
$pdo->exec("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('tax_invoice.cutoff', '2026-11-27 19:36:59')");
/** 一个商机 + 报价单 + 已开单、没确认到账的订单。100 件，成本 10,000，卖 12,000 → 货款 120 万，毛利 20 万 */
$mk = function (int $id, int $cust, int $owner, string $channel = 'company', float $tax = 0.11, ?string $confirmed = null) use ($pdo) {
    $pdo->exec("INSERT INTO inquiries (id, no, customer_id, title, status, owner_id, created_by, created_at) VALUES ({$id}, 'P-XQ{$id}', {$cust}, '测试{$id}', 'pending_payment', {$owner}, {$owner}, '2026-11-01 09:00:00')");
    $pdo->exec("INSERT INTO inquiry_items (id, inquiry_id, line_no, product_name, qty) VALUES ({$id}, {$id}, 1, '货{$id}', 100)");
    $pdo->prepare("INSERT INTO customer_quotes (id, no, inquiry_id, customer_id, status, total, currency, tax_rate, tax_included, payment_channel, markup_strategy) VALUES (?,?,?,?,'sent',1200000,'IDR',?,0,?,'{\"type\":\"none\"}')")
        ->execute([$id, "P-BJ{$id}", $id, $cust, $tax, $channel]);
    $pdo->exec("INSERT INTO customer_quote_items (quote_id, inquiry_item_id, product_name, unit, qty, cost_price, sell_price) VALUES ({$id}, {$id}, '货{$id}', '件', 100, 10000, 12000)");
    $pdo->prepare("INSERT INTO orders (id, no, quote_id, customer_id, status, total_amount, currency, supplier_name, deal_confirmed_at, deal_last_action, created_at) VALUES (?,?,?,?,'in_progress',1200000,'IDR','编的供应商',?,?,'2026-11-02 10:00:00')")
        ->execute([$id, "P-SO{$id}", $id, $cust, $confirmed, $confirmed ? 'confirm' : '']);
};
$mk(1, 1, 502); $mk(2, 1, 502); $mk(3, 2, 503); $mk(4, 1, 502, 'factory'); $mk(5, 1, 502, 'private_idr', 0); $mk(6, 1, 502); $mk(7, 3, 505);
$mk(8, 1, 502, 'company', 0.11, '2026-11-20 10:00:00');       // 上线前确认的老单
$mk(9, 1, 502, 'private_idr', 0, '2026-12-01 10:00:00');      // 上线前确认、说好走私账的
$mk(10, 1, 502, 'private_idr', 0);                             // 说好走私账，最后打到公司账户
$row = fn (int $id) => $pdo->query("SELECT * FROM orders WHERE id = {$id}")->fetch();
$frozen = fn () => md5(json_encode([
    $pdo->query("SELECT id, no, quote_id, customer_id, status, total_amount, currency, supplier_name, created_at FROM orders ORDER BY id")->fetchAll(),
    array_map(fn ($t) => $pdo->query("SELECT * FROM {$t} ORDER BY id")->fetchAll(), ['customer_quotes', 'customer_quote_items', 'payments', 'customers']),
]));
$before = $frozen();

echo "一、确认到账要选钱是怎么付的\n";
$r = $call('handle_confirmDealPayment', ['order_id' => 1], 502);
$ok('没选：不让确认，提示刷新页面', empty($r['success']) && str_contains($r['message'], 'F5') && empty($row(1)['deal_confirmed_at']), $r);
$r = $call('handle_confirmDealPayment', ['order_id' => 1, 'pay_via' => 'company'], 502);
$ok('对公：成交，没有要催的', !empty($r['success']) && $row(1)['deal_pay_via'] === 'company' && $row(1)['corp_state'] === '' && $row(1)['deal_confirmed_at'], $r);
$r = $call('handle_confirmDealPayment', ['order_id' => 2, 'pay_via' => 'private_cny', 'corp' => 'done', 'note' => '付了 ¥ 640，说下周转'], 502);
$ok('人民币：照样成交；确认的时候只能是「等对公」，不能一步到「已到」', !empty($r['success']) && $row(2)['deal_confirmed_at'] && $row(2)['deal_pay_via'] === 'private_cny' && $row(2)['corp_state'] === 'wait' && $row(2)['corp_note'] === '付了 ¥ 640，说下周转', $row(2));
$ok('商机变成已成交', $pdo->query("SELECT status FROM inquiries WHERE id = 2")->fetchColumn() === 'won');
$log = $pdo->query("SELECT action, reason, user_name FROM deal_confirm_logs WHERE order_id = 2")->fetchAll();
$ok('操作记录里写着怎么付的', count($log) === 1 && $log[0]['action'] === 'confirm' && $log[0]['reason'] === '人民币付款，等客户对公转账（付了 ¥ 640，说下周转）' && $log[0]['user_name'] === '销售甲', $log);
$r = $call('handle_confirmDealPayment', ['order_id' => 3, 'pay_via' => 'private_idr'], 503);
$ok('对私、没说要不要补：当成要催', !empty($r['success']) && $row(3)['corp_state'] === 'wait', $r);
$r = $call('handle_confirmDealPayment', ['order_id' => 4], 502);
$ok('客户直付工厂的：不用选', !empty($r['success']) && $row(4)['deal_pay_via'] === 'factory' && $row(4)['corp_state'] === '', $r);
$r = $call('handle_confirmDealPayment', ['order_id' => 5, 'pay_via' => 'private_idr', 'corp' => 'none'], 502);
$ok('开单就说好走私账的：不用补，也不用写原因', !empty($r['success']) && $row(5)['corp_state'] === 'none', $r);
$r = $call('handle_confirmDealPayment', ['order_id' => 6, 'pay_via' => 'private_idr', 'corp' => 'none'], 502);
$ok('说好对公、加了 PPN 的选不用补：没写原因不让过', empty($r['success']) && str_contains($r['message'], '原因') && empty($row(6)['deal_confirmed_at']), $r);
$r = $call('handle_confirmDealPayment', ['order_id' => 6, 'pay_via' => 'private_idr', 'corp' => 'none', 'note' => '客户不要税票'], 502);
$ok('写了原因就行', !empty($r['success']) && $row(6)['corp_state'] === 'none', $r);
$call('handle_confirmDealPayment', ['order_id' => 7, 'pay_via' => 'private_cny'], 505);
$call('handle_confirmDealPayment', ['order_id' => 10, 'pay_via' => 'company'], 502);
$ok('乱填的付款方式不收', empty($call('handle_confirmDealPayment', ['order_id' => 8, 'pay_via' => 'cash'], 501)['success']));

echo "二、业绩和毛利\n";
$sum = function () use ($call) {
    $D = $call('handle_weeklyReport', [])['data'] ?? [];
    $t = $D['totals'][0] ?? [];
    return [(int) ($t['orders'] ?? 0), (float) ($t['amount'] ?? 0), (float) ($t['profit'] ?? 0), $D];
};
[$n0, $a0, $p0, $D] = $sum();
$ok('这周确认的 8 单全算：对公、对私、人民币、直付工厂都在', $n0 === 8 && $near($a0, 8 * 1200000) && $near($p0, 8 * 200000), [$n0, $a0, $p0]);
$w2 = array_values(array_filter($D['deals'], fn ($x) => $x['no'] === 'P-SO2'))[0] ?? [];
$ok('周报的单子上带着付款方式', ($w2['pay_via'] ?? '') === 'private_cny' && $w2['corp_state'] === 'wait' && $near($w2['profit'], 200000), $w2);
$ok('周报里有要催的清单', count($D['corp_todo'] ?? []) === 3, $D['corp_todo'] ?? null);
$at = $row(2)['deal_confirmed_at'];
$r = $call('handle_saveDealPay', ['order_id' => 2, 'corp' => 'done'], 502);
[$n1, $a1, $p1] = $sum();
$ok('对公到了：确认到账的时间不变，业绩和毛利一分没多', !empty($r['success']) && $row(2)['deal_confirmed_at'] === $at && [$n1, $a1, $p1] === [$n0, $a0, $p0], [$r, $n1, $a1, $p1]);
$ok('只点「对公到了」：原来的付款方式和备注还在，记下谁点的', $row(2)['corp_state'] === 'done' && $row(2)['deal_pay_via'] === 'private_cny' && $row(2)['corp_note'] === '付了 ¥ 640，说下周转' && $row(2)['corp_at'] && (int) $row(2)['corp_by'] === 502, $row(2));

echo "三、提醒清单\n";
$todo = fn (int $uid = 501, int $branch = 0) => array_column($call('handle_listCorpTodo', [], $uid, $branch)['items'] ?? [], null, 'order_id');
$t = $todo();
$ok('管理员看到 3 单：2 单催对公、1 单要开税票', array_keys($t) === [3, 7, 2] && $t[3]['step'] === 'corp' && $t[2]['step'] === 'tax', array_map(fn ($x) => $x['step'], $t));
$ok('要客户转的是含 PPN 的总额', $near($t[3]['amount'], 1332000) && $near($t[3]['net'], 1200000), $t[3]);
$ok('不用补的、对公的、直付工厂的都不在', !isset($t[1]) && !isset($t[4]) && !isset($t[5]) && !isset($t[6]));
$pdo->exec("UPDATE orders SET deal_confirmed_at = '" . date('Y-m-d', strtotime('-5 days')) . " 23:50:00' WHERE id = 7");
$t = $todo();
$ok('等得久的排前面，天数按日子算', array_keys($t) === [7, 3, 2] && $t[7]['days'] === 5 && $t[3]['days'] === 0, array_map(fn ($x) => $x['days'], $t));
$ok('销售只看自己的', array_keys($todo(502)) === [2] && array_keys($todo(503)) === [3], [array_keys($todo(502)), array_keys($todo(503))]);
$ok('要开税票那一步：销售点不了（等财务），开税票的账号能点', $todo(502)[2]['can_operate'] === false && $todo(504)[2]['can_operate'] === true && $todo(503)[3]['can_operate'] === true);
$ok('三宝垄的销售看不到雅加达的', array_keys($todo(505)) === [7]);
$ok('开税票的账号看全公司，也能点', array_keys($todo(504)) === [7, 3, 2] && $todo(504)[7]['can_operate'] === true);
$ok('管理员切到雅加达：没有三宝垄的', array_keys($todo(501, 1)) === [3, 2]);
$call('handle_markTaxInvoice', ['order_id' => 2, 'side' => 'out', 'status' => 'done'], 504);
$ok('税票登记已开：从提醒里消失', !isset($todo()[2]));

echo "四、税票清单\n";
$tax = function () use ($call) {
    $r = $call('handle_listTaxInvoices', []);
    $m = [];
    foreach (['out', 'in'] as $s) foreach ($r[$s] ?? [] as $x) $m[$s . $x['order_id']] = $x;
    return $m;
};
$x = $tax();
$ok('还没转对公：客户税票「等对公」，不催财务现在开', $x['out3']['state'] === 'wait' && $x['out3']['why'] === 'corp_wait', $x['out3']);
$ok('供应商的票照样要拿', $x['in3']['state'] === 'todo', $x['in3']);
$ok('不用补对公的：两边都不用开', $x['out6']['state'] === 'skip' && $x['in6']['state'] === 'skip' && $x['out5']['state'] === 'skip');
$ok('对公付的：未开', $x['out1']['state'] === 'todo');
$ok('说好走私账、最后打到公司账户的：要开税票', $x['out10']['state'] === 'todo', $x['out10']);
$ok('老单的规则没变：上线前的算已处理，说好对私的不用开', $x['out8']['why'] === 'history' && $x['out9']['state'] === 'skip' && $x['out9']['why'] === 'private', [$x['out8']['why'], $x['out9']]);
$call('handle_saveDealPay', ['order_id' => 3, 'corp' => 'done'], 504);
$x = $tax();
$ok('对公到了：转到「未开」，写明是对公到了的', $x['out3']['state'] === 'todo' && $x['out3']['why'] === 'corp_done' && $x['out3']['corp_at'], $x['out3']);
$li = $call('handle_listInquiries', []);
$deal = [];
foreach ($li['items'] ?? [] as $i) if (!empty($i['deal'])) $deal[(int) $i['id']] = $i['deal'];
$ok('商机列表带着付款方式和税票状态', $deal[7]['tax'] === 'wait' && $deal[7]['pay_via'] === 'private_cny' && $deal[7]['corp_state'] === 'wait' && $deal[3]['tax'] === 'todo' && $deal[8]['pay_via'] === '', $deal[7] ?? null);

echo "五、改付款情况、权限\n";
$r = $call('handle_saveDealPay', ['order_id' => 8, 'corp' => 'done'], 502);
$ok('老单没记过付款方式，只点「对公到了」：要先选怎么付的', empty($r['success']) && str_contains($r['message'], '对公、对私'), $r);
$r = $call('handle_saveDealPay', ['order_id' => 8, 'pay_via' => 'private_cny', 'corp' => 'wait'], 502);
$ok('老单补标成「人民币、等对公」：进提醒，税票也从「老单」变成「等对公」', !empty($r['success']) && isset($todo()[8]) && $tax()['out8']['state'] === 'wait' && $row(8)['deal_confirmed_at'] === '2026-11-20 10:00:00', $r);
$ok('别的销售改不了', ($call('handle_saveDealPay', ['order_id' => 8, 'corp' => 'done'], 503)['success'] ?? null) === false && $row(8)['corp_state'] === 'wait');
$ok('三宝垄的销售改不了雅加达的', ($call('handle_saveDealPay', ['order_id' => 8, 'corp' => 'done'], 505)['success'] ?? null) === false);
$ok('开税票的账号能给三宝垄的单点「对公到了」', !empty($call('handle_saveDealPay', ['order_id' => 7, 'corp' => 'done'], 504)['success']) && $row(7)['corp_state'] === 'done');
$cnt = fn () => (int) $pdo->query("SELECT COUNT(*) FROM deal_confirm_logs")->fetchColumn();
$c0 = $cnt();
$ok('没改动就不多记一条', !empty($call('handle_saveDealPay', ['order_id' => 7, 'corp' => 'done'], 504)['success']) && $cnt() === $c0);
$call('handle_saveDealPay', ['order_id' => 7, 'pay_via' => 'company'], 501);
$ok('改成对公：不用催了，记一条「改付款方式」', $row(7)['corp_state'] === '' && $row(7)['corp_at'] === null && $pdo->query("SELECT action FROM deal_confirm_logs ORDER BY id DESC LIMIT 1")->fetchColumn() === 'pay_via', $row(7));
$ok('说好对公的改成不用补：一样要写原因', ($call('handle_saveDealPay', ['order_id' => 8, 'corp' => 'none'], 501)['success'] ?? null) === false && $row(8)['corp_state'] === 'wait');
$ok('直付工厂的不能改', ($call('handle_saveDealPay', ['order_id' => 4, 'pay_via' => 'company'], 501)['success'] ?? null) === false);
$r = $call('handle_revokeDealPayment', ['order_id' => 8, 'reason' => '点错了'], 502);
$ok('撤销成交：付款方式清空，从提醒里消失', !empty($r['success']) && $row(8)['deal_pay_via'] === '' && $row(8)['corp_state'] === '' && !isset($todo()[8]), $r);
$ok('没确认到账的单不能改付款方式', ($call('handle_saveDealPay', ['order_id' => 8, 'pay_via' => 'company'], 501)['success'] ?? null) === false && $row(8)['deal_pay_via'] === '');

echo "六、给客户看的\n";
$c = $call('handle_createContract', ['order_id' => 3], 501);
$cid = (int) ($c['id'] ?? $pdo->query("SELECT MAX(id) FROM contracts")->fetchColumn());
$raw = json_encode($call('handle_getContract', ['id' => $cid, 'view' => 'customer'], 501), JSON_UNESCAPED_UNICODE);
$ok('合同里没有付款方式、备注', $cid > 0 && str_contains($raw, 'P-SO3') && !str_contains($raw, 'deal_pay_via') && !str_contains($raw, 'corp_'), substr($raw, 0, 200));
$tok = (string) ($call('handle_createTrackLink', ['inquiry_id' => 2])['token'] ?? '');
$raw = json_encode($call('handle_publicTrack', ['token' => $tok]), JSON_UNESCAPED_UNICODE);
$ok('客户进度页里也没有', $tok !== '' && str_contains($raw, '"success":true') && !str_contains($raw, 'private_cny') && !str_contains($raw, 'corp_') && !str_contains($raw, '下周转'), substr($raw, 0, 200));

echo "七、别的数据没动\n";
$ok('订单金额、报价、收款、客户和开始时一模一样', $frozen() === $before);

@unlink($db);
@unlink($db . '-wal');
@unlink($db . '-shm');
echo $fail ? "\n✗ {$fail} 项没通过\n" : "\n✓ 全部通过\n";
exit($fail ? 1 : 0);
