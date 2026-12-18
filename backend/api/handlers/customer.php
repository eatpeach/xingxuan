<?php

function handle_listCustomers(PDO $pdo, array $input, array $user): void
{
    $kw = trim((string) ($input['keyword'] ?? ''));
    $page = pageInt($input['page'] ?? 1, 1);
    // 上限 5000（20261126）：原来是 200，下拉框一次要拿全部客户；客户数一过 200，最老的那批就从下拉里消失了
    $size = pageInt($input['page_size'] ?? 20, 20, 1, 5000);

    // 分公司隔离（20261203）：只列本分公司的客户；管理员按顶部切换的分公司
    $bSql = branchColSql('c.branch_id', $user);
    $where = 'c.id IS NOT NULL' . $bSql;
    $params = [];
    if ($kw !== '') {
        $where .= " AND (c.name LIKE ? OR c.phone LIKE ? OR c.company LIKE ? OR c.short_name LIKE ? OR c.code LIKE ?)";
        $like = "%{$kw}%";
        $params = [$like, $like, $like, $like, $like];
    }
    $cat = trim((string) ($input['category'] ?? ''));
    if ($cat !== '') {
        $where .= " AND c.category = ?";
        $params[] = $cat;
    }
    /* 20261006：销售不再被挡在别人客户之外 —— 他们需要服务老客户。
     * 改成「全部可见 + 标出哪些是自己的」，默认只看自己的（mine=1），
     * 想找老客户时切到全部。真正不该互看的是成本毛利，那在报价/订单那边另有口径。
     */
    $uid = (int) ($user['id'] ?? 0);
    if (!empty($input['mine'])) {
        $where .= " AND c.owner_id = ?";
        $params[] = $uid;
    } elseif (isset($input['owner_id']) && $input['owner_id'] !== '') {
        // 管理员（或销售）按归属人筛：看某个人手上有哪些客户
        $where .= " AND c.owner_id = ?";
        $params[] = (int) $input['owner_id'];
    }
    // 聚合：每个客户的报价数、最新报价金额、最高已成交订单金额
    $sql = "SELECT c.*,
                   (SELECT COUNT(*) FROM customer_quotes q WHERE q.customer_id = c.id) AS quote_count,
                   (SELECT q.total FROM customer_quotes q WHERE q.customer_id = c.id ORDER BY q.id DESC LIMIT 1) AS latest_quote_total,
                   (SELECT q.currency FROM customer_quotes q WHERE q.customer_id = c.id ORDER BY q.id DESC LIMIT 1) AS latest_quote_currency,
                   (SELECT COALESCE(SUM(q.total), 0) FROM customer_quotes q WHERE q.customer_id = c.id) AS total_quoted,
                   (SELECT COUNT(*) FROM customer_quotes q WHERE q.customer_id = c.id AND q.deal_status = 'won') AS won_count,
                   (SELECT COALESCE(SUM(q.total), 0) FROM customer_quotes q WHERE q.customer_id = c.id AND q.deal_status = 'won') AS won_amount
            FROM customers c
            WHERE {$where}
            ORDER BY c.id DESC";
    $sql = str_replace('FROM customers c', ', (SELECT ch.name FROM channels ch WHERE ch.id = c.channel_id) AS channel_name'
        // 20261218：归属销售的名字。看全公司客户的账号拿不到别的分公司的账号列表，靠它显示名字
        . ", (SELECT COALESCE(NULLIF(ou.name, ''), ou.username) FROM users ou WHERE ou.id = c.owner_id) AS owner_name"
        . ' FROM customers c', $sql);
    $countSql = "SELECT COUNT(*) FROM customers c WHERE {$where}";
    $ret = paginate($pdo, $sql, $params, $page, $size, $countSql);

    // 每行标出是不是我的 —— 列表上要能一眼分开，这是老板明确要的
    foreach ($ret['items'] as &$r) {
        $r['is_mine'] = ((int) ($r['owner_id'] ?? 0) === $uid) ? 1 : 0;
    }
    unset($r);

    // 两个页签各自的总数（不受当前筛选影响）
    $stMine = $pdo->prepare("SELECT COUNT(*) FROM customers c WHERE c.owner_id = ?{$bSql}");
    $stMine->execute([$uid]);
    $ret['mine_count'] = (int) $stMine->fetchColumn();
    $ret['all_count'] = (int) $pdo->query("SELECT COUNT(*) FROM customers c WHERE 1=1{$bSql}")->fetchColumn();

    jsonOk($ret);
}

