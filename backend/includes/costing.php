<?php
/**
 * 成本与毛利核算（20261217）—— 只按「毛利」算，没有「加价率」这一项
 *
 * 每一行：
 *   报价金额 = 数量 × 报价单价
 *   成本金额 = 数量 × 供应商成本单价
 *   毛利额   = 报价金额 − 成本金额
 *   毛利率   = 毛利额 ÷ 报价金额（以卖价为分母）
 * 整单：各行相加；整单毛利率 = 毛利额合计 ÷ 报价合计（不是各行毛利率求平均）。
 *
 * 口径：
 *  1. 报价单价用「分摊运费之前」的货物单价 customer_quote_items.sell_price —— 毛利只算货物，运费不算利润。
 *     （运费加进单价后客户看到的是 price_with_freight / line_total，那两列这里不用。）
 *  2. 金额按不含税算：现在的单子税都是另加的，sell_price 本来就不含税；
 *     存量的「价内含税」单（tax_included = 1）先 ÷ (1 + 税率) 再算。成本单价按不含税录入。
 *     按含税价报的单（price_incl_tax = 1，20261230）：库里的单价和成本本来就已经换成不含税，这里不用再除；
 *     页面上让人填 / 核对的单价和成本用含税数（unit_shown / cost_shown），毛利额照旧是不含税的。
 *  3. 成本没填就是没填，不当 0 去算：这一行的成本金额 / 毛利额 / 毛利率都是 null（页面显示「未填成本」）。
 *     只要有一行没填，整单的成本合计 / 毛利就不出数，免得拿半截成本算出个虚高的毛利。
 *     报价金额为 0 时毛利率是 null（页面显示「-」）。任何地方都不会出现 NaN / INF / 除以 0。
 *  4. 这里的数都保留原始精度，不取整；取整只在显示 / 导出时做（印尼盾不带小数，百分比 2 位）。
 *
 * 什么算「没填成本」：
 *  - cost_price 是空 / 0（系统里一直是这个约定，见 _factoryRebateAuto 的 no_cost）
 *  - 历史订单导入、快速开票、散客报价这三种入口没有成本可填，建单时代码自动写了 成本价 = 售价（markup 0）。
 *    那不是真成本，按没填处理（否则这些老单全显示「毛利 0」）。判断条件写死：报价单类型是这几种、
 *    这一行没有供货来源、成本价和售价相等。填上真实成本（和售价不同）之后就按真成本算。
 *
 * 前端 frontend/src/utils/costing.ts 是同一套算法（编辑时实时算），两边各有测试：
 * backend/tests/costing_test.php、frontend/tests/costing.test.ts
 */

/** 建单时自动把成本价写成售价的入口（customer_quotes.markup_strategy.type） */
const COSTING_PLACEHOLDER_TYPES = ['imported', 'imported_batch', 'casual', 'direct'];

/** 报价单类型：markup_strategy 可能是 JSON 串，也可能已经解成数组 */
function costingQuoteType($markupStrategy): string
{
    if (is_string($markupStrategy) && $markupStrategy !== '') $markupStrategy = json_decode($markupStrategy, true);
    return is_array($markupStrategy) ? (string) ($markupStrategy['type'] ?? '') : '';
}

/** 「价内含税」的老单要除的系数；其余是 1 */
function costingTaxDivisor($taxIncluded, $taxRate): float
{
    $rate = (float) $taxRate;
    return ((int) $taxIncluded) === 1 && $rate > 0 ? 1 + $rate : 1.0;
}

/** 这一行有没有填成本 */
function costingHasCost(array $item, string $quoteType = ''): bool
{
    $cost = $item['cost_price'] ?? null;
    if ($cost === null || $cost === '' || !is_numeric($cost) || (float) $cost <= 0) return false;
    if (in_array($quoteType, COSTING_PLACEHOLDER_TYPES, true)
        && empty($item['source_supplier_quote_item_id'])
        && abs((float) $cost - (float) ($item['sell_price'] ?? 0)) < 0.005) {
        return false;   // 建单时自动填的 成本价 = 售价，不是真成本
    }
    return true;
}

/**
 * 一行的核算。
 * @return array{qty: float, unit_price: float, quote_amount: float, has_cost: bool,
 *               cost_price: ?float, cost_amount: ?float, profit: ?float, margin_pct: ?float}
 *         margin_pct 是百分数（9.0909… 表示 9.09%）
 */
