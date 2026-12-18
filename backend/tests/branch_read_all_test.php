<?php
/**
 * 分公司隔离 + 「可登记税票的账号只读看全公司」测试（20261217）
 *
 * 要守住的两件事：
 *   1) 开了「可登记税票」的雅加达账号，能【看】三宝垄的商机和客户（开税票要看明细和税卡资料）；
 *   2) 但它【改不了】三宝垄的任何东西；没开这个开关的账号、三宝垄自己的账号，隔离照旧。
 *
 * 在临时数据库上跑，不碰正式数据：php backend/tests/branch_read_all_test.php
 */
if (PHP_SAPI !== 'cli') exit;
$db = sys_get_temp_dir() . '/xx_branch_test_' . getmypid() . '.db';
@unlink($db);
putenv("XX_DB_PATH={$db}");
$php = PHP_BINARY;
$call = function (string $fn, array $input, int $uid) use ($php, $db) {
    $cmd = 'XX_DB_PATH=' . escapeshellarg($db) . ' ' . escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/_call.php') . ' '
        . escapeshellarg($fn) . ' ' . escapeshellarg(json_encode($input, JSON_UNESCAPED_UNICODE)) . ' ' . $uid . ' 2>&1';
    $out = (string) shell_exec($cmd);
    $j = json_decode(trim(substr($out, (int) strpos($out, '{'))), true);
    return is_array($j) ? $j : ['success' => false, 'message' => 'RAW: ' . $out];
};

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../includes/helpers.php';
$d = Database::getInstance();
$d->initialize();
$pdo = $d->getConnection();

$fail = 0;
$ok = function (string $name, bool $cond, string $detail = '') use (&$fail) {
    echo ($cond ? '  ✓ ' : '  ✗ ') . $name . ($cond || $detail === '' ? '' : "  —— {$detail}") . "\n";
    if (!$cond) $fail++;
};
$denied = fn (array $r) => empty($r['success']) && strpos((string) ($r['message'] ?? ''), '分公司') !== false;
$ids = fn (array $r) => array_map(fn ($x) => (int) $x['id'], $r['items'] ?? ($r['data']['items'] ?? []));

