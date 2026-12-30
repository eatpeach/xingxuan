<?php

/**
 * 改商机状态的唯一入口：更新 status 的同时记一条流转日志。
 *
 * 状态变更原先散落在 6 个 handler 里各写各的 UPDATE，谁也没记时间，
 * 于是「这单在待派单卡了几天」根本查不出来。统一走这里，以后新增流转点也不会漏记。
 * 状态没变化时不写日志（避免重复提交刷出一堆同状态记录）。
 */
function _setInquiryStatus(PDO $pdo, int $id, string $to, ?int $userId = null): void
{
    $st = $pdo->prepare("SELECT status FROM inquiries WHERE id = ?");
    $st->execute([$id]);
    $from = (string) $st->fetchColumn();
    if ($from === $to) return;

    $pdo->prepare("UPDATE inquiries SET status = ?, updated_at = datetime('now','localtime') WHERE id = ?")
        ->execute([$to, $id]);
    $pdo->prepare("INSERT INTO inquiry_status_logs (inquiry_id, from_status, to_status, user_id) VALUES (?, ?, ?, ?)")
        ->execute([$id, $from, $to, $userId]);
}

/**
 * 某个商机的完整状态流转：每段停留多久。
 * 存量商机没有日志，用建单时间补一条起点，免得前端拿到空数组以为坏了。
 */