/** 为已存在客户新增一条"快速口头报价"（建简化询价 + 报价）*/
function handle_createCasualQuote(PDO $pdo, array $input, array $user): void
{
    $cid = (int) ($input['customer_id'] ?? 0);
    $amount = (float) ($input['amount'] ?? 0);
    if ($cid <= 0 || $amount <= 0) jsonError('参数错误（customer_id 和 amount）');

    $st = $pdo->prepare("SELECT id FROM customers WHERE id = ?");
    $st->execute([$cid]);
    if (!$st->fetchColumn()) jsonError('客户不存在', 404);

    $currency = strtoupper((string) ($input['currency'] ?? 'IDR'));
    if (!in_array($currency, ['IDR', 'CNY'], true)) $currency = 'IDR';
    $remark = (string) ($input['remark'] ?? '');
    $now = date('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        $inqNo = nextInquiryNo($pdo);
        $pdo->prepare("INSERT INTO inquiries
            (no, customer_id, title, status, remark, created_by, currency, created_at, updated_at)
            VALUES (?, ?, ?, 'quoted', ?, ?, ?, ?, ?)")
            ->execute([$inqNo, $cid, '直接口头报价', '客户补登', (int) $user['id'], $currency, $now, $now]);
        $iid = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO inquiry_items
            (inquiry_id, line_no, product_name, spec, unit, qty, remark)
            VALUES (?, 1, ?, '', '式', 1, ?)")
            ->execute([$iid, $remark ?: '直接报价', $remark]);
        $iiid = (int) $pdo->lastInsertId();

        $cqNo = nextCustomerQuoteNo($pdo);
        $validUntil = date('Y-m-d 23:59:59', strtotime('+7 days'));
        // 这条一出生就是 status='sent'（「随手报价」= 补登一张已经给出去的报价），
        // 但此前 sent_at 一直是空的，于是「哪些发了还没回音」口径残缺：
        // 一部分 sent 算得出天数、一部分算不出。补上（20260810-12，CTO 裁决）。
        //
        // 🔴 语义：真实发送时刻发生在系统之外、无从得知。
        //    这里的 sent_at = **登记时刻**，含义是「不晚于此时已发出」，不是精确发送时间。
        //    如实记录一个我们确实知道的事实（此刻它已处于已发送状态），而不是编一个不知道的值。
        $pdo->prepare("INSERT INTO customer_quotes
            (no, inquiry_id, customer_id, status, markup_strategy, total, valid_until, remark, created_by, currency, created_at, updated_at, sent_at)
            VALUES (?, ?, ?, 'sent', ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $cqNo, $iid, $cid,
                json_encode(['type' => 'casual'], JSON_UNESCAPED_UNICODE),
                $amount, $validUntil, $remark,
                (int) $user['id'], $currency, $now, $now, $now,
            ]);
        $qid = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO customer_quote_items
            (quote_id, inquiry_item_id, source_supplier_quote_item_id, show_brand, brand_display, model_display,
             product_name, spec, unit, qty, cost_price, sell_price, markup_amount, remark)
            VALUES (?, ?, NULL, 1, '', '', ?, '', '式', 1, ?, ?, 0, ?)")
            ->execute([$qid, $iiid, '直接报价', $amount, $amount, $remark]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonError('快速报价创建失败：' . $e->getMessage(), 500);
    }

    opLog($pdo, 'customer_quote', $qid, 'casual_quote', $cqNo, (int) $user['id']);
    jsonOk(['quote_id' => $qid, 'quote_no' => $cqNo]);
}

/** 表单里指定的分公司：只认管理员 / 财务传的、且确实存在的；其他情况返回 0 */
function _customerBranchInput(PDO $pdo, array $input, array $user): int
{
    $b = (int) ($input['branch_id'] ?? 0);
    if (!$b || !isGlobalRole($user)) return 0;
    return isset(branchList($pdo)[$b]) ? $b : 0;
}

function handle_getCustomer(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) jsonError('客户不存在', 404);
    // 20261006：客户档案改成全员可见（销售要服务老客户）。
    // 这里不再拦读取；能不能改由 updateCustomer 的 ownsCustomer 把关。
    $row['is_mine'] = (!isSalesScoped($user) || (int) $row['owner_id'] === (int) ($user['id'] ?? 0)) ? 1 : 0;
    jsonOk(['data' => $row]);
}

function handle_createCustomer(PDO $pdo, array $input, array $user): void
{
    $name = trim((string) ($input['name'] ?? ''));
    if ($name === '') jsonError('姓名不能为空');

    $code = nextCustomerCode($pdo);
    $shortName = trim((string) ($input['short_name'] ?? ''));
    if ($shortName === '') $shortName = $name;

    $st = $pdo->prepare("INSERT INTO customers
        (code, name, short_name, company, tax_no, phone, email, wechat, address, source, category, channel_id, sales_id, owner_id, remark, material_needs)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $st->execute([
        $code,
        $name,
        $shortName,
        (string) ($input['company'] ?? ''),
        (string) ($input['tax_no'] ?? ''),
        (string) ($input['phone'] ?? ''),
        (string) ($input['email'] ?? ''),
        (string) ($input['wechat'] ?? ''),
        (string) ($input['address'] ?? ''),
        (string) ($input['source'] ?? ''),
        (string) ($input['category'] ?? ''),
        (int) ($input['channel_id'] ?? 0),
        (int) ($input['sales_id'] ?? $user['id']),
        // 归属：销售自己录的就归自己；管理员录的可以指定归谁，不指定先挂自己名下
        isSalesScoped($user) ? (int) $user['id'] : (int) ($input['owner_id'] ?? $user['id']),
        (string) ($input['remark'] ?? ''),
        (string) ($input['material_needs'] ?? ''),
    ]);
    $cid = (int) $pdo->lastInsertId();
    // 税卡地址（20261201，送货单用）：单独写，不动上面那条按位置绑定的长 SQL
    if (isset($input['tax_address'])) {
        $pdo->prepare("UPDATE customers SET tax_address = ? WHERE id = ?")->execute([trim((string) $input['tax_address']), $cid]);
    }
    // 分公司（20261203）：谁录的归谁的分公司；管理员可以在表单里指定，没指定就按顶部切换的那家（没切 = 总部）
    $pdo->prepare("UPDATE customers SET branch_id = ? WHERE id = ?")->execute([_customerBranchInput($pdo, $input, $user) ?: branchForNewRecord($user), $cid]);
    $GLOBALS['XX_REQ_BRANCH'] = branchOfEntity($pdo, 'customer', $cid);   // 下面顺手建的询价 / 报价单号跟着这个分公司走
    opLog($pdo, 'customer', $cid, 'create', "{$code} {$name}", (int) $user['id']);

    // 快速报价：勾选「已报价」时直接建一条简化询价 + 报价记录
    $quotedAmount = (float) ($input['quoted_amount'] ?? 0);
    if (!empty($input['has_quoted']) && $quotedAmount > 0) {
        $currency = strtoupper((string) ($input['quoted_currency'] ?? 'IDR'));
        if (!in_array($currency, ['IDR', 'CNY'], true)) $currency = 'IDR';
        $quotedRemark = (string) ($input['quoted_remark'] ?? '');
        $now = date('Y-m-d H:i:s');

        // 1) 询价
        $inqNo = nextInquiryNo($pdo);
        $pdo->prepare("INSERT INTO inquiries
            (no, customer_id, title, status, remark, created_by, currency, created_at, updated_at)
            VALUES (?, ?, ?, 'quoted', ?, ?, ?, ?, ?)")
            ->execute([$inqNo, $cid, '直接口头报价', '客户登记时直接报价', (int) $user['id'], $currency, $now, $now]);
        $iid = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO inquiry_items
            (inquiry_id, line_no, product_name, spec, unit, qty, remark)
            VALUES (?, 1, ?, '', '式', 1, ?)")
            ->execute([$iid, $quotedRemark ?: '直接报价', $quotedRemark]);
        $iiid = (int) $pdo->lastInsertId();

        // 2) 报价
        $cqNo = nextCustomerQuoteNo($pdo);
        $validUntil = date('Y-m-d 23:59:59', strtotime('+7 days'));
        $pdo->prepare("INSERT INTO customer_quotes
            (no, inquiry_id, customer_id, status, markup_strategy, total, valid_until, remark, created_by, currency, created_at, updated_at)
            VALUES (?, ?, ?, 'sent', ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $cqNo, $iid, $cid,
                json_encode(['type' => 'casual'], JSON_UNESCAPED_UNICODE),
                $quotedAmount, $validUntil, $quotedRemark,
                (int) $user['id'], $currency, $now, $now,
            ]);
        $qid = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO customer_quote_items
            (quote_id, inquiry_item_id, source_supplier_quote_item_id, show_brand, brand_display, model_display,
             product_name, spec, unit, qty, cost_price, sell_price, markup_amount, remark)
            VALUES (?, ?, NULL, 1, '', '', ?, '', '式', 1, ?, ?, 0, ?)")
            ->execute([$qid, $iiid, '直接报价', $quotedAmount, $quotedAmount, $quotedRemark]);

        opLog($pdo, 'customer_quote', $qid, 'casual_quote_on_create', $cqNo, (int) $user['id']);
        jsonOk(['id' => $cid, 'code' => $code, 'quote_id' => $qid, 'quote_no' => $cqNo]);
        return;
    }

    jsonOk(['id' => $cid, 'code' => $code]);
}

function handle_updateCustomer(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $st = $pdo->prepare("SELECT id FROM customers WHERE id = ?");
    $st->execute([$id]);
    if (!$st->fetchColumn()) jsonError('客户不存在', 404);
    // 看可以随便看，改只能改自己的 —— 不然互相改资料、抢客户，事后也说不清
    if (!ownsCustomer($pdo, $user, $id)) jsonError('这个客户不是你名下的，不能修改。需要接手请让管理员转交。', 403);

    // 改归属人只有管理员能做，销售不能把别人的客户划到自己名下
    if (!isSalesScoped($user) && array_key_exists('owner_id', $input)) {
        $pdo->prepare("UPDATE customers SET owner_id = ? WHERE id = ?")
            ->execute([(int) $input['owner_id'], $id]);
    }

    $name = (string) ($input['name'] ?? '');
    $shortName = trim((string) ($input['short_name'] ?? ''));
    if ($shortName === '') $shortName = $name;

    $st = $pdo->prepare("UPDATE customers SET
        name=?, short_name=?, company=?, tax_no=?, phone=?, email=?, wechat=?, address=?, source=?, category=?, channel_id=?, sales_id=?, remark=?, material_needs=?,
        updated_at=datetime('now','localtime')
        WHERE id = ?");
    $st->execute([
        $name,
        $shortName,
        (string) ($input['company'] ?? ''),
        (string) ($input['tax_no'] ?? ''),
        (string) ($input['phone'] ?? ''),
        (string) ($input['email'] ?? ''),
        (string) ($input['wechat'] ?? ''),
        (string) ($input['address'] ?? ''),
        (string) ($input['source'] ?? ''),
        (string) ($input['category'] ?? ''),
        (int) ($input['channel_id'] ?? 0),
        (int) ($input['sales_id'] ?? 0) ?: null,
        (string) ($input['remark'] ?? ''),
        (string) ($input['material_needs'] ?? ''),
        $id,
    ]);
    // 税卡地址：前端没传这个字段就不动它（别的入口改客户时不会被清空）
    if (isset($input['tax_address'])) {
        $pdo->prepare("UPDATE customers SET tax_address = ? WHERE id = ?")->execute([trim((string) $input['tax_address']), $id]);
    }
    // 只有管理员 / 财务能把客户划到另一个分公司（该客户的商机、订单会一起跟过去）
    if ($b = _customerBranchInput($pdo, $input, $user)) {
        $old = branchOfEntity($pdo, 'customer', $id);
        if ($b !== $old) {
            $pdo->prepare("UPDATE customers SET branch_id = ? WHERE id = ?")->execute([$b, $id]);
            opLog($pdo, 'customer', $id, 'change_branch', "分公司 {$old} → {$b}", (int) $user['id']);
        }
    }
    jsonOk(['id' => $id]);
}

/**
 * 删除客户（20261125 加保护）
 * 原来任何登录账号都能直接删、不查名下有没有单子，删了不可恢复。现在：
 *  1) 销售只能删自己名下的客户；
 *  2) 名下只要有商机 / 报价 / 订单 / 服务费发票 / 工作计划 / 由线索转来，一律不许删；
 *  3) 删之前把整行资料写进操作日志，误删能照着恢复。
 */
function handle_deleteCustomer(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) jsonError('客户不存在', 404);

    if (isSalesScoped($user) && (int) ($row['owner_id'] ?? 0) !== (int) $user['id']) {
        jsonError('这个客户不是你名下的，不能删除。需要处理请找管理员。', 403);
    }

    $refs = [
        '商机'       => "SELECT COUNT(*) FROM inquiries WHERE customer_id = ?",
        '报价'       => "SELECT COUNT(*) FROM customer_quotes WHERE customer_id = ?",
        '订单'       => "SELECT COUNT(*) FROM orders WHERE customer_id = ?",
        '服务费发票' => "SELECT COUNT(*) FROM service_invoices WHERE customer_id = ?",
        '工作计划'   => "SELECT COUNT(*) FROM work_plans WHERE customer_id = ?",
        '线索转化记录' => "SELECT COUNT(*) FROM leads WHERE converted_customer_id = ?",
    ];
    $has = [];
    foreach ($refs as $label => $sql) {
        $c = $pdo->prepare($sql);
        $c->execute([$id]);
        $n = (int) $c->fetchColumn();
        if ($n > 0) $has[] = "{$label} {$n} 条";
    }
    if ($has) {
        jsonError('这个客户名下还有 ' . implode('、', $has) . '，不能删除。删了这些记录就找不到客户了。');
    }

    opLog($pdo, 'customer', $id, 'delete', json_encode($row, JSON_UNESCAPED_UNICODE), (int) $user['id']);
    $pdo->prepare("DELETE FROM customers WHERE id = ?")->execute([$id]);
    jsonOk();
}

/**
 * 只改客户归属（20260825）
 * 单开一个口子而不是走 updateCustomer：那个是全字段更新，
 * 批量指派时没必要把客户资料整个重写一遍，也免得漏传字段把内容清空。
 */
function handle_updateCustomerOwner(PDO $pdo, array $input, array $user): void
{
    if (isSalesScoped($user)) jsonError('只有管理员可以指派客户归属', 403);
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('参数缺失');
    $ownerId = (int) ($input['owner_id'] ?? 0);
    $pdo->prepare("UPDATE customers SET owner_id = ?, updated_at = datetime('now','localtime') WHERE id = ?")
        ->execute([$ownerId, $id]);
    opLog($pdo, 'customer', $id, 'set_owner', (string) $ownerId, (int) $user['id']);
    jsonOk();
}
