<?php
/**
 * 成本与毛利核算的接口（20261217）。计算规则见 includes/costing.php。
 *
 *   getQuoteCosting          内部核算：逐行 + 合计（只给登录的内部页面）
 *   saveQuoteCosts           只改成本单价：不动售价 / 总额 / 发票 / 订单金额，锁定的报价单也能填
 *   exportQuoteExcel         客户版 Excel：只有 6 列，取数走 quoteCustomerView()，拿不到成本
 *   exportQuoteInternalExcel 内部版 Excel：多 4 列内部核算 + 合计，文件里写明「不要发给客户」
 *
 * 入参一律叫 quote_id —— 分公司那道闸（branchGuard）按这个名字自动核对，不用另外登记。
 */
require_once __DIR__ . '/../../includes/costing.php';
require_once __DIR__ . '/../../includes/xlsx.php';

function handle_getQuoteCosting(PDO $pdo, array $input): void
{
    $qid = (int) ($input['quote_id'] ?? 0);
    if (!$qid) jsonError('请指定报价单');
    jsonOk(['data' => quoteCosting($pdo, $qid)]);
}

/**
 * 只改成本单价。
 * 为什么不走「修改报价单」：那个接口会重算运费、同步订单金额、已开票的还会把发票作废——
 * 补一个成本不该有这些后果。成本是内部数，不出现在任何给客户的单据上。
 *
 * 输入：quote_id, costs: [{item_id, cost_price}]（cost_price 留空 / 0 = 没填），
 *       price_incl_tax（1 = 填的是含税成本；按含税价报的单必须带，入库换成不含税）
 */
function handle_saveQuoteCosts(PDO $pdo, array $input, array $user): void
{
    $qid = (int) ($input['quote_id'] ?? 0);
    if (!$qid) jsonError('请指定报价单');
    $costs = $input['costs'] ?? null;
    if (!is_array($costs) || !$costs) jsonError('没有要保存的成本');

    $st = $pdo->prepare("SELECT price_incl_tax, tax_rate, tax_included FROM customer_quotes WHERE id = ?");
    $st->execute([$qid]);
    [, $pf] = priceInclFromInput($input, $st->fetch() ?: []);

    $st = $pdo->prepare("SELECT id, sell_price, cost_price FROM customer_quote_items WHERE quote_id = ?");
    $st->execute([$qid]);
    $items = [];
    foreach ($st->fetchAll() as $it) $items[(int) $it['id']] = $it;
    if (!$items) jsonError('报价单不存在或没有明细', 404);

    $changes = [];
    foreach ($costs as $c) {
        $iid = (int) ($c['item_id'] ?? 0);
        if (!isset($items[$iid])) jsonError('有一行明细不属于这张报价单，请刷新后重试');
        $raw = $c['cost_price'] ?? null;
        if ($raw === null || $raw === '') {
            $cost = 0.0;
        } else {
            if (!is_numeric($raw)) jsonError('成本单价必须是数字');
            $cost = (float) $raw;
            if ($cost < 0 || is_nan($cost) || is_infinite($cost)) jsonError('成本单价不能是负数');
        }
        if (abs($cost - priceShown((float) $items[$iid]['cost_price'], $pf)) < 1e-9) continue;   // 没变的行不动
        $changes[$iid] = priceStored($cost, $pf);
    }

    quoteSaveCosts($pdo, $qid, $changes, $user);
    jsonOk(['changed' => count($changes), 'data' => quoteCosting($pdo, $qid)]);
}

/**
 * 只改成本单价（[明细 id => 成本单价]）：不动售价、含运费单价、总额、发票、订单金额，留操作日志。
 * 「内部核算」里的「填写 / 修改成本」和「修改报价单」里只改了成本这两条路都走这里（20261223）。
 */