function costingLine(array $item, string $quoteType = '', float $taxDivisor = 1.0): array
{
    $qty = (float) ($item['qty'] ?? 0);
    $unit = (float) ($item['sell_price'] ?? 0) / ($taxDivisor > 0 ? $taxDivisor : 1.0);
    $quote = $qty * $unit;
    $has = costingHasCost($item, $quoteType);
    $cost = $has ? (float) $item['cost_price'] : null;
    $costAmt = $has ? $qty * $cost : null;
    $profit = $has ? $quote - $costAmt : null;
    return [
        'qty' => $qty,
        'unit_price' => $unit,
        'quote_amount' => $quote,
        'has_cost' => $has,
        'cost_price' => $cost,
        'cost_amount' => $costAmt,
        'profit' => $profit,
        'margin_pct' => $has && abs($quote) > 1e-9 ? $profit / $quote * 100 : null,
    ];
}

/**
 * 整单合计（传入 costingLine 的结果）。
 * complete = 每一行都填了成本；不完整时 cost_total / profit_total / margin_pct 都是 null。
 */
function costingSummary(array $lines): array
{
    $quote = 0.0;
    $cost = 0.0;
    $missing = 0;
    foreach ($lines as $l) {
        $quote += (float) $l['quote_amount'];
        if (!empty($l['has_cost'])) $cost += (float) $l['cost_amount'];
        else $missing++;
    }
    $n = count($lines);
    $complete = $n > 0 && $missing === 0;
    $profit = $complete ? $quote - $cost : null;
    return [
        'lines' => $n,
        'missing_cost_lines' => $missing,
        'complete' => $complete,
        'quote_total' => $quote,
        'cost_total' => $complete ? $cost : null,
        'profit_total' => $profit,
        'margin_pct' => $complete && abs($quote) > 1e-9 ? $profit / $quote * 100 : null,
    ];
}

/**
 * 一张报价单的内部核算：逐行 + 合计。只给登录的内部页面用，任何给客户的出口都不许调它。
 */
function quoteCosting(PDO $pdo, int $quoteId): array
{
    $st = $pdo->prepare("SELECT id, no, currency, markup_strategy, tax_included, tax_rate, price_incl_tax, freight_mode, freight_amount, total
        FROM customer_quotes WHERE id = ?");
    $st->execute([$quoteId]);
    $q = $st->fetch();
    if (!$q) jsonError('报价单不存在', 404);
    $type = costingQuoteType($q['markup_strategy']);
    $div = costingTaxDivisor($q['tax_included'], $q['tax_rate']);
    $st = $pdo->prepare("SELECT id, product_name, spec, unit, qty, cost_price, sell_price, source_supplier_quote_item_id
        FROM customer_quote_items WHERE quote_id = ? ORDER BY id ASC");
    $st->execute([$quoteId]);
    $lines = [];
    foreach ($st->fetchAll() as $it) {
        $lines[] = [
            'item_id' => (int) $it['id'],
            'product_name' => (string) $it['product_name'],
            'spec' => (string) $it['spec'],
            'unit' => (string) $it['unit'],
            // 前端编辑成本时要用同一套规则实时重算，所以把原始售价和「有没有供货来源」也带上
            'sell_price' => (float) $it['sell_price'],
            'has_source' => !empty($it['source_supplier_quote_item_id']),
        ] + costingLine($it, $type, $div);
    }
    $mode = (string) ($q['freight_mode'] ?: 'collect');
    return [
        'quote_id' => (int) $q['id'],
        'quote_no' => (string) $q['no'],
        'currency' => (string) ($q['currency'] ?: 'IDR'),
        'quote_type' => $type,
        'tax_divisor' => $div,
        // 1 = 按含税价报的单：页面填成本、看单价用含税数（× tax_rate 换算）
        'price_incl_tax' => priceInclOn($q) ? 1 : 0,
        'tax_rate' => (float) $q['tax_rate'],
        'freight_mode' => $mode,
        'freight_amount' => $mode === 'collect' ? 0.0 : (float) $q['freight_amount'],
        'lines' => $lines,
        'summary' => costingSummary($lines),
    ];
}

/**
 * 一批报价单的整单合计（列表用，一次查完，不逐单查）。
 * @return array<int, array> quote_id => costingSummary()
 */
function quoteCostingSummaries(PDO $pdo, array $quoteIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $quoteIds))));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT id, markup_strategy, tax_included, tax_rate FROM customer_quotes WHERE id IN ({$in})");
    $st->execute($ids);
    $meta = [];
    foreach ($st->fetchAll() as $q) {
        $meta[(int) $q['id']] = [costingQuoteType($q['markup_strategy']), costingTaxDivisor($q['tax_included'], $q['tax_rate'])];
    }
    $st = $pdo->prepare("SELECT quote_id, qty, cost_price, sell_price, source_supplier_quote_item_id
        FROM customer_quote_items WHERE quote_id IN ({$in}) ORDER BY id ASC");
    $st->execute($ids);
    $byQuote = [];
    foreach ($st->fetchAll() as $it) {
        $qid = (int) $it['quote_id'];
        if (!isset($meta[$qid])) continue;
        $byQuote[$qid][] = costingLine($it, $meta[$qid][0], $meta[$qid][1]);
    }
    $out = [];
    foreach ($meta as $qid => $_) $out[$qid] = costingSummary($byQuote[$qid] ?? []);
    return $out;
}

