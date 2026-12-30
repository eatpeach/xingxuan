<?php
/**
 * 按含税价报的单（20261230）
 *
 * 起因：跟单给客户报的是含税价（比如 39,000 / 张），系统只认不含税价，他得先自己 ÷ 1.11 填 35,135.14，
 * 系统再 × 1.11 加回来，合计就差几盾到几十盾；再加上运费凑整，一张 3 亿多的单差了五万多。
 * 客户拿计算器按「单价 × 数量 + 运费」算，对不上就不认这张单。
 *
 * 做法：商机 / 报价单上多一个标记 price_incl_tax。
 *   1 = 这张单的单价、成本价、运费都是含税的（11% 已经在里面），页面上填的、单据上印的都是含税数，合计 = 各行相加，不再另外加税；
 *   0 = 照旧：填不含税价，系统在合计上另加 11%。
 *
 * 🔴 入库的数永远是不含税的（sell_price / cost_price / supplier_price / freight_amount / total / orders.total_amount …），
 *    系统里几十处统计、毛利、对账都是按不含税算的，一个都不用改。含税单入库时 ÷ 1.11 **不取整**，
 *    所以 × 1.11 取整一定能还原成当初填的那个含税数；整单总额入库留 2 位小数（人民币 4 位），_orderGrossOf() 乘回去一盾不差。
 *    ⚠ 别在别处把含税单的单价 round 到 2 位再存回去；要显示就用 priceShown() / amountShown()。
 *
 * 🔴 接口里的价格是哪种口径，由请求自己带 price_incl_tax 说明，见 priceInclFromInput()。
 *
 * 前端 frontend/src/utils/priceBasis.ts 是同一套，改一边必须改另一边。
 * 测试：backend/tests/price_basis_test.php、frontend/tests/priceBasis.test.ts
 */

/** 这张单（报价单 / 商机的一行记录）是不是按含税价报的。不涉税的单谈不上含税价 */
function priceInclOn(array $q): bool
{
    return (int) ($q['price_incl_tax'] ?? 0) === 1 && (float) ($q['tax_rate'] ?? 0) > 0 && (int) ($q['tax_included'] ?? 0) !== 1;
}

/** 不含税 × 这个数 = 单据上的数。含税单 1.11，其余 1 */
function priceFactor(array $q): float
{
    return priceInclOn($q) ? 1 + (float) $q['tax_rate'] : 1.0;
}

function _priceIsCny(string $currency): bool
{
    return strtoupper($currency) === 'CNY';
}

/** 单价：库里的不含税数 → 给人看、给人填的数 */
function priceShown(float $net, float $factor): float
{
    return $factor > 1 ? round($net * $factor, 2) : $net;
}

/** 单价 / 运费：人填的数 → 入库的不含税数（不取整，见文件头） */
function priceStored(float $shown, float $factor): float
{
    return $factor > 1 ? $shown / $factor : $shown;
}

/** 金额（每行金额、运费、合计）：库里的不含税数 → 单据上的数。含税单取整到盾 / 分，因为它当初就是整数 */
function amountShown(float $net, float $factor, string $currency = 'IDR'): float
{
    return $factor > 1 ? round($net * $factor, _priceIsCny($currency) ? 2 : 0) : $net;
}

/** 整单总额：单据上的数 → 入库的不含税总额。小数位留够，_orderGrossOf() 乘回去一定等于原来的数 */
function totalStored(float $shown, float $factor, string $currency = 'IDR'): float
{
    return $factor > 1 ? round($shown / $factor, _priceIsCny($currency) ? 4 : 2) : $shown;
}

/**
 * 请求里的价格是哪种口径。返回 [0/1, 系数（1 或 1.11）]。
 *  - 带了 price_incl_tax：按它的（不涉税的单、存量「价内含税」的单没有这回事，一律当 0）
 *  - 没带：商机 / 报价单本来就是不含税的 → 按不含税（和以前一样）；
 *          本来是含税单 → 报错。多半是没刷新的旧页面，或者接口忘了带，猜错一次就差 11%，宁可不让存
 */
function priceInclFromInput(array $input, array $doc): array
{
    if (array_key_exists('price_incl_tax', $input)) {
        $on = (int) (bool) $input['price_incl_tax'];
    } elseif (priceInclOn($doc)) {
        jsonError('这张单是按含税价报的，当前页面是旧版本，请刷新页面再操作（调接口要带 price_incl_tax，说明填的是含税价还是不含税价）', 409);
    } else {
        $on = 0;
    }
    $doc['price_incl_tax'] = $on;
    return [priceInclOn($doc) ? 1 : 0, priceFactor($doc)];
}

/**
 * 一张报价单的钱怎么算：全部按「单据上的数」算好，再换成入库的不含税数。
 *
 * @param array $q      报价单这一行（currency / freight_mode / freight_amount / price_incl_tax / tax_rate …）
 * @param array $items  明细（qty、sell_price，按 id 排好）
 * @return array factor 系数；shown 分摊结果（单据上的数，见 freightAllocate）；freight_line 单独列的那行运费（单据上的数，没有就是 0）；
 *               total_shown 单据上「货品 + 运费」的合计（含税单 = 客户要付的总额；不含税单 = 加税前的合计）；
 *               total 入库的不含税总额
 */
function quoteMoneyCalc(array $q, array $items, int $algo = FREIGHT_ALGO_CURRENT): array
{
    $cur = strtoupper((string) (($q['currency'] ?? '') ?: 'IDR'));
    $f = priceFactor($q);
    $mode = freightMode($q['freight_mode'] ?? 'collect');
    $freight = $mode === 'in_price' || $mode === 'separate' ? round(amountShown((float) ($q['freight_amount'] ?? 0), $f, $cur), 2) : 0.0;
    $lines = array_map(fn ($it) => ['qty' => (float) $it['qty'], 'price' => priceShown((float) $it['sell_price'], $f)], array_values($items));
    // 只有「加进单价」才把运费摊进客户价格；到付 / 单独列 / 我方承担客户看到的就是原单价
    $res = freightAllocate($lines, $mode === 'in_price' ? $freight : 0.0, $cur, $algo, $f > 1);
    $line = $mode === 'separate' ? $freight : 0.0;
    $shown = $line > 0 ? round($res['total'] + $line, 2) : $res['total'];
    return ['factor' => $f, 'mode' => $mode, 'shown' => $res, 'freight_line' => $line, 'total_shown' => $shown, 'total' => totalStored($shown, $f, $cur)];
}