function handle_getInquiryStatusFlow(PDO $pdo, array $input): void
{
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('请指定商机');
    $st = $pdo->prepare("SELECT status, created_at FROM inquiries WHERE id = ?");
    $st->execute([$id]);
    $inq = $st->fetch();
    if (!$inq) jsonError('商机不存在', 404);

    $st = $pdo->prepare("SELECT l.from_status, l.to_status, l.created_at, u.name AS user_name
                         FROM inquiry_status_logs l
                         LEFT JOIN users u ON u.id = l.user_id
                         WHERE l.inquiry_id = ? ORDER BY l.id ASC");
    $st->execute([$id]);
    $logs = $st->fetchAll();

    // 起点：建单
    $flow = [[
        'status' => $logs ? (string) ($logs[0]['from_status'] ?: 'draft') : (string) $inq['status'],
        'at' => (string) $inq['created_at'],
        'user_name' => '',
    ]];
    foreach ($logs as $l) {
        $flow[] = [
            'status' => (string) $l['to_status'],
            'at' => (string) $l['created_at'],
            'user_name' => (string) ($l['user_name'] ?? ''),
        ];
    }
    // 每段停留时长（秒）：最后一段算到现在
    $n = count($flow);
    for ($i = 0; $i < $n; $i++) {
        $end = $i + 1 < $n ? strtotime($flow[$i + 1]['at']) : time();
        $flow[$i]['seconds'] = max(0, $end - strtotime($flow[$i]['at']));
    }
    jsonOk(['items' => $flow]);
}

function _loadInquiry(PDO $pdo, int $id, bool $withItems = true): array
{
    $st = $pdo->prepare("SELECT i.*, c.name AS customer_name, c.short_name AS customer_short_name,
                                c.code AS customer_code, c.company AS customer_company
                         FROM inquiries i
                         LEFT JOIN customers c ON c.id = i.customer_id
                         WHERE i.id = ?");
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) jsonError('询价单不存在', 404);
    if ($withItems) {
        $st = $pdo->prepare("SELECT * FROM inquiry_items WHERE inquiry_id = ? ORDER BY line_no ASC, id ASC");
        $st->execute([$id]);
        $row['items'] = $st->fetchAll();
    }
    return $row;
}

function _replaceInquiryItems(PDO $pdo, int $inquiryId, array $items): void
{
    $pdo->prepare("DELETE FROM inquiry_items WHERE inquiry_id = ?")->execute([$inquiryId]);
    $st = $pdo->prepare("INSERT INTO inquiry_items
        (inquiry_id, line_no, product_name, spec, unit, qty, target_price, remark, image_path)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    foreach (array_values($items) as $i => $it) {
        $st->execute([
            $inquiryId,
            (int) ($it['line_no'] ?? ($i + 1)),
            (string) ($it['product_name'] ?? ''),
            (string) ($it['spec'] ?? ''),
            (string) ($it['unit'] ?? '件'),
            (float) ($it['qty'] ?? 1),
            isset($it['target_price']) && $it['target_price'] !== '' ? (float) $it['target_price'] : null,
            (string) ($it['remark'] ?? ''),
            // 从 Excel 里抠出来的需求图（storage 下的相对路径），没有就空串
            (string) ($it['image_path'] ?? ''),
        ]);
    }
}

function handle_listInquiries(PDO $pdo, array $input, array $user): void
{
    $kw = trim((string) ($input['keyword'] ?? ''));
    $status = trim((string) ($input['status'] ?? ''));
    $pool = trim((string) ($input['pool'] ?? ''));
    $cid = (int) ($input['customer_id'] ?? 0);
    $page = pageInt($input['page'] ?? 1, 1);
    $size = pageInt($input['page_size'] ?? 20, 20, 1, 200);

    // 分公司隔离（20261203）：商机跟着客户走
    $bSql = branchCustSql('i.customer_id', $user);
    $where = '1=1' . $bSql;
    $params = [];
    if ($kw !== '') {
        // 支持按 群编号/客户名/简称 搜索
        $where .= " AND (i.no LIKE ? OR i.title LIKE ? OR c.code LIKE ? OR c.name LIKE ? OR c.short_name LIKE ?)";
        $like = "%{$kw}%";
        $params = [$like, $like, $like, $like, $like];
    }
    if ($status === 'not_won') {
        // 未成交 = 除已成交以外的全部（草稿、派单中、待付款…）。筛选项只留「未成交 / 已成交」两个（20261126）
        $where .= " AND i.status != 'won'";
    } elseif ($status !== '') {
        $where .= " AND i.status = ?";
        $params[] = $status;
    }
    if ($cid > 0) {
        $where .= " AND i.customer_id = ?";
        $params[] = $cid;
    }
    /* 20261006：销售走全流程，商机全部可见。
     * 改成「全部可见 + 默认只看自己的」，和客户管理一个套路：
     * mine=1 只看自己的，不传就是全部。
     * 「自己的」= 客户归我 或 商机归我（从公海捡到手的也算）。
     */
    $uid = (int) ($user['id'] ?? 0);
    $mineSql = "(i.customer_id IN (SELECT id FROM customers WHERE owner_id = {$uid}) OR i.owner_id = {$uid})";
    if (!empty($input['mine'])) $where .= " AND {$mineSql}";
    // 创建时间区间筛选。前端传的是 YYYY-MM-DD，止期要补到当天 23:59:59，
    // 否则 created_at 带时分秒时当天的记录会被漏掉
    $createdFrom = trim((string) ($input['created_from'] ?? ''));
    $createdTo = trim((string) ($input['created_to'] ?? ''));
    if ($createdFrom !== '') {
        $where .= " AND i.created_at >= ?";
        $params[] = strlen($createdFrom) <= 10 ? $createdFrom . ' 00:00:00' : $createdFrom;
    }
    if ($createdTo !== '') {
        $where .= " AND i.created_at <= ?";
        $params[] = strlen($createdTo) <= 10 ? $createdTo . ' 23:59:59' : $createdTo;
    }
    if (in_array($pool, ['private', 'public', 'lost'], true)) {
        // 存量行 pool 为 NULL/'' 时按私海处理
        if ($pool === 'private') {
            $where .= " AND COALESCE(NULLIF(i.pool, ''), 'private') = 'private'";
        } else {
            $where .= " AND i.pool = ?";
            $params[] = $pool;
        }
    }
    $sql = "SELECT i.*, c.name AS customer_name, c.short_name AS customer_short_name, c.code AS customer_code,
                   u.name AS creator_name, u.username AS creator_username,
                   uo.name AS owner_name, uo.username AS owner_username,
                   (SELECT COUNT(*) FROM inquiry_items t WHERE t.inquiry_id = i.id) AS items_count,
                   -- 当前状态是什么时候进来的：没有流转记录（存量数据）就回落建单时间
                   COALESCE((SELECT l.created_at FROM inquiry_status_logs l
                              WHERE l.inquiry_id = i.id AND l.to_status = i.status
                              ORDER BY l.id DESC LIMIT 1), i.created_at) AS status_since,
                   (SELECT q.total FROM customer_quotes q WHERE q.inquiry_id = i.id ORDER BY q.id DESC LIMIT 1) AS latest_quote_total,
                   (SELECT q.currency FROM customer_quotes q WHERE q.inquiry_id = i.id ORDER BY q.id DESC LIMIT 1) AS latest_quote_currency,
                   -- 报价生命周期（20260810-12）：列表里要看得见状态、发送时间、有没有过期。
                   -- 沿用上面两行的相关子查询写法（同一张表、同一个 ORDER BY，索引走一样的路），
                   -- 没有改成 JOIN 派生表——那要动已有的两行，收益不抵风险。
                   (SELECT q.status FROM customer_quotes q WHERE q.inquiry_id = i.id ORDER BY q.id DESC LIMIT 1) AS latest_quote_status,
                   (SELECT q.sent_at FROM customer_quotes q WHERE q.inquiry_id = i.id ORDER BY q.id DESC LIMIT 1) AS latest_quote_sent_at,
                   (SELECT q.valid_until FROM customer_quotes q WHERE q.inquiry_id = i.id ORDER BY q.id DESC LIMIT 1) AS latest_quote_valid_until,
                   (SELECT q.deal_status FROM customer_quotes q WHERE q.inquiry_id = i.id ORDER BY q.id DESC LIMIT 1) AS latest_quote_deal_status
                   , c.owner_id AS customer_owner_id
            FROM inquiries i
            LEFT JOIN customers c ON c.id = i.customer_id
            LEFT JOIN users u ON u.id = i.created_by
            LEFT JOIN users uo ON uo.id = i.owner_id
            WHERE {$where} ORDER BY i.id DESC";
    $countSql = "SELECT COUNT(*) FROM inquiries i LEFT JOIN customers c ON c.id = i.customer_id WHERE {$where}";
    $ret = paginate($pdo, $sql, $params, $page, $size, $countSql);
    // 标出哪些是自己的，列表上要能一眼分开
    foreach ($ret['items'] as &$r) {
        $r['is_mine'] = ((int) ($r['owner_id'] ?? 0) === $uid || (int) ($r['customer_owner_id'] ?? 0) === $uid) ? 1 : 0;
    }
    unset($r);
    // 「确认到账」列要的订单信息
    _dealAttachToInquiries($pdo, $ret['items'], $user);
    // 客户税票开了没有（20261127），只读标记
    _taxAttachToInquiries($pdo, $ret['items']);
    $stM = $pdo->prepare("SELECT COUNT(*) FROM inquiries i WHERE {$mineSql}{$bSql}");
    $stM->execute();
    $ret['mine_count'] = (int) $stM->fetchColumn();
    $ret['all_count'] = (int) $pdo->query("SELECT COUNT(*) FROM inquiries i WHERE 1=1{$bSql}")->fetchColumn();
    jsonOk($ret);
}

function handle_getInquiry(PDO $pdo, array $input, array $user): void
{
    $row = _loadInquiry($pdo, (int) ($input['id'] ?? 0), true);
    // 20261006：销售走全流程，商机详情不再按归属拦。
    // 是不是自己的照样标出来，列表和详情都靠它区分
    $row['is_mine'] = (!isSalesScoped($user)
        || (int) ($row['owner_id'] ?? 0) === (int) $user['id']) ? 1 : 0;
    jsonOk(['data' => $row]);
}


const PAYMENT_CHANNELS = ['company', 'private_idr', 'private_cny', 'factory'];

/** 付款方式：老值 private 按币种归到印尼盾 / 人民币私户 */
function normPaymentChannel($v, string $currency = 'IDR'): string
{
    $v = (string) $v;
    if ($v === 'private') return strtoupper($currency) === 'CNY' ? 'private_cny' : 'private_idr';
    return in_array($v, PAYMENT_CHANNELS, true) ? $v : '';
}

/** 从请求里取商机的运费 / 付款方式（没传的字段沿用 $row）。运费带了就按它的口径（含税 / 不含税）换成不含税入库 */
function _inquiryDealTerms(array $input, array $row, string $currency): array
{
    $freight = (float) ($row['freight_amount'] ?? 0);
    if (array_key_exists('freight_amount', $input)) {
        [, $pf] = priceInclFromInput($input, $row);
        $freight = priceStored(max(0.0, (float) $input['freight_amount']), $pf);
    }
    $channel = array_key_exists('payment_channel', $input)
        ? normPaymentChannel($input['payment_channel'], $currency)
        : normPaymentChannel($row['payment_channel'] ?? '', $currency);
    $account = array_key_exists('payment_account_id', $input)
        ? ((int) $input['payment_account_id'] ?: null)
        : (!empty($row['payment_account_id']) ? (int) $row['payment_account_id'] : null);
    // 客户直付工厂：不选、也不显示我方任何银行账号
    if ($channel === 'factory') $account = null;
    return [
        'freight_mode' => array_key_exists('freight_mode', $input) ? freightMode($input['freight_mode']) : freightMode($row['freight_mode'] ?? 'collect'),
        'freight_amount' => $freight,
        'payment_channel' => $channel,
        'payment_account_id' => $account,
    ];
}

/**
 * 商机上的运费 / 付款方式改了 → 同步到它的报价单。
 * 运费变了要重新分摊、重算总价（并同步订单金额）；已开的发票金额对不上了，作废逼着重开。
 */
function _inquirySyncDealTerms(PDO $pdo, int $id, array $row, array $terms, array $user): int
{
    $freightChanged = $terms['freight_mode'] !== freightMode($row['freight_mode'] ?? 'collect')
        || abs($terms['freight_amount'] - (float) ($row['freight_amount'] ?? 0)) > 0.001;
    $payChanged = $terms['payment_channel'] !== normPaymentChannel($row['payment_channel'] ?? '', (string) ($row['currency'] ?? 'IDR'))
        || (int) $terms['payment_account_id'] !== (int) ($row['payment_account_id'] ?? 0);
    if (!$freightChanged && !$payChanged) return 0;

    $st = $pdo->prepare("SELECT id, total, invoice_no FROM customer_quotes WHERE inquiry_id = ?");
    $st->execute([$id]);
    $n = 0;
    foreach ($st->fetchAll() as $q) {
        $qid = (int) $q['id'];
        if ($payChanged) {
            $pdo->prepare("UPDATE customer_quotes SET payment_channel = ?, payment_account_id = ? WHERE id = ?")
                ->execute([$terms['payment_channel'], $terms['payment_account_id'], $qid]);
        }
        if ($freightChanged) {
            $pdo->prepare("UPDATE customer_quotes SET freight_mode = ?, freight_amount = ? WHERE id = ?")
                ->execute([$terms['freight_mode'], $terms['freight_amount'], $qid]);
            $newTotal = quoteApplyFreight($pdo, $qid);
            if (!empty($q['invoice_no']) && abs($newTotal - (float) $q['total']) > 0.001) {
                $pdo->prepare("UPDATE customer_quotes SET invoice_void_at = datetime('now','localtime'),
                        invoice_void_reason = ?, invoice_rev = COALESCE(invoice_rev, 0) + 1,
                        invoice_no = '', invoice_amount = NULL, invoice_issued_at = NULL, invoice_due_at = NULL WHERE id = ?")
                    ->execute([sprintf('运费变更作废原发票 %s', $q['invoice_no']), $qid]);
            }
        }
        $n++;
    }
    opLog($pdo, 'inquiry', $id, 'sync_deal_terms', json_encode($terms, JSON_UNESCAPED_UNICODE) . " → {$n} 张报价", (int) $user['id']);
    return $n;
}

/** 报价单已锁定时，销售不能再改运费（会改动客户价格）；管理员不限 */
function _inquiryGuardLockedFreight(PDO $pdo, int $id, array $row, array $terms, array $user): void
{
    if (quoteCanEditLocked($user)) return;
    $freightChanged = $terms['freight_mode'] !== freightMode($row['freight_mode'] ?? 'collect')
        || abs($terms['freight_amount'] - (float) ($row['freight_amount'] ?? 0)) > 0.001;
    if (!$freightChanged) return;
    $st = $pdo->prepare("SELECT * FROM customer_quotes WHERE inquiry_id = ?");
    $st->execute([$id]);
    foreach ($st->fetchAll() as $q) {
        if (quoteIsLocked($pdo, $q)) {
            jsonError("报价单 {$q['no']} 已提交锁定，不能再改运费。需要调整请联系管理员，或新建商机重新报价");
        }
    }
}

function handle_createInquiry(PDO $pdo, array $input, array $user): void
{
    $cid = (int) ($input['customer_id'] ?? 0);
    if ($cid <= 0) jsonError('请选择客户');
    $st = $pdo->prepare("SELECT id FROM customers WHERE id = ?");
    $st->execute([$cid]);
    if (!$st->fetchColumn()) jsonError('客户不存在');

    $items = $input['items'] ?? [];
    if (!is_array($items) || empty($items)) jsonError('明细不能为空');

    // 默认价外加税：销售填的价就是净价，VAT 加上去。
    // 原先默认 1（价内含税）会从填的价里倒推扣出税额，跟销售的心理预期正好相反。
    $taxIncluded = isset($input['tax_included']) ? (int) (bool) $input['tax_included'] : 0;
    $taxRate = isset($input['tax_rate']) ? (float) $input['tax_rate'] : 0.11;
    $currency = strtoupper((string) ($input['currency'] ?? 'IDR'));
    if (!in_array($currency, ['IDR', 'CNY'], true)) $currency = 'IDR';

    $terms = _inquiryDealTerms($input, ['tax_rate' => $taxRate, 'tax_included' => $taxIncluded], $currency);
    // 按含税价报的单（20261230）：之后这个商机里填的成本价、售价、运费都是含税数，见 includes/price_basis.php
    $incl = !empty($input['price_incl_tax']) && $taxRate > 0 && !$taxIncluded ? 1 : 0;
    $no = nextInquiryNo($pdo);
    $st = $pdo->prepare("INSERT INTO inquiries
        (no, customer_id, title, status, deadline, remark, created_by, tax_included, tax_rate, currency, price_incl_tax,
         freight_mode, freight_amount, payment_channel, payment_account_id)
        VALUES (?, ?, ?, 'draft', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $st->execute([
        $no,
        $cid,
        (string) ($input['title'] ?? ''),
        $input['deadline'] ?? null,
        (string) ($input['remark'] ?? ''),
        (int) $user['id'],
        $taxIncluded,
        $taxRate,
        $currency,
        $incl,
        $terms['freight_mode'],
        $terms['freight_amount'],
        $terms['payment_channel'],
        $terms['payment_account_id'],
    ]);
    $id = (int) $pdo->lastInsertId();
    _replaceInquiryItems($pdo, $id, $items);
    opLog($pdo, 'inquiry', $id, 'create', $no, (int) $user['id']);
    jsonOk(['id' => $id, 'no' => $no]);
}

/**
 * 只调整商机明细的显示顺序（20260824）
 *
 * 为什么不走 updateInquiry：那条是「删光重建」，行 id 会变，
 * 而 supplier_quote_items.inquiry_item_id 是按 id 关联的，重建会把已收到的供应商报价全打散。
 * 本接口只 UPDATE line_no，不动 id、不动内容，所以【已派单的商机也能安全排序】。
 */
function handle_reorderInquiryItems(PDO $pdo, array $input, array $user): void
{
    $iid = (int) ($input['inquiry_id'] ?? $input['id'] ?? 0);
    if (!$iid) jsonError('请指定商机');
    $ids = $input['item_ids'] ?? $input['ids'] ?? [];
    if (!is_array($ids) || empty($ids)) jsonError('缺少排序结果');
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

    // 只接受属于该商机的行，防越权改别人的单
    $st = $pdo->prepare("SELECT id FROM inquiry_items WHERE inquiry_id = ?");
    $st->execute([$iid]);
    $own = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if (empty($own)) jsonError('该商机没有明细');

    $ordered = array_values(array_filter($ids, fn ($x) => in_array($x, $own, true)));
    // 前端没传到的行（理论上不该有）按原顺序补在后面，避免丢行
    foreach ($own as $x) {
        if (!in_array($x, $ordered, true)) $ordered[] = $x;
    }

    $pdo->beginTransaction();
    try {
        $up = $pdo->prepare("UPDATE inquiry_items SET line_no = ? WHERE id = ? AND inquiry_id = ?");
        foreach ($ordered as $i => $itemId) {
            $up->execute([$i + 1, $itemId, $iid]);
        }
        $pdo->prepare("UPDATE inquiries SET updated_at = datetime('now','localtime') WHERE id = ?")->execute([$iid]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonError('排序保存失败：' . $e->getMessage(), 500);
    }

    opLog($pdo, 'inquiry', $iid, 'reorder_items', count($ordered) . ' 行', (int) ($user['id'] ?? 0));
    jsonOk(['count' => count($ordered)]);
}

function handle_updateInquiry(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $row = _loadInquiry($pdo, $id, false);
    if (!in_array($row['status'], ['draft', 'to_dispatch'], true)) {
        jsonError('当前状态不允许修改');
    }
    $taxIncluded = isset($input['tax_included']) ? (int) (bool) $input['tax_included'] : (int) $row['tax_included'];
    $taxRate = isset($input['tax_rate']) ? (float) $input['tax_rate'] : (float) $row['tax_rate'];
    $currency = strtoupper((string) ($input['currency'] ?? $row['currency']));
    if (!in_array($currency, ['IDR', 'CNY'], true)) $currency = 'IDR';

    $terms = _inquiryDealTerms($input, $row, $currency);
    _inquiryGuardLockedFreight($pdo, $id, $row, $terms, $user);
    $pdo->prepare("UPDATE inquiries SET freight_mode=?, freight_amount=?, payment_channel=?, payment_account_id=? WHERE id = ?")
        ->execute([$terms['freight_mode'], $terms['freight_amount'], $terms['payment_channel'], $terms['payment_account_id'], $id]);
    $st = $pdo->prepare("UPDATE inquiries SET customer_id=?, title=?, deadline=?, remark=?,
        tax_included=?, tax_rate=?, currency=?,
        updated_at=datetime('now','localtime') WHERE id = ?");
    $st->execute([
        (int) ($input['customer_id'] ?? $row['customer_id']),
        (string) ($input['title'] ?? ''),
        $input['deadline'] ?? null,
        (string) ($input['remark'] ?? ''),
        $taxIncluded,
        $taxRate,
        $currency,
        $id,
    ]);
    if (isset($input['items']) && is_array($input['items'])) {
        _replaceInquiryItems($pdo, $id, $input['items']);
    }

    // 税点 / 币种改了，直接同步到已生成的对客报价单。
    // 打印页的净额、税额、价税合计都是按 tax_included + tax_rate 实时算的（QuotePrint/InvoicePrint），
    // 所以同步这几列就够了，不需要重新生成报价——重新生成会先删旧报价，
    // 而 orders.quote_id 是 ON DELETE CASCADE，会连带删掉订单/收款/返佣（20260808-05 号单），
    // 有订单的单子因此被硬拦，导致「改了税点却改不动报价单和发票」这个死循环。
    $taxChanged = $taxIncluded !== (int) $row['tax_included']
        || abs($taxRate - (float) $row['tax_rate']) > 1e-9
        || $currency !== strtoupper((string) $row['currency']);
    $syncedQuotes = 0;
    if ($taxChanged) {
        $up = $pdo->prepare("UPDATE customer_quotes SET tax_included=?, tax_rate=?, currency=?,
            updated_at=datetime('now','localtime') WHERE inquiry_id = ?");
        $up->execute([$taxIncluded, $taxRate, $currency, $id]);
        $syncedQuotes = $up->rowCount();
        // 订单币种跟着走，免得财务页和报价单显示的货币对不上
        $pdo->prepare("UPDATE orders SET currency = ? WHERE quote_id IN
            (SELECT id FROM customer_quotes WHERE inquiry_id = ?)")->execute([$currency, $id]);
        opLog($pdo, 'inquiry', $id, 'sync_tax_to_quotes', "含税={$taxIncluded} 税率={$taxRate} {$currency} → {$syncedQuotes} 张报价", (int) $user['id']);
    }

    $syncedQuotes = max($syncedQuotes, _inquirySyncDealTerms($pdo, $id, $row, $terms, $user));
    opLog($pdo, 'inquiry', $id, 'update', '', (int) $user['id']);
    jsonOk(['id' => $id, 'synced_quotes' => $syncedQuotes]);
}

// 编辑基础信息（名称/截止/备注），任意状态可改
function handle_updateInquiryBasic(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $row = _loadInquiry($pdo, $id, false);

    // 税点 / 币种也放在这里改：handle_updateInquiry 只允许 draft/to_dispatch 状态动，
    // 但税点填错往往是开票时才发现的，那时商机早过了那两个状态，
    // 不放开就只能作废订单重来（05 号单的硬拦），代价太大。
    $taxIncluded = isset($input['tax_included']) ? (int) (bool) $input['tax_included'] : (int) $row['tax_included'];
    $taxRate = isset($input['tax_rate']) ? (float) $input['tax_rate'] : (float) $row['tax_rate'];
    $currency = strtoupper((string) ($input['currency'] ?? $row['currency']));
    if (!in_array($currency, ['IDR', 'CNY'], true)) $currency = 'IDR';

    $terms = _inquiryDealTerms($input, $row, $currency);
    _inquiryGuardLockedFreight($pdo, $id, $row, $terms, $user);
    $pdo->prepare("UPDATE inquiries SET freight_mode=?, freight_amount=?, payment_channel=?, payment_account_id=? WHERE id = ?")
        ->execute([$terms['freight_mode'], $terms['freight_amount'], $terms['payment_channel'], $terms['payment_account_id'], $id]);
    $st = $pdo->prepare("UPDATE inquiries SET title=?, deadline=?, remark=?,
        tax_included=?, tax_rate=?, currency=?,
        updated_at=datetime('now','localtime') WHERE id = ?");
    $st->execute([
        (string) ($input['title'] ?? ''),
        $input['deadline'] ?? null,
        (string) ($input['remark'] ?? ''),
        $taxIncluded,
        $taxRate,
        $currency,
        $id,
    ]);

    // 同步到已生成的报价单（打印页按这几列实时算税额，不必重新生成报价）
    $taxChanged = $taxIncluded !== (int) $row['tax_included']
        || abs($taxRate - (float) $row['tax_rate']) > 1e-9
        || $currency !== strtoupper((string) $row['currency']);
    $syncedQuotes = 0;
    if ($taxChanged) {
        $up = $pdo->prepare("UPDATE customer_quotes SET tax_included=?, tax_rate=?, currency=?,
            updated_at=datetime('now','localtime') WHERE inquiry_id = ?");
        $up->execute([$taxIncluded, $taxRate, $currency, $id]);
        $syncedQuotes = $up->rowCount();
        $pdo->prepare("UPDATE orders SET currency = ? WHERE quote_id IN
            (SELECT id FROM customer_quotes WHERE inquiry_id = ?)")->execute([$currency, $id]);
        opLog($pdo, 'inquiry', $id, 'sync_tax_to_quotes', "含税={$taxIncluded} 税率={$taxRate} {$currency} → {$syncedQuotes} 张报价", (int) $user['id']);
    }

    $syncedQuotes = max($syncedQuotes, _inquirySyncDealTerms($pdo, $id, $row, $terms, $user));
    opLog($pdo, 'inquiry', $id, 'update_basic', '', (int) $user['id']);
    jsonOk(['id' => $id, 'synced_quotes' => $syncedQuotes]);
}

// 交付流程信息（收货信息/生产排期/预计交付/备注）
function handle_saveInquiryDelivery(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    _loadInquiry($pdo, $id, false);
    $st = $pdo->prepare("UPDATE inquiries SET delivery_receiver=?, delivery_schedule=?,
        delivery_expected_at=?, delivery_remark=?, updated_at=datetime('now','localtime') WHERE id = ?");
    $st->execute([
        (string) ($input['delivery_receiver'] ?? ''),
        (string) ($input['delivery_schedule'] ?? ''),
        $input['delivery_expected_at'] ?? null,
        (string) ($input['delivery_remark'] ?? ''),
        $id,
    ]);
    opLog($pdo, 'inquiry', $id, 'save_delivery', '', (int) $user['id']);
    jsonOk(['id' => $id]);
}

/**
 * 删商机。
 *
 * ⚠ 不能只 DELETE FROM inquiries：customer_quotes.inquiry_id 上**没有外键约束**
 * （supplier_quotes 同理），只删商机的话报价单会留下来，挂在它下面的订单、合同、
 * 收款、返佣、退款也跟着留着，Dashboard 和财务管理照样统计得到——就是「删了还有残留」。
 * 这里显式把报价单删掉，orders 那条链靠 customer_quotes 的 CASCADE 带走。
 */
function handle_deleteInquiry(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('请指定商机');

    $st = $pdo->prepare("SELECT no FROM inquiries WHERE id = ?");
    $st->execute([$id]);
    $no = (string) $st->fetchColumn();
    if ($no === '') jsonError('商机不存在', 404);

    // 有钱的单子不许删：删了收款和返佣一起没，且不可恢复（同 20260808-05 的底线）
    $st = $pdo->prepare("SELECT
            COALESCE((SELECT COUNT(*) FROM payments p
                        JOIN orders o ON o.id = p.order_id
                        JOIN customer_quotes q ON q.id = o.quote_id
                       WHERE q.inquiry_id = ?), 0),
            COALESCE((SELECT COUNT(*) FROM commissions cm
                        JOIN orders o ON o.id = cm.order_id
                        JOIN customer_quotes q ON q.id = o.quote_id
                       WHERE q.inquiry_id = ?), 0)");
    $st->execute([$id, $id]);
    [$payCnt, $commCnt] = array_values($st->fetch(PDO::FETCH_NUM));
    if ((int) $payCnt > 0 || (int) $commCnt > 0) {
        $d = [];
        if ($payCnt > 0) $d[] = "收款 {$payCnt} 笔";
        if ($commCnt > 0) $d[] = "返佣 {$commCnt} 条";
        jsonError("该商机下已有" . implode('、', $d) . "，不能删除。请先在财务管理里处理（退款 / 删除记录），或改为关闭商机。");
    }

    $pdo->beginTransaction();
    try {
        // 报价单 → 订单 → 合同/收款/返佣/退款 全靠这一条的 CASCADE 带走
        $pdo->prepare("DELETE FROM customer_quotes WHERE inquiry_id = ?")->execute([$id]);
        // 供应商报价的 inquiry_id 同样没有外键，也得显式删
        $pdo->prepare("DELETE FROM supplier_quotes WHERE inquiry_id = ?")->execute([$id]);
        // 商机本体：inquiry_items / inquiry_attachments / dispatches / status_logs 有 CASCADE
        $pdo->prepare("DELETE FROM inquiries WHERE id = ?")->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonError('删除失败：' . $e->getMessage());
    }
    opLog($pdo, 'inquiry', $id, 'delete', $no, (int) ($user['id'] ?? 0));
    jsonOk();
}

function handle_exportInquiryExcel(PDO $pdo, array $input): void
{
    $iid = (int) ($input['id'] ?? 0);
    if (!$iid) jsonError('请指定询价单');

    $st = $pdo->prepare("SELECT i.*, c.name as customer_name, c.company as customer_company, c.code as customer_code
                         FROM inquiries i LEFT JOIN customers c ON c.id = i.customer_id
                         WHERE i.id = ?");
    $st->execute([$iid]);
    $inq = $st->fetch();
    if (!$inq) jsonError('询价单不存在', 404);

    $st = $pdo->prepare("SELECT * FROM inquiry_items WHERE inquiry_id = ? ORDER BY line_no ASC, id ASC");
    $st->execute([$iid]);
    $items = $st->fetchAll();

    $currency = $inq['currency'] ?: 'IDR';
    $sym = $currency === 'CNY' ? '¥' : 'Rp';
    $curName = $currency === 'CNY' ? '人民币' : '印尼盾';
    $taxLabel = ((int) $inq['tax_included']) ? '含税' : '不含税';
    $taxPctRaw = (float) $inq['tax_rate'] * 100;
    $taxPct = rtrim(rtrim(number_format($taxPctRaw, 2, '.', ''), '0'), '.');

    $companyName = getSetting($pdo, 'company_name', '星选建材');

    require_once __DIR__ . '/../../includes/xlsx.php';
    $b = new XlsxBuilder('询价单');
    // 列宽（10 列）：序号 / 产品名 / 规格 / 数量 / 单位 / 品牌 / 型号 / 单价 / 货期 / 备注
    $colWidths = [6, 28, 26, 10, 8, 16, 18, 14, 12, 22];
    $b->setColWidths($colWidths);

    // 标题（合并 A1:J1）
    $title = "{$companyName}  询价单  {$inq['no']}";
    $b->mergeRange('A1:J1', $title, XlsxBuilder::S_TITLE, 36);

    // 元信息块（两列 K-V，跨 A:J）
    $customerName = trim(($inq['customer_name'] ?? '') . ($inq['customer_company'] ? ' / ' . $inq['customer_company'] : ''));
    $createdDate = !empty($inq['created_at']) ? substr($inq['created_at'], 0, 10) : date('Y-m-d');

    $metaPairs = [
        ['询价单号', $inq['no']],
        ['创建日期', $createdDate],
        ['标题', (string) $inq['title']],
        ['客户', $customerName ?: '-'],
        ['货币', "{$currency}（{$curName}） {$sym}"],
        ['报价口径', "{$taxLabel}，VAT {$taxPct}%"],
    ];
    if (!empty($inq['deadline'])) {
        $metaPairs[] = ['报价截止', $inq['deadline']];
    }
    if (!empty($inq['remark'])) {
        $metaPairs[] = ['备注', $inq['remark']];
    }

    // 元信息每行：A=key, B:E=value(merged), F=key, G:J=value(merged)；备注等长内容单独占一行 A=k, B:J=v
    // 把内容长的 / 含换行的（如备注、标题）单独一行铺满
    $shortPairs = [];
    $longPairs = [];
    foreach ($metaPairs as $pair) {
        $isLong = mb_strlen((string) $pair[1], 'UTF-8') > 30 || strpos((string) $pair[1], "\n") !== false;
        if ($isLong) $longPairs[] = $pair;
        else $shortPairs[] = $pair;
    }

    $widthBE = $colWidths[1] + $colWidths[2] + $colWidths[3] + $colWidths[4];
    $widthGJ = $colWidths[5] + $colWidths[6] + $colWidths[7] + $colWidths[8] + $colWidths[9];
    $widthBJ = $widthBE + $widthGJ;

    $i = 0;
    while ($i < count($shortPairs)) {
        $left = $shortPairs[$i];
        $right = $shortPairs[$i + 1] ?? null;
        if ($right) {
            $cells = [
                ['val' => $left[0], 'style' => XlsxBuilder::S_META_K],
                ['val' => $left[1], 'style' => XlsxBuilder::S_META_V],
                ['val' => '', 'style' => XlsxBuilder::S_META_V],
                ['val' => '', 'style' => XlsxBuilder::S_META_V],
                ['val' => '', 'style' => XlsxBuilder::S_META_V],
                ['val' => $right[0], 'style' => XlsxBuilder::S_META_K],
                ['val' => $right[1], 'style' => XlsxBuilder::S_META_V],
                ['val' => '', 'style' => XlsxBuilder::S_META_V],
                ['val' => '', 'style' => XlsxBuilder::S_META_V],
                ['val' => '', 'style' => XlsxBuilder::S_META_V],
            ];
            $lL = _xlsxEstimateLines((string) $left[1], $widthBE);
            $lR = _xlsxEstimateLines((string) $right[1], $widthGJ);
            $h = max(22, max($lL, $lR) * 16 + 6);
            $b->row($cells, XlsxBuilder::S_DEFAULT, $h);
            $r = _xlsxRowIdx($b);
            _xlsxAddMerge($b, "B{$r}:E{$r}");
            _xlsxAddMerge($b, "G{$r}:J{$r}");
            $i += 2;
        } else {
            $cells = [['val' => $left[0], 'style' => XlsxBuilder::S_META_K]];
            for ($k = 0; $k < 9; $k++) {
                $cells[] = ['val' => $k === 0 ? $left[1] : '', 'style' => XlsxBuilder::S_META_V];
            }
            $lines = _xlsxEstimateLines((string) $left[1], $widthBJ);
            $h = max(22, $lines * 16 + 6);
            $b->row($cells, XlsxBuilder::S_DEFAULT, $h);
            $r = _xlsxRowIdx($b);
            _xlsxAddMerge($b, "B{$r}:J{$r}");
            $i++;
        }
    }
    // 长内容（标题 / 备注 / 长客户）单独成行，A=key + B:J=value
    foreach ($longPairs as $pair) {
        $cells = [['val' => $pair[0], 'style' => XlsxBuilder::S_META_K]];
        for ($k = 0; $k < 9; $k++) {
            $cells[] = ['val' => $k === 0 ? $pair[1] : '', 'style' => XlsxBuilder::S_META_V];
        }
        $lines = _xlsxEstimateLines((string) $pair[1], $widthBJ);
        $h = max(22, $lines * 16 + 6);
        $b->row($cells, XlsxBuilder::S_DEFAULT, $h);
        $r = _xlsxRowIdx($b);
        _xlsxAddMerge($b, "B{$r}:J{$r}");
    }

    // 空行
    $b->emptyRow(8);

    // 表头
    $b->row(
        ['序号', '产品名', '规格', '需求数量', '单位', '品牌', '型号', "单价({$sym})", '货期', '备注'],
        XlsxBuilder::S_HEADER,
        30,
    );

    // 数据行（按内容估算行高，让长规格 / 长产品名一次性展示）
    foreach ($items as $it) {
        $rowVals = [
            (string) $it['line_no'],
            (string) $it['product_name'],
            (string) $it['spec'],
            (string) $it['qty'],
            (string) $it['unit'],
            '', '', '', '', '',
        ];
        $maxLines = 1;
        foreach ($rowVals as $cIdx => $v) {
            if ($v === '') continue;
            $lines = _xlsxEstimateLines($v, $colWidths[$cIdx] ?? 12);
            if ($lines > $maxLines) $maxLines = $lines;
        }
        $rowHeight = max(24, $maxLines * 16 + 6); // 16pt per line + 6pt padding

        $b->row([
            ['val' => (int) $it['line_no'], 'style' => XlsxBuilder::S_DATA_CENTER],
            ['val' => (string) $it['product_name'], 'style' => XlsxBuilder::S_DATA_LEFT],
            ['val' => (string) $it['spec'], 'style' => XlsxBuilder::S_DATA_LEFT],
            ['val' => (float) $it['qty'], 'style' => XlsxBuilder::S_DATA_CENTER],
            ['val' => (string) $it['unit'], 'style' => XlsxBuilder::S_DATA_CENTER],
            ['val' => '', 'style' => XlsxBuilder::S_DATA_CENTER],
            ['val' => '', 'style' => XlsxBuilder::S_DATA_CENTER],
            ['val' => '', 'style' => XlsxBuilder::S_DATA_CENTER],
            ['val' => '', 'style' => XlsxBuilder::S_DATA_CENTER],
            ['val' => '', 'style' => XlsxBuilder::S_DATA_CENTER],
        ], XlsxBuilder::S_DATA_CENTER, $rowHeight);
    }

    // 合计行（A:G 合并显示「合计」，H/I/J 留给供应商）
    $totalCells = [];
    $totalCells[] = ['val' => '合计', 'style' => XlsxBuilder::S_TOTAL];
    for ($k = 0; $k < 6; $k++) $totalCells[] = ['val' => '', 'style' => XlsxBuilder::S_TOTAL];
    $totalCells[] = ['val' => '', 'style' => XlsxBuilder::S_DATA_CENTER];
    $totalCells[] = ['val' => '', 'style' => XlsxBuilder::S_DATA_CENTER];
    $totalCells[] = ['val' => '', 'style' => XlsxBuilder::S_DATA_CENTER];
    $b->row($totalCells, XlsxBuilder::S_TOTAL, 28);
    $r = _xlsxRowIdx($b);
    _xlsxAddMerge($b, "A{$r}:G{$r}");

    // 说明
    $b->emptyRow(6);
    $note1 = '说明：请在「品牌 / 型号 / 单价 / 货期 / 备注」列填写报价，填完发回销售。';
    $note2 = "本次询价使用 {$currency}（{$curName}），单价为{$taxLabel}口径，VAT {$taxPct}%。";
    $b->row([['val' => $note1, 'style' => XlsxBuilder::S_NOTE]]);
    _xlsxAddMerge($b, 'A' . _xlsxRowIdx($b) . ':J' . _xlsxRowIdx($b));
    $b->row([['val' => $note2, 'style' => XlsxBuilder::S_NOTE]]);
    _xlsxAddMerge($b, 'A' . _xlsxRowIdx($b) . ':J' . _xlsxRowIdx($b));

    $filename = '询价_' . $inq['no'] . '_' . date('Ymd') . '.xlsx';
    $b->emit($filename);
    exit;
}

/**
 * 估算字符串在指定列宽（Excel 字符宽度单位）下需要几行
 * CJK 计 2，其他计 1，强制换行(\n)按行切，每行再按宽度向上取整
 */
function _xlsxEstimateLines(string $text, float $colWidth): int
{
    if ($text === '') return 1;
    $segments = preg_split('/\\r?\\n/u', $text) ?: [$text];
    $totalLines = 0;
    foreach ($segments as $seg) {
        $w = 0.0;
        $len = mb_strlen($seg, 'UTF-8');
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($seg, $i, 1, 'UTF-8');
            // 简单判断：码点 > 127 视为宽字符（CJK / 全角）
            $w += (mb_ord($ch, 'UTF-8') > 127) ? 2.0 : 1.0;
        }
        // colWidth 是 Excel 默认字号下 ≈ 字符数，预留一点 padding
        $effective = max(1.0, $colWidth - 1);
        $lines = (int) ceil($w / $effective);
        $totalLines += max(1, $lines);
    }
    return max(1, $totalLines);
}

// XlsxBuilder 内部 rowIdx / merges 是 private，下面两个小辅助通过反射访问，避免改类暴露 setter
function _xlsxRowIdx(XlsxBuilder $b): int
{
    $rp = new ReflectionProperty(XlsxBuilder::class, 'rowIdx');
    $rp->setAccessible(true);
    return (int) $rp->getValue($b);
}
function _xlsxAddMerge(XlsxBuilder $b, string $range): void
{
    $rp = new ReflectionProperty(XlsxBuilder::class, 'merges');
    $rp->setAccessible(true);
    $arr = $rp->getValue($b);
    $arr[] = $range;
    $rp->setValue($b, $arr);
}

/**
 * 派单（支持按行拆分，20260824）
 *
 * 真实流程是「电缆派给 A 家、管材派给 B 家」，不是整单群发。
 * 传 item_ids 就只把这几行派给选中的供应商；不传 = 整单（兼容老行为）。
 * 同一家可以分多次派不同的行，范围会累加（不会把上次派的覆盖掉）。
 */
function handle_dispatchInquiry(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $row = _loadInquiry($pdo, $id, true);
    if (empty($row['items'])) jsonError('询价单无明细，无法派单');

    $supplierIds = $input['supplier_ids'] ?? [];
    if (!is_array($supplierIds) || empty($supplierIds)) jsonError('请选择供应商');
    $expireDays = max(1, (int) ($input['expire_days'] ?? 7));

    // 本次派单覆盖的明细行；只接受属于本商机的行
    $ownItemIds = array_map(fn ($it) => (int) $it['id'], $row['items']);
    $itemIds = $input['item_ids'] ?? [];
    $itemIds = is_array($itemIds)
        ? array_values(array_intersect(array_map('intval', $itemIds), $ownItemIds))
        : [];
    // 没勾行 = 整单派
    $scoped = !empty($itemIds);
    $effectiveItems = $scoped ? $itemIds : $ownItemIds;

    $st = $pdo->prepare("SELECT id, supplier_id FROM dispatches WHERE inquiry_id = ?");
    $st->execute([$id]);
    $existingMap = [];
    foreach ($st->fetchAll() as $d) $existingMap[(int) $d['supplier_id']] = (int) $d['id'];

    $created = [];
    $updated = [];
    $ins = $pdo->prepare("INSERT INTO dispatches
        (inquiry_id, supplier_id, token, token_expire_at, status, sent_at)
        VALUES (?, ?, ?, datetime('now','localtime','+{$expireDays} days'), 'sent', datetime('now','localtime'))");
    $insItem = $pdo->prepare("INSERT OR IGNORE INTO dispatch_items (dispatch_id, inquiry_item_id) VALUES (?, ?)");
    $supExist = $pdo->prepare("SELECT id FROM suppliers WHERE id = ?");

    foreach ($supplierIds as $sid) {
        $sid = (int) $sid;
        if ($sid <= 0) continue;
        $supExist->execute([$sid]);
        if (!$supExist->fetchColumn()) continue;

        if (isset($existingMap[$sid])) {
            // 这家已经派过了：不重复建单，只把本次勾的行【追加】进它的范围
            $did = $existingMap[$sid];
            if ($scoped) {
                // 老派单是「整单」（没有 dispatch_items 记录）时，追加范围没有意义 —— 它本来就全包
                $cnt = $pdo->prepare("SELECT COUNT(*) FROM dispatch_items WHERE dispatch_id = ?");
                $cnt->execute([$did]);
                if ((int) $cnt->fetchColumn() > 0) {
                    foreach ($itemIds as $iid) $insItem->execute([$did, $iid]);
                    $updated[] = ['dispatch_id' => $did, 'supplier_id' => $sid, 'added' => count($itemIds)];
                }
            }
            continue;
        }

        $token = genShareToken();
        $ins->execute([$id, $sid, $token]);
        $did = (int) $pdo->lastInsertId();
        if ($scoped) {
            foreach ($itemIds as $iid) $insItem->execute([$did, $iid]);
        }
        $created[] = [
            'id' => $did, 'supplier_id' => $sid, 'token' => $token,
            'items_count' => count($effectiveItems), 'scoped' => $scoped ? 1 : 0,
        ];
    }

    if (in_array($row['status'], ['draft', 'to_dispatch'], true)) {
        _setInquiryStatus($pdo, $id, 'dispatching', (int) ($user['id'] ?? 0) ?: null);
    }
    opLog($pdo, 'inquiry', $id, 'dispatch',
        sprintf('派给 %d 家%s', count($created), $scoped ? '（' . count($itemIds) . ' 行）' : '（整单）'),
        (int) $user['id']);
    jsonOk(['created' => $created, 'updated' => $updated, 'scoped' => $scoped, 'item_count' => count($effectiveItems)]);
}

/** 某次派单覆盖了哪几行（空 = 整单） */
function _dispatchItemIds(PDO $pdo, int $dispatchId): array
{
    $st = $pdo->prepare("SELECT inquiry_item_id FROM dispatch_items WHERE dispatch_id = ?");
    $st->execute([$dispatchId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * 派单覆盖情况：哪几行还没派给任何供应商、每行分别派给了谁。
 * 长清单按类拆派时，最容易出的错就是漏掉几行没派 —— 这个接口就是防这个。
 */
function handle_getDispatchCoverage(PDO $pdo, array $input): void
{
    $id = (int) ($input['id'] ?? $input['inquiry_id'] ?? 0);
    if (!$id) jsonError('请指定商机');

    $st = $pdo->prepare("SELECT id, line_no, product_name, spec, unit, qty, image_path
                         FROM inquiry_items WHERE inquiry_id = ? ORDER BY line_no ASC, id ASC");
    $st->execute([$id]);
    $items = $st->fetchAll();

    $st = $pdo->prepare("SELECT d.id, d.supplier_id, s.name AS supplier_name,
                                (SELECT COUNT(*) FROM dispatch_items di WHERE di.dispatch_id = d.id) AS scoped_count
                         FROM dispatches d LEFT JOIN suppliers s ON s.id = d.supplier_id
                         WHERE d.inquiry_id = ?");
    $st->execute([$id]);
    $dispatches = $st->fetchAll();

    $cover = [];   // inquiry_item_id => [supplier_name...]
    foreach ($dispatches as $d) {
        $name = (string) ($d['supplier_name'] ?: ('供应商#' . $d['supplier_id']));
        if ((int) $d['scoped_count'] === 0) {
            // 整单派：覆盖所有行
            foreach ($items as $it) $cover[(int) $it['id']][] = $name;
        } else {
            foreach (_dispatchItemIds($pdo, (int) $d['id']) as $iid) $cover[$iid][] = $name;
        }
    }

    $rows = [];
    $uncovered = 0;
    foreach ($items as $it) {
        $sups = $cover[(int) $it['id']] ?? [];
        if (empty($sups)) $uncovered++;
        $rows[] = [
            'id' => (int) $it['id'],
            'line_no' => (int) $it['line_no'],
            'product_name' => (string) $it['product_name'],
            'spec' => (string) $it['spec'],
            'unit' => (string) $it['unit'],
            'qty' => (float) $it['qty'],
            'image_path' => (string) ($it['image_path'] ?? ''),
            'suppliers' => array_values(array_unique($sups)),
        ];
    }
    jsonOk(['items' => $rows, 'total' => count($rows), 'uncovered' => $uncovered]);
}

function handle_listDispatches(PDO $pdo, array $input): void
{
    $id = (int) ($input['id'] ?? 0);
    $st = $pdo->prepare("SELECT d.*, s.name AS supplier_name,
                                (SELECT COUNT(*) FROM dispatch_items di WHERE di.dispatch_id = d.id) AS scoped_count,
                                (SELECT COUNT(*) FROM inquiry_items ii WHERE ii.inquiry_id = d.inquiry_id) AS total_items
        FROM dispatches d LEFT JOIN suppliers s ON s.id = d.supplier_id
        WHERE d.inquiry_id = ? ORDER BY d.id ASC");
    $st->execute([$id]);
    $rows = $st->fetchAll();
    // 按行派单：scoped_count>0 时带出具体行，前端要显示「派了哪几项」
    foreach ($rows as &$r) {
        $r['scoped_count'] = (int) $r['scoped_count'];
        $r['total_items'] = (int) $r['total_items'];
        $r['covered_count'] = $r['scoped_count'] > 0 ? $r['scoped_count'] : $r['total_items'];
        $r['item_ids'] = $r['scoped_count'] > 0 ? _dispatchItemIds($pdo, (int) $r['id']) : [];
    }
    unset($r);
    jsonOk(['items' => $rows]);
}

function handle_shareLinks(PDO $pdo, array $input): void
{
    $id = (int) ($input['id'] ?? 0);
    $base = rtrim((string) ($input['public_base'] ?? ''), '/');
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $base = "{$scheme}://{$host}";
    }
    $st = $pdo->prepare("SELECT d.*, s.name AS supplier_name
        FROM dispatches d LEFT JOIN suppliers s ON s.id = d.supplier_id
        WHERE d.inquiry_id = ?");
    $st->execute([$id]);
    $rows = $st->fetchAll();
    $out = array_map(function ($d) use ($base) {
        return [
            'dispatch_id' => (int) $d['id'],
            'supplier_id' => (int) $d['supplier_id'],
            'supplier_name' => $d['supplier_name'],
            'url' => "{$base}/p/quote/{$d['token']}",
            'expire_at' => $d['token_expire_at'],
            'status' => $d['status'],
        ];
    }, $rows);
    jsonOk(['items' => $out]);
}

function handle_compareInquiry(PDO $pdo, array $input): void
{
    $id = (int) ($input['id'] ?? 0);
    $row = _loadInquiry($pdo, $id, true);

    $st = $pdo->prepare("SELECT q.*, s.name AS supplier_name FROM supplier_quotes q
        LEFT JOIN suppliers s ON s.id = q.supplier_id
        -- rejected（未采纳）也要放行：13 号单让「采纳一条、其余标未采纳」成为常规动作，
        -- 若不放行，采纳的一瞬间其余几家就从对比页消失，销售改主意或想按另一家
        -- 重新生成报价时行都没了。void（作废）仍排除——「作废」的语义就是这条不算数了。
        WHERE q.inquiry_id = ? AND q.status IN ('submitted','adopted','rejected')");
    $st->execute([$id]);
    $quotes = $st->fetchAll();

    $itemsMap = [];
    if ($quotes) {
        $ids = array_column($quotes, 'id');
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT * FROM supplier_quote_items WHERE quote_id IN ({$ph})");
        $st->execute($ids);
        foreach ($st->fetchAll() as $qi) {
            $itemsMap[(int) $qi['quote_id']][] = $qi;
        }
    }

    $rows = [];
    foreach ($row['items'] as $it) {
        $offers = [];
        foreach ($quotes as $q) {
            foreach (($itemsMap[(int) $q['id']] ?? []) as $qi) {
                if ((int) $qi['inquiry_item_id'] === (int) $it['id']) {
                    $offers[] = [
                        'supplier_quote_item_id' => (int) $qi['id'],
                        'supplier_quote_id' => (int) $q['id'],
                        'supplier_id' => (int) $q['supplier_id'],
                        'supplier_name' => $q['supplier_name'],
                        'brand' => $qi['brand'],
                        'model' => $qi['model'],
                        'spec' => $qi['spec'],
                        'supplier_price' => (float) $qi['supplier_price'],
                        'lead_time' => $qi['lead_time'],
                        'remark' => $qi['remark'],
                    ];
                }
            }
        }
        $rows[] = [
            'inquiry_item_id' => (int) $it['id'],
            'line_no' => (int) $it['line_no'],
            'product_name' => $it['product_name'],
            'spec' => $it['spec'],
            'qty' => (float) $it['qty'],
            'unit' => $it['unit'],
            'target_price' => $it['target_price'] !== null ? (float) $it['target_price'] : null,
            'offers' => $offers,
        ];
    }
    // 运费默认值：已有对客报价就沿用它的（重新生成时不丢），否则用商机上的
    $stF = $pdo->prepare("SELECT freight_mode, freight_amount FROM customer_quotes WHERE inquiry_id = ? ORDER BY id DESC LIMIT 1");
    $stF->execute([$id]);
    $fq = $stF->fetch() ?: $row;
    $stQ = $pdo->prepare("SELECT id, no, production_cycle FROM customer_quotes WHERE inquiry_id = ? ORDER BY id DESC LIMIT 1");
    $stQ->execute([$id]);
    $cq = $stQ->fetch();
    $cqItems = [];
    if ($cq) {
        $stQi = $pdo->prepare("SELECT inquiry_item_id, source_supplier_quote_item_id, cost_price, sell_price, qty, lead_time, show_brand
            FROM customer_quote_items WHERE quote_id = ? ORDER BY id");
        $stQi->execute([(int) $cq['id']]);
        foreach ($stQi->fetchAll() as $qi) {
            $cqItems[] = [
                'inquiry_item_id' => (int) $qi['inquiry_item_id'],
                'source_supplier_quote_item_id' => $qi['source_supplier_quote_item_id'] !== null ? (int) $qi['source_supplier_quote_item_id'] : null,
                'cost_price' => (float) $qi['cost_price'], 'sell_price' => (float) $qi['sell_price'], 'qty' => (float) $qi['qty'],
                'lead_time' => (string) $qi['lead_time'], 'show_brand' => (int) $qi['show_brand'],
            ];
        }
    }
    jsonOk([
        'inquiry_id' => $id,
        'rows' => $rows,
        'currency' => strtoupper((string) ($row['currency'] ?? 'IDR')),
        // 下面所有价格都是库里的不含税数；页面按 price_incl_tax 换成含税的显示和填写（20261230）
        'price_incl_tax' => (int) ($row['price_incl_tax'] ?? 0),
        'tax_rate' => (int) ($row['tax_included'] ?? 0) === 1 ? 0.0 : (float) ($row['tax_rate'] ?? 0),
        'freight_mode' => freightMode($fq['freight_mode'] ?? 'collect'),
        'freight_amount' => (float) ($fq['freight_amount'] ?? 0),
        // 已有对客报价单时把它当前的内容带出去：对比表要按报价单显示（成本 / 售价 / 数量 / 选的哪家），
        // 不能每次从供应商报价重新算 —— 改过的报价单（加了货品、手改了价）会显示成 Rp 0，误点生成还会被覆盖
        'quote' => $cq ? [
            'id' => (int) $cq['id'], 'no' => $cq['no'], 'production_cycle' => (string) ($cq['production_cycle'] ?? ''),
            'items' => $cqItems,
        ] : null,
    ]);
}

/**
 * 换「这个商机的价格填的是含税价还是不含税价」（20261230，报价页上那个切换按钮）。
 *
 * 输入：inquiry_id, price_incl_tax（换成哪种）, how
 *   how = convert 价格本身没变，只是换一种写法（33,783.78 → 37,500）：库里存的不含税数不用动
 *   how = keep    数字不变，它们本来就是另一种口径，当初填错了（填的 37,500 其实是含税价）：
 *                 把这个商机里已经填的供应商报价、运费按新口径重新换算入库
 * 已经生成的对客报价单不动（要重新生成，或者去「修改报价单」里换）。
 */
function handle_setInquiryPriceBasis(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['inquiry_id'] ?? 0);
    $row = _loadInquiry($pdo, $id, false);
    $on = !empty($input['price_incl_tax']) ? 1 : 0;
    $how = (string) ($input['how'] ?? 'convert');
    if (!in_array($how, ['keep', 'convert'], true)) jsonError('参数错误');
    if ($on && ((float) $row['tax_rate'] <= 0 || (int) $row['tax_included'] === 1)) {
        jsonError('这个商机没有加 PPN，不用选含税价；要加税先到「编辑商机概览」里把税点打开');
    }
    $was = (int) ($row['price_incl_tax'] ?? 0);
    if ($was === $on) jsonOk(['price_incl_tax' => $on, 'changed_prices' => 0]);

    $old = priceFactor($row);
    $new = priceFactor(['price_incl_tax' => $on] + $row);
    $n = 0;
    $pdo->beginTransaction();
    try {
        if ($how === 'keep' && abs($old - $new) > 1e-9) {
            $st = $pdo->prepare("SELECT i.id, i.supplier_price, i.quote_id FROM supplier_quote_items i
                JOIN supplier_quotes q ON q.id = i.quote_id WHERE q.inquiry_id = ?");
            $st->execute([$id]);
            $up = $pdo->prepare("UPDATE supplier_quote_items SET supplier_price = ? WHERE id = ?");
            $sqs = [];
            foreach ($st->fetchAll() as $r) {
                if ((float) $r['supplier_price'] <= 0) continue;
                $up->execute([priceStored(priceShown((float) $r['supplier_price'], $old), $new), (int) $r['id']]);
                $sqs[(int) $r['quote_id']] = true;
                $n++;
            }
            $sum = $pdo->prepare("UPDATE supplier_quotes SET total = (SELECT COALESCE(SUM(supplier_price * qty), 0) FROM supplier_quote_items WHERE quote_id = ?) WHERE id = ?");
            foreach (array_keys($sqs) as $sid) $sum->execute([$sid, $sid]);
            $pdo->prepare("UPDATE inquiries SET freight_amount = ? WHERE id = ?")
                ->execute([priceStored(priceShown((float) ($row['freight_amount'] ?? 0), $old), $new), $id]);
        }
        $pdo->prepare("UPDATE inquiries SET price_incl_tax = ?, updated_at = datetime('now','localtime') WHERE id = ?")->execute([$on, $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    opLog($pdo, 'inquiry', $id, 'price_basis', ($on ? '改成按含税价填' : '改成按不含税价填') . ($how === 'keep' ? "，已填的数字不变（{$n} 个供应商价重新换算）" : '，已填的价格换算'), (int) $user['id']);
    jsonOk(['price_incl_tax' => $on, 'changed_prices' => $n]);
}

/** 询价附件允许的扩展名 → 落盘时用的扩展名（20260810-14）
 *
 * 口径依据（不是拍脑袋定的）：询价页那个 AI 解析上传口的 accept 就是本项目对
 * 「客户实际会发什么」的回答 —— `Inquiries.tsx:512`：image/*、.pdf、.xlsx、.csv、.txt。
 * 附件是【留存原件】而不是拿去解析，所以在此基础上加了 Word 和老版 Excel（规格书常见）。
 *
 * ⚠ 名单外的一律拒绝。**尤其 html / htm / svg / xml / js**：
 * 它们会在同源以 text/html 渲染 → 存储型 XSS → 偷 localStorage 里的 token（见 _ATTACH_DENY_MIME）。
 */
const _ATTACH_EXT_WHITELIST = [
    'pdf' => 'pdf',
    'jpg' => 'jpg', 'jpeg' => 'jpg', 'png' => 'png', 'webp' => 'webp', 'gif' => 'gif',
    'xlsx' => 'xlsx', 'xls' => 'xls', 'csv' => 'csv',
    'docx' => 'docx', 'doc' => 'doc',
    'txt' => 'txt',
];

/** 无论扩展名叫什么，检测出这些 MIME 一律拒绝 —— 堵「evil.html 改名成 evil.pdf」 */
const _ATTACH_DENY_MIME = [
    'text/html', 'application/xhtml+xml', 'image/svg+xml',
    'text/xml', 'application/xml', 'application/javascript', 'text/javascript',
    'application/x-httpd-php', 'text/x-php',
];

/** 图片扩展名必须真的是图片 —— 这几类 MIME 检测可靠，可以强校验 */
const _ATTACH_IMAGE_MIME = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

function handle_uploadInquiryAttachment(PDO $pdo, array $input): void
{
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('参数缺失');
    $st = $pdo->prepare("SELECT id FROM inquiries WHERE id = ?");
    $st->execute([$id]);
    if (!$st->fetchColumn()) jsonError('询价单不存在', 404);
    if (empty($_FILES['file'])) jsonError('未上传文件');

    $f = $_FILES['file'];
    if ($f['error'] !== UPLOAD_ERR_OK) {
        // 区分「PHP 自己按 ini 拒了」和别的失败，否则用户只看到「上传失败」，
        // 完全不知道是文件太大——而 ini 的上限往往比本函数的 20MB 小得多（见下）。
        if (in_array((int) $f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            jsonError('文件超过服务器允许的上传大小（当前上限 ' . ini_get('upload_max_filesize') . '），请压缩后再传');
        }
        jsonError('上传失败（错误码 ' . (int) $f['error'] . '）');
    }

    // ---------- 1. 大小 ----------
    // 20MB：与本项目已有的最大上限一致（uploadVoucher 20MB、aiParseInquiryFile 20MB），
    // 不额外发明一个数值让用户去猜。图纸类 PDF 常见 5~15MB，够用。
    //
    // ⚠ 这只是【上限的上限】。实际能传多大 = min(post_max_size, upload_max_filesize, 20MB)，
    // 前两个由服务器 php.ini 决定，本函数管不着。本机预检时实测 php.ini 是
    // post_max_size=8M / upload_max_filesize=2M —— 超过 8M 的请求在进入本函数之前
    // 就被 PHP 拒绝了（$_FILES 甚至是空的）。生产的 ini 值需要确认，见本单结论。
    $maxBytes = 20 * 1024 * 1024;
    if ((int) ($f['size'] ?? 0) > $maxBytes) jsonError('附件不能超过 20MB');

    // ---------- 2. 扩展名白名单 ----------
    $ext = strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION));
    if (!isset(_ATTACH_EXT_WHITELIST[$ext])) {
        jsonError('不支持的文件类型。可上传：PDF、图片（JPG/PNG/WebP/GIF）、Excel（xlsx/xls/csv）、Word（docx/doc）、txt');
    }
    $safeExt = _ATTACH_EXT_WHITELIST[$ext];

    // ---------- 3. 内容检测：扩展名可以撒谎，内容不行 ----------
    $mime = _aiDetectMime($f['tmp_name'], (string) $f['name']);
    if (in_array($mime, _ATTACH_DENY_MIME, true)) {
        // 关键一层：把 evil.html 改名成 evil.pdf 也过不去。
        // 这类文件会在同源以 text/html 渲染，是存储型 XSS 的载体，
        // 而 token 存在 localStorage，同源 XSS 直接读得走。
        jsonError('文件内容被识别为网页/脚本类型，出于安全考虑不允许上传');
    }
    if (in_array($safeExt, ['jpg', 'png', 'webp', 'gif'], true)
        && !in_array($mime, _ATTACH_IMAGE_MIME, true)) {
        jsonError('该文件扩展名是图片，但内容不是图片');
    }

    // ---------- 4. 落盘：文件名完全重写，用户输入不参与路径 ----------
    // 原先是 date('YmdHis') . '_' . 用户原名，两个问题：
    //   a) 用户扩展名原样保留（本单要堵的就是这个）
    //   b) 秒级粒度，同一秒传两个同名文件会被 move_uploaded_file 静默覆盖
    // 现在文件名与用户输入无关，路径穿越、同名覆盖、扩展名伪造一并消失。
    // 原始文件名照旧存 DB 的 filename 列，展示用。
    $dir = __DIR__ . '/../../storage/inquiry';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $rel = 'inquiry/' . date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '.' . $safeExt;
    $abs = __DIR__ . '/../../storage/' . $rel;
    if (!move_uploaded_file($f['tmp_name'], $abs)) jsonError('保存文件失败');

    // 原始文件名去掉控制字符并限长，避免脏数据进 DB 影响展示
    $origName = preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $f['name']);
    $origName = mb_substr($origName !== '' ? $origName : ('附件.' . $safeExt), 0, 200);

    $st = $pdo->prepare("INSERT INTO inquiry_attachments (inquiry_id, filename, file_path, size) VALUES (?, ?, ?, ?)");
    $st->execute([$id, $origName, $rel, (int) ($f['size'] ?? 0)]);
    jsonOk(['id' => (int) $pdo->lastInsertId(), 'filename' => $origName, 'file_path' => $rel]);
}

// 商机池流转：私海 private / 公海 public / 已流失 lost
// 移入公海清空负责人；从公海认领回私海时负责人=当前用户；标记流失可带原因
function handle_setInquiryPool(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $pool = trim((string) ($input['pool'] ?? ''));
    if (!$id) jsonError('参数缺失');
    if (!in_array($pool, ['private', 'public', 'lost'], true)) jsonError('pool 取值错误');
    $reason = (string) ($input['reason'] ?? '');
    if (mb_strlen($reason) > 500) jsonError('原因过长（最多 500 字）');

    $st = $pdo->prepare("SELECT id FROM inquiries WHERE id = ?");
    $st->execute([$id]);
    if (!$st->fetch()) jsonError('商机不存在', 404);

    if ($pool === 'public') {
        $pdo->prepare("UPDATE inquiries SET pool='public', owner_id=0,
            updated_at=datetime('now','localtime') WHERE id=?")->execute([$id]);
    } elseif ($pool === 'lost') {
        $pdo->prepare("UPDATE inquiries SET pool='lost', lost_reason=?,
            updated_at=datetime('now','localtime') WHERE id=?")->execute([$reason, $id]);
    } else {
        $pdo->prepare("UPDATE inquiries SET pool='private', owner_id=?, lost_reason='',
            updated_at=datetime('now','localtime') WHERE id=?")
            ->execute([(int) ($user['id'] ?? 0), $id]);
    }
    jsonOk(['pool' => $pool]);
}
