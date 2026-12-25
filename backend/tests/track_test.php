<?php
/**
 * 客户进度页 + 发货跟踪测试（20261218）：php backend/tests/track_test.php
 *
 * 守住 handlers/track.php 文件头那几条红线：
 *   一、链接：没有 / 猜的 / 换掉的 token 一律打不开
 *   二、客户看不到成本、毛利、供应商、内部备注、货拉拉链接、收款账户；草稿报价不显示价格
 *   三、防止客户找到供应商：离第一次定位 3 公里以内客户看不到位置；到了就不再给位置
 *   四、司机只能往前点进度，没车牌不能出发；签收只能在出发以后，签过不能再签
 *   五、整个功能不改报价、订单、收款的任何数据；分公司隔离照样拦
 *   六、拉拉木的实时地图（20261225）：默认不给客户，跟单点了才给，而且只在「运输中」给；只认 share.lalamove.com
 *
 * 在临时数据库上跑，不碰正式数据。
 */
if (PHP_SAPI !== 'cli') exit;
$db = sys_get_temp_dir() . '/xx_track_test_' . getmypid() . '.db';
@unlink($db);
putenv("XX_DB_PATH={$db}");
$php = PHP_BINARY;
$call = function (string $fn, array $input, int $uid = 401) use ($db, $php) {
    $cmd = 'XX_DB_PATH=' . escapeshellarg($db) . ' ' . escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/_call.php') . ' '
        . escapeshellarg($fn) . ' ' . escapeshellarg(json_encode($input, JSON_UNESCAPED_UNICODE)) . ' ' . $uid;
    $out = (string) shell_exec($cmd . ' 2>&1');
    $j = json_decode(trim(substr($out, (int) strpos($out, '{'))), true);
    return is_array($j) ? $j + ['_raw' => $out] : ['success' => false, 'message' => 'RAW: ' . $out, '_raw' => $out];
};

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../includes/helpers.php';
require __DIR__ . '/../api/handlers/track.php';
$d = Database::getInstance();
$d->initialize();
$pdo = $d->getConnection();

$fail = 0;
$ok = function (string $name, bool $cond, string $detail = '') use (&$fail) {
    echo ($cond ? '  ✓ ' : '  ✗ ') . $name . ($cond || $detail === '' ? '' : "  —— {$detail}") . "\n";
    if (!$cond) $fail++;
};
/** 这个键在、而且值是 null。不能写 ($x[$k] ?? 'x') === null —— ?? 会把 null 换掉 */
$isNull = fn ($arr, string $k) => is_array($arr) && array_key_exists($k, $arr) && $arr[$k] === null;

