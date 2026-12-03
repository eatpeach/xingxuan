<?php

/**
 * 送货单 SURAT JALAN（20261201）
 *
 * 以前用 Excel 手工做。现在在订单里点「生成送货单」：带出订单货品 → 弹窗里改 → 存一条记录 → 打印 / 下载 PDF。
 * - 只有手动点才生成；一张订单可以有多张（分批送货）。
 * - 单子上只有品名、数量、单位，绝不带价格 / 成本 / 供应商。
 * - 客户名称、地址、货品都存快照，客户资料或订单后来改了，不影响已开的送货单。
 * - 单号 HH-年后两位-月份-当月流水（三位），年月跟送货日期走；可手改，不能重复（作废的单号也占着，不回收）。
 *
 * 回滚：删掉本文件和路由即可；delivery_notes 表、customers.tax_address 列不影响别的功能。
 */

function _dnPrefix(PDO $pdo, string $date): string
{
    $ts = strtotime($date) ?: time();
    // 分公司（20261203）：总部 HH-，三宝垄 SM-，各排各的流水
    $head = branchNoPrefix($pdo) ?: 'HH';
    return $head . '-' . date('y', $ts) . '-' . date('m', $ts) . '-';
}

/** 这个月份的下一个单号 */
function _dnNextNo(PDO $pdo, string $date): string
{
    $prefix = _dnPrefix($pdo, $date);
    $st = $pdo->prepare("SELECT no FROM delivery_notes WHERE no LIKE ?");
    $st->execute([$prefix . '%']);
    $max = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $no) {
        $tail = substr((string) $no, strlen($prefix));
        if (preg_match('/^\d+$/', $tail)) $max = max($max, (int) $tail);
    }
    return $prefix . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
}

