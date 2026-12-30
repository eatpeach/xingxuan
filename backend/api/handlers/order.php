<?php
require_once __DIR__ . '/../../includes/costing.php';   // 成本毛利核算 + 客户版视图（20261217）
/**
 * 订单履约：成交后的合同/付款/发票/返佣全流程
 */

function _nextOrderNo(PDO $pdo): string
{
    // 分公司前缀（20261203）：总部 SO…，三宝垄 SMSO…，各排各的流水
    $head = branchNoPrefix($pdo) . 'SO';
    $datePart = date('Ymd');
    $like = $head . $datePart . '%';
    $st = $pdo->prepare("SELECT no FROM orders WHERE no LIKE ? ORDER BY no DESC LIMIT 1");
    $st->execute([$like]);
    $last = (string) $st->fetchColumn();
    $seq = $last ? (int) substr($last, strlen($head . $datePart)) + 1 : 1;
    return $head . $datePart . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
}

// ============ 成交状态 ============

function handle_setDealStatus(PDO $pdo, array $input, array $user): void
{
    $qid = (int) ($input['quote_id'] ?? 0);
    $status = (string) ($input['status'] ?? '');
    if (!$qid || !in_array($status, ['won', 'lost', 'pending'], true)) jsonError('参数错误');

    $st = $pdo->prepare("SELECT * FROM customer_quotes WHERE id = ?");
    $st->execute([$qid]);
    $q = $st->fetch();
    if (!$q) jsonError('报价单不存在', 404);

    $now = date('Y-m-d H:i:s');
    if ($status === 'won') {
        // 开单时确认付款方式 / 收款账户 / PPN（20261112）：没带就沿用报价单上的
        if (array_key_exists('payment_channel', $input)) {
            $ch = normPaymentChannel($input['payment_channel'], (string) ($q['currency'] ?? 'IDR'));
            $acc = $ch === 'factory' ? null : ((int) ($input['payment_account_id'] ?? 0) ?: null);
            $pdo->prepare("UPDATE customer_quotes SET payment_channel = ?, payment_account_id = ? WHERE id = ?")->execute([$ch, $acc, $qid]);
            if (!empty($q['inquiry_id'])) {
                $pdo->prepare("UPDATE inquiries SET payment_channel = ?, payment_account_id = ? WHERE id = ?")
                    ->execute([$ch, $acc, (int) $q['inquiry_id']]);
            }
        }
        if (array_key_exists('tax_rate', $input)) {
            $tr = (float) $input['tax_rate'] > 0 ? 0.11 : 0.0;
            $pdo->prepare("UPDATE customer_quotes SET tax_included = 0, tax_rate = ? WHERE id = ?")->execute([$tr, $qid]);
            if (!empty($q['inquiry_id'])) {
                $pdo->prepare("UPDATE inquiries SET tax_included = 0, tax_rate = ? WHERE id = ?")->execute([$tr, (int) $q['inquiry_id']]);
            }
        }
        $pdo->prepare("UPDATE customer_quotes SET deal_status='won', won_at=?, lost_at=NULL, lost_reason='' WHERE id=?")
            ->execute([$now, $qid]);
        // 幂等：已有 order 就返回旧的
        $st = $pdo->prepare("SELECT * FROM orders WHERE quote_id = ? LIMIT 1");
        $st->execute([$qid]);
        $existing = $st->fetch();
        if ($existing) {
            jsonOk(['order_id' => (int) $existing['id'], 'order_no' => $existing['no'], 'already' => true]);
            return;
        }
        $no = _nextOrderNo($pdo);
        // 供应商从报价明细反查（可能多家），写进 supplier_name 做摘要 + 列表筛选用；
        // 精确的「哪几行归哪家、各多少钱」由 getOrder 里的 suppliers 拆分实时给出
        $bd = _quoteSupplierBreakdown($pdo, $qid);
        $supplierText = _supplierSummaryText($bd);
        $pdo->prepare("INSERT INTO orders (no, quote_id, customer_id, status, total_amount, currency, supplier_name, created_by)
            VALUES (?, ?, ?, 'pending_contract', ?, ?, ?, ?)")
            ->execute([$no, $qid, (int) $q['customer_id'], (float) $q['total'], (string) ($q['currency'] ?: 'IDR'), $supplierText, (int) $user['id']]);
        $oid = (int) $pdo->lastInsertId();
        // 开单 ≠ 成交（20261112）：商机进「待付款（未成交）」，跟单在商机管理里确认到账后才变「已成交」
        if (!empty($q['inquiry_id'])) {
            _setInquiryStatus($pdo, (int) $q['inquiry_id'], 'pending_payment', (int) $user['id']);
        }
        opLog($pdo, 'order', $oid, 'create_from_quote', $no, (int) $user['id']);
        jsonOk(['order_id' => $oid, 'order_no' => $no]);
    } elseif ($status === 'lost') {
        $reason = trim((string) ($input['reason'] ?? ''));
        $pdo->prepare("UPDATE customer_quotes SET deal_status='lost', lost_at=?, lost_reason=?, won_at=NULL WHERE id=?")
            ->execute([$now, $reason, $qid]);
        opLog($pdo, 'customer_quote', $qid, 'mark_lost', $reason, (int) $user['id']);
        jsonOk();
    } else {
        $pdo->prepare("UPDATE customer_quotes SET deal_status='pending', won_at=NULL, lost_at=NULL, lost_reason='' WHERE id=?")
            ->execute([$qid]);
        jsonOk();
    }
}

// ============ 订单 ============

function handle_listOrders(PDO $pdo, array $input, array $user): void
{
    $where = '1=1' . branchCustSql('o.customer_id', $user);   // 分公司隔离（20261203）
    $params = [];
    if (!empty($input['status'])) {
        $where .= " AND o.status = ?";
        $params[] = $input['status'];
    }
    if (!empty($input['keyword'])) {
        $kw = '%' . trim($input['keyword']) . '%';
        $where .= " AND (o.no LIKE ? OR c.name LIKE ? OR c.short_name LIKE ? OR c.code LIKE ? OR o.supplier_name LIKE ? OR o.contract_no LIKE ?)";
        for ($i = 0; $i < 6; $i++) $params[] = $kw;
    }
    if (!empty($input['supplier_name'])) {
        $where .= " AND o.supplier_name = ?";
        $params[] = (string) $input['supplier_name'];
    }
    /* 20261006：销售走全流程，订单全部可见；默认只看自己的（mine=1）。
     * 财务管理那几张表【没有】跟着放开 —— 那是全公司的钱。 */
    $uid = (int) ($user['id'] ?? 0);
    if (!empty($input['mine'])) {
        $where .= " AND o.customer_id IN (SELECT id FROM customers WHERE owner_id = ?)";
        $params[] = $uid;
    }
    // 按商机筛：订单 → 报价 → 商机（两跳）。countSql 原本不 JOIN customer_quotes，
    // 用到别名 q 时必须补上，否则计数 SQL 报「no such column: q.inquiry_id」
    $countJoinQuote = '';
    if (!empty($input['inquiry_id'])) {
        $where .= " AND q.inquiry_id = ?";
        $params[] = (int) $input['inquiry_id'];
        $countJoinQuote = ' LEFT JOIN customer_quotes q ON q.id = o.quote_id';
    }
    $page = pageInt($input['page'] ?? 1, 1);
    $size = pageInt($input['page_size'] ?? 20, 20, 1, 200);
    $sql = "SELECT o.*, c.name AS customer_name, c.short_name AS customer_short_name, c.code AS customer_code,
                   q.no AS quote_no, q.invoice_no, q.paid_at AS invoice_paid_at, q.tax_rate, q.tax_included, q.price_incl_tax,
                   COALESCE(q.invoice_pph_amount, 0) AS pph_withheld,
                   (SELECT COUNT(*) FROM contracts WHERE order_id = o.id) AS contracts_count,
                   (SELECT COUNT(*) FROM contracts WHERE order_id = o.id AND status='signed') AS contracts_signed,
                   -- 只有财务确认到账的才算已收，再减掉已退款；待确认的单独给一列，前端好提示
                   (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE order_id = o.id AND status = 'confirmed')
                     - (SELECT COALESCE(SUM(amount), 0) FROM refunds WHERE order_id = o.id AND status = 'done') AS paid_sum,
                   (SELECT COALESCE(SUM(amount), 0) FROM refunds WHERE order_id = o.id AND status = 'done') AS refunded_sum,
                   (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE order_id = o.id AND status = 'pending') AS pending_sum,
                   (SELECT COUNT(*) FROM payments WHERE order_id = o.id) AS payments_count,
                   (SELECT COUNT(*) FROM commissions WHERE order_id = o.id) AS commissions_count,
                   (SELECT COUNT(*) FROM commissions WHERE order_id = o.id AND status='paid') AS commissions_paid
            FROM orders o
            LEFT JOIN customers c ON c.id = o.customer_id
            LEFT JOIN customer_quotes q ON q.id = o.quote_id
            WHERE {$where} ORDER BY o.id DESC";
    $countSql = "SELECT COUNT(*) FROM orders o LEFT JOIN customers c ON c.id = o.customer_id{$countJoinQuote} WHERE {$where}";
    $ret = paginate($pdo, $sql, $params, $page, $size, $countSql);
    // 商机详情里按商机查订单时，顺带给出「客户直付工厂」的应收返佣（列表页不算，免得每行多查）
    if (!empty($input['inquiry_id'])) {
        foreach ($ret['items'] as &$o) $o['factory_rebate'] = factoryRebateInfo($pdo, $o);
        unset($o);
    }
    // 客户总共要付的（含 PPN）和应收，列表上的收款进度按它算
    foreach ($ret['items'] as &$o) {
        $o['gross_total'] = _orderGrossOf((float) $o['total_amount'], $o['tax_rate'] ?? 0, $o['tax_included'] ?? 0, (string) $o['currency']);
        $o['payable_total'] = $o['gross_total'] - (float) ($o['pph_withheld'] ?? 0);
    }
    unset($o);
    // 整单毛利（20261217）：订单的明细就是报价单的明细，按报价单一次算完。没填全成本的单 profit_total / margin_pct 是 null
    $costing = quoteCostingSummaries($pdo, array_column($ret['items'], 'quote_id'));
    foreach ($ret['items'] as &$o) $o['costing'] = $costing[(int) $o['quote_id']] ?? null;
    unset($o);
    jsonOk($ret);
}

/** 返回所有出现过的供应商名 + 各自订单数 + 金额合计，给前端筛选用 */
function handle_bulkDeleteOrders(PDO $pdo, array $input, array $user): void
{
    $ids = array_values(array_filter(array_map('intval', $input['ids'] ?? [])));
    if (empty($ids)) jsonError('请选择订单');
    $ph = implode(',', array_fill(0, count($ids), '?'));
    // 找出关联的 quote_id 和 inquiry_id，级联清理（FK cascade 应该够，但保险起见）
    $st = $pdo->prepare("SELECT id, quote_id FROM orders WHERE id IN ({$ph})");
    $st->execute($ids);
    $rows = $st->fetchAll();
    $qIds = array_column($rows, 'quote_id');

    $pdo->prepare("DELETE FROM orders WHERE id IN ({$ph})")->execute($ids);
    // 同时清理对应报价单（避免孤儿）
    if (!empty($qIds)) {
        $qph = implode(',', array_fill(0, count($qIds), '?'));
        $pdo->prepare("DELETE FROM customer_quotes WHERE id IN ({$qph})")->execute($qIds);
    }
    opLog($pdo, 'order', null, 'bulk_delete', count($ids) . ' 单', (int) $user['id']);
    jsonOk(['affected' => count($ids)]);
}

function handle_bulkUpdateOrderSupplier(PDO $pdo, array $input, array $user): void
{
    $ids = array_values(array_filter(array_map('intval', $input['ids'] ?? [])));
    if (empty($ids)) jsonError('请选择订单');
    $supplier = trim((string) ($input['supplier_name'] ?? ''));
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $params = array_merge([$supplier], $ids);
    $pdo->prepare("UPDATE orders SET supplier_name = ?, updated_at = datetime('now','localtime') WHERE id IN ({$ph})")
        ->execute($params);
    opLog($pdo, 'order', null, 'bulk_update_supplier', "{$supplier} → " . count($ids) . ' 单', (int) $user['id']);
    jsonOk(['affected' => count($ids)]);
}

function handle_listOrderSuppliers(PDO $pdo): void
{
    $rows = $pdo->query("SELECT supplier_name, COUNT(*) AS cnt, COALESCE(SUM(total_amount),0) AS total
        FROM orders
        WHERE supplier_name != ''" . branchCustSql('customer_id') . "
        GROUP BY supplier_name
        ORDER BY cnt DESC")->fetchAll();
    jsonOk(['items' => $rows]);
}

function _loadOrder(PDO $pdo, int $id): array
{
    $st = $pdo->prepare("SELECT o.*, c.name AS customer_name, c.short_name AS customer_short_name,
                                c.code AS customer_code, c.company AS customer_company, c.phone AS customer_phone,
                                q.no AS quote_no, q.status AS quote_status, q.invoice_no, q.invoice_due_at, q.paid_at AS quote_paid_at,
                                q.tax_rate, q.tax_included, q.price_incl_tax, q.total AS quote_total, q.invoice_amount, COALESCE(q.invoice_pph_amount, 0) AS pph_withheld,
                                s.name AS salesperson_name
                         FROM orders o
                         LEFT JOIN customers c ON c.id = o.customer_id
                         LEFT JOIN customer_quotes q ON q.id = o.quote_id
                         LEFT JOIN salespersons s ON s.id = o.salesperson_id
                         WHERE o.id = ?");
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) jsonError('订单不存在', 404);
    // 客户总共要付的（含 PPN）；应收 = 它 − 客户代扣的 PPh
    $row['gross_total'] = _orderGrossOf((float) $row['total_amount'], $row['tax_rate'] ?? 0, $row['tax_included'] ?? 0, (string) $row['currency']);
    $row['payable_total'] = $row['gross_total'] - (float) ($row['pph_withheld'] ?? 0);
    return $row;
}

function handle_getOrder(PDO $pdo, array $input, array $user): void
{
    $oid = (int) ($input['id'] ?? 0);
    $order = _loadOrder($pdo, $oid);
    // 20261006：销售走全流程，订单详情不再按归属拦
    // 多供应商拆分（实时按报价明细算，报价改了这里跟着变）
    $supplierBreakdown = !empty($order['quote_id'])
        ? _quoteSupplierBreakdown($pdo, (int) $order['quote_id'])
        : [];
    // 子记录
    $st = $pdo->prepare("SELECT * FROM contracts WHERE order_id = ? ORDER BY id DESC");
    $st->execute([$oid]);
    $contracts = $st->fetchAll();
    $st = $pdo->prepare("SELECT * FROM payments WHERE order_id = ? ORDER BY id ASC");
    $st->execute([$oid]);
    $payments = $st->fetchAll();
    $st = $pdo->prepare("SELECT * FROM commissions WHERE order_id = ? ORDER BY id ASC");
    $st->execute([$oid]);
    $commissions = $st->fetchAll();
    $st = $pdo->prepare("SELECT * FROM refunds WHERE order_id = ? ORDER BY id DESC");
    $st->execute([$oid]);
    $refunds = $st->fetchAll();
    // 只有财务确认到账的才算已收，再减掉已退款；待确认的单列，前端提示「另有 X 待确认」
    $isConfirmed = fn($p) => ($p['status'] ?? 'confirmed') === 'confirmed';
    $confirmedSum = array_sum(array_map(fn($p) => (float) $p['amount'], array_filter($payments, $isConfirmed)));
    $pendingSum = array_sum(array_map(fn($p) => (float) $p['amount'], array_filter($payments, fn($p) => !$isConfirmed($p))));
    $refundedSum = array_sum(array_map(fn($r) => (float) $r['amount'], array_filter($refunds, fn($r) => $r['status'] === 'done')));
    jsonOk([
        'suppliers' => $supplierBreakdown,
        'supplier_count' => count(array_filter($supplierBreakdown, fn ($g) => $g['supplier_id'] !== null)),
        // 整单的报价合计 / 成本合计 / 毛利额 / 毛利率（实时按报价明细算，改数量、改价、增删明细后跟着变）
        'costing' => !empty($order['quote_id']) ? quoteCosting($pdo, (int) $order['quote_id']) : null,
        'order' => $order,
        'contracts' => $contracts,
        'payments' => $payments,
        'commissions' => $commissions,
        'refunds' => $refunds,
        'paid_sum' => $confirmedSum - $refundedSum,
        'pending_sum' => $pendingSum,
        'refunded_sum' => $refundedSum,
    ]);
}

function handle_updateOrder(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('参数缺失');
    _requireOrderAccess($pdo, $user, $id);
    $fields = ['status', 'salesperson_id', 'channel_partner_id', 'commission_rule_json', 'remark', 'supplier_name', 'contract_no'];
    $sets = [];
    $params = [];
    foreach ($fields as $f) {
        if (array_key_exists($f, $input)) {
            $sets[] = "{$f} = ?";
            $params[] = $input[$f];
        }
    }
    if (empty($sets)) jsonError('无字段更新');
    $sets[] = "updated_at = datetime('now','localtime')";
    $params[] = $id;
    $pdo->prepare("UPDATE orders SET " . implode(',', $sets) . " WHERE id = ?")->execute($params);
    opLog($pdo, 'order', $id, 'update', '', (int) $user['id']);
    jsonOk();
}

// ============ 合同 ============

function _defaultContractClauses(array $order, PDO $pdo): array
{
    $sym = $order['currency'] === 'CNY' ? '¥' : 'Rp';
    $amt = $sym . ' ' . number_format((float) $order['total_amount']);
    $companyName = getSetting($pdo, 'company_name', '星选建材');
    $bankName = getSetting($pdo, 'bank_name', 'BCA');
    $bankNo = getSetting($pdo, 'bank_account_no', '');
    $bankHolder = getSetting($pdo, 'bank_account_name', '');
    $today = date('Y-m-d');
    $contractNo = (string) $order['no'];
    // 买方写公司抬头（有的话），不写「徐总」这种称呼
    $customer = (string) (($order['customer_company'] ?? '') ?: $order['customer_name']);
    $quoteNo = (string) ($order['quote_no'] ?? '');

    // 金额和收款账户以这张单的报价单为准（20261120）：
    //  - PPN 是价外加的，订单金额不含 PPN。原来写「已包含税费」，加 PPN 的单合同金额会比发票少 11%
    //  - 收款账户用开单时选定的那个，不是系统设置里的旧账户；客户直付工厂的单不印我方账号
    $st = $pdo->prepare("SELECT * FROM customer_quotes WHERE id = ?");
    $st->execute([(int) ($order['quote_id'] ?? 0)]);
    $q = $st->fetch() ?: [];
    // 卖方抬头和打印页一致：这张单选了开票主体就用开票主体
    if (trim((string) ($q['invoice_entity_name'] ?? '')) !== '') $companyName = trim((string) $q['invoice_entity_name']);
    $money = fn (float $n) => $sym . ' ' . number_format($n, $order['currency'] === 'CNY' ? 2 : 0);
    $net = (float) $order['total_amount'];
    $taxRate = (float) ($q['tax_rate'] ?? 0);
    if ($taxRate > 0 && empty($q['tax_included'])) {
        $pct = rtrim(rtrim(number_format($taxRate * 100, 2), '0'), '.');
        if (priceInclOn($q)) {
            // 按含税价报的单（20261230）：先写客户认得的含税总额，再写其中多少是税
            $grand = _orderGrossOf($net, $taxRate, 0, (string) $order['currency']);
            $taxPart = $grand - round($net, $order['currency'] === 'CNY' ? 2 : 0);
            $amtCn = "本合同总金额（含 PPN {$pct}%）为 " . $money($grand) . "，其中不含 PPN 的货款 " . $money($net) . "，PPN " . $money($taxPart) . "。";
            $amtId = "Total nilai kontrak (termasuk PPN {$pct}%) adalah " . $money($grand) . ", terdiri dari nilai barang belum termasuk PPN " . $money($net) . " dan PPN " . $money($taxPart) . ".";
        } else {
            $taxAmt = round($net * $taxRate, 2);
            $amtCn = "货款 " . $money($net) . "（不含 PPN），PPN {$pct}% " . $money($taxAmt) . "，本合同总金额（含 PPN）为 " . $money($net + $taxAmt) . "。";
            $amtId = "Nilai barang " . $money($net) . " (belum termasuk PPN), PPN {$pct}% " . $money($taxAmt) . ", sehingga total nilai kontrak (termasuk PPN) adalah " . $money($net + $taxAmt) . ".";
        }
    } else {
        $amtCn = "本合同总金额为 {$amt}" . ($taxRate > 0 ? '，已包含 PPN。' : '，不涉及 PPN。');
        $amtId = "Total nilai kontrak ini adalah {$amt}" . ($taxRate > 0 ? ', sudah termasuk PPN.' : ', tidak dikenakan PPN.');
    }
    $channel = (string) ($q['payment_channel'] ?? '');
    if ($channel === 'factory') {
        $payCn = "3. 货款由乙方直接支付给供货工厂，收款账户以工厂提供的为准；";
        $payId = "3. Pembayaran dilakukan langsung oleh Pihak Kedua kepada pabrik pemasok, ke rekening yang diberikan pabrik;";
    } else {
        $acc = null;
        $accId = (int) ($q['payment_account_id'] ?? 0) ?: (int) ($q['invoice_account_id'] ?? 0);
        if ($accId) {
            $st = $pdo->prepare("SELECT bank_name, account_number, account_name FROM payment_accounts WHERE id = ?");
            $st->execute([$accId]);
            $acc = $st->fetch() ?: null;
        }
        if ($acc) { $bankName = $acc['bank_name']; $bankNo = $acc['account_number']; $bankHolder = $acc['account_name']; }
        $payCn = "3. 收款账户：{$bankName} / {$bankNo} / {$bankHolder}；";
        $payId = "3. Rekening Penerima: {$bankName} / {$bankNo} / {$bankHolder};";
    }

    return [
        [
            'title_cn' => '合同信息',
            'body_cn' => "合同编号：{$contractNo}\n签订日期：{$today}\n关联报价单：{$quoteNo}",
            'title_id' => 'Informasi Kontrak',
            'body_id' => "Nomor Kontrak: {$contractNo}\nTanggal: {$today}\nQuotation Terkait: {$quoteNo}",
        ],
        [
            'title_cn' => '一、合同双方',
            'body_cn' => "甲方（卖方）：{$companyName}\n乙方（买方）：{$customer}",
            'title_id' => 'I. Para Pihak',
            'body_id' => "Pihak Pertama (Penjual): {$companyName}\nPihak Kedua (Pembeli): {$customer}",
        ],
        [
            'title_cn' => '二、合同标的',
            'body_cn' => "本合同标的为甲方提供给乙方的建材商品，具体品名、规格、数量、单价见所附报价单 {$quoteNo}，作为本合同不可分割的一部分。",
            'title_id' => 'II. Objek Kontrak',
            'body_id' => "Objek kontrak adalah bahan bangunan yang disediakan oleh Pihak Pertama kepada Pihak Kedua. Detail produk, spesifikasi, jumlah dan harga satuan tercantum pada Quotation {$quoteNo} terlampir, yang merupakan bagian tidak terpisahkan dari kontrak ini.",
        ],
        [
            'title_cn' => '三、合同总金额',
            'body_cn' => "{$amtCn}\n如最终交付数量与报价单不符，按实际交付数量结算。",
            'title_id' => 'III. Total Nilai Kontrak',
            'body_id' => "{$amtId}\nApabila jumlah barang yang diserahkan berbeda dengan Quotation, penyelesaian dilakukan berdasarkan jumlah aktual yang diserahkan.",
        ],
        [
            'title_cn' => '四、付款方式',
            'body_cn' => "1. 乙方应在合同签订后 3 个工作日内支付定金（合同金额的 50%）；\n2. 余款于发货前一次性付清，或按双方书面约定的分期方式支付；\n{$payCn}\n4. 转账时须备注合同编号 {$contractNo}，款项到达甲方账户即视为有效付款。",
            'title_id' => 'IV. Metode Pembayaran',
            'body_id' => "1. Pihak Kedua wajib membayar uang muka (50% dari nilai kontrak) dalam 3 hari kerja setelah penandatanganan kontrak;\n2. Sisa pembayaran dilunasi sebelum pengiriman, atau dibayar secara mengangsur sesuai kesepakatan tertulis kedua belah pihak;\n{$payId}\n4. Pada saat transfer wajib mencantumkan nomor kontrak {$contractNo}. Pembayaran dianggap sah setelah dana masuk ke rekening Pihak Pertama.",
        ],
        [
            'title_cn' => '五、交货方式与时间',
            'body_cn' => "1. 交货方式：工厂自提（默认）/ 由甲方代为安排物流；\n2. 交货时间：在乙方支付定金且确认订单后 7-15 个工作日内备货完毕，具体以双方书面确认为准；\n3. 交货地点：双方另行书面约定。",
            'title_id' => 'V. Metode dan Waktu Pengiriman',
            'body_id' => "1. Metode pengiriman: Diambil sendiri di pabrik (default) atau diatur oleh Pihak Pertama;\n2. Waktu pengiriman: 7-15 hari kerja setelah pembayaran uang muka dan konfirmasi pesanan, dengan konfirmasi tertulis kedua belah pihak;\n3. Tempat penyerahan: ditentukan secara terpisah secara tertulis oleh kedua belah pihak.",
        ],
        [
            'title_cn' => '六、验收与质量标准',
            'body_cn' => "1. 商品按中国国家相关行业标准生产与检验；\n2. 乙方应在收货当日完成验收，对数量、外观、规格的异议应于当日以书面方式提出，逾期视为验收合格；\n3. 隐蔽质量问题：自交货之日起 30 日内提出。",
            'title_id' => 'VI. Pemeriksaan dan Standar Mutu',
            'body_id' => "1. Barang diproduksi dan diuji sesuai standar industri nasional Tiongkok yang berlaku;\n2. Pihak Kedua wajib menyelesaikan pemeriksaan pada hari penerimaan barang. Keberatan terkait jumlah, tampilan dan spesifikasi harus diajukan secara tertulis pada hari yang sama. Jika lewat dari waktu tersebut, dianggap lulus pemeriksaan;\n3. Cacat tersembunyi: diajukan dalam waktu 30 hari sejak tanggal penyerahan barang.",
        ],
        [
            'title_cn' => '七、违约责任',
            'body_cn' => "1. 乙方逾期付款的，每逾期一日按未付款金额的 0.05% 支付违约金；\n2. 甲方逾期交货的，每逾期一日按已收款金额的 0.05% 支付违约金；\n3. 因不可抗力造成的延误，双方互不追究违约责任。",
            'title_id' => 'VII. Tanggung Jawab Wanprestasi',
            'body_id' => "1. Apabila Pihak Kedua terlambat membayar, denda 0,05% per hari dari jumlah yang belum dibayar;\n2. Apabila Pihak Pertama terlambat mengirim, denda 0,05% per hari dari jumlah yang telah diterima;\n3. Keterlambatan akibat force majeure tidak menimbulkan tanggung jawab wanprestasi bagi kedua belah pihak.",
        ],
        [
            'title_cn' => '八、不可抗力',
            'body_cn' => "因自然灾害、战争、政府行为、流行病等不可抗力事件导致一方无法履行合同的，应及时通知对方并提供有效证明，双方协商处理，互不承担违约责任。",
            'title_id' => 'VIII. Force Majeure',
            'body_id' => "Apabila pelaksanaan kontrak terhambat oleh peristiwa force majeure seperti bencana alam, perang, tindakan pemerintah, wabah penyakit dan sebagainya, pihak yang terdampak wajib segera memberitahukan pihak lain dengan bukti yang sah. Kedua belah pihak akan bermusyawarah dan tidak saling menuntut wanprestasi.",
        ],
        [
            'title_cn' => '九、保密条款',
            'body_cn' => "双方对履行本合同过程中获知的商业秘密负有保密义务，未经对方书面同意不得向第三方披露，本条款在合同终止后仍然有效。",
            'title_id' => 'IX. Kerahasiaan',
            'body_id' => "Kedua belah pihak wajib menjaga kerahasiaan informasi bisnis yang diperoleh selama pelaksanaan kontrak, tidak boleh diungkapkan kepada pihak ketiga tanpa persetujuan tertulis pihak lain. Klausul ini tetap berlaku setelah kontrak berakhir.",
        ],
        [
            'title_cn' => '十、争议解决',
            'body_cn' => "因本合同引起的任何争议，双方应首先通过友好协商解决；协商不成的，提交印尼当地有管辖权的仲裁机构裁决，仲裁结果对双方均具有约束力。",
            'title_id' => 'X. Penyelesaian Sengketa',
            'body_id' => "Setiap sengketa yang timbul dari kontrak ini diselesaikan terlebih dahulu melalui musyawarah. Apabila musyawarah tidak berhasil, sengketa diajukan ke lembaga arbitrase yang berwenang di Indonesia dan putusan arbitrase bersifat mengikat para pihak.",
        ],
        [
            'title_cn' => '十一、合同变更',
            'body_cn' => "本合同的任何修改、补充须由双方书面签署，口头约定不具法律效力。",
            'title_id' => 'XI. Perubahan Kontrak',
            'body_id' => "Setiap perubahan atau tambahan terhadap kontrak ini harus dibuat secara tertulis dan ditandatangani oleh kedua belah pihak. Kesepakatan lisan tidak memiliki kekuatan hukum.",
        ],
        [
            'title_cn' => '十二、合同生效',
            'body_cn' => "本合同自双方签字盖章之日起生效，一式两份，双方各执一份，具有同等法律效力。本合同中文与印尼文具有同等效力，如有歧义以中文为准。",
            'title_id' => 'XII. Pemberlakuan Kontrak',
            'body_id' => "Kontrak ini berlaku sejak ditandatangani dan distempel oleh kedua belah pihak, dibuat dalam dua rangkap, masing-masing pihak menyimpan satu rangkap, dan memiliki kekuatan hukum yang sama. Versi Bahasa Mandarin dan Indonesia memiliki kekuatan yang sama; apabila terjadi perbedaan penafsiran, versi Bahasa Mandarin yang berlaku.",
        ],
    ];
}

function handle_createContract(PDO $pdo, array $input, array $user): void
{
    $oid = (int) ($input['order_id'] ?? 0);
    if (!$oid) jsonError('参数缺失');
    _requireOrderAccess($pdo, $user, $oid);
    $order = _loadOrder($pdo, $oid);
    $clauses = isset($input['clauses']) && is_array($input['clauses'])
        ? $input['clauses']
        : _defaultContractClauses($order, $pdo);
    $clausesJson = json_encode($clauses, JSON_UNESCAPED_UNICODE);

    $st = $pdo->prepare("SELECT MAX(version) FROM contracts WHERE order_id = ?");
    $st->execute([$oid]);
    $version = ((int) $st->fetchColumn()) + 1;
    $pdo->prepare("INSERT INTO contracts (order_id, version, clauses_json, status)
        VALUES (?, ?, ?, 'pending')")
        ->execute([$oid, $version, $clausesJson]);
    $cid = (int) $pdo->lastInsertId();
    opLog($pdo, 'contract', $cid, 'create', 'v' . $version, (int) $user['id']);
    jsonOk(['id' => $cid, 'version' => $version]);
}

/** 合同打印页用：合同条款 + 订单 + 报价单（货品清单、税、开票主体） */
function handle_getContract(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM contracts WHERE id = ?");
    $st->execute([$id]);
    $c = $st->fetch();
    if (!$c) jsonError('合同不存在', 404);
    _requireOrderAccess($pdo, $user, (int) $c['order_id']);
    // 这个接口只给合同打印页用，合同是给客户的：订单、报价单都走客户版，成本 / 毛利 / 供应商 / 返佣在这里就去掉（20261217）
    $order = orderCustomerView(_loadOrder($pdo, (int) $c['order_id']));
    $quote = quoteCustomerView(_loadCustomerQuote($pdo, (int) $order['quote_id']));
    $c['clauses'] = json_decode((string) $c['clauses_json'], true) ?: [];
    jsonOk(['data' => ['contract' => $c, 'order' => $order, 'quote' => $quote]]);
}

function handle_updateContract(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('参数缺失');
    $sets = [];
    $params = [];
    if (isset($input['clauses']) && is_array($input['clauses'])) {
        $sets[] = "clauses_json = ?";
        $params[] = json_encode($input['clauses'], JSON_UNESCAPED_UNICODE);
    }
    foreach (['status', 'signed_pdf_path'] as $f) {
        if (array_key_exists($f, $input)) {
            $sets[] = "{$f} = ?";
            $params[] = $input[$f];
        }
    }
    if (!empty($input['status']) && $input['status'] === 'signed') {
        $sets[] = "signed_at = datetime('now','localtime')";
    }
    if (empty($sets)) jsonError('无字段更新');
    $sets[] = "updated_at = datetime('now','localtime')";
    $params[] = $id;
    $pdo->prepare("UPDATE contracts SET " . implode(',', $sets) . " WHERE id = ?")->execute($params);
    opLog($pdo, 'contract', $id, 'update', '', (int) $user['id']);
    jsonOk();
}

function handle_deleteContract(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $pdo->prepare("DELETE FROM contracts WHERE id = ?")->execute([$id]);
    opLog($pdo, 'contract', $id, 'delete', '', (int) $user['id']);
    jsonOk();
}

// ============ 付款 ============

/* ===== 无合同成交（20260825）=====
 *
 * 老板的真实流程：很多客户报完价直接打款，根本不签合同 ——
 * 只要收到付款凭证就算成交、流程走完。
 * 系统原来硬性要求「先签合同」，这类单永远停在「待签合同」，
 * 订单详情里全是走不完的待办，看着像没做完，其实早就结了。
 *
 * 处理方式：不逼老板去点开关，而是自己认出来 ——
 * 「传了付款凭证 + 这单没有合同」= 无合同成交，自动切到简易流程并推进状态。
 * 认错了也能在界面上一键切回标准流程（少数确实要签合同的大单）。
 */

/**
 * 订单归属校验（20260825）
 *
 * 列表过滤只解决「看不到」，解决不了「知道 id 就能写」——
 * 销售完全可以拿别家订单的 id 去录款、传凭证、改状态。
 * 所有会改订单及其子记录（收款/退款/合同/返佣）的入口都要过这道闸。
 */
function _requireOrderAccess(PDO $pdo, array $user, int $orderId): void
{
    /* 20261006：老板改口径 —— 销售要能走全流程（自己录报价、自己生成订单、
     * 自己传凭证），所以这里对所有角色放行。
     *
     * 函数【故意保留】：录款、退款、改订单、传凭证等十来个入口都从这里过，
     * 哪天要重新按归属收口，改这一处就够，不用再把那十处翻一遍。
     */
}

/**
 * 客户总共要付多少（含 PPN）。订单金额 total_amount 是不含 PPN 的货款，PPN 价外另加（20261125）。
 * 原来「应收 / 未收 / 收满」都拿不含税货款比，加了 PPN 的单收到全款会显示多收 11%，定金比例也跟着算错。
 */
function _orderGrossOf(float $net, $taxRate, $taxIncluded, string $currency = 'IDR'): float
{
    $rate = ((float) $taxRate > 0 && empty($taxIncluded)) ? (float) $taxRate : 0.0;
    return round($net * (1 + $rate), strtoupper($currency) === 'CNY' ? 2 : 0);
}

function _orderGross(PDO $pdo, int $oid): float
{
    $st = $pdo->prepare("SELECT o.total_amount, o.currency, q.tax_rate, q.tax_included FROM orders o
        LEFT JOIN customer_quotes q ON q.id = o.quote_id WHERE o.id = ?");
    $st->execute([$oid]);
    $r = $st->fetch() ?: [];
    return _orderGrossOf((float) ($r['total_amount'] ?? 0), $r['tax_rate'] ?? 0, $r['tax_included'] ?? 0, (string) ($r['currency'] ?? 'IDR'));
}

/** 客户替我们代扣的 PPh 金额（开票时定下的快照） */
function _orderPphWithheld(PDO $pdo, int $oid): float
{
    $st = $pdo->prepare("SELECT COALESCE(q.invoice_pph_amount, 0) FROM orders o
        JOIN customer_quotes q ON q.id = o.quote_id WHERE o.id = ?");
    $st->execute([$oid]);
    return (float) $st->fetchColumn();
}

/** 这单已确认到账多少（口径与订单页 / 财务一致：只算 confirmed，再减已退款） */
function _orderPaidSum(PDO $pdo, int $oid): float
{
    $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE order_id = ? AND status = 'confirmed'");
    $st->execute([$oid]);
    $paid = (float) $st->fetchColumn();
    $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM refunds WHERE order_id = ? AND status = 'done'");
    $st->execute([$oid]);
    return $paid - (float) $st->fetchColumn();
}

/**
 * 收款有变动后重算订单状态。
 *
 * 简易流程下：收满 = 已完成，收了一部分 = 履约中。
 * 标准流程下只做「有钱进来就别再挂着待签合同」这一件事，
 * 合同/发票/返佣该怎么走还是怎么走，不越权替老板判完成。
 *
 * 只在「系统自己推进过」的状态之间流转（pending_contract / in_progress / completed），
 * 人工改成 cancelled 之类的一律不碰。
 */
function _orderAutoAdvance(PDO $pdo, int $oid, ?int $userId = null): void
{
    $st = $pdo->prepare("SELECT id, status, total_amount, flow_mode, completed_at FROM orders WHERE id = ?");
    $st->execute([$oid]);
    $o = $st->fetch();
    if (!$o) return;
    if (!in_array($o['status'], ['pending_contract', 'in_progress', 'completed'], true)) return;

    // 有没有合同
    $st = $pdo->prepare("SELECT COUNT(*) FROM contracts WHERE order_id = ?");
    $st->execute([$oid]);
    $hasContract = (int) $st->fetchColumn() > 0;

    // 有没有带凭证的收款 —— 老板说的「上传了付款凭证就算成交」
    $st = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE order_id = ? AND voucher_path != ''");
    $st->execute([$oid]);
    $hasVoucher = (int) $st->fetchColumn() > 0;

    $mode = (string) $o['flow_mode'];
    if ($mode === '' && $hasVoucher && !$hasContract) {
        $mode = 'simple';
        $pdo->prepare("UPDATE orders SET flow_mode = 'simple' WHERE id = ?")->execute([$oid]);
        opLog($pdo, 'order', $oid, 'flow_simple', '收到付款凭证且无合同，自动转为无合同成交', $userId);
    }

    // 客户代扣了 PPh 的，打过来的钱本来就少这一截 —— 收到「订单额 − PPh」就算收满。
    // 不扣掉的话，开了 PPh 的单永远差 2% 收不满，永远停在履约中、永远挂在应收里
    $total = _orderGross($pdo, $oid) - _orderPphWithheld($pdo, $oid);
    $paid = _orderPaidSum($pdo, $oid);
    $newStatus = $o['status'];

    if ($mode === 'simple') {
        if ($total > 0 && $paid + 0.005 >= $total) {
            $newStatus = 'completed';
        } elseif ($paid > 0) {
            $newStatus = 'in_progress';
        }
    } else {
        // 标准流程：只把「待签合同」推到「履约中」，完成与否仍由人点
        if ($paid > 0 && $o['status'] === 'pending_contract') $newStatus = 'in_progress';
    }

    // 退款退回去了就别继续挂着已完成
    if ($newStatus === 'completed' && $total > 0 && $paid + 0.005 < $total) {
        $newStatus = $paid > 0 ? 'in_progress' : 'pending_contract';
    }

    if ($newStatus === $o['status']) return;

    if ($newStatus === 'completed') {
        $pdo->prepare("UPDATE orders SET status = 'completed',
                completed_at = COALESCE(NULLIF(completed_at,''), datetime('now','localtime')),
                updated_at = datetime('now','localtime') WHERE id = ?")->execute([$oid]);
    } else {
        $pdo->prepare("UPDATE orders SET status = ?, completed_at = NULL,
                updated_at = datetime('now','localtime') WHERE id = ?")->execute([$newStatus, $oid]);
    }
    opLog($pdo, 'order', $oid, 'auto_status', "{$o['status']} → {$newStatus}（" . ($mode === 'simple' ? '无合同成交' : '标准流程') . "）", $userId);
}

/** 手动切换流程模式：自动认错了（或反过来）时用 */
function handle_setOrderFlowMode(PDO $pdo, array $input, array $user): void
{
    $oid = (int) ($input['id'] ?? $input['order_id'] ?? 0);
    if (!$oid) jsonError('参数缺失');
    _requireOrderAccess($pdo, $user, $oid);
    $mode = (string) ($input['flow_mode'] ?? '');
    if (!in_array($mode, ['', 'simple'], true)) jsonError('流程模式不合法');

    $pdo->prepare("UPDATE orders SET flow_mode = ?, updated_at = datetime('now','localtime') WHERE id = ?")
        ->execute([$mode, $oid]);
    opLog($pdo, 'order', $oid, 'set_flow_mode', $mode === 'simple' ? '无合同成交' : '标准流程', (int) $user['id']);
    _orderAutoAdvance($pdo, $oid, (int) $user['id']);
    jsonOk(['flow_mode' => $mode]);
}

function handle_addPayment(PDO $pdo, array $input, array $user): void
{
    $oid = (int) ($input['order_id'] ?? 0);
    $amount = (float) ($input['amount'] ?? 0);
    if (!$oid || $amount <= 0) jsonError('参数错误');
    _requireOrderAccess($pdo, $user, $oid);
    $paymentRatio = (string) ($input['payment_ratio'] ?? '');
    $accountId = (int) ($input['account_id'] ?? 0) ?: null;

    // 首款不再限制最低 50%（20261125）：定金比例由业务自己定，30% / 20% 都常见

    $pdo->prepare("INSERT INTO payments (order_id, type, amount, method, paid_at, voucher_path, remark, payment_ratio, account_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([
            $oid,
            (string) ($input['type'] ?? 'deposit'),
            $amount,
            (string) ($input['method'] ?? ''),
            $input['paid_at'] ?? date('Y-m-d H:i:s'),
            (string) ($input['voucher_path'] ?? ''),
            (string) ($input['remark'] ?? ''),
            $paymentRatio,
            $accountId,
        ]);
    $pid = (int) $pdo->lastInsertId();
    // 录款时就带了凭证、且是 admin 亲自录的：同上，直接确认，别让单子卡在待确认
    if (trim((string) ($input['voucher_path'] ?? '')) !== '' && ($user['role'] ?? '') === 'admin') {
        $pdo->prepare("UPDATE payments SET status = 'confirmed', confirmed_at = datetime('now','localtime'),
                confirmed_by = ? WHERE id = ?")->execute([(int) $user['id'], $pid]);
    }
    opLog($pdo, 'payment', $pid, 'add', (string) $amount, (int) $user['id']);
    _orderAutoAdvance($pdo, $oid, (int) $user['id']);
    // 返回 id：前端录款时选的付款凭证要拿它接着上传
    jsonOk(['id' => $pid]);
}

/**
 * 财务确认到账。销售录的收款是 pending，财务核对银行流水后才 confirmed。
 * 只有 confirmed 的收款算数——收款进度、待收尾款都按 confirmed 统计。
 */
function handle_confirmPayment(PDO $pdo, array $input, array $user): void
{
    if (!in_array($user['role'], ['admin', 'finance'], true)) jsonError('只有财务或管理员可以确认到账', 403);
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('参数错误');
    $st = $pdo->prepare("SELECT status, voucher_path FROM payments WHERE id = ?");
    $st->execute([$id]);
    $p = $st->fetch();
    if (!$p) jsonError('收款记录不存在', 404);
    if ($p['status'] === 'confirmed') jsonOk(['already' => true]);

    $pdo->prepare("UPDATE payments SET status = 'confirmed', confirmed_at = datetime('now','localtime'),
            confirmed_by = ?, confirm_remark = ? WHERE id = ?")
        ->execute([(int) $user['id'], (string) ($input['remark'] ?? ''), $id]);
    opLog($pdo, 'payment', $id, 'confirm', '', (int) $user['id']);
    // 确认到账后订单状态可能就该变了（简易流程收满即完成）
    $oq = $pdo->prepare("SELECT order_id FROM payments WHERE id = ?");
    $oq->execute([$id]);
    _orderAutoAdvance($pdo, (int) $oq->fetchColumn(), (int) $user['id']);
    jsonOk();
}

/** 撤销确认（认错款、退回重核时用），退回 pending */
function handle_unconfirmPayment(PDO $pdo, array $input, array $user): void
{
    if (!in_array($user['role'], ['admin', 'finance'], true)) jsonError('只有财务或管理员可以撤销确认', 403);
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('参数错误');
    $pdo->prepare("UPDATE payments SET status = 'pending', confirmed_at = NULL, confirmed_by = NULL,
            confirm_remark = ? WHERE id = ?")
        ->execute([(string) ($input['remark'] ?? ''), $id]);
    opLog($pdo, 'payment', $id, 'unconfirm', (string) ($input['remark'] ?? ''), (int) $user['id']);
    $oq = $pdo->prepare("SELECT order_id FROM payments WHERE id = ?");
    $oq->execute([$id]);
    _orderAutoAdvance($pdo, (int) $oq->fetchColumn(), (int) $user['id']);
    jsonOk();
}

/** 待财务确认的收款（财务的工作台） */
function handle_listPendingPayments(PDO $pdo, array $input, array $user): void
{
    $rows = $pdo->query("SELECT p.*, o.no AS order_no, o.currency, o.total_amount,
                                c.name AS customer_name, c.short_name AS customer_short_name,
                                q.invoice_no
                         FROM payments p
                         LEFT JOIN orders o ON o.id = p.order_id
                         LEFT JOIN customers c ON c.id = o.customer_id
                         LEFT JOIN customer_quotes q ON q.id = o.quote_id
                         WHERE p.status = 'pending'" . salesScopeSql($user, 'o.customer_id') . branchCustSql('o.customer_id', $user) . "
                         ORDER BY p.id DESC")->fetchAll();
    jsonOk(['items' => $rows]);
}

/**
 * 待收尾款监控：只统计已确认到账的收款，差额 > 0 的订单就是欠款。
 * 部分开票 / 只收首款的单子全在这里冒出来，不用一单单点进去看。
 */
function handle_listReceivables(PDO $pdo, array $input, array $user): void
{
    $rows = $pdo->query("SELECT o.id, o.no AS order_no, o.quote_id, o.currency, o.total_amount, o.status, o.created_at,
                                c.name AS customer_name, c.short_name AS customer_short_name,
                                q.invoice_no, q.invoice_amount, q.invoice_due_at, q.tax_rate, q.tax_included,
                                COALESCE(q.invoice_pph_amount, 0) AS pph_withheld,
                                COALESCE((SELECT SUM(amount) FROM payments
                                          WHERE order_id = o.id AND status = 'confirmed'), 0)
                                - COALESCE((SELECT SUM(amount) FROM refunds
                                          WHERE order_id = o.id AND status = 'done'), 0) AS paid_sum,
                                COALESCE((SELECT SUM(amount) FROM payments
                                          WHERE order_id = o.id AND status = 'pending'), 0) AS pending_sum,
                                COALESCE((SELECT SUM(amount) FROM refunds
                                          WHERE order_id = o.id AND status = 'done'), 0) AS refunded_sum
                         FROM orders o
                         LEFT JOIN customers c ON c.id = o.customer_id
                         LEFT JOIN customer_quotes q ON q.id = o.quote_id
                         WHERE o.status != 'cancelled'
                           -- 客户直付工厂：钱不经我们的手，不是我们的应收
                           AND COALESCE(q.payment_channel, '') != 'factory'" . salesScopeSql($user, 'o.customer_id') . branchCustSql('o.customer_id', $user) . "
                         ORDER BY o.id DESC")->fetchAll();
    $items = [];
    foreach ($rows as $r) {
        // 客户代扣的 PPh 不是欠款：那笔钱客户替我们交给税局了，拿 bukti potong 抵税
        // 应收按含 PPN 的总额算：客户欠的是货款 + PPN
        $r['gross_total'] = _orderGrossOf((float) $r['total_amount'], $r['tax_rate'], $r['tax_included'], (string) $r['currency']);
        $balance = $r['gross_total'] - (float) $r['pph_withheld'] - (float) $r['paid_sum'];
        if ($balance <= 0.005) continue;   // 已收齐的不算欠款
        $r['balance'] = $balance;
        $r['overdue'] = !empty($r['invoice_due_at']) && strtotime($r['invoice_due_at']) < time();
        $items[] = $r;
    }
    jsonOk(['items' => $items]);
}

// ============ 退款 ============

/** 退款列表。status 传 pending / done / rejected 可筛，不传给全部 */
function handle_listRefunds(PDO $pdo, array $input, array $user): void
{
    $where = '1=1';
    $params = [];
    if (!empty($input['status'])) {
        $where .= ' AND r.status = ?';
        $params[] = (string) $input['status'];
    }
    if (!empty($input['order_id'])) {
        $where .= ' AND r.order_id = ?';
        $params[] = (int) $input['order_id'];
    }
    // 销售只看自己客户的退款
    $where .= salesScopeSql($user, 'o.customer_id') . branchCustSql('o.customer_id', $user);
    $st = $pdo->prepare("SELECT r.*, o.no AS order_no, o.currency, o.total_amount,
                                c.name AS customer_name, c.short_name AS customer_short_name,
                                u.name AS created_by_name, h.name AS handled_by_name
                         FROM refunds r
                         LEFT JOIN orders o ON o.id = r.order_id
                         LEFT JOIN customers c ON c.id = o.customer_id
                         LEFT JOIN users u ON u.id = r.created_by
                         LEFT JOIN users h ON h.id = r.handled_by
                         WHERE {$where}
                         ORDER BY r.id DESC");
    $st->execute($params);
    jsonOk(['items' => $st->fetchAll()]);
}

/** 发起退款申请。不直接改账，等财务处理后才从已收里扣 */
function handle_createRefund(PDO $pdo, array $input, array $user): void
{
    $oid = (int) ($input['order_id'] ?? 0);
    $amount = (float) ($input['amount'] ?? 0);
    if (!$oid || $amount <= 0) jsonError('参数错误');
    _requireOrderAccess($pdo, $user, $oid);

    // 不许退超过实收（已确认收款 - 已退款）
    $st = $pdo->prepare("SELECT
            COALESCE((SELECT SUM(amount) FROM payments WHERE order_id = ? AND status = 'confirmed'), 0)
          - COALESCE((SELECT SUM(amount) FROM refunds WHERE order_id = ? AND status = 'done'), 0)");
    $st->execute([$oid, $oid]);
    $refundable = (float) $st->fetchColumn();
    if ($amount > $refundable + 0.005) {
        jsonError('退款金额超过该订单实收金额（可退 ' . number_format($refundable) . '）');
    }

    $pdo->prepare("INSERT INTO refunds (order_id, payment_id, amount, reason, status, created_by)
        VALUES (?, ?, ?, ?, 'pending', ?)")
        ->execute([
            $oid,
            (int) ($input['payment_id'] ?? 0) ?: null,
            $amount,
            (string) ($input['reason'] ?? ''),
            (int) $user['id'],
        ]);
    $rid = (int) $pdo->lastInsertId();
    opLog($pdo, 'refund', $rid, 'create', (string) $amount, (int) $user['id']);
    jsonOk(['id' => $rid]);
}

/** 财务处理退款：done = 已退款（从已收里扣），rejected = 驳回 */
function handle_handleRefund(PDO $pdo, array $input, array $user): void
{
    if (!in_array($user['role'], ['admin', 'finance'], true)) jsonError('只有财务或管理员可以处理退款', 403);
    $id = (int) ($input['id'] ?? 0);
    $status = (string) ($input['status'] ?? '');
    if (!$id || !in_array($status, ['done', 'rejected', 'pending'], true)) jsonError('参数错误');
    $pdo->prepare("UPDATE refunds SET status = ?, handled_by = ?, handled_at = datetime('now','localtime'),
            handle_remark = ? WHERE id = ?")
        ->execute([$status, (int) $user['id'], (string) ($input['remark'] ?? ''), $id]);
    opLog($pdo, 'refund', $id, 'handle', $status, (int) $user['id']);
    // 退款会改变「已收满」的判断，订单状态要跟着退回去
    $oq = $pdo->prepare("SELECT order_id FROM refunds WHERE id = ?");
    $oq->execute([$id]);
    $roid = (int) $oq->fetchColumn();
    if ($roid) _orderAutoAdvance($pdo, $roid, (int) $user['id']);
    jsonOk();
}

function handle_deleteRefund(PDO $pdo, array $input, array $user): void
{
    if (!in_array($user['role'], ['admin', 'finance'], true)) jsonError('只有财务或管理员可以删除退款记录', 403);
    $id = (int) ($input['id'] ?? 0);
    $pdo->prepare("DELETE FROM refunds WHERE id = ?")->execute([$id]);
    opLog($pdo, 'refund', $id, 'delete', '', (int) $user['id']);
    jsonOk();
}

function handle_deletePayment(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    // 先记下属于哪一单，删完才好回头重算状态（删掉最后一笔收款就不该再算已完成）
    $oq = $pdo->prepare("SELECT order_id FROM payments WHERE id = ?");
    $oq->execute([$id]);
    $oid = (int) $oq->fetchColumn();
    if ($oid) _requireOrderAccess($pdo, $user, $oid);
    $pdo->prepare("DELETE FROM payments WHERE id = ?")->execute([$id]);
    opLog($pdo, 'payment', $id, 'delete', '', (int) $user['id']);
    if ($oid) _orderAutoAdvance($pdo, $oid, (int) $user['id']);
    jsonOk();
}

// ============ 返佣 ============

function handle_addCommission(PDO $pdo, array $input, array $user): void
{
    $oid = (int) ($input['order_id'] ?? 0);
    $amount = (float) ($input['amount'] ?? 0);
    if (!$oid) jsonError('参数错误');
    _requireOrderAccess($pdo, $user, $oid);
    $bid = (int) ($input['beneficiary_id'] ?? 0) ?: null;
    $bname = (string) ($input['beneficiary_name'] ?? '');
    if ($bid && !$bname) {
        $st = $pdo->prepare("SELECT name FROM salespersons WHERE id = ?");
        $st->execute([$bid]);
        $bname = (string) $st->fetchColumn();
    }
    $pdo->prepare("INSERT INTO commissions (order_id, beneficiary_id, beneficiary_name, rule_snapshot, amount, status, remark)
        VALUES (?, ?, ?, ?, ?, 'pending', ?)")
        ->execute([
            $oid, $bid, $bname,
            (string) ($input['rule_snapshot'] ?? ''),
            $amount,
            (string) ($input['remark'] ?? ''),
        ]);
    opLog($pdo, 'commission', (int) $pdo->lastInsertId(), 'add', (string) $amount, (int) $user['id']);
    jsonOk();
}

function handle_updateCommission(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('参数缺失');
    $sets = [];
    $params = [];
    foreach (['amount', 'status', 'voucher_path', 'remark'] as $f) {
        if (array_key_exists($f, $input)) {
            $sets[] = "{$f} = ?";
            $params[] = $input[$f];
        }
    }
    if (!empty($input['status']) && $input['status'] === 'settled') {
        $sets[] = "settled_at = datetime('now','localtime')";
    }
    if (empty($sets)) jsonError('无字段更新');
    $params[] = $id;
    $pdo->prepare("UPDATE commissions SET " . implode(',', $sets) . " WHERE id = ?")->execute($params);
    opLog($pdo, 'commission', $id, 'update', '', (int) $user['id']);
    jsonOk();
}

function handle_deleteCommission(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $pdo->prepare("DELETE FROM commissions WHERE id = ?")->execute([$id]);
    opLog($pdo, 'commission', $id, 'delete', '', (int) $user['id']);
    jsonOk();
}

// ============ 业务员 ============

// ============ 录入历史订单（一次性补录已完成的旧单） ============
/**
 * 输入：
 *   customer_id, order_date (YYYY-MM-DD), currency, tax_included, tax_rate,
 *   items: [{product_name, spec, qty, unit, sell_price, brand?, model?}],
 *   total_override?  (覆盖明细总额)
 *   payment_status:  none / partial / full,
 *   paid_amount?, paid_at?, payment_method?
 *   is_completed: 0/1, completed_at?
 *   salesperson_id?, commission_amount?, commission_status?
 *   issue_invoice: 0/1（是否同时生成发票号）
 *   bank_name? / bank_account_no? / bank_account_name?
 *   remark?
 */
function handle_importHistoricalOrder(PDO $pdo, array $input, array $user): void
{
    $cid = (int) ($input['customer_id'] ?? 0);
    if (!$cid) jsonError('请选择客户');
    $orderDate = (string) ($input['order_date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $orderDate)) jsonError('日期格式应为 YYYY-MM-DD');
    $orderDt = $orderDate . ' 10:00:00';

    $items = $input['items'] ?? [];
    if (!is_array($items) || empty($items)) jsonError('请至少填一行明细');

    $valid = [];
    $sumTotal = 0.0;
    foreach ($items as $it) {
        $name = trim((string) ($it['product_name'] ?? ''));
        $qty = (float) ($it['qty'] ?? 0);
        $sell = (float) ($it['sell_price'] ?? 0);
        if ($name === '' || $qty <= 0 || $sell <= 0) continue;
        $valid[] = [
            'product_name' => $name,
            'spec' => (string) ($it['spec'] ?? ''),
            'unit' => (string) ($it['unit'] ?? '件') ?: '件',
            'qty' => $qty,
            'sell_price' => $sell,
            'brand' => (string) ($it['brand'] ?? ''),
            'model' => (string) ($it['model'] ?? ''),
        ];
        $sumTotal += $qty * $sell;
    }
    if (empty($valid)) jsonError('明细行需有产品名 / 数量 / 单价');

    $total = isset($input['total_override']) && (float) $input['total_override'] > 0
        ? (float) $input['total_override']
        : $sumTotal;

    $taxIncluded = isset($input['tax_included']) ? (int) (bool) $input['tax_included'] : 1;
    $taxRate = isset($input['tax_rate']) ? (float) $input['tax_rate'] : 0.11;
    $currency = strtoupper((string) ($input['currency'] ?? 'IDR'));
    if (!in_array($currency, ['IDR', 'CNY'], true)) $currency = 'IDR';

    $paymentStatus = (string) ($input['payment_status'] ?? 'none'); // none / partial / full
    $paidAmount = (float) ($input['paid_amount'] ?? 0);
    if ($paymentStatus === 'full') $paidAmount = $total;
    $paidAt = (string) ($input['paid_at'] ?? '') ?: ($paidAmount > 0 ? $orderDt : null);
    if ($paidAt && preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidAt)) $paidAt .= ' 12:00:00';

    $isCompleted = (int) (bool) ($input['is_completed'] ?? 0);
    $completedAt = (string) ($input['completed_at'] ?? '');
    if ($isCompleted && !$completedAt) $completedAt = $paidAt ?: $orderDt;
    if ($completedAt && preg_match('/^\d{4}-\d{2}-\d{2}$/', $completedAt)) $completedAt .= ' 18:00:00';

    $issueInvoice = (int) (bool) ($input['issue_invoice'] ?? 0);
    $remark = (string) ($input['remark'] ?? '');

    $pdo->beginTransaction();
    try {
        // 1. 询价
        $inqNo = nextInquiryNo($pdo);
        $title = '历史订单 - ' . $orderDate;
        $pdo->prepare("INSERT INTO inquiries
            (no, customer_id, title, status, remark, created_by,
             tax_included, tax_rate, currency, created_at, updated_at)
            VALUES (?, ?, ?, 'won', ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $inqNo, $cid, $title, '历史订单补录: ' . $remark,
                (int) $user['id'],
                $taxIncluded, $taxRate, $currency,
                $orderDt, $orderDt,
            ]);
        $iid = (int) $pdo->lastInsertId();

        $insIi = $pdo->prepare("INSERT INTO inquiry_items
            (inquiry_id, line_no, product_name, spec, unit, qty, remark)
            VALUES (?, ?, ?, ?, ?, ?, ?)");
        $iiIds = [];
        foreach ($valid as $idx => $v) {
            $insIi->execute([$iid, $idx + 1, $v['product_name'], $v['spec'], $v['unit'], $v['qty'], '']);
            $iiIds[] = (int) $pdo->lastInsertId();
        }

        // 2. 客户报价 + 标记成交/已付款 + 可选开票
        $cqNo = nextCustomerQuoteNo($pdo);
        $validUntil = date('Y-m-d 23:59:59', strtotime($orderDate . ' +30 days'));
        $invoiceNo = null;
        $invoiceIssuedAt = null;
        $invoiceDueAt = null;
        if ($issueInvoice) {
            $invoiceNo = _nextInvoiceNo($pdo);
            $invoiceIssuedAt = $orderDt;
            $invoiceDueAt = date('Y-m-d 23:59:59', strtotime($orderDate . ' +30 days'));
        }
        // 补录也要写主体+账户快照（20260809-08）。这条路径不走 issueInvoice，
        // 以前只写三个银行字段、主体全空，等于生产「会跟着设置漂」的发票。
        // 不加「必须选账户」的硬闸门——补录的是既成事实，当时用哪个账户未必说得清；
        // 但没选就用当前 system_settings 冻结进去，绝不留空。
        $snap = _buildInvoiceSnapshot($pdo, (int) ($input['account_id'] ?? 0), [
            'bank_name' => (string) ($input['bank_name'] ?? ''),
            'bank_account_no' => (string) ($input['bank_account_no'] ?? ''),
            'bank_account_name' => (string) ($input['bank_account_name'] ?? ''),
            'bank_swift' => (string) ($input['bank_swift'] ?? ''),
        ]);

        $pdo->prepare("INSERT INTO customer_quotes
            (no, inquiry_id, customer_id, status, markup_strategy, total, valid_until, remark, created_by,
             tax_included, tax_rate, currency,
             invoice_no, invoice_issued_at, invoice_due_at,
             invoice_bank_name, invoice_bank_account_no, invoice_bank_account_name,
             invoice_bank_swift, invoice_bank_branch,
             invoice_entity_id, invoice_entity_name, invoice_entity_tax_no,
             invoice_entity_address, invoice_entity_phone, invoice_entity_logo_path,
             invoice_account_id,
             deal_status, won_at, paid_at,
             created_at, updated_at)
            VALUES (?, ?, ?, 'confirmed', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'won', ?, ?, ?, ?)")
            ->execute([
                $cqNo, $iid, $cid,
                json_encode(['type' => 'imported'], JSON_UNESCAPED_UNICODE),
                $total, $validUntil, $remark, (int) $user['id'],
                $taxIncluded, $taxRate, $currency,
                $invoiceNo, $invoiceIssuedAt, $invoiceDueAt,
                $snap['invoice_bank_name'], $snap['invoice_bank_account_no'], $snap['invoice_bank_account_name'],
                $snap['invoice_bank_swift'], $snap['invoice_bank_branch'],
                $snap['invoice_entity_id'], $snap['invoice_entity_name'], $snap['invoice_entity_tax_no'],
                $snap['invoice_entity_address'], $snap['invoice_entity_phone'], $snap['invoice_entity_logo_path'],
                $snap['invoice_account_id'],
                $orderDt, // won_at
                $paymentStatus === 'full' ? ($paidAt ?: $orderDt) : null, // paid_at on quote
                $orderDt, $orderDt,
            ]);
        $qid = (int) $pdo->lastInsertId();

        $insCq = $pdo->prepare("INSERT INTO customer_quote_items
            (quote_id, inquiry_item_id, source_supplier_quote_item_id, show_brand, brand_display, model_display,
             product_name, spec, unit, qty, cost_price, sell_price, markup_amount, remark)
            VALUES (?, ?, NULL, 1, ?, ?, ?, ?, ?, ?, ?, ?, 0, '')");
        foreach ($valid as $idx => $v) {
            $insCq->execute([
                $qid, $iiIds[$idx],
                $v['brand'], $v['model'],
                $v['product_name'], $v['spec'], $v['unit'], $v['qty'],
                $v['sell_price'], $v['sell_price'],
            ]);
        }

        // 3. 订单
        $orderNo = _nextOrderNo($pdo);
        $orderStatus = $isCompleted ? 'completed' : ($paidAmount > 0 ? 'in_progress' : 'pending_contract');
        $salespersonId = (int) ($input['salesperson_id'] ?? 0) ?: null;
        $pdo->prepare("INSERT INTO orders
            (no, quote_id, customer_id, status, total_amount, currency,
             salesperson_id, completed_at, completion_remark, remark, created_by,
             supplier_name, contract_no,
             created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $orderNo, $qid, $cid,
                $orderStatus, $total, $currency,
                $salespersonId,
                $isCompleted ? $completedAt : null,
                $isCompleted ? '历史订单补录完结' : '',
                $remark,
                (int) $user['id'],
                (string) ($input['supplier_name'] ?? ''),
                (string) ($input['contract_no'] ?? ''),
                $orderDt, $orderDt,
            ]);
        $oid = (int) $pdo->lastInsertId();
        // 补录的历史订单是已经做完的生意，直接记为已成交，成交时间 = 订单日期
        _dealMarkConfirmed($pdo, $oid, (int) $user['id'], 'import', $orderDt);

        // 4. 付款记录
        if ($paidAmount > 0) {
            $pdo->prepare("INSERT INTO payments
                (order_id, type, amount, method, paid_at, remark, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?)")
                ->execute([
                    $oid,
                    $paymentStatus === 'full' ? 'full' : 'deposit',
                    $paidAmount,
                    (string) ($input['payment_method'] ?? '历史补录'),
                    $paidAt ?: $orderDt,
                    '补录',
                    $orderDt,
                ]);
        }

        // 5. 返佣
        $commissionAmount = (float) ($input['commission_amount'] ?? 0);
        if ($salespersonId && $commissionAmount > 0) {
            $stB = $pdo->prepare("SELECT name FROM salespersons WHERE id = ?");
            $stB->execute([$salespersonId]);
            $bname = (string) $stB->fetchColumn();
            $commStatus = (string) ($input['commission_status'] ?? ($isCompleted ? 'paid' : 'pending'));
            $pdo->prepare("INSERT INTO commissions
                (order_id, beneficiary_id, beneficiary_name, amount, status, settled_at, remark, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([
                    $oid, $salespersonId, $bname, $commissionAmount,
                    $commStatus,
                    $commStatus === 'paid' ? ($completedAt ?: $orderDt) : null,
                    '历史补录',
                    $orderDt,
                ]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonError('录入失败：' . $e->getMessage(), 500);
    }

    opLog($pdo, 'order', $oid, 'import_historical', $orderNo, (int) $user['id']);
    jsonOk([
        'order_id' => $oid,
        'order_no' => $orderNo,
        'quote_id' => $qid,
        'quote_no' => $cqNo,
        'invoice_no' => $invoiceNo,
    ]);
}

// ============ Excel 批量导入历史订单 ============

/** 解析 xlsx 为关联数组行（首行视为表头） */
function _orderXlsxToRows(string $path): array
{
    if (!class_exists('ZipArchive')) return [];
    $z = new ZipArchive();
    if ($z->open($path) !== true) return [];

    $shared = [];
    $idx = $z->locateName('xl/sharedStrings.xml');
    if ($idx !== false) {
        $xml = $z->getFromIndex($idx);
        if ($xml) {
            $sx = @simplexml_load_string($xml);
            if ($sx) {
                foreach ($sx->si as $si) {
                    $val = (string) $si->t;
                    if ($val === '') {
                        $parts = [];
                        foreach ($si->r ?: [] as $r) $parts[] = (string) $r->t;
                        $val = implode('', $parts);
                    }
                    $shared[] = trim(preg_replace('/[ \t]{2,}/u', ' ', $val));
                }
            }
        }
    }

    $sheetXml = '';
    for ($i = 0; $i < $z->numFiles; $i++) {
        $name = $z->getNameIndex($i);
        if (strpos($name, 'xl/worksheets/') === 0 && substr($name, -4) === '.xml') {
            $sheetXml = $z->getFromIndex($i);
            break;
        }
    }
    $z->close();
    if (!$sheetXml) return [];

    $sx = @simplexml_load_string($sheetXml);
    if (!$sx) return [];

    $rowsRaw = [];
    foreach ($sx->sheetData->row ?: [] as $row) {
        $cells = [];
        foreach ($row->c ?: [] as $c) {
            $ref = (string) $c['r'];
            $col = preg_replace('/\d+/', '', $ref);
            $type = (string) $c['t'];
            if ($type === 's') {
                $cells[$col] = $shared[(int) $c->v] ?? '';
            } elseif ($type === 'inlineStr') {
                $cells[$col] = (string) ($c->is->t ?? '');
            } else {
                $cells[$col] = (string) $c->v;
            }
        }
        $rowsRaw[] = $cells;
    }
    if (empty($rowsRaw)) return [];

    // 表头列名标准化映射
    $aliasMap = [
        'supplier_name' => ['供应商', '厂家', '厂商', '供货商'],
        'contract_no' => ['合同号', '合同编号', '订单编号', '合同'],
        'name' => ['客户简称', '客户名', '简称', '客户'],
        'company' => ['公司', '客户公司'],
        'phone' => ['电话', '客户电话', '手机'],
        'customer_code' => ['客户编号', '编号'],
        'order_date' => ['下单日期', '日期', '订单日期'],
        'currency' => ['货币'],
        'tax_included' => ['含税'],
        'tax_rate' => ['税率', '税率%'],
        'total' => ['销售总价(含税', '销售总价含税', '含税总价', '含税金额', '总金额', '总额'],
        'total_ex_tax' => ['销售总价(不含税', '销售总价不含税', '不含税总价', '不含税金额'],
        'cost_amount' => ['厂家直出', '直出销售', '直出金额', '成本', '不含税成本'],
        'commission_pct' => ['提点%', '提点', '返点%', '返点比例', '点数'],
        'product_summary' => ['商品摘要', '商品', '产品', '产品名'],
        'spec' => ['规格'],
        'qty' => ['数量'],
        'unit' => ['单位'],
        'payment_status' => ['付款状态', '付款'],
        'paid_amount' => ['已收款', '已收金额', '已收'],
        'paid_at' => ['收款日期'],
        'payment_method' => ['付款方式'],
        'is_completed' => ['是否完成', '完成', '已完成'],
        'completed_at' => ['完成日期'],
        'is_invoiced' => ['是否开票'],
        'is_delivered' => ['是否送货'],
        'delivered_at' => ['送货日期'],
        'salesperson_name' => ['业务员', '业务员姓名'],
        'commission_gross' => ['返点金额', '返点(', '返点'],
        'pph_deduction' => ['pph', 'PPH', '扣除pph', 'PPh扣除', 'PPh'],
        'commission_net' => ['最终返点', '净返点', '实际返点'],
        'commission_amount' => ['佣金', '佣金金额'],
        'issue_invoice' => ['开发票', '开发票号'],
        'bank_name' => ['银行'],
        'bank_account_no' => ['账号', '银行账号'],
        'bank_account_name' => ['账户名', '开户人'],
        'remark' => ['备注', '说明'],
    ];

    // 反查：header value → field key
    $headerMap = [];
    foreach ($rowsRaw[0] as $col => $name) {
        $name = trim((string) $name);
        if ($name === '') continue;
        foreach ($aliasMap as $field => $aliases) {
            foreach ($aliases as $alias) {
                if (mb_strpos($name, $alias) !== false) {
                    $headerMap[$col] = $field;
                    break 2;
                }
            }
        }
    }

    $result = [];
    for ($i = 1; $i < count($rowsRaw); $i++) {
        $r = $rowsRaw[$i];
        $assoc = [];
        foreach ($headerMap as $col => $field) {
            $assoc[$field] = trim((string) ($r[$col] ?? ''));
        }
        if (empty(array_filter($assoc, fn($v) => $v !== ''))) continue;
        $result[] = $assoc;
    }
    return $result;
}

function _normBool($v): int
{
    $s = strtolower(trim((string) $v));
    if (in_array($s, ['1', 'y', 'yes', 'true', '是', '√', 'on'], true)) return 1;
    return 0;
}

function _normDate(string $s): string
{
    $s = trim($s);
    if ($s === '') return '';
    // 处理 Excel 日期数字
    if (is_numeric($s) && (float) $s > 25569) {
        // Excel epoch 1899-12-30
        return date('Y-m-d', (int) (((float) $s - 25569) * 86400));
    }
    // 已是 Y-m-d 或带时间
    if (preg_match('/^(\d{4})[\/\-\.](\d{1,2})[\/\-\.](\d{1,2})/', $s, $m)) {
        return sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
    }
    $t = strtotime($s);
    return $t ? date('Y-m-d', $t) : '';
}

/** 单行 → 创建一条历史订单（内部使用，复用 importHistoricalOrder 逻辑） */
function _createHistoricalOrderFromRow(PDO $pdo, array $row, array $user): array
{
    // 1. 找/建客户
    $name = (string) ($row['name'] ?? '');
    $phone = (string) ($row['phone'] ?? '');
    if ($name === '' && $phone === '') throw new RuntimeException('客户名和电话至少填一个');

    $cid = 0;
    if ($phone !== '') {
        $st = $pdo->prepare("SELECT id FROM customers WHERE phone = ? LIMIT 1");
        $st->execute([$phone]);
        $cid = (int) $st->fetchColumn();
    }
    if (!$cid && $name !== '') {
        $st = $pdo->prepare("SELECT id FROM customers WHERE name = ? OR short_name = ? LIMIT 1");
        $st->execute([$name, $name]);
        $cid = (int) $st->fetchColumn();
    }
    if (!$cid) {
        // 自动建客户
        $newName = $name !== '' ? $name : ('客户_' . $phone);
        $pdo->prepare("INSERT INTO customers (name, short_name, company, phone)
            VALUES (?, ?, ?, ?)")
            ->execute([$newName, $newName, (string) ($row['company'] ?? ''), $phone]);
        $cid = (int) $pdo->lastInsertId();
    }

    // 2. 业务员
    $spName = (string) ($row['salesperson_name'] ?? '');
    $spId = null;
    if ($spName !== '') {
        $st = $pdo->prepare("SELECT id FROM salespersons WHERE name = ? LIMIT 1");
        $st->execute([$spName]);
        $spId = (int) $st->fetchColumn();
        if (!$spId) {
            $pdo->prepare("INSERT INTO salespersons (name, type) VALUES (?, 'sales')")
                ->execute([$spName]);
            $spId = (int) $pdo->lastInsertId();
        }
    }

    // 3. 拼装 input 调用现有 importHistoricalOrder 内部逻辑
    $tmpNum = function ($v) { return (float) preg_replace('/[\s,]/', '', (string) $v); };
    $total = $tmpNum($row['total'] ?? 0);
    $qty = (float) ($row['qty'] ?? 1) ?: 1;
    $sellPrice = $qty > 0 ? $total / $qty : $total;
    $items = [[
        'product_name' => (string) ($row['product_summary'] ?? '商品'),
        'spec' => (string) ($row['spec'] ?? ''),
        'qty' => $qty,
        'unit' => (string) ($row['unit'] ?? '件') ?: '件',
        'sell_price' => $sellPrice,
    ]];

    $payStatus = strtolower((string) ($row['payment_status'] ?? ''));
    if (in_array($payStatus, ['全款', 'full', '已全款', '已收齐', '已收'], true)) $payStatus = 'full';
    elseif (in_array($payStatus, ['部分', 'partial'], true)) $payStatus = 'partial';
    else $payStatus = 'none';

    // 解析数字（容忍逗号/空格）
    $num = function ($v) {
        $s = preg_replace('/[\s,]/', '', (string) $v);
        return (float) $s;
    };

    $input = [
        'supplier_name' => (string) ($row['supplier_name'] ?? ''),
        'contract_no' => (string) ($row['contract_no'] ?? ''),
        'cost_amount' => $num($row['cost_amount'] ?? 0),
        'total_ex_tax' => $num($row['total_ex_tax'] ?? 0),
        'is_delivered' => _normBool($row['is_delivered'] ?? '0'),
        'delivered_at' => _normDate((string) ($row['delivered_at'] ?? '')),
        'is_invoiced' => _normBool($row['is_invoiced'] ?? '0'),
        'commission_pct' => $num($row['commission_pct'] ?? 0),
        'commission_gross' => $num($row['commission_gross'] ?? 0),
        'pph_deduction' => $num($row['pph_deduction'] ?? 0),
        'commission_net' => $num($row['commission_net'] ?? 0),
        'customer_id' => $cid,
        'order_date' => _normDate((string) ($row['order_date'] ?? '')) ?: date('Y-m-d'),
        'currency' => strtoupper((string) ($row['currency'] ?? 'IDR')),
        'tax_included' => _normBool($row['tax_included'] ?? '1'),
        'tax_rate' => isset($row['tax_rate']) && $row['tax_rate'] !== ''
            ? (float) $row['tax_rate'] / 100
            : 0.11,
        'items' => $items,
        'total_override' => $total,
        'payment_status' => $payStatus,
        'paid_amount' => (float) ($row['paid_amount'] ?? 0),
        'paid_at' => _normDate((string) ($row['paid_at'] ?? '')),
        'payment_method' => (string) ($row['payment_method'] ?? '银行转账'),
        'is_completed' => _normBool($row['is_completed'] ?? '1'),
        'completed_at' => _normDate((string) ($row['completed_at'] ?? '')),
        'salesperson_id' => $spId,
        'commission_amount' => (float) ($row['commission_amount'] ?? 0),
        'issue_invoice' => _normBool($row['issue_invoice'] ?? '1'),
        'bank_name' => (string) ($row['bank_name'] ?? ''),
        'bank_account_no' => (string) ($row['bank_account_no'] ?? ''),
        'bank_account_name' => (string) ($row['bank_account_name'] ?? ''),
        'remark' => (string) ($row['remark'] ?? ''),
    ];

    // 复用现有 importHistoricalOrder 内部逻辑：抽取核心写库代码
    $orderDate = $input['order_date'];
    $orderDt = $orderDate . ' 10:00:00';

    $validItems = $input['items'];
    $sumTotal = 0;
    foreach ($validItems as $it) $sumTotal += $it['qty'] * $it['sell_price'];
    $orderTotal = $input['total_override'] > 0 ? $input['total_override'] : $sumTotal;

    $taxIncluded = $input['tax_included'];
    $taxRate = $input['tax_rate'];
    $currency = in_array($input['currency'] ?? '', ['IDR', 'CNY'], true) ? $input['currency'] : 'IDR';

    $paymentStatus = $input['payment_status'];
    $paidAmount = $paymentStatus === 'full' ? $orderTotal : $input['paid_amount'];
    $paidAt = $input['paid_at'] ?: ($paidAmount > 0 ? $orderDt : null);
    if ($paidAt && preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidAt)) $paidAt .= ' 12:00:00';

    $isCompleted = (int) $input['is_completed'];
    $completedAt = $input['completed_at'];
    if ($isCompleted && !$completedAt) $completedAt = $paidAt ?: $orderDt;
    if ($completedAt && preg_match('/^\d{4}-\d{2}-\d{2}$/', $completedAt)) $completedAt .= ' 18:00:00';

    // 询价
    $inqNo = nextInquiryNo($pdo);
    $pdo->prepare("INSERT INTO inquiries
        (no, customer_id, title, status, remark, created_by,
         tax_included, tax_rate, currency, created_at, updated_at)
        VALUES (?, ?, ?, 'won', ?, ?, ?, ?, ?, ?, ?)")
        ->execute([
            $inqNo, $cid,
            '历史订单 - ' . $orderDate,
            '批量导入',
            (int) $user['id'],
            $taxIncluded, $taxRate, $currency,
            $orderDt, $orderDt,
        ]);
    $iid = (int) $pdo->lastInsertId();

    $insIi = $pdo->prepare("INSERT INTO inquiry_items
        (inquiry_id, line_no, product_name, spec, unit, qty, remark)
        VALUES (?, ?, ?, ?, ?, ?, '')");
    $iiIds = [];
    foreach ($validItems as $i => $v) {
        $insIi->execute([$iid, $i + 1, $v['product_name'], $v['spec'], $v['unit'], $v['qty']]);
        $iiIds[] = (int) $pdo->lastInsertId();
    }

    // 报价 + 发票
    $cqNo = nextCustomerQuoteNo($pdo);
    $validUntil = date('Y-m-d 23:59:59', strtotime($orderDate . ' +30 days'));
    $invoiceNo = null;
    $invoiceIssuedAt = null;
    $invoiceDueAt = null;
    if ($input['issue_invoice']) {
        $invoiceNo = _nextInvoiceNo($pdo);
        $invoiceIssuedAt = $orderDt;
        $invoiceDueAt = date('Y-m-d 23:59:59', strtotime($orderDate . ' +30 days'));
    }

    // 批量补录同样接快照（20260809-08），与单条补录、issueInvoice 共用 _buildInvoiceSnapshot
    $snap = _buildInvoiceSnapshot($pdo, (int) ($input['account_id'] ?? 0), [
        'bank_name' => (string) ($input['bank_name'] ?? ''),
        'bank_account_no' => (string) ($input['bank_account_no'] ?? ''),
        'bank_account_name' => (string) ($input['bank_account_name'] ?? ''),
        'bank_swift' => (string) ($input['bank_swift'] ?? ''),
    ]);

    $pdo->prepare("INSERT INTO customer_quotes
        (no, inquiry_id, customer_id, status, markup_strategy, total, valid_until, remark, created_by,
         tax_included, tax_rate, currency,
         invoice_no, invoice_issued_at, invoice_due_at,
         invoice_bank_name, invoice_bank_account_no, invoice_bank_account_name,
         invoice_bank_swift, invoice_bank_branch,
         invoice_entity_id, invoice_entity_name, invoice_entity_tax_no,
         invoice_entity_address, invoice_entity_phone, invoice_entity_logo_path,
         invoice_account_id,
         deal_status, won_at, paid_at, created_at, updated_at)
        VALUES (?, ?, ?, 'confirmed', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'won', ?, ?, ?, ?)")
        ->execute([
            $cqNo, $iid, $cid,
            json_encode(['type' => 'imported_batch'], JSON_UNESCAPED_UNICODE),
            $orderTotal, $validUntil, $input['remark'], (int) $user['id'],
            $taxIncluded, $taxRate, $currency,
            $invoiceNo, $invoiceIssuedAt, $invoiceDueAt,
            $snap['invoice_bank_name'], $snap['invoice_bank_account_no'], $snap['invoice_bank_account_name'],
            $snap['invoice_bank_swift'], $snap['invoice_bank_branch'],
            $snap['invoice_entity_id'], $snap['invoice_entity_name'], $snap['invoice_entity_tax_no'],
            $snap['invoice_entity_address'], $snap['invoice_entity_phone'], $snap['invoice_entity_logo_path'],
            $snap['invoice_account_id'],
            $orderDt,
            $paymentStatus === 'full' ? ($paidAt ?: $orderDt) : null,
            $orderDt, $orderDt,
        ]);
    $qid = (int) $pdo->lastInsertId();

    $insCq = $pdo->prepare("INSERT INTO customer_quote_items
        (quote_id, inquiry_item_id, source_supplier_quote_item_id, show_brand, brand_display, model_display,
         product_name, spec, unit, qty, cost_price, sell_price, markup_amount, remark)
        VALUES (?, ?, NULL, 1, '', '', ?, ?, ?, ?, ?, ?, 0, '')");
    foreach ($validItems as $i => $v) {
        $insCq->execute([
            $qid, $iiIds[$i],
            $v['product_name'], $v['spec'], $v['unit'], $v['qty'],
            $v['sell_price'], $v['sell_price'],
        ]);
    }

    // 订单
    $orderNo = _nextOrderNo($pdo);
    $orderStatus = $isCompleted ? 'completed' : ($paidAmount > 0 ? 'in_progress' : 'pending_contract');
    $deliveredAt = $input['delivered_at'] ?? '';
    if ($deliveredAt && preg_match('/^\d{4}-\d{2}-\d{2}$/', $deliveredAt)) $deliveredAt .= ' 12:00:00';
    $pdo->prepare("INSERT INTO orders
        (no, quote_id, customer_id, status, total_amount, currency,
         salesperson_id, completed_at, completion_remark, remark, created_by,
         contract_no, cost_amount, total_ex_tax, is_delivered, delivered_at, is_invoiced, supplier_name,
         created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([
            $orderNo, $qid, $cid,
            $orderStatus, $orderTotal, $currency,
            $input['salesperson_id'],
            $isCompleted ? $completedAt : null,
            $isCompleted ? '批量补录完结' : '',
            $input['remark'],
            (int) $user['id'],
            $input['contract_no'] ?? '',
            $input['cost_amount'] ?? 0,
            $input['total_ex_tax'] ?? 0,
            $input['is_delivered'] ?? 0,
            $deliveredAt ?: null,
            $input['is_invoiced'] ?? 0,
            $input['supplier_name'] ?? '',
            $orderDt, $orderDt,
        ]);
    $oid = (int) $pdo->lastInsertId();
    // 补录的历史订单是已经做完的生意，直接记为已成交，成交时间 = 订单日期
    _dealMarkConfirmed($pdo, $oid, (int) $user['id'], 'import', $orderDt);

    if ($paidAmount > 0) {
        $pdo->prepare("INSERT INTO payments
            (order_id, type, amount, method, paid_at, remark, created_at)
            VALUES (?, ?, ?, ?, ?, '批量补录', ?)")
            ->execute([
                $oid,
                $paymentStatus === 'full' ? 'full' : 'deposit',
                $paidAmount,
                $input['payment_method'],
                $paidAt ?: $orderDt,
                $orderDt,
            ]);
    }

    // 返点 / 佣金（兼容旧字段 commission_amount + 新字段 gross/net/pct/pph）
    $commPct = (float) ($input['commission_pct'] ?? 0);
    $commGross = (float) ($input['commission_gross'] ?? 0);
    $commNet = (float) ($input['commission_net'] ?? 0);
    $commPph = (float) ($input['pph_deduction'] ?? 0);
    $commAmount = (float) ($input['commission_amount'] ?? 0);
    // 反算：如果 gross 没填但有 pct + total_ex_tax → 计算
    if ($commGross == 0 && $commPct > 0) {
        $base = $input['total_ex_tax'] ?: $orderTotal;
        $commGross = $base * $commPct / 100;
    }
    if ($commNet == 0 && $commGross > 0) {
        $commNet = $commGross - $commPph;
    }
    if ($commAmount == 0) $commAmount = $commNet ?: $commGross;

    if ($commAmount > 0) {
        $bid = $input['salesperson_id'];
        $bname = '';
        if ($bid) {
            $stB = $pdo->prepare("SELECT name FROM salespersons WHERE id = ?");
            $stB->execute([$bid]);
            $bname = (string) $stB->fetchColumn();
        }
        $commStatus = $isCompleted ? 'paid' : 'pending';
        $ruleSnap = $commPct > 0 ? sprintf('%.2f%% - PPh %.2f', $commPct, $commPph) : '';
        $pdo->prepare("INSERT INTO commissions
            (order_id, beneficiary_id, beneficiary_name, amount, status, settled_at, remark, created_at,
             gross_amount, pph_deduction, net_amount, commission_pct, rule_snapshot)
            VALUES (?, ?, ?, ?, ?, ?, '批量补录', ?, ?, ?, ?, ?, ?)")
            ->execute([
                $oid, $bid, $bname, $commAmount,
                $commStatus,
                $commStatus === 'paid' ? ($completedAt ?: $orderDt) : null,
                $orderDt,
                $commGross, $commPph, $commNet, $commPct, $ruleSnap,
            ]);
    }

    return ['order_no' => $orderNo, 'invoice_no' => $invoiceNo, 'amount' => $orderTotal];
}

function handle_importHistoricalOrdersBatch(PDO $pdo, array $input, array $user): void
{
    if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
        jsonError('请上传 Excel 文件');
    }
    $f = $_FILES['file'];
    if ((int) $f['error'] !== UPLOAD_ERR_OK) jsonError('上传失败');
    if ((int) $f['size'] > 20 * 1024 * 1024) jsonError('文件不能超过 20MB');

    $rows = _orderXlsxToRows($f['tmp_name']);
    if (empty($rows)) jsonError('解析 Excel 失败或表里没有数据行');

    $defaultSupplier = trim((string) ($_POST['default_supplier_name'] ?? ''));

    $success = [];
    $failed = [];
    foreach ($rows as $idx => $row) {
        if ($defaultSupplier !== '' && empty(trim((string) ($row['supplier_name'] ?? '')))) {
            $row['supplier_name'] = $defaultSupplier;
        }
        try {
            $pdo->beginTransaction();
            $r = _createHistoricalOrderFromRow($pdo, $row, $user);
            $pdo->commit();
            $success[] = ['row' => $idx + 2, 'order_no' => $r['order_no'], 'amount' => $r['amount']];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $failed[] = ['row' => $idx + 2, 'error' => $e->getMessage(), 'row_data' => $row];
        }
    }
    opLog($pdo, 'order', null, 'batch_import', sprintf('成功 %d 失败 %d', count($success), count($failed)), (int) $user['id']);
    jsonOk(['success' => $success, 'failed' => $failed, 'total' => count($rows)]);
}

/** 下载批量导入模板（按厂家返点表式样设计） */
function handle_downloadOrderImportTemplate(PDO $pdo): void
{
    require_once __DIR__ . '/../../includes/xlsx.php';
    $b = new XlsxBuilder('历史订单批量导入');
    $b->setColWidths([
        14, 16, 12, 18, 18, 18, 8, 14, 8, 8, 12,
        12, 14, 10, 14, 14, 10, 24,
    ]);

    $headers = [
        '供应商', '合同号', '客户简称', '销售总价(含税)*', '销售总价(不含税)', '厂家直出价(不含税)',
        '提点%', '已收款金额', '是否开票', '是否送货', '送货日期',
        '货币', '业务员姓名', 'PPh%', '返点金额', '最终返点', '已完成', '备注',
    ];
    $b->row($headers, XlsxBuilder::S_HEADER, 30);

    // 示例：参考实际厂家返点表
    $rows = [
        ['神州电缆', 'SZXL07L260417', 'anhe', '2,668,022,260', '2,403,623,658', '2,090,106,230', '1.50', '2,668,022,260', '是', '是', '2026-05-30', 'IDR', '张军', '2.5', '', '', '是', ''],
        ['神州电缆', 'SZXL01L260429', '', '22,218,371', '20,016,550', '19,060,000', '6.50', '22,218,371', '否', '是', '2026-05-04', 'IDR', '张军', '2.5', '', '', '是', ''],
        ['神州电缆', '无合同 BB-01-260407', '', '34,110,000', '34,110,000', '', '1.50', '34,110,000', '否', '是', '2026-04-06', 'IDR', '张军', '2.5', '', '', '是', '不开票'],
    ];
    foreach ($rows as $r) {
        $b->row($r, XlsxBuilder::S_DATA_LEFT, 24);
    }

    $b->emptyRow(6);
    $b->row([['val' => '说明：每行 = 一个订单。带 * 必填。客户/业务员找不到会自动建。提点 / PPh 用数字（如 1.5 表示 1.5%），返点金额可留空自动按 提点% × 不含税总价 计算；最终返点 = 返点 − PPh 扣除。', 'style' => XlsxBuilder::S_NOTE]]);

    $b->emit('历史订单批量导入模板.xlsx');
    exit;
}

function _orderImagePrompt(string $year, bool $textMode = false): string
{
    $modeIntro = $textMode
        ? "下面给你的内容是 PDF 抽取出来的文本（已尽量保留表格列对齐）。请按规则识别每一行订单。"
        : "客户给你一张厂家返点订单表的图片，请逐行精确识别每行订单。";
    return $modeIntro . "\n\n"
        . "**典型列顺序**（不一定都有）：\n"
        . "1. 合同号 2. 客户简称 3. 销售总价(含税) 4. 销售总价(不含税) 5. 厂家直出价(不含税)\n"
        . "6. 提点% 7. 已收款 8. 下单未收 9. 送货未收 10. 是否开票 11. 是否送货 12. 送货日期\n"
        . "13. 返点金额 14. 扣除pph 15. 最终返点 16. 备注\n\n"
        . "**输出**：{\"rows\":[{...}, ...]}\n\n"
        . "**每行字段**（无值留 ''）：\n"
        . "- contract_no / name / total / total_ex_tax / cost_amount / commission_pct\n"
        . "- paid_amount / is_invoiced (是/否) / is_delivered (是/否) / delivered_at (YYYY-MM-DD，年用 {$year})\n"
        . "- commission_gross / pph_deduction / commission_net / remark / salesperson_name\n\n"
        . "规则：千分位逗号去掉；'不开票' → total 取下一列且 is_invoiced='否' remark='不开票'；\n"
        . "中文日期 '5月30日' → '{$year}-05-30'；跳过表头和合计行。\n"
        . "不输出 markdown，只输出 JSON。";
}

/** 调 pdftoppm 把 PDF 前 N 页转 jpg，返回 data URL 数组 */
function _pdfToImageDataUrls(string $pdfPath, int $maxPages = 3, ?string &$diag = null): array
{
    $diag = '';
    $bin = _findShellCommand('pdftoppm');
    if ($bin === '') {
        $diag = 'pdftoppm 找不到（PHP-FPM PATH 缺失，也没在 /usr/bin /usr/local/bin /bin 里）';
        return [];
    }
    // 优先用 storage/tmp（确认 www 可写），避开 systemd PrivateTmp / open_basedir 限制
    $tmpDir = __DIR__ . '/../../storage/tmp';
    if (!is_dir($tmpDir)) @mkdir($tmpDir, 0775, true);
    if (!is_writable($tmpDir)) $tmpDir = sys_get_temp_dir();
    $tmpPrefix = $tmpDir . '/svxlsx_' . substr(md5($pdfPath . microtime(true)), 0, 10);

    $cmd = escapeshellarg($bin) . ' -jpeg -r 180 -f 1 -l ' . (int) $maxPages . ' '
        . escapeshellarg($pdfPath) . ' ' . escapeshellarg($tmpPrefix) . ' 2>&1';
    $out = [];
    $code = 0;
    @exec($cmd, $out, $code);
    $files = glob($tmpPrefix . '*.jpg') ?: [];
    if (empty($files)) {
        $diag = sprintf(
            'pdftoppm 执行返回 code=%d 输出=%s tmp_prefix=%s tmp_writable=%s pdf_size=%s',
            $code,
            implode(' | ', array_slice($out, 0, 3)),
            $tmpPrefix,
            is_writable(dirname($tmpPrefix)) ? 'yes' : 'no',
            file_exists($pdfPath) ? (string) filesize($pdfPath) : 'missing'
        );
    }
    sort($files);
    $urls = [];
    foreach ($files as $fp) {
        $bin = file_get_contents($fp);
        @unlink($fp);
        if ($bin === false) continue;
        $urls[] = 'data:image/jpeg;base64,' . base64_encode($bin);
    }
    return $urls;
}

function _orderParseAndReturn(PDO $pdo, array $resp, string $name, string $mime, int $size, int $uid): void
{
    $content = (string) ($resp['choices'][0]['message']['content'] ?? '');
    $parsed = json_decode($content, true);
    if (!is_array($parsed) || !isset($parsed['rows'])) jsonError('AI 返回格式异常: ' . substr($content, 0, 300), 500);
    opLog($pdo, 'order', null, 'ai_parse_order_image',
        sprintf('%s (%s) → %d 行', $name, $mime, count($parsed['rows'])),
        $uid);
    jsonOk(['rows' => $parsed['rows']]);
}

/** 通过图片 / PDF AI 识别 → 返回与模板字段对齐的 JSON 行数组 */
function handle_aiParseHistoricalOrderImage(PDO $pdo, array $input, array $user): void
{
    if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
        jsonError('请上传图片或 PDF');
    }
    $f = $_FILES['file'];
    if ((int) $f['error'] !== UPLOAD_ERR_OK) jsonError('上传失败');
    if ((int) $f['size'] > 30 * 1024 * 1024) jsonError('文件不能超过 30MB');

    $mime = _aiDetectMime($f['tmp_name'], (string) $f['name']);
    $name = (string) $f['name'];
    $isImage = in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true);
    $isPdf = $mime === 'application/pdf' || str_ends_with(strtolower($name), '.pdf');
    if (!$isImage && !$isPdf) {
        jsonError('请上传图片（jpg/png/webp/gif）或 PDF');
    }

    $cfg = _aiOpenaiCfg($pdo);
    if (!$cfg) jsonError('AI 未配置：请到「系统设置」填 OpenAI API Key', 503);

    // PDF 分支：尝试 pdftotext 抽文字，没有就尝试转图片（pdftoppm）
    if ($isPdf) {
        $text = _aiReadPdfAsText($f['tmp_name']);
        if (trim($text) !== '') {
            // 文字 PDF → 走文字模式（同一份系统 prompt）
            if (mb_strlen($text) > 30000) $text = mb_substr($text, 0, 30000);
            $resp = _aiCallOpenAI($cfg, [
                ['role' => 'system', 'content' => _orderImagePrompt(date('Y'), true)],
                ['role' => 'user', 'content' => "PDF 提取的文本（保留了原表布局）：\n{$text}"],
            ], ['model' => $cfg['vision_model']]);
            _orderParseAndReturn($pdo, $resp, $name, $mime, $f['size'], (int) ($user['id'] ?? 0));
            return;
        }
        // 文字提取失败 → 尝试转图片
        $imgUrls = _pdfToImageDataUrls($f['tmp_name'], 3); // 最多前 3 页
        if (empty($imgUrls)) {
            jsonError('PDF 无法识别（既无可抽文字也无 poppler-utils）。请把 PDF 截图后上传。');
        }
        $userContent = [
            ['type' => 'text', 'text' => '这是 PDF 转出的表格图，逐行识别并输出 JSON'],
        ];
        foreach ($imgUrls as $u) {
            $userContent[] = ['type' => 'image_url', 'image_url' => ['url' => $u, 'detail' => 'high']];
        }
        $resp = _aiCallOpenAI($cfg, [
            ['role' => 'system', 'content' => _orderImagePrompt(date('Y'), false)],
            ['role' => 'user', 'content' => $userContent],
        ], ['model' => $cfg['vision_model']]);
        _orderParseAndReturn($pdo, $resp, $name, $mime, $f['size'], (int) ($user['id'] ?? 0));
        return;
    }

    // 图片分支
    $bin = file_get_contents($f['tmp_name']);
    if ($bin === false) jsonError('读取上传文件失败');
    $dataUrl = 'data:' . $mime . ';base64,' . base64_encode($bin);

    $resp = _aiCallOpenAI($cfg, [
        ['role' => 'system', 'content' => _orderImagePrompt(date('Y'), false)],
        ['role' => 'user', 'content' => [
            ['type' => 'text', 'text' => '请识别这张厂家返点订单表，逐行输出 JSON。务必看清每个数字位数。'],
            ['type' => 'image_url', 'image_url' => ['url' => $dataUrl, 'detail' => 'high']],
        ]],
    ], ['model' => $cfg['vision_model']]);
    _orderParseAndReturn($pdo, $resp, $name, $mime, (int) $f['size'], (int) ($user['id'] ?? 0));
}

/** 接收 JSON 行数组（来自 AI 识别后的确认）→ 批量录入 */
function handle_importHistoricalOrdersFromJson(PDO $pdo, array $input, array $user): void
{
    $rows = $input['rows'] ?? [];
    if (!is_array($rows) || empty($rows)) jsonError('请提供 rows 数组');

    // 整批次默认供应商（每行未填则用这个）
    $defaultSupplier = trim((string) ($input['default_supplier_name'] ?? ''));

    $success = [];
    $failed = [];
    foreach ($rows as $idx => $row) {
        if ($defaultSupplier !== '' && empty(trim((string) ($row['supplier_name'] ?? '')))) {
            $row['supplier_name'] = $defaultSupplier;
        }
        try {
            $pdo->beginTransaction();
            $r = _createHistoricalOrderFromRow($pdo, $row, $user);
            $pdo->commit();
            $success[] = ['row' => $idx + 1, 'order_no' => $r['order_no'], 'amount' => $r['amount']];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $failed[] = ['row' => $idx + 1, 'error' => $e->getMessage()];
        }
    }
    opLog($pdo, 'order', null, 'batch_import_json',
        sprintf('成功 %d 失败 %d', count($success), count($failed)),
        (int) $user['id']);
    jsonOk(['success' => $success, 'failed' => $failed, 'total' => count($rows)]);
}

// ============ 通用凭证上传（图片 / PDF） ============
function handle_uploadVoucher(PDO $pdo, array $input, array $user): void
{
    if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
        jsonError('请上传文件');
    }
    $f = $_FILES['file'];
    if ((int) $f['error'] !== UPLOAD_ERR_OK) jsonError('上传失败 code=' . (int) $f['error']);
    if ((int) $f['size'] > 20 * 1024 * 1024) jsonError('文件不能超过 20MB');

    $entity = preg_replace('/[^a-z]/', '', strtolower((string) ($_POST['entity'] ?? 'misc'))) ?: 'misc';
    $entityId = (int) ($_POST['entity_id'] ?? 0);

    $base = __DIR__ . '/../../storage/vouchers/' . $entity . '/' . ($entityId ?: 'misc');
    if (!is_dir($base)) @mkdir($base, 0775, true);
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!preg_match('/^[a-z0-9]{1,5}$/', $ext)) $ext = 'bin';
    $name = date('YmdHis') . '_' . substr(md5($f['name'] . rand()), 0, 6) . '.' . $ext;
    $abs = $base . '/' . $name;
    if (!move_uploaded_file($f['tmp_name'], $abs)) jsonError('保存失败');
    $rel = 'vouchers/' . $entity . '/' . ($entityId ?: 'misc') . '/' . $name;
    // 公开 URL：/storage/<rel>
    $url = '/storage/' . $rel;

    // 若指定了 entity + entity_id，自动绑定到对应表
    if ($entityId > 0) {
        // 归属校验统一走 _requireOrderAccess（当前对销售放行，见该函数说明）
        if (true) {
            $ownerSql = [
                'payment' => "SELECT order_id FROM payments WHERE id = ?",
                'commission' => "SELECT order_id FROM commissions WHERE id = ?",
                'contract' => "SELECT order_id FROM contracts WHERE id = ?",
                'refund' => "SELECT order_id FROM refunds WHERE id = ?",
                'order' => "SELECT id FROM orders WHERE id = ?",
            ][$entity] ?? '';
            if ($ownerSql !== '') {
                $oq = $pdo->prepare($ownerSql);
                $oq->execute([$entityId]);
                $ordId = (int) $oq->fetchColumn();
                if ($ordId) _requireOrderAccess($pdo, $user, $ordId);
            }
        }
        if ($entity === 'payment') {
            $pdo->prepare("UPDATE payments SET voucher_path = ? WHERE id = ?")->execute([$url, $entityId]);

            // 老板的规则是「我传了付款凭证就算到账」。但收款默认是 pending（等财务核流水），
            // 不确认的话金额不计入「已收」，订单永远走不到完成，和他说的对不上。
            // 由 admin 亲自传凭证 = 他本人确认过这笔钱到了，直接置为 confirmed。
            // 【必须这么做而不是另立一套「有凭证也算已收」的口径】——否则工作台、应收、
            // 订单状态会各算各的，同一笔钱一处显示已收一处显示未收。全系统只保留 confirmed 一个口径。
            if (($user['role'] ?? '') === 'admin') {
                $pdo->prepare("UPDATE payments SET status = 'confirmed',
                        confirmed_at = COALESCE(confirmed_at, datetime('now','localtime')),
                        confirmed_by = COALESCE(confirmed_by, ?)
                    WHERE id = ? AND status != 'confirmed'")
                    ->execute([(int) $user['id'], $entityId]);
            }

            $oq = $pdo->prepare("SELECT order_id FROM payments WHERE id = ?");
            $oq->execute([$entityId]);
            $povid = (int) $oq->fetchColumn();
            if ($povid) _orderAutoAdvance($pdo, $povid, (int) ($user['id'] ?? 0));
        } elseif ($entity === 'commission') {
            $pdo->prepare("UPDATE commissions SET voucher_path = ? WHERE id = ?")->execute([$url, $entityId]);
        } elseif ($entity === 'contract') {
            $pdo->prepare("UPDATE contracts SET signed_pdf_path = ? WHERE id = ?")->execute([$url, $entityId]);
        } elseif ($entity === 'order') {
            $pdo->prepare("UPDATE orders SET completion_voucher_path = ? WHERE id = ?")->execute([$url, $entityId]);
        } elseif ($entity === 'refund') {
            $pdo->prepare("UPDATE refunds SET voucher_path = ? WHERE id = ?")->execute([$url, $entityId]);
        }
    }
    opLog($pdo, 'voucher', $entityId, 'upload', "{$entity}: {$name}", (int) ($user['id'] ?? 0));
    jsonOk(['url' => $url, 'name' => $f['name']]);
}

// ============ 完成订单 ============
function handle_completeOrder(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('参数缺失');
    _requireOrderAccess($pdo, $user, $id);
    $remark = (string) ($input['remark'] ?? '');
    $now = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE orders SET status='completed', completed_at=?, completion_remark=?,
        updated_at=datetime('now','localtime') WHERE id = ?")
        ->execute([$now, $remark, $id]);
    opLog($pdo, 'order', $id, 'complete', $remark, (int) $user['id']);
    jsonOk();
}

function handle_listSalespersons(PDO $pdo): void
{
    $rows = $pdo->query("SELECT * FROM salespersons ORDER BY id DESC")->fetchAll();
    jsonOk(['items' => $rows]);
}
function handle_createSalesperson(PDO $pdo, array $input, array $user): void
{
    $pdo->prepare("INSERT INTO salespersons (name, type, phone, wechat, commission_default_pct, remark)
        VALUES (?, ?, ?, ?, ?, ?)")
        ->execute([
            trim((string) ($input['name'] ?? '')),
            (string) ($input['type'] ?? 'sales'),
            (string) ($input['phone'] ?? ''),
            (string) ($input['wechat'] ?? ''),
            (float) ($input['commission_default_pct'] ?? 5),
            (string) ($input['remark'] ?? ''),
        ]);
    jsonOk(['id' => (int) $pdo->lastInsertId()]);
}
function handle_updateSalesperson(PDO $pdo, array $input): void
{
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('参数缺失');
    $pdo->prepare("UPDATE salespersons SET name=?, type=?, phone=?, wechat=?, commission_default_pct=?, remark=? WHERE id=?")
        ->execute([
            trim((string) ($input['name'] ?? '')),
            (string) ($input['type'] ?? 'sales'),
            (string) ($input['phone'] ?? ''),
            (string) ($input['wechat'] ?? ''),
            (float) ($input['commission_default_pct'] ?? 5),
            (string) ($input['remark'] ?? ''),
            $id,
        ]);
    jsonOk();
}
function handle_deleteSalesperson(PDO $pdo, array $input): void
{
    $pdo->prepare("DELETE FROM salespersons WHERE id = ?")->execute([(int) ($input['id'] ?? 0)]);
    jsonOk();
}
