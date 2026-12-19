<?php
/**
 * 发票条款默认值测试（20261219）：php backend/tests/doc_terms_test.php
 *
 * 要守住的事：
 *   1) 交货地的默认是「送货到客户指定地址」；结算方式、交货期的默认没动
 *   2) 改默认之前开出去的发票（没单独改过交货地的）仍然是「工厂自提」，不跟着变
 *   3) 和默认一样的不落库（= 用默认）；和默认不一样的落库，并且带好英文 / 印尼文
 *
 * 在临时数据库上跑，不碰正式数据。
 */
if (PHP_SAPI !== 'cli') exit;
$db = sys_get_temp_dir() . '/xx_docterms_test_' . getmypid() . '.db';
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
require __DIR__ . '/../api/handlers/doc_terms.php';
$d = Database::getInstance();
$d->initialize();
$pdo = $d->getConnection();

$fail = 0;
$ok = function (string $name, bool $cond, string $detail = '') use (&$fail) {
    echo ($cond ? '  ✓ ' : '  ✗ ') . $name . ($cond || $detail === '' ? '' : "  —— {$detail}") . "\n";
    if (!$cond) $fail++;
};
$NEW = '送货到客户指定地址';
$OLD = '工厂自提';

echo "1. 默认值\n";
$ok('没开票的单：交货地默认送货到客户指定地址', docTermDefaults(null)['place'] === $NEW && docTermDefaults('')['place'] === $NEW);
$ok('改默认之后开的发票：送货到客户指定地址', docTermDefaults(DOC_TERM_PLACE_SWITCH_AT)['place'] === $NEW && docTermDefaults('2027-01-05 09:00:00')['place'] === $NEW);
$ok('改默认之前开的发票：仍是工厂自提', docTermDefaults('2026-12-19 12:59:59')['place'] === $OLD && docTermDefaults('2026-11-10 10:00:00')['place'] === $OLD);
$dn = docTermDefaults(null);
$do = docTermDefaults('2026-11-10 10:00:00');
$ok('结算方式、交货期的默认没动', $dn['payment'] === '付清全款后发货' && $dn['lead'] === '现货' && $do['payment'] === $dn['payment'] && $do['lead'] === $dn['lead']);
$p = _docTermPreset('place', $NEW);
$ok('新默认有固定的英文 / 印尼文', $p && $p['en'] === "delivered to the customer's designated address." && $p['id'] === 'dikirim ke alamat yang ditentukan pelanggan.');

$ok('句尾带句号也认得出（以前按字节删句号，会把「址」削成乱码）', _docTermStripDot($NEW . '。') === $NEW && _docTermStripDot($NEW) === $NEW && _docTermStripDot('现货.') === '现货' && _docTermPreset('place', $NEW . '。') !== null);
$p2 = _docTermPreset('place', '送货到客户地址：Jl. Raya Serpong No. 8, Tangerang');
$ok('带具体地址的写法照旧', $p2 && strpos($p2['id'], 'Jl. Raya Serpong No. 8, Tangerang') !== false);

echo "2. 保存条款\n";
$pdo->exec("INSERT INTO users (id, username, password_hash, name, role) VALUES (101, 'admin_t', 'x', '管理员', 'admin')");
$pdo->exec("INSERT INTO customers (id, name, company) VALUES (1, '测试客户', '测试客户公司')");
foreach ([1 => null, 2 => '2026-12-10 10:00:00', 3 => '2026-12-21 10:00:00'] as $id => $issued) {
    $pdo->exec("INSERT INTO inquiries (id, no, customer_id, title, status, created_by, owner_id, tax_included, tax_rate, currency) VALUES ({$id}, 'T-INQ{$id}', 1, '测试', 'quoted', 101, 101, 0, 0.11, 'IDR')");
    $pdo->prepare("INSERT INTO customer_quotes (id, no, inquiry_id, customer_id, status, total, currency, invoice_no, invoice_issued_at) VALUES (?, ?, ?, 1, 'sent', 1000000, 'IDR', ?, ?)")
        ->execute([$id, "T-BJ{$id}", $id, $issued ? "T-INV{$id}" : '', $issued]);
}
$stored = function (int $id) use ($pdo) {
    return json_decode((string) $pdo->query("SELECT doc_terms FROM customer_quotes WHERE id = {$id}")->fetchColumn(), true) ?: [];
};
$base = ['payment' => '付清全款后发货', 'lead' => '现货'];

$r = $call('handle_saveQuoteDocTerms', ['quote_id' => 1] + $base + ['place' => $NEW], 101);
$ok('没开票的单存「送货到客户指定地址」= 用默认，不落库', !empty($r['success']) && $stored(1) === [], json_encode([$r, $stored(1)], JSON_UNESCAPED_UNICODE));
$r = $call('handle_saveQuoteDocTerms', ['quote_id' => 1] + $base + ['place' => $OLD], 101);
$s = $stored(1);
$ok('没开票的单改成「工厂自提」会存下来，带英文 / 印尼文', !empty($r['success']) && ($s['place']['cn'] ?? '') === $OLD && ($s['place']['en'] ?? '') === 'pick-up at the factory.' && ($s['place']['id'] ?? '') === 'diambil sendiri di pabrik.' && empty($r['untranslated']), json_encode([$r, $s], JSON_UNESCAPED_UNICODE));
$r = $call('handle_saveQuoteDocTerms', ['quote_id' => 1] + $base + ['place' => ''], 101);
$ok('清空 = 恢复默认', !empty($r['success']) && $stored(1) === []);

$r = $call('handle_saveQuoteDocTerms', ['quote_id' => 2] + $base + ['place' => $OLD], 101);
$ok('老发票存「工厂自提」= 它自己的默认，不落库', !empty($r['success']) && $stored(2) === [], json_encode([$r, $stored(2)], JSON_UNESCAPED_UNICODE));
$r = $call('handle_saveQuoteDocTerms', ['quote_id' => 2] + $base + ['place' => $NEW], 101);
$s = $stored(2);
$ok('老发票改成「送货到客户指定地址」会存下来，带英文 / 印尼文', !empty($r['success']) && ($s['place']['cn'] ?? '') === $NEW && ($s['place']['en'] ?? '') !== '' && ($s['place']['id'] ?? '') !== '' && empty($r['untranslated']), json_encode([$r, $s], JSON_UNESCAPED_UNICODE));

$r = $call('handle_saveQuoteDocTerms', ['quote_id' => 3] + $base + ['place' => $NEW], 101);
$ok('新发票存「送货到客户指定地址」= 用默认，不落库', !empty($r['success']) && $stored(3) === []);
$r = $call('handle_saveQuoteDocTerms', ['quote_id' => 3, 'payment' => '先付 30% 定金，发货前结清尾款', 'lead' => '现货', 'place' => $NEW], 101);
$s = $stored(3);
$ok('只改结算方式时，交货地不会被顺手存成别的', !empty($r['success']) && array_keys($s) === ['payment'], json_encode($s, JSON_UNESCAPED_UNICODE));

@unlink($db);
@unlink($db . '-wal');
@unlink($db . '-shm');
echo $fail ? "\n✗ {$fail} 项没通过\n" : "\n✓ 全部通过\n";
exit($fail ? 1 : 0);