function _dnLoadOrder(PDO $pdo, int $oid): array
{
    $st = $pdo->prepare("SELECT o.id, o.no, o.quote_id, o.customer_id, o.status,
            c.name AS customer_name, c.short_name AS customer_short_name, c.code AS customer_code,
            c.company AS customer_company, c.tax_no AS customer_tax_no,
            c.tax_address AS customer_tax_address, c.address AS customer_address, c.phone AS customer_phone
        FROM orders o LEFT JOIN customers c ON c.id = o.customer_id WHERE o.id = ?");
    $st->execute([$oid]);
    $o = $st->fetch();
    if (!$o) jsonError('订单不存在', 404);
    return $o;
}

/** 整理货品行：去掉空行，数量保留原样的数字 */
function _dnCleanItems($raw): array
{
    $out = [];
    foreach ((array) $raw as $it) {
        if (!is_array($it)) continue;
        $name = trim((string) ($it['name'] ?? ''));
        if ($name === '') continue;
        $out[] = [
            'name' => mb_substr($name, 0, 500),
            'qty' => round((float) ($it['qty'] ?? 0), 4),
            'unit' => mb_substr(trim((string) ($it['unit'] ?? '')), 0, 30),
            'order_item_id' => !empty($it['order_item_id']) ? (int) $it['order_item_id'] : null,
        ];
    }
    return $out;
}

function _dnRow(array $r): array
{
    $r['items'] = json_decode((string) ($r['items'] ?? '[]'), true) ?: [];
    $r['item_count'] = count($r['items']);
    return $r;
}

/** 弹窗的默认值：订单货品、客户税卡名称 / 地址、建议单号、这个客户以前用过的地址和收货人 */
function handle_getDeliveryNoteDefaults(PDO $pdo, array $input, array $user): void
{
    $o = _dnLoadOrder($pdo, (int) ($input['order_id'] ?? 0));
    $st = $pdo->prepare("SELECT id, product_name, spec, qty, unit FROM customer_quote_items WHERE quote_id = ? ORDER BY id ASC");
    $st->execute([(int) $o['quote_id']]);
    $items = [];
    foreach ($st->fetchAll() as $it) {
        // 品名 + 规格原样拼，不翻译
        $name = trim((string) $it['product_name'] . ' ' . (string) $it['spec']);
        $items[] = ['name' => $name, 'qty' => (float) $it['qty'], 'unit' => (string) $it['unit'], 'order_item_id' => (int) $it['id']];
    }
    $today = date('Y-m-d');
    // 这个客户以前送货单上填过的地址 / 收货人，下次直接选
    $st = $pdo->prepare("SELECT address, receiver_name, receiver_phone FROM delivery_notes WHERE customer_id = ? ORDER BY id DESC LIMIT 30");
    $st->execute([(int) $o['customer_id']]);
    $addresses = $receivers = [];
    foreach ($st->fetchAll() as $h) {
        $a = trim((string) $h['address']);
        if ($a !== '' && !in_array($a, $addresses, true)) $addresses[] = $a;
        // 「收货人」一栏已去掉（20261201），只按电话记
        $ph = trim((string) $h['receiver_phone']);
        if ($ph !== '' && !isset($receivers[$ph])) $receivers[$ph] = ['name' => (string) $h['receiver_name'], 'phone' => $ph];
    }
    jsonOk([
        'order' => ['id' => (int) $o['id'], 'no' => $o['no'], 'customer_id' => (int) $o['customer_id'],
            'customer_label' => ($o['customer_short_name'] ?: $o['customer_name'])],
        // 税卡名称 = 客户资料里的「公司名称」（开发票的买方抬头也是它）；没填就空着让人手填
        'customer_name' => (string) ($o['customer_company'] ?? ''),
        'tax_address' => (string) ($o['customer_tax_address'] ?? ''),
        'history_addresses' => $addresses,
        'history_receivers' => array_values($receivers),
        'date' => $today,
        'no' => _dnNextNo($pdo, $today),
        'items' => $items,
    ]);
}

/** 改了日期，重新要一个那个月的单号 */
function handle_nextDeliveryNoteNo(PDO $pdo, array $input, array $user): void
{
    $date = (string) ($input['date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) jsonError('日期不对');
    jsonOk(['no' => _dnNextNo($pdo, $date)]);
}

/** 新建 / 修改（传 id 就是改）。改的时候订单不能换 */
function handle_saveDeliveryNote(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $date = trim((string) ($input['date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) jsonError('请选择日期');
    $customerName = trim((string) ($input['customer_name'] ?? ''));
    if ($customerName === '') jsonError('请填写客户名称');
    $items = _dnCleanItems($input['items'] ?? []);
    if (!$items) jsonError('至少要有一行货品');
    foreach ($items as $it) {
        if ($it['qty'] <= 0) jsonError("「{$it['name']}」的数量要大于 0");
    }
    $no = trim((string) ($input['no'] ?? ''));
    $uid = (int) $user['id'];
    $uname = (string) (($user['name'] ?? '') ?: ($user['username'] ?? ''));

    $pdo->beginTransaction();
    try {
        if ($id) {
            $st = $pdo->prepare("SELECT * FROM delivery_notes WHERE id = ?");
            $st->execute([$id]);
            $old = $st->fetch();
            if (!$old) jsonError('送货单不存在', 404);
            if ($old['status'] === 'void') jsonError('这张送货单已作废，不能再改');
            $orderId = (int) $old['order_id'];
            $customerId = (int) $old['customer_id'];
        } else {
            $o = _dnLoadOrder($pdo, (int) ($input['order_id'] ?? 0));
            $orderId = (int) $o['id'];
            $customerId = (int) $o['customer_id'];
        }
        $GLOBALS['XX_REQ_BRANCH'] = branchOfEntity($pdo, 'customer', $customerId) ?: BRANCH_HQ;
        if ($no === '') $no = _dnNextNo($pdo, $date);
        if (mb_strlen($no) > 40) jsonError('单号太长');
        $st = $pdo->prepare("SELECT id FROM delivery_notes WHERE no = ? AND id != ?");
        $st->execute([$no, $id]);
        if ($st->fetchColumn()) jsonError("单号 {$no} 已经用过了，请换一个");

        $vals = [
            $no, $customerName,
            trim((string) ($input['address'] ?? '')),
            trim((string) ($input['receiver_name'] ?? '')),
            trim((string) ($input['receiver_phone'] ?? '')),
            trim((string) ($input['note'] ?? '')),
            $date,
            json_encode($items, JSON_UNESCAPED_UNICODE),
        ];
        if ($id) {
            $pdo->prepare("UPDATE delivery_notes SET no=?, customer_name=?, address=?, receiver_name=?, receiver_phone=?, note=?, date=?, items=?,
                updated_by=?, updated_at=datetime('now','localtime') WHERE id=?")->execute([...$vals, $uid, $id]);
            opLog($pdo, 'delivery_note', $id, 'update', $no, $uid);
        } else {
            $pdo->prepare("INSERT INTO delivery_notes (no, customer_name, address, receiver_name, receiver_phone, note, date, items,
                order_id, customer_id, created_by, created_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([...$vals, $orderId, $customerId, $uid, $uname]);
            $id = (int) $pdo->lastInsertId();
            opLog($pdo, 'delivery_note', $id, 'create', $no, $uid);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // 两个人同时用了同一个单号：唯一索引兜底
        if (stripos($e->getMessage(), 'UNIQUE') !== false) jsonError("单号 {$no} 已经用过了，请换一个");
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    jsonOk(['id' => $id, 'no' => $no]);
}

function handle_listDeliveryNotes(PDO $pdo, array $input, array $user): void
{
    $oid = (int) ($input['order_id'] ?? 0);
    if (!$oid) jsonError('参数缺失');
    $st = $pdo->prepare("SELECT * FROM delivery_notes WHERE order_id = ? ORDER BY id DESC");
    $st->execute([$oid]);
    jsonOk(['items' => array_map('_dnRow', $st->fetchAll())]);
}

function handle_getDeliveryNote(PDO $pdo, array $input, array $user): void
{
    $st = $pdo->prepare("SELECT d.*, o.no AS order_no FROM delivery_notes d LEFT JOIN orders o ON o.id = d.order_id WHERE d.id = ?");
    $st->execute([(int) ($input['id'] ?? 0)]);
    $r = $st->fetch();
    if (!$r) jsonError('送货单不存在', 404);
    jsonOk(['data' => _dnRow($r)]);
}

/** 作废：记录留着（单号不回收），列表里划掉 */
function handle_voidDeliveryNote(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $st = $pdo->prepare("SELECT no, status FROM delivery_notes WHERE id = ?");
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) jsonError('送货单不存在', 404);
    if ($r['status'] === 'void') jsonError('已经是作废状态了');
    $pdo->prepare("UPDATE delivery_notes SET status='void', updated_by=?, updated_at=datetime('now','localtime') WHERE id=?")
        ->execute([(int) $user['id'], $id]);
    opLog($pdo, 'delivery_note', $id, 'void', (string) $r['no'], (int) $user['id']);
    jsonOk();
}
