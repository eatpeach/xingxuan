<?php
/**
 * 周报（20261218）：每周的 业绩（确认到账）/ 毛利 / 进线，打开就是最新的，不用手动统计。
 *
 * 统计周：周五 20:00（雅加达）到下周五 20:00。服务器按北京时间存时间（Asia/Shanghai，比雅加达快 1 小时），
 *        所以库里的口径是「周五 21:00 → 下周五 21:00」。要改截止时间改 WEEKLY_CUTOFF_TIME。
 *
 * 口径（和工作台一致，别另起一套）：
 *  - 业绩 = 本周「确认到账」的订单（dealWonSql，按 orders.deal_confirmed_at 落在哪一周），金额是 orders.total_amount（不含 PPN 的货款）。
 *    客户先付了私账 / 人民币的一样算（20261224）；以后对公的钱到了不改 deal_confirmed_at，所以不会在后面某一周再算一次。
 *  - 毛利 = 报价明细算出来的货物毛利（includes/costing.php，运费不算利润）−「我方承担」的运费。
 *    只把【真的有成本】的单算进毛利合计：
 *      · 有行没填成本 → 「未填成本」
 *      · 每行成本都等于售价（毛利正好 0）→ 「成本=售价」：多半是把客户价当供应商价录进去了、没录真实底价
 *    这两类都单独列出来，提醒去商机「内部核算」里补，不当 0 算进毛利率。
 *  - 进线 = 进线跟进里的线索。按进线日期算周；当天录的用录入时间精确到时分。
 *  - 谁的客户：从谁的进线转化来就算谁的（leads.converted_customer_id）；不是进线转化的老客户，算客户的负责人（customers.owner_id）。
 *
 * 权限：和工作台一样——销售（非分公司负责人）只看自己名下客户和自己的进线；分公司按 branch.php 收口。
 * 这个接口只读，不写任何数据。
 */

/** 截止：周五 21:00 北京时间 = 周五 20:00 雅加达 */
const WEEKLY_CUTOFF_TIME = '21:00:00';

/**
 * 某一周的起止（服务器时间字符串）。$weekEnd 是那一周的周五日期（YYYY-MM-DD），不传 = 当前还没截止的这一周。
 * @return array{start: string, end: string, friday: string}
 */
function weeklyWindow(?string $weekEnd = null, ?int $now = null): array
{
    $now = $now ?? time();
    if ($weekEnd && preg_match('/^\d{4}-\d{2}-\d{2}$/', $weekEnd) && strtotime($weekEnd)) {
        $fri = strtotime($weekEnd);
        // 传进来的不是周五：取它所在那一周的周五（往后找）
        $dow = (int) date('w', $fri);
        if ($dow !== 5) $fri = strtotime('+' . ((5 - $dow + 7) % 7) . ' days', $fri);
    } else {
        $dow = (int) date('w', $now);
        $fri = strtotime(date('Y-m-d', $now) . ' +' . ((5 - $dow + 7) % 7) . ' days');
        // 今天就是周五而且已经过了截止时间：这一周已经结束，算下一周
        if ($dow === 5 && date('H:i:s', $now) >= WEEKLY_CUTOFF_TIME) $fri = strtotime('+7 days', $fri);
    }
    $friday = date('Y-m-d', $fri);
    $end = $friday . ' ' . WEEKLY_CUTOFF_TIME;
    $start = date('Y-m-d', strtotime('-7 days', $fri)) . ' ' . WEEKLY_CUTOFF_TIME;
    return ['start' => $start, 'end' => $end, 'friday' => $friday];
}

/** 进线的时间点：当天录入的用录入时间，补录的（进线日期不是录入那天）按进线日期中午算 */
function _weeklyLeadTimeSql(string $a = 'l'): string
{
    return "(CASE WHEN date({$a}.created_at) = {$a}.lead_date THEN {$a}.created_at ELSE {$a}.lead_date || ' 12:00:00' END)";
}