/* ================= 客户版：给客户的出口只能拿到这个 =================
 *
 * 报价单 / 发票的打印页、客户版 Excel 都从这里取数。成本、毛利、供货来源这些字段在服务端就去掉，
 * 不是靠前端不显示。新加内部字段时，如果名字里不带下面这些词，要记得加进来（测试会扫一遍）。
 */

/** 明细行上的内部字段 */
const COSTING_INTERNAL_ITEM_FIELDS = ['cost_price', 'markup_amount', 'source_supplier_quote_item_id'];
/** 报价单上的内部字段：加价策略（里面可能带供应商名和加价比例）、按供应商拆分（带成本和毛利） */
const COSTING_INTERNAL_QUOTE_FIELDS = ['markup_strategy', 'suppliers', 'supplier_count', 'costing'];

/** 订单上的内部字段：成本、供应商、返佣 / 佣金、钱先进了哪个账户（合同打印页会带订单信息，那也是给客户的出口） */
const COSTING_INTERNAL_ORDER_FIELDS = ['cost_amount', 'supplier_name', 'commission_rule_json', 'channel_partner_id',
    'factory_rebate_amount', 'factory_rebate_confirmed_at', 'factory_rebate_confirmed_by', 'factory_rebate_remark', 'costing',
    'deal_pay_via', 'corp_state', 'corp_note', 'corp_at', 'corp_by'];

function orderCustomerView(array $o): array
{
    foreach (COSTING_INTERNAL_ORDER_FIELDS as $f) unset($o[$f]);
    return $o;
}

function quoteCustomerView(array $q): array
{
    foreach (COSTING_INTERNAL_QUOTE_FIELDS as $f) unset($q[$f]);
    foreach (($q['items'] ?? []) as $i => $it) {
        foreach (COSTING_INTERNAL_ITEM_FIELDS as $f) unset($it[$f]);
        $q['items'][$i] = $it;
    }
    $q['view'] = 'customer';
    return $q;
}

/** 显示用：金额取整（印尼盾不带小数，人民币 2 位）。null → 传进来的占位文字 */
function costingFmtMoney(?float $v, string $currency = 'IDR', string $empty = '未填成本'): string
{
    if ($v === null || is_nan($v) || is_infinite($v)) return $empty;
    $s = strtoupper($currency) === 'CNY' ? number_format(abs($v), 2, '.', ',') : number_format(round(abs($v)), 0, '.', ',');
    // 四舍五入后是 0 就不带负号（-0.3 盾显示成 0，不显示 -0）
    return ($v < 0 && (float) str_replace(',', '', $s) != 0 ? '-' : '') . $s;
}

/** 显示用：毛利率 2 位小数。没填成本 → 「未填成本」，报价金额为 0 → 「-」 */
function costingFmtPct(?float $pct, bool $hasCost = true): string
{
    if (!$hasCost) return '未填成本';
    if ($pct === null || is_nan($pct) || is_infinite($pct)) return '-';
    $s = number_format($pct, 2, '.', '');
    return ($s === '-0.00' ? '0.00' : $s) . '%';
}