function quoteSaveCosts(PDO $pdo, int $qid, array $changes, array $user, string $via = ''): void
{
    if (!$changes) return;
    $before = quoteCosting($pdo, $qid)['summary'];
    $pdo->beginTransaction();
    try {
        // markup_amount 是「售价 − 成本」的冗余列，和「修改报价单」保持同一个写法
        $up = $pdo->prepare("UPDATE customer_quote_items SET cost_price = ?, markup_amount = sell_price - ? WHERE id = ? AND quote_id = ?");
        foreach ($changes as $iid => $cost) $up->execute([$cost, $cost, $iid, $qid]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonError('保存失败：' . $e->getMessage(), 500);
    }
    $after = quoteCosting($pdo, $qid)['summary'];
    $txt = fn (array $s) => $s['complete'] ? number_format((float) $s['cost_total']) : ('未填全（差 ' . $s['missing_cost_lines'] . ' 行）');
    opLog($pdo, 'customer_quote', $qid, 'update_costs',
        sprintf('%s改了 %d 行成本单价；成本合计 %s → %s', $via, count($changes), $txt($before), $txt($after)),
        (int) ($user['id'] ?? 0));
}

/** 导出共用：报价单头上的几行信息 */
function _costingXlsxMeta(XlsxBuilder $b, array $pairs, string $lastCol): void
{
    foreach ($pairs as [$k, $v]) {
        $b->row([['val' => $k, 'style' => XlsxBuilder::S_META_K], ['val' => (string) $v, 'style' => XlsxBuilder::S_META_V]], XlsxBuilder::S_META_V, 22);
        _xlsxAddMerge($b, 'B' . _xlsxRowIdx($b) . ':' . $lastCol . _xlsxRowIdx($b));
    }
}

/**
 * 客户看到的单价 / 金额：运费加进单价时是含运费单价和含运费小计，和报价单 PDF 同一个口径。
 * 按含税价报的单返回含税数（20261230）。前端同一个函数是 utils/docCheck.ts 的 docLine()。
 */
function _quoteCustomerLine(array $q, array $it): array
{
    $f = priceFactor($q);
    $cur = (string) ($q['currency'] ?? 'IDR');
    $inPrice = ($q['freight_mode'] ?? 'collect') === 'in_price';
    $unit = priceShown($inPrice && $it['price_with_freight'] !== null ? (float) $it['price_with_freight'] : (float) $it['sell_price'], $f);
    $amount = $inPrice && $it['line_total'] !== null ? amountShown((float) $it['line_total'], $f, $cur)
        : ($f > 1 ? round($unit * (float) $it['qty'], _priceIsCny($cur) ? 2 : 0) : $unit * (float) $it['qty']);
    return [$unit, $amount];
}

/**
 * 客户看到的合计（和报价单 / 发票 PDF 同一个算法，前端是 utils/docCheck.ts 的 docTotals()）：
 * incl 单价是不是含税价；freight 单独列的那行运费；net 不含税合计；tax 税额；grand 客户一共付多少。
 */
function _quoteCustomerTotals(array $q): array
{
    $cur = (string) (($q['currency'] ?? '') ?: 'IDR');
    $total = (float) ($q['total'] ?? 0);
    $rate = (float) ($q['tax_rate'] ?? 0);
    $legacyIncl = (int) ($q['tax_included'] ?? 0) === 1;      // 存量的「价内含税」单：total 本身就是含税总额
    $f = priceFactor($q);
    $freight = ($q['freight_mode'] ?? 'collect') === 'separate' ? amountShown((float) ($q['freight_amount'] ?? 0), $f, $cur) : 0.0;
    if ($rate <= 0) return ['incl' => false, 'freight' => $freight, 'net' => $total, 'tax' => 0.0, 'grand' => $total, 'rate' => 0.0];
    if ($legacyIncl) return ['incl' => true, 'freight' => $freight, 'net' => $total / (1 + $rate), 'tax' => $total - $total / (1 + $rate), 'grand' => $total, 'rate' => $rate];
    if ($f > 1) {
        $grand = _orderGrossOf($total, $rate, 0, $cur);
        return ['incl' => true, 'freight' => $freight, 'net' => $total, 'tax' => $grand - $total, 'grand' => $grand, 'rate' => $rate];
    }
    return ['incl' => false, 'freight' => $freight, 'net' => $total, 'tax' => $total * $rate, 'grand' => $total + $total * $rate, 'rate' => $rate];
}

/**
 * 客户版 Excel：产品名称 / 规格 / 数量 / 单位 / 报价单价 / 报价金额，只有这 6 列。
 * 全是写死的数值和文字：没有公式、没有隐藏列 / 隐藏表、没有批注，文件属性也是空的。
 */
function handle_exportQuoteExcel(PDO $pdo, array $input): void
{
    $qid = (int) ($input['quote_id'] ?? 0);
    if (!$qid) jsonError('请指定报价单');
    // 先过客户版这一层：下面的代码根本拿不到成本、毛利、供货来源
    $q = quoteCustomerView(_loadCustomerQuote($pdo, $qid));
    if (($q['status'] ?? '') === 'to_review') jsonError('这张报价单有追加物料还在待审批，审批通过后再导出');
    $issues = array_filter(moneyAudit($pdo, $qid), fn ($i) => in_array($i['code'], ['quote_total', 'line_total', 'order_total'], true));
    if ($issues) jsonError('金额校验没通过，不能导出：' . implode('；', array_column($issues, 'message')));

    $cur = (string) ($q['currency'] ?: 'IDR');
    $sym = $cur === 'CNY' ? '¥' : 'Rp';
    $num = $cur === 'CNY' ? XlsxBuilder::S_NUM2 : XlsxBuilder::S_NUM;
    $totalNum = $cur === 'CNY' ? XlsxBuilder::S_TOTAL_NUM2 : XlsxBuilder::S_TOTAL_NUM;

    $b = new XlsxBuilder('报价单');
    $colWidths = [30, 28, 10, 8, 18, 20];
    $b->setColWidths($colWidths);
    $b->mergeRange('A1:F1', getSetting($pdo, 'company_name', '星选建材') . '  报价单  ' . $q['no'], XlsxBuilder::S_TITLE, 36);
    $meta = [
        ['客户', (string) ($q['customer_company'] ?: $q['customer_name'] ?: '-')],
        ['报价单号', (string) $q['no']],
        ['日期', substr((string) ($q['created_at'] ?? ''), 0, 10)],
        ['货币', $cur],
    ];
    if (!empty($q['valid_until'])) $meta[] = ['有效期至', substr((string) $q['valid_until'], 0, 10)];
    if (!empty($q['production_cycle'])) $meta[] = ['生产周期', (string) $q['production_cycle']];
    _costingXlsxMeta($b, $meta, 'F');
    $b->emptyRow(6);

    // 合计和单价口径：和报价单 PDF 同一个算法；按含税价报的单，单价和金额都是含税数（20261230）
    $sum = _quoteCustomerTotals($q);
    $inclTag = $sum['incl'] && priceInclOn($q) ? '（含税）' : '';
    $b->row(['产品名称', '规格', '数量', '单位', "报价单价{$inclTag}({$sym})", "报价金额{$inclTag}({$sym})"], XlsxBuilder::S_HEADER, 28);
    foreach ($q['items'] as $it) {
        [$unit, $amount] = _quoteCustomerLine($q, $it);
        $name = (string) $it['product_name'];
        // 品牌 / 型号：报价单 PDF 上印在产品名下面，这里并进产品名称一格
        $brand = !empty($it['show_brand']) ? implode(' / ', array_filter([(string) ($it['brand_display'] ?? ''), (string) ($it['model_display'] ?? '')])) : '';
        if ($brand !== '') $name .= "（{$brand}）";
        $lines = max(_xlsxEstimateLines($name, $colWidths[0]), _xlsxEstimateLines((string) $it['spec'], $colWidths[1]));
        $b->row([
            ['val' => $name, 'style' => XlsxBuilder::S_DATA_LEFT],
            ['val' => (string) $it['spec'], 'style' => XlsxBuilder::S_DATA_LEFT],
            ['val' => (float) $it['qty'], 'style' => XlsxBuilder::S_DATA_CENTER],
            ['val' => (string) $it['unit'], 'style' => XlsxBuilder::S_DATA_CENTER],
            ['val' => $unit, 'style' => $num],
            ['val' => $amount, 'style' => $num],
        ], XlsxBuilder::S_DATA_CENTER, max(24, $lines * 16 + 6));
    }

    // 运费单独列一行（20261230）：和货品排在一起，数量写 1
    if ($sum['freight'] > 0) {
        $b->row([
            ['val' => '运费', 'style' => XlsxBuilder::S_DATA_LEFT], ['val' => '', 'style' => XlsxBuilder::S_DATA_LEFT],
            ['val' => 1, 'style' => XlsxBuilder::S_DATA_CENTER], ['val' => '项', 'style' => XlsxBuilder::S_DATA_CENTER],
            ['val' => $sum['freight'], 'style' => $num], ['val' => $sum['freight'], 'style' => $num],
        ], XlsxBuilder::S_DATA_CENTER, 24);
    }

    // 合计（税率 0 = 不涉税，只有一行合计）
    $rate = $sum['rate'];
    $incl = $sum['incl'];
    $net = $sum['net'];
    $grand = $sum['grand'];
    $tax = $inclTag !== '' ? $grand - round($net, $cur === 'CNY' ? 2 : 0) : $sum['tax'];
    $pct = rtrim(rtrim(number_format($rate * 100, 2, '.', ''), '0'), '.');
    $sumRow = function (string $label, float $v) use ($b, $totalNum) {
        $b->row([
            ['val' => $label, 'style' => XlsxBuilder::S_TOTAL], ['val' => '', 'style' => XlsxBuilder::S_TOTAL],
            ['val' => '', 'style' => XlsxBuilder::S_TOTAL], ['val' => '', 'style' => XlsxBuilder::S_TOTAL],
            ['val' => '', 'style' => XlsxBuilder::S_TOTAL], ['val' => $v, 'style' => $totalNum],
        ], XlsxBuilder::S_TOTAL, 26);
        _xlsxAddMerge($b, 'A' . _xlsxRowIdx($b) . ':E' . _xlsxRowIdx($b));
    };
    if ($inclTag !== '') {
        // 上面每行都是含税数，先写合计（各行相加正好等于它），再写其中多少是税
        $sumRow('合计（含税）', $grand);
        $sumRow('其中 不含税货款', $net);
        $sumRow("其中 税额 VAT {$pct}%", $tax);
    } elseif ($rate > 0) {
        $sumRow('小计（不含税）', $net);
        $sumRow("税额 VAT {$pct}%", $tax);
        $sumRow($incl ? '合计（含税）' : '税后合计', $grand);
    } else {
        $sumRow('合计', $grand);
    }

    $b->emptyRow(6);
    $mode = (string) ($q['freight_mode'] ?? 'collect');
    $notes = ["货币：{$cur}"];
    if ($rate > 0) $notes[] = ($incl ? '以上单价含税' : '以上单价不含税') . "（VAT {$pct}%）";
    $notes[] = ['in_price' => '运费：已含在单价内', 'separate' => '运费：已单独列出', 'absorb' => '运费：免运费'][$mode] ?? '运费：到付';
    foreach ($notes as $n) {
        $b->row([['val' => '* ' . $n, 'style' => XlsxBuilder::S_NOTE]]);
        _xlsxAddMerge($b, 'A' . _xlsxRowIdx($b) . ':F' . _xlsxRowIdx($b));
    }

    $b->emit('报价单_' . $q['no'] . '.xlsx');
    exit;
}

/**
 * 内部版 Excel：客户版 6 列 + 供应商成本单价 / 成本金额 / 毛利额 / 毛利率，最后一行合计。
 * 文件名、表名、第一行都写明「内部版（含成本），不要发给客户」。
 */
function handle_exportQuoteInternalExcel(PDO $pdo, array $input, array $user): void
{
    $qid = (int) ($input['quote_id'] ?? 0);
    if (!$qid) jsonError('请指定报价单');
    $q = _loadCustomerQuote($pdo, $qid);
    $c = quoteCosting($pdo, $qid);
    $cur = $c['currency'];
    $sym = $cur === 'CNY' ? '¥' : 'Rp';
    $cny = $cur === 'CNY';
    $num = fn (bool $red = false) => $cny ? ($red ? XlsxBuilder::S_NUM2_RED : XlsxBuilder::S_NUM2) : ($red ? XlsxBuilder::S_NUM_RED : XlsxBuilder::S_NUM);
    $tnum = fn (bool $red = false) => $cny ? ($red ? XlsxBuilder::S_TOTAL_NUM2_RED : XlsxBuilder::S_TOTAL_NUM2) : ($red ? XlsxBuilder::S_TOTAL_NUM_RED : XlsxBuilder::S_TOTAL_NUM);
    $inPrice = $c['freight_mode'] === 'in_price' && $c['freight_amount'] > 0;

    $b = new XlsxBuilder('内部版-不要发给客户');
    $colWidths = [28, 24, 10, 8, 16, 18, 18, 18, 18, 12];
    $b->setColWidths($colWidths);
    $b->mergeRange('A1:J1', '⚠ 内部版（含成本），不要发给客户', XlsxBuilder::S_WARN, 30);
    $b->mergeRange('A2:J2', getSetting($pdo, 'company_name', '星选建材') . '  报价单内部核算  ' . $q['no'], XlsxBuilder::S_TITLE, 34);
    _costingXlsxMeta($b, [
        ['客户', (string) ($q['customer_company'] ?: $q['customer_name'] ?: '-')],
        ['报价单号', (string) $q['no']],
        ['导出时间', date('Y-m-d H:i')],
        ['货币', $cur],
    ], 'J');
    $b->emptyRow(6);

    $b->row(['产品名称', '规格', '数量', '单位',
        ($inPrice ? '报价单价（不含运费）' : '报价单价') . "({$sym})", "报价金额({$sym})",
        "供应商成本单价({$sym})", "成本金额({$sym})", "毛利额({$sym})", '毛利率'], XlsxBuilder::S_HEADER, 32);
    foreach ($c['lines'] as $l) {
        $neg = $l['has_cost'] && $l['profit'] < 0;
        $rowLines = max(_xlsxEstimateLines($l['product_name'], $colWidths[0]), _xlsxEstimateLines($l['spec'], $colWidths[1]));
        $missing = ['val' => '未填成本', 'style' => XlsxBuilder::S_DATA_CENTER];
        $b->row([
            ['val' => $l['product_name'], 'style' => XlsxBuilder::S_DATA_LEFT],
            ['val' => $l['spec'], 'style' => XlsxBuilder::S_DATA_LEFT],
            ['val' => $l['qty'], 'style' => XlsxBuilder::S_DATA_CENTER],
            ['val' => $l['unit'], 'style' => XlsxBuilder::S_DATA_CENTER],
            ['val' => $l['unit_price'], 'style' => $num()],
            ['val' => $l['quote_amount'], 'style' => $num()],
            $l['has_cost'] ? ['val' => $l['cost_price'], 'style' => $num()] : $missing,
            $l['has_cost'] ? ['val' => $l['cost_amount'], 'style' => $num()] : $missing,
            $l['has_cost'] ? ['val' => $l['profit'], 'style' => $num($neg)] : $missing,
            ['val' => costingFmtPct($l['margin_pct'], $l['has_cost']), 'style' => $neg ? XlsxBuilder::S_TEXT_RED : XlsxBuilder::S_DATA_CENTER],
        ], XlsxBuilder::S_DATA_CENTER, max(24, $rowLines * 16 + 6));
    }

    // 合计：整单毛利率 = 毛利额合计 ÷ 报价合计（不是各行毛利率求平均）；有一行没填成本就不出成本合计和毛利
    $s = $c['summary'];
    $neg = $s['complete'] && $s['profit_total'] < 0;
    $gap = ['val' => $s['lines'] ? '有 ' . $s['missing_cost_lines'] . ' 行未填成本' : '-', 'style' => XlsxBuilder::S_TOTAL];
    $b->row([
        ['val' => '合计', 'style' => XlsxBuilder::S_TOTAL], ['val' => '', 'style' => XlsxBuilder::S_TOTAL],
        ['val' => '', 'style' => XlsxBuilder::S_TOTAL], ['val' => '', 'style' => XlsxBuilder::S_TOTAL],
        ['val' => '', 'style' => XlsxBuilder::S_TOTAL],
        ['val' => $s['quote_total'], 'style' => $tnum()],
        ['val' => '', 'style' => XlsxBuilder::S_TOTAL],
        $s['complete'] ? ['val' => $s['cost_total'], 'style' => $tnum()] : $gap,
        $s['complete'] ? ['val' => $s['profit_total'], 'style' => $tnum($neg)] : $gap,
        ['val' => costingFmtPct($s['margin_pct'], $s['complete']), 'style' => $neg ? XlsxBuilder::S_TEXT_RED : XlsxBuilder::S_TOTAL],
    ], XlsxBuilder::S_TOTAL, 28);
    _xlsxAddMerge($b, 'A' . _xlsxRowIdx($b) . ':E' . _xlsxRowIdx($b));

    $b->emptyRow(6);
    $notes = [
        '毛利额 = 报价金额 − 成本金额；毛利率 = 毛利额 ÷ 报价金额；整单毛利率 = 毛利额合计 ÷ 报价合计。',
        '金额都是不含税的；毛利只算货物，运费不算利润。',
    ];
    if ($inPrice) $notes[] = '这单运费 ' . $sym . ' ' . costingFmtMoney($c['freight_amount'], $cur) . ' 已分摊进客户看到的单价；上表的报价单价、报价金额是分摊前的货物价格。';
    if ($c['freight_mode'] === 'separate' && $c['freight_amount'] > 0) $notes[] = '这单运费 ' . $sym . ' ' . costingFmtMoney($c['freight_amount'], $cur) . '（不含税）在单据上单独列了一行，没有计入上表。';
    if ($c['freight_mode'] === 'absorb' && $c['freight_amount'] > 0) $notes[] = '这单运费 ' . $sym . ' ' . costingFmtMoney($c['freight_amount'], $cur) . ' 由我方承担，没有计入上表。';
    if ($c['tax_divisor'] > 1 || $c['price_incl_tax']) $notes[] = '这张单的客户单价是含税价，上表已换算成不含税。';
    $notes[] = '本文件含成本和毛利，仅供内部使用，不要发给客户。';
    foreach ($notes as $n) {
        $b->row([['val' => '* ' . $n, 'style' => XlsxBuilder::S_NOTE]]);
        _xlsxAddMerge($b, 'A' . _xlsxRowIdx($b) . ':J' . _xlsxRowIdx($b));
    }

    opLog($pdo, 'customer_quote', $qid, 'export_internal_xlsx', '导出内部版（含成本）', (int) ($user['id'] ?? 0));
    $b->emit('内部版_含成本_不要发给客户_' . $q['no'] . '.xlsx');
    exit;
}