/** 订单毛利（单张）：货物毛利 − 我方承担运费。返回 [状态, 毛利, 报价合计, 缺几行成本] */
function _weeklyOrderProfit(?array $summary, string $freightMode, float $freightAmount): array
{
    if (!$summary || (int) $summary['lines'] === 0) return ['no_items', null, 0.0, 0];
    if (!$summary['complete']) return ['missing_cost', null, (float) $summary['quote_total'], (int) $summary['missing_cost_lines']];
    $goods = (float) $summary['profit_total'];
    // 每行成本都等于售价：毛利正好是 0，几乎不可能是真的，按「没录真实底价」处理
    if ((float) $summary['quote_total'] > 0 && abs($goods) < 0.5) return ['cost_eq_sell', null, (float) $summary['quote_total'], 0];
    $absorb = $freightMode === 'absorb' ? $freightAmount : 0.0;
    return ['ok', $goods - $absorb, (float) $summary['quote_total'], 0];
}

function handle_weeklyReport(PDO $pdo, array $input, array $user): void
{
    $w = weeklyWindow(isset($input['week_end']) ? (string) $input['week_end'] : null);
    $uid = (int) ($user['id'] ?? 0);
    $scoped = isSalesScoped($user);

    // 客户范围：销售只算自己名下的客户 + 分公司
    $custScope = ($scoped ? " AND o.customer_id IN (SELECT id FROM customers WHERE owner_id = {$uid})" : '') . branchCustSql('o.customer_id', $user);
    $leadScope = ($scoped ? " AND l.owner_id = {$uid}" : '') . branchUserSql('l.owner_id', $user);
    $leadTime = _weeklyLeadTimeSql('l');

    // 谁的客户：进线转化来的算进线负责人；否则算客户负责人
    $ownerSql = "COALESCE(
        (SELECT lu.name FROM leads ll JOIN users lu ON lu.id = ll.owner_id WHERE ll.converted_customer_id = c.id AND ll.owner_id > 0 ORDER BY ll.id LIMIT 1),
        cu.name, '')";

    // ---------- 1. 本周到账订单 ----------
    $st = $pdo->prepare("
        SELECT o.id, o.no, o.quote_id, o.customer_id, o.currency, o.total_amount, o.deal_confirmed_at,
               o.deal_pay_via AS pay_via, o.corp_state,
               q.inquiry_id, q.freight_mode, q.freight_amount,
               c.code AS customer_code, COALESCE(NULLIF(c.short_name, ''), c.name) AS customer_name,
               cu.name AS customer_owner, {$ownerSql} AS owner,
               i.title AS inquiry_title
        FROM orders o
        LEFT JOIN customer_quotes q ON q.id = o.quote_id
        LEFT JOIN customers c ON c.id = o.customer_id
        LEFT JOIN users cu ON cu.id = c.owner_id
        LEFT JOIN inquiries i ON i.id = q.inquiry_id
        WHERE " . dealWonSql('o') . " AND o.deal_confirmed_at >= ? AND o.deal_confirmed_at < ?{$custScope}
        ORDER BY o.total_amount DESC");
    $st->execute([$w['start'], $w['end']]);
    $deals = $st->fetchAll();
    $costing = quoteCostingSummaries($pdo, array_column($deals, 'quote_id'));

    $totals = [];   // 按币种
    $byOwner = [];
    $needCost = [];
    foreach ($deals as &$d) {
        [$state, $profit, $quoteTotal, $missing] = _weeklyOrderProfit($costing[(int) $d['quote_id']] ?? null,
            (string) ($d['freight_mode'] ?? ''), (float) ($d['freight_amount'] ?? 0));
        $cur = (string) ($d['currency'] ?: 'IDR');
        $amt = (float) $d['total_amount'];
        $owner = trim((string) $d['owner']) ?: '未分配';
        $d['owner'] = $owner;
        $d['customer_owner'] = (string) ($d['customer_owner'] ?? '');
        $d['total_amount'] = $amt;
        $d['profit_state'] = $state;
        $d['profit'] = $profit;
        $d['margin_pct'] = $profit !== null && $quoteTotal > 0 ? $profit / $quoteTotal * 100 : null;
        $d['missing_cost_lines'] = $missing;
        $d['freight_absorbed'] = ($d['freight_mode'] ?? '') === 'absorb' ? (float) $d['freight_amount'] : 0.0;
        unset($d['freight_mode'], $d['freight_amount']);

        $t = &$totals[$cur];
        $t ??= ['currency' => $cur, 'orders' => 0, 'amount' => 0.0, 'profit' => 0.0, 'profit_orders' => 0, 'profit_base' => 0.0, 'no_profit_orders' => 0];
        $t['orders']++;
        $t['amount'] += $amt;
        if ($profit !== null) { $t['profit'] += $profit; $t['profit_orders']++; $t['profit_base'] += $quoteTotal; }
        else $t['no_profit_orders']++;
        unset($t);

        $k = $owner . '|' . $cur;
        $o = &$byOwner[$k];
        $o ??= ['owner' => $owner, 'currency' => $cur, 'orders' => 0, 'amount' => 0.0, 'profit' => 0.0, 'profit_orders' => 0];
        $o['orders']++;
        $o['amount'] += $amt;
        if ($profit !== null) { $o['profit'] += $profit; $o['profit_orders']++; }
        unset($o);

        if ($profit === null && $state !== 'no_items') {
            $needCost[] = ['order_no' => $d['no'], 'inquiry_id' => (int) $d['inquiry_id'], 'customer_name' => $d['customer_name'],
                'customer_code' => $d['customer_code'], 'owner' => $owner, 'amount' => $amt, 'currency' => $cur,
                'state' => $state, 'missing_cost_lines' => $missing];
        }
    }
    unset($d);
    foreach ($totals as &$t) $t['margin_pct'] = $t['profit_base'] > 0 ? $t['profit'] / $t['profit_base'] * 100 : null;
    unset($t);
    $byOwner = array_values($byOwner);
    usort($byOwner, fn ($a, $b) => [$a['currency'] !== 'IDR', -$a['amount']] <=> [$b['currency'] !== 'IDR', -$b['amount']]);

    // ---------- 2. 上周 + 近 8 周走势（只算印尼盾，和看板一致） ----------
    $first = weeklyWindow(date('Y-m-d', strtotime('-49 days', strtotime($w['friday']))));
    $st = $pdo->prepare("SELECT o.quote_id, o.currency, o.total_amount, o.deal_confirmed_at, q.freight_mode, q.freight_amount
        FROM orders o LEFT JOIN customer_quotes q ON q.id = o.quote_id
        WHERE " . dealWonSql('o') . " AND o.deal_confirmed_at >= ? AND o.deal_confirmed_at < ?{$custScope}");
    $st->execute([$first['start'], $w['end']]);
    $hist = $st->fetchAll();
    $histCost = quoteCostingSummaries($pdo, array_column($hist, 'quote_id'));
    $trend = [];
    for ($i = 7; $i >= 0; $i--) {
        $wk = weeklyWindow(date('Y-m-d', strtotime('-' . (7 * $i) . ' days', strtotime($w['friday']))));
        $trend[$wk['friday']] = ['friday' => $wk['friday'], 'start' => $wk['start'], 'end' => $wk['end'],
            'orders' => 0, 'amount' => 0.0, 'profit' => 0.0, 'profit_orders' => 0, 'leads' => 0];
    }
    foreach ($hist as $h) {
        if (($h['currency'] ?: 'IDR') !== 'IDR') continue;
        foreach ($trend as $f => $wk) {
            if ($h['deal_confirmed_at'] >= $wk['start'] && $h['deal_confirmed_at'] < $wk['end']) {
                $trend[$f]['orders']++;
                $trend[$f]['amount'] += (float) $h['total_amount'];
                [, $p] = _weeklyOrderProfit($histCost[(int) $h['quote_id']] ?? null, (string) ($h['freight_mode'] ?? ''), (float) ($h['freight_amount'] ?? 0));
                if ($p !== null) { $trend[$f]['profit'] += $p; $trend[$f]['profit_orders']++; }
                break;
            }
        }
    }
    $st = $pdo->prepare("SELECT {$leadTime} AS t FROM leads l WHERE {$leadTime} >= ? AND {$leadTime} < ?{$leadScope}");
    $st->execute([$first['start'], $w['end']]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) {
        foreach ($trend as $f => $wk) {
            if ($t >= $wk['start'] && $t < $wk['end']) { $trend[$f]['leads']++; break; }
        }
    }
    $trend = array_values($trend);

    // ---------- 3. 本周进线 ----------
    $st = $pdo->prepare("SELECT l.id, l.lead_date, l.name, l.source, l.level, l.status, l.demand_status, l.demand, l.owner_id,
            l.converted_customer_id, l.created_at, l.next_follow_at, l.remark, l.sheet, l.status_notes, l.lead_type, u.name AS owner_name
        FROM leads l LEFT JOIN users u ON u.id = l.owner_id
        WHERE {$leadTime} >= ? AND {$leadTime} < ?{$leadScope}
        ORDER BY {$leadTime} DESC");
    $st->execute([$w['start'], $w['end']]);
    $leads = $st->fetchAll();
    $overdueDays = _leadOverdueDays($pdo);
    $leadBy = ['owner' => [], 'source' => [], 'level' => [], 'tag' => []];
    foreach ($leads as &$l) {
        $l['owner_name'] = (string) ($l['owner_name'] ?: '未分配');
        $p = _leadProgress($pdo, (int) $l['id'], $l, $overdueDays);
        $l['todo'] = (string) ($p['todo'] ?? '');
        // 进线表格（20261218）：表格里的进线没有九步进度，周报里看它最新一条状态
        $notes = array_values(array_filter(_leadNotes($l['status_notes'] ?? ''), fn ($x) => trim($x) !== ''));
        $l['sheet_mode'] = !empty($p['sheet_mode']);
        $l['last_note'] = $notes ? (string) end($notes) : '';
        unset($l['status_notes']);
        $l['progress'] = $p['progress'] ?? null;
        $l['overdue'] = !empty($p['overdue']);
        // 表格里的进线不分「精准 / 潜在 / 普通」，分的是需求标签（客户 / 厂家 / 物流）；老流程留下的几条仍按原来的级别数
        $l['tag'] = $l['sheet_mode'] ? (trim((string) $l['lead_type']) !== '' ? trim((string) $l['lead_type']) : '没标') : '';
        $dims = ['owner' => $l['owner_name'], 'source' => (string) ($l['source'] ?: 'other')];
        if ($l['sheet_mode']) $dims['tag'] = $l['tag'];
        else $dims['level'] = (string) ($l['level'] ?: 'normal');
        unset($l['lead_type']);
        foreach ($dims as $dim => $key) {
            $leadBy[$dim][$key] = ($leadBy[$dim][$key] ?? 0) + 1;
        }
    }
    unset($l);
    foreach ($leadBy as $dim => $m) {
        arsort($m);
        $leadBy[$dim] = array_map(fn ($k, $v) => ['key' => (string) $k, 'count' => $v], array_keys($m), array_values($m));
    }

    // ---------- 4. 下周要跟进 ----------
    // 进线：所有没走完的（不只本周的），超时的排前面
    $st = $pdo->query("SELECT l.id, l.lead_date, l.name, l.source, l.level, l.status, l.demand_status, l.owner_id,
            l.next_follow_at, l.created_at, l.sheet, u.name AS owner_name
        FROM leads l LEFT JOIN users u ON u.id = l.owner_id
        WHERE l.status NOT IN ('won','paused','invalid') AND COALESCE(l.demand_status, 'has') != 'none'{$leadScope}
        ORDER BY l.id DESC LIMIT 300");
    $leadTodo = [];
    foreach ($st->fetchAll() as $l) {
        $p = _leadProgress($pdo, (int) $l['id'], $l, $overdueDays);
        if (!empty($p['finished']) || empty($p['todo'])) continue;
        $leadTodo[] = ['id' => (int) $l['id'], 'name' => $l['name'], 'owner_name' => (string) ($l['owner_name'] ?: '未分配'),
            'level' => $l['level'], 'lead_date' => $l['lead_date'], 'todo' => $p['todo'], 'overdue' => !empty($p['overdue']),
            'stalled_days' => (int) ($p['stalled_days'] ?? 0)];
    }
    usort($leadTodo, fn ($a, $b) => [!$a['overdue'], $a['level'] !== 'precise', -$a['stalled_days']] <=> [!$b['overdue'], $b['level'] !== 'precise', -$b['stalled_days']]);
    $leadTodoTotal = count($leadTodo);
    $leadTodo = array_slice($leadTodo, 0, 30);

    // 订单：已开单、还没确认到账的（要催款）
    $st = $pdo->query("
        SELECT o.id, o.no, o.currency, o.total_amount, o.created_at, q.inquiry_id,
               c.code AS customer_code, COALESCE(NULLIF(c.short_name, ''), c.name) AS customer_name, {$ownerSql} AS owner,
               (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.order_id = o.id) AS paid
        FROM orders o
        LEFT JOIN customer_quotes q ON q.id = o.quote_id
        LEFT JOIN customers c ON c.id = o.customer_id
        LEFT JOIN users cu ON cu.id = c.owner_id
        WHERE " . dealPendingSql('o') . "{$custScope}
        ORDER BY o.total_amount DESC LIMIT 30");
    $pending = array_map(function ($r) {
        $r['owner'] = trim((string) $r['owner']) ?: '未分配';
        $r['total_amount'] = (float) $r['total_amount'];
        $r['paid'] = (float) $r['paid'];
        $r['days'] = max(0, (int) floor((time() - strtotime((string) $r['created_at'])) / 86400));
        return $r;
    }, $st->fetchAll());
    $pendingTotal = [];
    foreach ($pdo->query("SELECT o.currency, COUNT(*) AS n, COALESCE(SUM(o.total_amount), 0) AS amt FROM orders o
        WHERE " . dealPendingSql('o') . "{$custScope} GROUP BY o.currency")->fetchAll() as $r) {
        $pendingTotal[] = ['currency' => $r['currency'] ?: 'IDR', 'orders' => (int) $r['n'], 'amount' => (float) $r['amt']];
    }

    // ---------- 5. 其它本周数字 ----------
    $cnt = function (string $sql) use ($pdo, $w) {
        $st = $pdo->prepare($sql);
        $st->execute([$w['start'], $w['end']]);
        return (int) $st->fetchColumn();
    };
    $iScope = ($scoped ? " AND i.customer_id IN (SELECT id FROM customers WHERE owner_id = {$uid})" : '') . branchCustSql('i.customer_id', $user);
    $qScope = ($scoped ? " AND q.customer_id IN (SELECT id FROM customers WHERE owner_id = {$uid})" : '') . branchCustSql('q.customer_id', $user);
    $cScope = ($scoped ? " AND c.owner_id = {$uid}" : '') . branchColSql('c.branch_id', $user);
    $other = [
        'new_customers' => $cnt("SELECT COUNT(*) FROM customers c WHERE c.created_at >= ? AND c.created_at < ?{$cScope}"),
        'new_inquiries' => $cnt("SELECT COUNT(*) FROM inquiries i WHERE i.created_at >= ? AND i.created_at < ?{$iScope}"),
        'quotes_sent' => $cnt("SELECT COUNT(*) FROM customer_quotes q WHERE q.sent_at >= ? AND q.sent_at < ?{$qScope}"),
        'orders_opened' => $cnt("SELECT COUNT(*) FROM orders o WHERE o.created_at >= ? AND o.created_at < ?{$custScope}"),
    ];

    jsonOk(['data' => [
        'week' => $w,
        'scoped' => $scoped,
        'totals' => array_values($totals),
        'deals' => $deals,
        'by_owner' => $byOwner,
        'need_cost' => $needCost,
        'trend' => $trend,
        'leads' => $leads,
        'lead_by' => $leadBy,
        'lead_todo' => $leadTodo,
        'lead_todo_total' => $leadTodoTotal,
        'pending' => $pending,
        'pending_total' => $pendingTotal,
        'corp_todo' => dealCorpTodo($pdo, $user),   // 要催对公、开税票的（全部，不只本周）
        'other' => $other,
    ]]);
}