// ---------- 造数据：雅加达客户 1 的商机 1（两行货），三宝垄客户 2 的商机 2 ----------
$pdo->exec("INSERT OR IGNORE INTO branches (id, code, name, no_prefix) VALUES (2, 'SMG_T', '三宝垄', 'SM')");
$pdo->exec("INSERT INTO users (id, username, password_hash, name, role, branch_id) VALUES
    (401, 'adm_k', 'x', '管理员K', 'admin', 1), (402, 'jkt_k', 'x', '雅加达销售', 'sales', 1), (403, 'sm_k', 'x', '三宝垄销售', 'sales', 2)");
$pdo->exec("INSERT INTO customers (id, name, short_name, owner_id, branch_id, tax_no) VALUES (1, '林总公司', '林总', 402, 1, 'NPWP-SECRET-777'), (2, '三宝垄客户', '王总', 403, 2, '')");
$pdo->exec("INSERT INTO suppliers (id, name) VALUES (1, '秘密供应商甲')");
$pdo->exec("INSERT INTO inquiries (id, no, customer_id, title, status) VALUES (1, 'T-XQ1', 1, '电缆和管子', 'quoted'), (2, 'T-XQ2', 2, '三宝垄的单', 'quoted')");
$pdo->exec("INSERT INTO inquiry_items (id, inquiry_id, line_no, product_name, spec, unit, qty) VALUES
    (11, 1, 1, 'YJV 电缆', '4×95', '米', 200), (12, 1, 2, 'PVC 管', '110', '根', 50), (21, 2, 1, '钢管', '2寸', '根', 10)");
// 草稿报价：只报了电缆
$pdo->exec("INSERT INTO customer_quotes (id, no, inquiry_id, customer_id, status, markup_strategy, total, tax_included, tax_rate, freight_mode, remark)
    VALUES (1, 'T-BJ1', 1, 1, 'draft', '{\"type\":\"flat_pct\",\"value\":10,\"supplier\":\"秘密供应商甲\"}', 62000000, 0, 0.11, 'collect', '内部备注：底价271717别外传')");
$pdo->exec("INSERT INTO customer_quote_items (quote_id, inquiry_item_id, source_supplier_quote_item_id, product_name, spec, unit, qty, cost_price, sell_price, markup_amount)
    VALUES (1, 11, 1, 'YJV 电缆', '4×95', '米', 200, 271717, 310000, 38283)");

$money = fn () => (string) $pdo->query("SELECT
    (SELECT COUNT(*) || ':' || COALESCE(SUM(total), 0) || ':' || GROUP_CONCAT(status) FROM customer_quotes) || '|' ||
    (SELECT COUNT(*) || ':' || COALESCE(SUM(cost_price + sell_price), 0) FROM customer_quote_items) || '|' ||
    (SELECT COUNT(*) || ':' || COALESCE(SUM(total_amount), 0) || ':' || COALESCE(GROUP_CONCAT(deal_confirmed_at), '') FROM orders) || '|' ||
    (SELECT COUNT(*) FROM payments)")->fetchColumn();

echo "一、链接\n";
$ok('没有 token 打不开', empty($call('handle_publicTrack', [])['success']));
$ok('瞎编的 token 打不开', empty($call('handle_publicTrack', ['token' => str_repeat('a', 32)])['success']));
$ok('带 SQL 的 token 打不开', empty($call('handle_publicTrack', ['token' => "' OR 1=1 --"])['success']));
$r = $call('handle_createTrackLink', ['inquiry_id' => 1]);
$tok = (string) ($r['token'] ?? '');
$ok('生成客户链接：32 位随机串', (bool) preg_match('/^[a-f0-9]{32}$/', $tok), json_encode($r));
$ok('再点一次还是同一条（不会每次换）', ($call('handle_createTrackLink', ['inquiry_id' => 1])['token'] ?? '') === $tok);
$ok('三宝垄销售给雅加达的商机生成链接：403', empty($call('handle_createTrackLink', ['inquiry_id' => 1], 403)['success']));

echo "二、客户看不到的东西\n";
$before = $money();
$p = $call('handle_publicTrack', ['token' => $tok]);
$ok('客户链接能打开', !empty($p['success']), $p['message'] ?? '');
$ok('草稿报价不给价格', $isNull($p['data'] ?? null, 'quote'));
$ok('明细两行都显示「报价中」', count($p['data']['items'] ?? []) === 2 && !array_filter($p['data']['items'], fn ($i) => $i['priced']));
$ok('第一步「报价」进行中，「付款」还没到', ($p['data']['steps']['quote'] ?? '') === 'current' && ($p['data']['steps']['payment'] ?? '') === 'todo');
$pdo->exec("UPDATE customer_quotes SET status = 'sent', sent_at = datetime('now','localtime') WHERE id = 1");
$p = $call('handle_publicTrack', ['token' => $tok]);
$raw = json_encode($p['data'] ?? [], JSON_UNESCAPED_UNICODE);
$ok('已发送的报价显示价格：电缆 310,000 × 200', ($p['data']['items'][0]['price'] ?? 0) == 310000 && ($p['data']['items'][0]['amount'] ?? 0) == 62000000, $raw);
$ok('没报价的那行不带价格', $isNull($p['data']['items'][1] ?? null, 'price'));
$ok('报了价的那行标「已报价」，没报的还是「报价中」', ($p['data']['items'][0]['priced'] ?? false) === true && ($p['data']['items'][1]['priced'] ?? true) === false);
$ok('税额 11% 另加：合计 68,820,000', abs(($p['data']['quote']['grand_total'] ?? 0) - 68820000) < 1);
foreach (['271717' => '成本价', '38283' => '加价额', '秘密供应商甲' => '供应商名', '内部备注' => '内部备注', 'NPWP-SECRET' => '客户税号',
          'cost_price' => '成本字段', 'markup' => '加价策略', 'source_supplier' => '供货来源', 'profit' => '毛利', 'supplier' => '供应商字段',
          'payment_account' => '收款账户', 'customer_id' => '客户 id'] as $needle => $what) {
    $ok("客户链接里没有{$what}", stripos($raw, (string) $needle) === false);
}

echo "三、付款只读「确认到账」\n";
$pdo->exec("INSERT INTO orders (id, no, quote_id, customer_id, status, total_amount, currency) VALUES (1, 'T-SO1', 1, 1, 'in_progress', 62000000, 'IDR')");
$p = $call('handle_publicTrack', ['token' => $tok]);
$ok('开单没到账：付款进行中', ($p['data']['steps']['payment'] ?? '') === 'current' && ($p['data']['payment']['paid'] ?? true) === false);
$pdo->exec("UPDATE orders SET deal_confirmed_at = '2026-12-16 15:00:00' WHERE id = 1");
$p = $call('handle_publicTrack', ['token' => $tok]);
$ok('确认到账后：付款完成，备货进行中', ($p['data']['steps']['payment'] ?? '') === 'done' && ($p['data']['steps']['prepare'] ?? '') === 'current');
$before = $money();

echo "四、发货：司机链接\n";
$s = $call('handle_saveShipment', ['inquiry_id' => 1, 'items_text' => '电缆 200 米', 'dest_text' => 'Jl. Daan Mogot KM 12',
    'lalamove_url' => 'https://lalamove.example/secret-pickup-address', 'driver_phone' => '0812-SECRET-99']);
$sid = (int) ($s['id'] ?? 0);
$ok('新建一车', $sid > 0, json_encode($s, JSON_UNESCAPED_UNICODE));
$dtok = (string) $pdo->query("SELECT token FROM shipments WHERE id = {$sid}")->fetchColumn();
$ok('自动挂上这单的订单', (int) $pdo->query("SELECT order_id FROM shipments WHERE id = {$sid}")->fetchColumn() === 1);
$g = $call('handle_publicDriverGet', ['token' => $dtok]);
$ok('司机链接能打开，看得到送货地址', ($g['data']['dest_text'] ?? '') === 'Jl. Daan Mogot KM 12');
$ok('司机链接里没有价格、客户名、货拉拉链接', !preg_match('/310000|林总|lalamove/i', json_encode($g['data'] ?? [], JSON_UNESCAPED_UNICODE)));
$ok('没车牌不能点出发', empty($call('handle_publicDriverUpdate', ['token' => $dtok, 'status' => 'departed'])['success']));
$ok('司机不能点签收', empty($call('handle_publicDriverUpdate', ['token' => $dtok, 'status' => 'signed'])['success']));
$ok('点「装好了」', !empty($call('handle_publicDriverUpdate', ['token' => $dtok, 'status' => 'loaded', 'plate_no' => 'b 1234 xyz'])['success']));
$ok('车牌自动大写', $pdo->query("SELECT plate_no FROM shipments WHERE id = {$sid}")->fetchColumn() === 'B 1234 XYZ');
$ok('客户签收：还没出发不能签', empty($call('handle_publicTrackSign', ['token' => $tok, 'shipment_id' => $sid, 'name' => '林总'])['success']));
// 跟单的内部说明（不给客户看）
$call('handle_updateShipmentStatus', ['shipment_id' => $sid, 'note' => '供应商仓库在 Cikarang，别告诉客户', 'visible' => 0]);
$ok('第一次定位（发车点，Cikarang 附近）', !empty($call('handle_publicDriverLocation', ['token' => $dtok, 'lat' => -6.2615, 'lng' => 107.1520])['success']));
$ok('点「出发」', !empty($call('handle_publicDriverUpdate', ['token' => $dtok, 'status' => 'departed'])['success']));
$ok('不能往回点「装好了」', empty($call('handle_publicDriverUpdate', ['token' => $dtok, 'status' => 'loaded'])['success']));
$pdo->exec("UPDATE shipments SET last_loc_at = datetime('now','localtime','-1 minute') WHERE id = {$sid}");
$call('handle_publicDriverLocation', ['token' => $dtok, 'lat' => -6.2700, 'lng' => 107.1600]);   // 约 1.3 公里
$p = $call('handle_publicTrack', ['token' => $tok]);
$sh = $p['data']['shipments'][0] ?? [];
$ok('离发车点 3 公里以内：客户看不到位置', $isNull($sh, 'location') && ($sh['location_hidden_reason'] ?? '') === 'near_origin', json_encode($sh));
$ok('客户看得到车牌，看不到司机电话（没勾）', ($sh['plate_no'] ?? '') === 'B 1234 XYZ' && ($sh['driver_phone'] ?? 'x') === '');
$raw = json_encode($p['data'] ?? [], JSON_UNESCAPED_UNICODE);
$ok('客户链接里没有货拉拉链接、发车点坐标、内部说明、司机电话', !preg_match('/lalamove|Cikarang|107\.152|SECRET/i', $raw), $raw);
$pdo->exec("UPDATE shipments SET last_loc_at = datetime('now','localtime','-1 minute') WHERE id = {$sid}");
$call('handle_publicDriverLocation', ['token' => $dtok, 'lat' => -6.2100, 'lng' => 106.9000]);   // 约 28 公里
$p = $call('handle_publicTrack', ['token' => $tok]);
$sh = $p['data']['shipments'][0] ?? [];
$ok('开出 3 公里以后：客户看得到位置', abs(($sh['location']['lat'] ?? 0) + 6.21) < 0.001, json_encode($sh));
$ok('配送进行中', ($p['data']['steps']['delivery'] ?? '') === 'current' && ($p['data']['steps']['prepare'] ?? '') === 'done');
$ok('位置上报太频繁的不收', !empty($call('handle_publicDriverLocation', ['token' => $dtok, 'lat' => -6.1, 'lng' => 106.8])['skipped']));
$ok('乱填坐标不收', empty($call('handle_publicDriverLocation', ['token' => $dtok, 'lat' => 'abc', 'lng' => 999])['success']));
$ok('点「到了」', !empty($call('handle_publicDriverUpdate', ['token' => $dtok, 'status' => 'arrived'])['success']));
$p = $call('handle_publicTrack', ['token' => $tok]);
$ok('到了以后不再给客户位置', $isNull($p['data']['shipments'][0] ?? null, 'location'));

echo "五、签收\n";
$ok('不填签收人不行', empty($call('handle_publicTrackSign', ['token' => $tok, 'shipment_id' => $sid, 'name' => ''])['success']));
$ok('别的商机的链接签不了这车', empty($call('handle_publicTrackSign', ['token' => _trackToken(), 'shipment_id' => $sid, 'name' => 'x'])['success']));
$r = $call('handle_publicTrackSign', ['token' => $tok, 'shipment_id' => $sid, 'name' => '林总', 'issue' => 1, 'note' => '少了 2 根']);
$ok('客户签收（反馈少货）', !empty($r['success']), $r['message'] ?? '');
$row = $pdo->query("SELECT status, sign_issue, sign_note FROM shipments WHERE id = {$sid}")->fetch();
$ok('状态签收、标了有问题', $row['status'] === 'signed' && (int) $row['sign_issue'] === 1 && $row['sign_note'] === '少了 2 根');
$ok('签过不能再签', empty($call('handle_publicTrackSign', ['token' => $tok, 'shipment_id' => $sid, 'name' => '林总'])['success']));
$ok('签收后司机链接不能再改', empty($call('handle_publicDriverUpdate', ['token' => $dtok, 'plate_no' => 'X'])['success']));
$p = $call('handle_publicTrack', ['token' => $tok]);
$ok('全部签收：最后一步完成', ($p['data']['steps']['signed'] ?? '') === 'done');
$in = $call('handle_getTrackInfo', ['inquiry_id' => 1]);
$ok('后台能看到全部（含内部说明、货拉拉链接）', str_contains(json_encode($in, JSON_UNESCAPED_UNICODE), 'Cikarang') && ($in['data']['shipments'][0]['lalamove_url'] ?? '') !== '');

echo "五之二、拉拉木的实时地图：点了才给客户看\n";
$llm = 'https://share.lalamove.com/?ID000000000000000&lang=id_ID&sign=abc123&source=android';
$ok('从一整段分享文字里取出链接', _trackLalamoveUrl("Lacak pesanan saya: {$llm} , terima kasih") === $llm);
$ok('没有斜杠的写法也认', _trackLalamoveUrl('https://share.lalamove.com?ID000&sign=a') === 'https://share.lalamove.com/?ID000&sign=a');
foreach (['https://share.lalamove.com.evil.example/?ID1&sign=a', 'https://lalamove.com/?ID1', 'https://evil.example/?u=share.lalamove.com', 'javascript:alert(1)', ''] as $bad) {
    $ok('不认：' . ($bad ?: '（空）'), _trackLalamoveUrl($bad) === '');
}
$views = fn () => (int) $pdo->query("SELECT view_count FROM track_links WHERE inquiry_id = 1")->fetchColumn();
/** 客户页上某一车的数据 */
$cust = function (int $id) use ($call, $tok) {
    foreach ($call('handle_publicTrack', ['token' => $tok])['data']['shipments'] ?? [] as $x) if ((int) $x['id'] === $id) return $x;
    return [];
};
$l = $call('handle_saveShipment', ['inquiry_id' => 1, 'title' => '拉拉木一车', 'lalamove_url' => "Halo, ini link pelacakan:\n{$llm}\nTerima kasih"]);
$lid = (int) ($l['id'] ?? 0);
$ok('整段话贴进来，只存里面那条链接', $pdo->query("SELECT lalamove_url FROM shipments WHERE id = {$lid}")->fetchColumn() === $llm);
$info = fn (int $id) => array_values(array_filter($call('handle_getTrackInfo', ['inquiry_id' => 1])['data']['shipments'] ?? [], fn ($x) => (int) $x['id'] === $id))[0] ?? [];
$ok('后台：可以开，但现在客户还看不到', ($info($lid)['can_live_map'] ?? null) === true && ($info($lid)['customer_sees_live_map'] ?? null) === false);
$call('handle_updateShipmentStatus', ['shipment_id' => $lid, 'status' => 'departed']);
$ok('没点「让客户直接看到」：就算在路上，客户也拿不到拉拉木链接', ($cust($lid)['live_map'] ?? null) === '' && !str_contains(json_encode($cust($lid)), 'lalamove'));
$call('handle_updateShipmentStatus', ['shipment_id' => $lid, 'status' => 'preparing']);
$r = $call('handle_setShipmentLiveMap', ['shipment_id' => $lid, 'on' => 1]);
$ok('点了以后：进度自动到「运输中」，客户拿到地图', !empty($r['success']) && ($cust($lid)['status'] ?? '') === 'departed' && ($cust($lid)['live_map'] ?? '') === $llm, json_encode($cust($lid)));
$ok('时间线里记了一条「运输中」，客户看得到', count(array_filter($cust($lid)['events'] ?? [], fn ($e) => $e['status'] === 'departed')) === 2);
$ok('给客户的数据里没有发车点、取货地址字段', !preg_match('/origin|pickup|lalamove_url/i', json_encode($cust($lid))));
$ok('后台标「客户能直接看到」', ($info($lid)['customer_sees_live_map'] ?? null) === true);
$ltok = (string) $pdo->query("SELECT token FROM shipments WHERE id = {$lid}")->fetchColumn();
$ok('司机链接里还是没有拉拉木链接', !str_contains(json_encode($call('handle_publicDriverGet', ['token' => $ltok])['data'] ?? []), 'lalamove'));
$call('handle_setShipmentLiveMap', ['shipment_id' => $lid, 'on' => 0]);
$ok('点「收回」后客户拿不到了，进度不动', ($cust($lid)['live_map'] ?? null) === '' && ($cust($lid)['status'] ?? '') === 'departed');
$call('handle_setShipmentLiveMap', ['shipment_id' => $lid, 'on' => 1]);
$n = count($cust($lid)['events'] ?? []);
$ok('本来就在「运输中」的，再开不会多记一条进度', $n === count(array_filter($info($lid)['events'], fn ($e) => $e['visible'])) && count(array_filter($cust($lid)['events'], fn ($e) => $e['status'] === 'departed')) === 2);
$call('handle_saveShipment', ['shipment_id' => $lid, 'title' => '拉拉木一车', 'lalamove_url' => $llm, 'plate_no' => 'b 9 x']);
$ok('改别的内容，不会把地图关掉', ($cust($lid)['live_map'] ?? '') === $llm);
$call('handle_saveShipment', ['shipment_id' => $lid, 'title' => '拉拉木一车', 'lalamove_url' => 'https://other-courier.example/track/1']);
$ok('链接换成别家的：客户页不嵌，地图自动关', ($cust($lid)['live_map'] ?? null) === '' && (int) $pdo->query("SELECT live_map FROM shipments WHERE id = {$lid}")->fetchColumn() === 0);
$ok('不是拉拉木的链接开不了', empty($call('handle_setShipmentLiveMap', ['shipment_id' => $lid, 'on' => 1])['success']));
$call('handle_saveShipment', ['shipment_id' => $lid, 'title' => '拉拉木一车', 'lalamove_url' => $llm]);
$ok('换回来也要重新点才给客户看', ($cust($lid)['live_map'] ?? null) === '');
$call('handle_setShipmentLiveMap', ['shipment_id' => $lid, 'on' => 1]);
$call('handle_updateShipmentStatus', ['shipment_id' => $lid, 'status' => 'arrived']);
$ok('到了以后客户就拿不到了，也不能再开', ($cust($lid)['live_map'] ?? null) === '' && empty($call('handle_setShipmentLiveMap', ['shipment_id' => $lid, 'on' => 1])['success']));
$ok('三宝垄销售动不了雅加达的这车', empty($call('handle_setShipmentLiveMap', ['shipment_id' => $lid, 'on' => 0], 403)['success']));
$v0 = $views();
$call('handle_publicTrack', ['token' => $tok, 'poll' => 1]);
$ok('页面自己刷新不算「客户打开过」', $views() === $v0);
$call('handle_publicTrack', ['token' => $tok]);
$ok('真的打开才算一次', $views() === $v0 + 1);

echo "六、换链接、分公司、不碰钱\n";
$new = (string) ($call('handle_createTrackLink', ['inquiry_id' => 1, 'reset' => 1])['token'] ?? '');
$ok('换一条新链接后，旧链接打不开', $new !== $tok && empty($call('handle_publicTrack', ['token' => $tok])['success']) && !empty($call('handle_publicTrack', ['token' => $new])['success']));
$nd = (string) ($call('handle_resetShipmentToken', ['shipment_id' => $sid])['token'] ?? '');
$ok('换司机链接后，旧的打不开', $nd !== '' && empty($call('handle_publicDriverGet', ['token' => $dtok])['success']));
$s2 = $call('handle_saveShipment', ['inquiry_id' => 2], 403);
$ok('三宝垄销售给自己的商机建发货', !empty($s2['success']));
$ok('雅加达销售改不了三宝垄的发货（shipment_id 也过分公司闸）', empty($call('handle_updateShipmentStatus', ['shipment_id' => (int) ($s2['id'] ?? 0), 'note' => 'x'], 402)['success']));
$ok('报价、订单、收款的数据一个都没变', $money() === $before, $before . ' → ' . $money());

@unlink($db);
@unlink($db . '-wal');
@unlink($db . '-shm');
echo $fail ? "\n✗ {$fail} 项没通过\n" : "\n✓ 全部通过\n";
exit($fail ? 1 : 0);