// ---- 准备数据
// 账号：201 管理员；202 雅加达销售（开了可登记税票）；203 雅加达销售（没开）；204 三宝垄销售；205 三宝垄销售（开了可登记税票）
$pdo->exec("INSERT INTO users (id, username, password_hash, name, role, branch_id, can_tax_invoice) VALUES
    (201, 'adm_t', 'x', '管理员', 'admin', 1, 0),
    (202, 'tax_t', 'x', '税票', 'sales', 1, 1),
    (203, 'jkt_t', 'x', '雅加达销售', 'sales', 1, 0),
    (204, 'smg_t', 'x', '三宝垄销售', 'sales', 2, 0),
    (205, 'smgtax_t', 'x', '三宝垄税票', 'sales', 2, 1)");
// 客户：1 雅加达的，2 三宝垄的；各有一个商机和一张报价单
$pdo->exec("INSERT INTO customers (id, name, code, branch_id, owner_id, tax_no, tax_address) VALUES
    (1, '雅加达客户', '10001', 1, 203, '', ''), (2, '三宝垄客户', '10002', 2, 204, '0123456789012345', 'Jl. Uji Semarang')");
$pdo->exec("INSERT INTO inquiries (id, no, customer_id, title, status, created_by, owner_id, currency) VALUES
    (1, 'XQ-T1', 1, '雅加达商机', 'quoted', 203, 203, 'IDR'),
    (2, 'SMXQ-T2', 2, '三宝垄商机', 'quoted', 204, 204, 'IDR')");
$pdo->exec("INSERT INTO inquiry_items (inquiry_id, line_no, product_name, qty) VALUES (1, 1, '电缆', 1), (2, 1, '角磨机', 2)");
$pdo->exec("INSERT INTO customer_quotes (id, no, inquiry_id, customer_id, status, total, currency) VALUES
    (1, 'BJ-T1', 1, 1, 'draft', 1000000, 'IDR'), (2, 'SMBJ-T2', 2, 2, 'draft', 2000000, 'IDR')");

echo "1. 开了可登记税票的雅加达账号：能看三宝垄的商机和客户\n";
$r = $call('handle_getInquiry', ['id' => 2], 202);
$ok('打开三宝垄商机详情', !empty($r['success']) && ($r['data']['no'] ?? '') === 'SMXQ-T2', $r['message'] ?? '');
$r = $call('handle_listInquiries', [], 202);
$ok('商机列表里两家分公司的都有', !empty($r['success']) && count(array_intersect([1, 2], $ids($r))) === 2, json_encode($ids($r)));
$ok('商机「全部」的数量 = 2', (int) ($r['all_count'] ?? 0) === 2, (string) ($r['all_count'] ?? ''));
$r = $call('handle_listCustomerQuotes', ['inquiry_id' => 2], 202);
$ok('三宝垄商机下的报价单能列出来', !empty($r['success']) && in_array(2, $ids($r), true), $r['message'] ?? json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $call('handle_getCustomerQuote', ['id' => 2], 202);
$ok('三宝垄的报价单 / 发票能打开', !empty($r['success']), $r['message'] ?? '');
$r = $call('handle_listCustomers', [], 202);
$ok('客户列表里两家分公司的都有', !empty($r['success']) && count(array_intersect([1, 2], $ids($r))) === 2, json_encode($ids($r)));
$smg = null;
foreach (($r['items'] ?? []) as $x) if ((int) $x['id'] === 2) $smg = $x;
$ok('列表里带着三宝垄客户的税号和税卡地址（开税票要用）', $smg && ($smg['tax_no'] ?? null) === '0123456789012345' && ($smg['tax_address'] ?? null) === 'Jl. Uji Semarang');
$ok('列表里带着归属销售的名字（不是只有账号编号）', $smg && ($smg['owner_name'] ?? '') === '三宝垄销售', json_encode($smg['owner_name'] ?? null, JSON_UNESCAPED_UNICODE));
$r = $call('handle_getCustomer', ['id' => 2], 202);
$ok('三宝垄客户的资料能打开', !empty($r['success']), $r['message'] ?? '');

echo "2. 但是只能看，不能动三宝垄的数据\n";
$r = $call('handle_updateCustomer', ['id' => 2, 'name' => '被改了'], 202);
$ok('改三宝垄客户资料：拒绝', $denied($r), json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('三宝垄客户名字没变', $pdo->query("SELECT name FROM customers WHERE id = 2")->fetchColumn() === '三宝垄客户');
$r = $call('handle_deleteCustomer', ['id' => 2], 202);
$ok('删三宝垄客户：拒绝', $denied($r), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $call('handle_updateInquiryBasic', ['id' => 2, 'title' => '被改了'], 202);
$ok('改三宝垄商机：拒绝', $denied($r), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $call('handle_deleteInquiry', ['id' => 2], 202);
$ok('删三宝垄商机：拒绝', $denied($r), json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('三宝垄商机还在、标题没变', $pdo->query("SELECT title FROM inquiries WHERE id = 2")->fetchColumn() === '三宝垄商机');
$r = $call('handle_createInquiry', ['customer_id' => 2, 'title' => '越界新建', 'items' => [['product_name' => 'x', 'qty' => 1]]], 202);
$ok('给三宝垄客户新建商机：拒绝', $denied($r), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $call('handle_issueInvoice', ['id' => 2, 'payment_channel' => 'company'], 202);
$ok('给三宝垄报价单开发票：拒绝', $denied($r), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $call('handle_updateQuoteItems', ['quote_id' => 2, 'items' => [], 'reason' => 'x'], 202);
$ok('改三宝垄报价单明细：拒绝', $denied($r), json_encode($r, JSON_UNESCAPED_UNICODE));

echo "3. 没开这个开关的雅加达账号：照旧看不到三宝垄\n";
$r = $call('handle_getInquiry', ['id' => 2], 203);
$ok('打开三宝垄商机：拒绝', $denied($r), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $call('handle_listInquiries', [], 203);
$ok('商机列表只有雅加达的', !empty($r['success']) && $ids($r) === [1], json_encode($ids($r)));
$r = $call('handle_listCustomers', [], 203);
$ok('客户列表只有雅加达的', !empty($r['success']) && $ids($r) === [1], json_encode($ids($r)));
$r = $call('handle_getCustomer', ['id' => 2], 203);
$ok('打开三宝垄客户：拒绝', $denied($r), json_encode($r, JSON_UNESCAPED_UNICODE));

echo "4. 三宝垄的账号：照旧只看得到三宝垄\n";
$r = $call('handle_listInquiries', [], 204);
$ok('三宝垄销售的商机列表只有三宝垄的', !empty($r['success']) && $ids($r) === [2], json_encode($ids($r)));
$r = $call('handle_getInquiry', ['id' => 1], 204);
$ok('三宝垄销售打开雅加达商机：拒绝', $denied($r), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $call('handle_updateCustomer', ['id' => 1, 'name' => '被改了'], 205);
$ok('三宝垄开了税票开关的账号改雅加达客户：拒绝', $denied($r), json_encode($r, JSON_UNESCAPED_UNICODE));
$ok('雅加达客户名字没变', $pdo->query("SELECT name FROM customers WHERE id = 1")->fetchColumn() === '雅加达客户');

echo "5. 管理员不受影响\n";
$r = $call('handle_listInquiries', [], 201);
$ok('管理员商机列表两家都有', !empty($r['success']) && count(array_intersect([1, 2], $ids($r))) === 2, json_encode($ids($r)));
$r = $call('handle_updateInquiryBasic', ['id' => 2, 'title' => '三宝垄商机'], 201);
$ok('管理员能改三宝垄商机', !empty($r['success']), $r['message'] ?? '');

@unlink($db);
@unlink($db . '-wal');
@unlink($db . '-shm');
echo $fail ? "\n✗ {$fail} 项没通过\n" : "\n✓ 全部通过\n";
exit($fail ? 1 : 0);
