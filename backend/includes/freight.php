<?php
/**
 * 运费方式 + 按金额权重分摊（20261112；20261216 改成「每行 单价 × 数量 = 小计」；20261221 含运费单价凑整百；
 * 20261230 改回精确：总价 = 货品 + 运费，一盾不差）
 *
 * 四种运费方式：
 *   collect  到付       —— 客户收货时自付，不计入订单金额，单据上注明「运费：到付」
 *   in_price 加进单价   —— 总运费按金额权重分摊进各行单价
 *   separate 单独列一行 —— 货品单价原样不动，单据上在货品下面多印一行「运费」，总价 = 货品 + 运费（20261230）
 *   absorb   我方承担   —— 不加到客户单价，运费记入该单成本（影响毛利），单据上写「运费：免运费」
 *
 * 分摊规则（不是平均分）：
 *   每行分摊运费 = 总运费 × (该行金额 ÷ 所有货品总金额)
 *   含运费单价   = 原单价 + 该行分摊运费 ÷ 该行数量，取整（IDR 到 1，CNY 到 0.01）
 *   每行小计     = 含运费单价 × 数量（同样取整）
 *   取整之后各行小计合计和「货品总额 + 运费」会差一点（尾差），怎么处理分两版：
 *
 *   算法 1（20261112，老单子）：尾差直接加到行金额最大那一行的小计上。
 *     总价对，但那一行 单价 × 数量 ≠ 小计，客户拿计算器一按就觉得算错了。
 *   算法 2（20261216 ~ 20261221）：尾差不进小计，改成把个别行的含运费单价调 1 个最小单位来凑平
 *     （找步数最少的调法；同数量的几行按金额占比分）。这样每一行 单价 × 数量 = 小计，
 *     总价仍然完全等于 货品总额 + 运费。只有实在凑不平时（数量带小数、数量的最大公约数除不尽差额、
 *     或者会把某行调到低于原单价）才把剩下的尾差照算法 1 放到金额最大那一行，编辑页会标「含尾差」。
 *   算法 3（20261221 ~ 20261230）：含运费单价凑整。算法 2 的单价是 42,543、12,126 这种零碎数，跟单看着难受，
 *     按跟单定的规则改成：
 *       ① 每行先照样按比例算出含运费单价，再四舍五入到「整百」——但档位不超过单价的 1%
 *          （一万以上整百，一千到一万整十，一千以下 1 盾），也不能让这一行进一档就多出总运费的 5% 以上
 *          （数量特别大的行退到整十 / 1 盾）；CNY 仍到分；凑完不能低于原单价；
 *       ② 不少收运费：凑完的合计比「货品 + 运费」少，就挑往下凑的行往上进一档补齐（挑最贴近补齐的那行）；
 *       ③ 多收得越少越好：再把往上凑的行能退一档的退掉（退了也不能少收）。
 *     每行 单价 × 数量 = 小计，没有尾差；总价 = 各行小计相加，会比「货品 + 运费」多一点点（凑整多收的部分，结果里的 rounding），
 *     单据上只写「单价已含运费」，不单列运费数，所以客户看不出差别。凑整多收的钱算在这单的运费里（alloc 合计 = 总价 − 货品）。
 *     ⚠ 停用原因：客户自己会算「货品 + 运费」，多一万盾他也对不上，单子就退回来了。
 *   算法 4（20261230 起，现行）：**总价永远 = 货品 + 运费，不多收、不少收**；单价在这个前提下尽量凑整。
 *     ① 先看能不能让每行含运费单价都是整百、同时合计正好等于总价；不行再依次试 整 50、整 10、只留一行零头、整 5、1 盾
 *        （档位不超过单价的 1%，便宜小件自动用小档；CNY 同理，最小到分）；
 *     ② 每行离「按金额占比算出来的单价」不超过 1%（或 1 档），不能低于原单价；有多种凑法时挑离占比最近的那种；
 *     ③ 数学上凑不出来的（比如 3 件货、运费除不尽），剩下的尾差放在金额最大那一行的小计上，编辑页会标「含尾差」，总价照样不差。
 *     嫌含运费单价不好看、或者客户要看得见运费的，用「单独列一行」：单价就是报的那个价。
 *
 * 🔴 报价单用的是哪一版存在 customer_quotes.freight_algo 上（老数据默认 1，重算一次就升到现行版）。
 *    换算法以后，已经开好的单子一个数都不会变；只有新生成、或重新保存运费 / 明细的单子按现行版算。
 *    对账 / 出门前检查必须按单子自己的版本核对，不能拿新算法去核老单子——否则老单子会被误报金额不对、开不了票。
 *
 * 顺序：先分摊运费，再算 PPN（打印页按 total 算税）；运费不参与加点（加点只作用在原单价上）。
 * 按含税价报的单（customer_quotes.price_incl_tax = 1，见 price_basis.php）：货品、运费、分摊全部按含税的数算，
 * 所以客户看到的总价 = 含税单价 × 数量 + 含税运费，算完再换回不含税入库。
 *
 * 前端 frontend/src/utils/freight.ts 是同一套算法（编辑页实时预览用），改一边必须改另一边，
 * 两边各有单元测试：backend/tests/freight_alloc_test.php、frontend/tests/freight.test.ts
 */

require_once __DIR__ . '/price_basis.php';

const FREIGHT_MODES = ['collect', 'in_price', 'separate', 'absorb'];
const FREIGHT_ALGO_TAIL = 1;      // 尾差加到金额最大那行的小计（老单子）
const FREIGHT_ALGO_NUDGE = 2;     // 微调个别行单价凑平，每行 单价 × 数量 = 小计
const FREIGHT_ALGO_ROUND = 3;     // 含运费单价凑整百（不少收运费），每行 单价 × 数量 = 小计
const FREIGHT_ALGO_EXACT = 4;     // 总价 = 货品 + 运费一盾不差，单价在这个前提下尽量凑整
const FREIGHT_ALGO_CURRENT = FREIGHT_ALGO_EXACT;
/** 凑平时搜索的工作量上限（状态数 × 走法数），超过就不搜、留尾差。前后端必须是同一个数 */
const FREIGHT_NUDGE_BUDGET = 600000;

function freightMode($v): string
{
    $v = (string) $v;
    return in_array($v, FREIGHT_MODES, true) ? $v : 'collect';
}

function freightRoundUnit(string $currency): float
{
    return strtoupper($currency) === 'CNY' ? 0.01 : 1.0;
}

function _freightRound(float $v, float $unit): float
{
    return round(round($v / $unit) * $unit, 2);
}

function freightAlgo($v): int
{
    $v = (int) $v;
    return in_array($v, [FREIGHT_ALGO_NUDGE, FREIGHT_ALGO_ROUND, FREIGHT_ALGO_EXACT], true) ? $v : FREIGHT_ALGO_TAIL;
}

/**
 * 算法 3：含运费单价凑整的档位。IDR 整百，但有两个上限，超了就退到整十、再退到 1 盾：
 *   ① 不超过单价的 1%（一万以下整十，一千以下 1 盾）——便宜的小件不能被凑得离谱；
 *   ② 这一行进一档多出来的钱（档位 × 数量）不超过总运费的 5%——数量特别大的行，凑整百一档就是几十上百万，
 *      会让客户多付一大截，这种行只凑到整十或 1 盾。
 * CNY 到分。
 */
function _freightRoundStep(float $exact, float $unit, float $qty, float $F): float
{
    if ($unit < 1) return $unit;
    $step = 100.0;
    while ($step > 1 && ($step * 100 > $exact + 1e-9 || $step * $qty > $F * 0.05 + 1e-9)) $step /= 10;
    return $step;
}

/** 算法 3 的主体（见文件头）。调用方已保证 $F > 0 且 $G > 0 */
function _freightAllocateRound(array $lines, array $goods, float $G, float $F, float $unit): array
{
    $target = round($G + $F, 2);
    $qty = [];
    $price = [];
    $exact = [];
    $step = [];
    $u = [];
    $subs = [];
    foreach ($lines as $i => $l) {
        $qty[$i] = (float) ($l['qty'] ?? 0);
        $price[$i] = (float) ($l['price'] ?? 0);
        if ($qty[$i] > 0) {
            $share = $goods[$i] / $G;
            $alloc = $F * $share;
            $exact[$i] = $price[$i] + $alloc / $qty[$i];
            $step[$i] = _freightRoundStep($exact[$i], $unit, $qty[$i], $F);
            $r = _freightRound($exact[$i], $step[$i]);
            if ($r < $price[$i] - 1e-9) $r = round($r + $step[$i], 2);   // 凑完不能低于原单价
            $u[$i] = $r;
        } else {
            $exact[$i] = $price[$i];
            $step[$i] = 0.0;
            $u[$i] = $price[$i];
        }
        $subs[$i] = _freightRound($u[$i] * $qty[$i], $unit);
    }
    $sum = function () use (&$subs): float {
        $s = 0.0;
        foreach ($subs as $v) $s += $v;
        return round($s, 2);
    };

    // ② 少收了：挑往下凑的行进一档；能一档补齐的挑最贴近的，补不齐的先挑一档最多的。都往上凑过了才轮到其他行
    for ($guard = 0; $guard < 10000; $guard++) {
        $deficit = round($target - $sum(), 2);
        if ($deficit <= 0) break;
        $anyDown = false;
        foreach ($subs as $i => $_) {
            if ($step[$i] > 0 && $u[$i] < $exact[$i] - 1e-9) $anyDown = true;
        }
        $pick = null;
        $pickCost = 0.0;
        $pickCovers = false;
        foreach ($subs as $i => $_) {
            if ($step[$i] <= 0) continue;
            if ($anyDown && !($u[$i] < $exact[$i] - 1e-9)) continue;
            $cost = round(_freightRound(($u[$i] + $step[$i]) * $qty[$i], $unit) - $subs[$i], 2);
            if ($cost <= 0) continue;
            $covers = $cost >= $deficit - 1e-9;
            if ($pick === null || ($covers && !$pickCovers) || ($covers && $pickCovers && $cost < $pickCost - 1e-9)
                || (!$covers && !$pickCovers && $cost > $pickCost + 1e-9)) {
                $pick = $i;
                $pickCost = $cost;
                $pickCovers = $covers;
            }
        }
        if ($pick === null) break;
        $u[$pick] = round($u[$pick] + $step[$pick], 2);
        $subs[$pick] = _freightRound($u[$pick] * $qty[$pick], $unit);
    }

    // ③ 多收了：往上凑的行里，能退一档又不会少收的，挑退得最多的先退
    for ($guard = 0; $guard < 10000; $guard++) {
        $over = round($sum() - $target, 2);
        if ($over <= 0) break;
        $pick = null;
        $pickCost = 0.0;
        foreach ($subs as $i => $_) {
            if ($step[$i] <= 0 || !($u[$i] > $exact[$i] + 1e-9)) continue;
            $nu = round($u[$i] - $step[$i], 2);
            if ($nu < $price[$i] - 1e-9) continue;
            $cost = round($subs[$i] - _freightRound($nu * $qty[$i], $unit), 2);
            if ($cost <= 0 || $cost > $over + 1e-9) continue;
            if ($pick === null || $cost > $pickCost + 1e-9) {
                $pick = $i;
                $pickCost = $cost;
            }
        }
        if ($pick === null) break;
        $u[$pick] = round($u[$pick] - $step[$pick], 2);
        $subs[$pick] = _freightRound($u[$pick] * $qty[$pick], $unit);
    }

    $out = [];
    foreach ($lines as $i => $l) {
        $out[$i] = [
            'goods' => $goods[$i],
            'share' => $goods[$i] / $G,
            'alloc' => round($subs[$i] - $goods[$i], 2),
            'price_with_freight' => $u[$i],
            'subtotal' => $subs[$i],
            'tail' => 0.0,
        ];
    }
    $total = $sum();
    return ['lines' => $out, 'goods_total' => $G, 'freight' => $F, 'total' => $total, 'tail_index' => null,
        'unallocated' => false, 'rounding' => round($total - $target, 2)];
}

function _freightGcd(int $a, int $b): int
{
    while ($b !== 0) {
        [$a, $b] = [$b, $a % $b];
    }
    return $a;
}

/* ================= 算法 4：总价一盾不差，单价尽量凑整（20261230） ================= */

/** 单价凑整的档位（最小单位的个数：IDR 1 盾，CNY 1 分） */
const FREIGHT_NICE_STEPS = [100, 50, 10, 5, 1];
/** 依次试哪几种凑法：[最大档位, 是不是留一行（数量最少的）吃零头] */
const FREIGHT_NICE_TRIES = [[100, false], [50, false], [10, false], [100, true], [5, false], [1, false]];
/** 最多挑几行来凑平；挑了几行 => 每行最多离开起点几档（行越多每行动得越少，工作量才不会爆） */
const FREIGHT_PICK_RANGE = [1 => 1000000, 2 => 1000, 3 => 100, 4 => 17, 5 => 7, 6 => 4];

/** 四舍五入到整数。不用 round()：它有预舍入，前端照搬起来麻烦，这里前后端都用 floor(x + 0.5) */
function _freightHalf(float $x): int
{
    return (int) floor($x + 0.5);
}

/** 这一行用多大的档：不超过 $cap，也不超过单价的 1% */
function _freightNiceStep(float $ideal, int $cap): int
{
    foreach (FREIGHT_NICE_STEPS as $s) {
        if ($s <= $cap && $s * 100 <= $ideal + 1e-9) return $s;
    }
    return 1;
}

/**
 * 从挑出来的几行里找一种调法，让差额 $R 正好变 0，并且离「按占比算的单价」最近。
 * $sel：[['w' => 调一档合计变多少, 'k' => 起点是第几档, 's' => 档位, 'ideal' => 按占比的单价, 'lo', 'hi' => 可以动的档数]]，按 w 从大到小。
 * 返回每行动几档；没有就 null。
 */
function _freightPick(array $sel, int $R): ?array
{
    $n = count($sel);
    if ($n === 0) return $R === 0 ? [] : null;
    $reach = array_fill(0, $n + 1, 0);      // 从第 j 行往后最多还能凑多少
    for ($j = $n - 1; $j >= 0; $j--) $reach[$j] = $reach[$j + 1] + $sel[$j]['w'] * max(-$sel[$j]['lo'], $sel[$j]['hi']);
    $best = null;
    $bestCost = INF;
    $cur = array_fill(0, $n, 0);
    $walk = function (int $j, int $r, float $c) use (&$walk, &$best, &$bestCost, &$cur, $sel, $reach, $n): void {
        $l = $sel[$j];
        if ($j === $n - 1) {
            if ($r % $l['w'] !== 0) return;
            $d = intdiv($r, $l['w']);
            if ($d < $l['lo'] || $d > $l['hi']) return;
            $dev = (($l['k'] + $d) * $l['s'] - $l['ideal']) / $l['ideal'];
            $c2 = $c + $dev * $dev;
            if ($c2 < $bestCost) {
                $bestCost = $c2;
                $cur[$j] = $d;
                $best = $cur;
            }
            return;
        }
        for ($d = $l['lo']; $d <= $l['hi']; $d++) {
            $nr = $r - $l['w'] * $d;
            if (abs($nr) > $reach[$j + 1]) continue;
            $dev = (($l['k'] + $d) * $l['s'] - $l['ideal']) / $l['ideal'];
            $c2 = $c + $dev * $dev;
            if ($c2 >= $bestCost) continue;
            $cur[$j] = $d;
            $walk($j + 1, $nr, $c2);
        }
    };
    $walk(0, $R, 0.0);
    return $best;
}

/**
 * 按给定的档位凑一次。$target 是总价（最小单位的个数，整数）。
 * 返回 ['k' => 每行第几档, 'left' => 还差多少没凑上]；$exact = true 时差一点都不行，凑不上返回 null。
 */
function _freightNiceTry(array $qty, array $ideal, array $floor, array $step, int $target, bool $exact): ?array
{
    $w = [];
    foreach ($qty as $i => $q) {
        $x = $q * $step[$i];
        $w[$i] = abs($x - _freightHalf($x)) < 1e-6 ? _freightHalf($x) : 0;     // 0 = 数量带小数、这个档位下调不动
    }
    // 起点：先算调不动的行，再从大到小逐行取最近的一档，把前面取整差出来的钱带给下一行，最后剩下的差额就很小
    $order = array_keys($qty);
    usort($order, fn ($a, $b) => (($w[$a] > 0 ? 1 : 0) <=> ($w[$b] > 0 ? 1 : 0)) ?: ($w[$b] <=> $w[$a]) ?: ($a <=> $b));
    $k = [];
    $kmin = [];
    $kmax = [];
    $sum = 0;
    $carry = 0.0;
    foreach ($order as $i) {
        $s = $step[$i];
        $tol = max((float) $s, $ideal[$i] * 0.01);
        $kmin[$i] = (int) ceil(max($ideal[$i] - $tol, $floor[$i]) / $s - 1e-9);
        $kmax[$i] = max($kmin[$i], (int) floor(($ideal[$i] + $tol) / $s + 1e-9));
        $k[$i] = min(max(_freightHalf(($ideal[$i] + $carry / $qty[$i]) / $s), $kmin[$i]), $kmax[$i]);
        $sub = $w[$i] > 0 ? $w[$i] * $k[$i] : _freightHalf($k[$i] * $s * $qty[$i]);
        $sum += $sub;
        $carry += $ideal[$i] * $qty[$i] - $sub;
    }
    $R = $target - $sum;
    if ($R === 0) return ['k' => $k, 'left' => 0];

    // 能凑出来的差额一定是「各行调一档的金额」最大公约数的倍数
    $adj = array_values(array_filter($order, fn ($i) => $w[$i] > 0));
    $g = 0;
    foreach ($adj as $i) $g = _freightGcd($g, $w[$i]);
    if ($g === 0) return $exact ? null : ['k' => $k, 'left' => $R];
    $left = 0;
    if ($R % $g !== 0) {
        if ($exact) return null;
        $near = _freightHalf($R / $g) * $g;     // 除不尽：凑到最近的倍数，剩下的留作尾差
        $left = $R - $near;
        $R = $near;
        if ($R === 0) return ['k' => $k, 'left' => $left];
    }

    // 挑几行出来凑：从「调一档变化最小」的开始，先挑能让最大公约数变小的，再补满
    $asc = array_reverse($adj);
    $max = count(FREIGHT_PICK_RANGE);
    $pick = [];
    $gg = 0;
    foreach ($asc as $i) {
        $ng = _freightGcd($gg, $w[$i]);
        if ($gg !== 0 && $ng === $gg) continue;
        $pick[$i] = true;
        $gg = $ng;
        if ($gg === $g || count($pick) === $max) break;
    }
    foreach ($asc as $i) {
        if (count($pick) >= $max) break;
        $pick[$i] = true;
    }
    $range = FREIGHT_PICK_RANGE[count($pick)];
    $sel = [];
    $idx = [];
    foreach ($adj as $i) {      // 按「调一档变化」从大到小；最后一行由整除直接定，不占工作量，放开到允许的范围
        if (empty($pick[$i])) continue;
        $last = count($idx) === count($pick) - 1;
        $sel[] = ['w' => intdiv($w[$i], $g), 'k' => $k[$i], 's' => $step[$i], 'ideal' => $ideal[$i],
            'lo' => $last ? $kmin[$i] - $k[$i] : max($kmin[$i] - $k[$i], -$range),
            'hi' => $last ? $kmax[$i] - $k[$i] : min($kmax[$i] - $k[$i], $range)];
        $idx[] = $i;
    }
    $delta = _freightPick($sel, intdiv($R, $g));
    if ($delta === null) return $exact ? null : ['k' => $k, 'left' => $left + $R];
    foreach ($idx as $j => $i) $k[$i] += $delta[$j];
    return ['k' => $k, 'left' => $left];
}

/** 算法 4 的主体（见文件头）。调用方已保证 $F > 0 且 $G > 0 */
function _freightAllocateExact(array $lines, array $goods, float $G, float $F, float $unit): array
{
    $target = round($G + $F, 2);
    $T = _freightHalf($target / $unit);
    $qty = [];
    $ideal = [];
    $floor = [];
    foreach ($lines as $i => $l) {
        $q = (float) ($l['qty'] ?? 0);
        $p = (float) ($l['price'] ?? 0);
        if ($q <= 0 || $p <= 0) continue;       // 没数量 / 没单价的行分不到运费，原样
        $qty[$i] = $q;
        $ideal[$i] = ($p + $F * ($goods[$i] / $G) / $q) / $unit;
        $floor[$i] = $p / $unit;                // 含运费单价不能低于原单价
    }

    $found = null;
    $step = [];
    $seen = [];
    foreach (FREIGHT_NICE_TRIES as $t => [$cap, $loose]) {
        $step = [];
        foreach ($ideal as $i => $x) $step[$i] = _freightNiceStep($x, $cap);
        if ($loose) {       // 数量最少的那行用最小单位，零头都放它身上
            $m = null;
            foreach ($qty as $i => $q) if ($m === null || $q < $qty[$m]) $m = $i;
            $step[$m] = 1;
        }
        $key = implode(',', $step);
        $lastTry = $t === count(FREIGHT_NICE_TRIES) - 1;
        if (isset($seen[$key]) && !$lastTry) continue;
        $seen[$key] = true;
        $found = _freightNiceTry($qty, $ideal, $floor, $step, $T, !$lastTry);
        if ($found !== null) break;
    }

    $out = [];
    $sum = 0.0;
    $maxIdx = null;
    foreach ($lines as $i => $l) {
        if (isset($qty[$i])) {
            $u = round($found['k'][$i] * $step[$i] * $unit, 2);
            $sub = _freightRound($u * $qty[$i], $unit);
        } else {
            $u = (float) ($l['price'] ?? 0);
            $sub = _freightRound($goods[$i], $unit);
        }
        $out[$i] = ['goods' => $goods[$i], 'share' => $goods[$i] / $G, 'alloc' => 0.0, 'price_with_freight' => $u, 'subtotal' => $sub, 'tail' => 0.0];
        $sum += $sub;
        if ($maxIdx === null || $goods[$i] > $goods[$maxIdx]) $maxIdx = $i;
    }
    $diff = round($target - $sum, 2);
    if (abs($diff) > 0.0001) {
        $out[$maxIdx]['subtotal'] = round($out[$maxIdx]['subtotal'] + $diff, 2);
        $out[$maxIdx]['tail'] = $diff;
    }
    foreach ($out as $i => $o) $out[$i]['alloc'] = round($o['subtotal'] - $goods[$i], 2);
    return ['lines' => $out, 'goods_total' => $G, 'freight' => $F, 'total' => $target,
        'tail_index' => abs($diff) > 0.0001 ? $maxIdx : null, 'unallocated' => false, 'rounding' => 0.0];
}

/**
 * 差额 $R（最小单位的个数）要靠「某行单价 ±1 个最小单位」凑出来：数量为 d 的行调一步，合计就变 d。
 * 广度优先找步数最少的调法。返回 [数量 => 调几步（带正负号）]；找不到 / 工作量超限返回 null。
 * $D：可调的数量，去重、从大到小。走法顺序是结果的一部分，前端必须一模一样。
 * $ban：不许走的方向，键是「±数量」（+d = 数量为 d 的行不许往上调，−d = 不许往下调）。
 */
function _freightNudgePlan(int $R, array $D, array $ban = []): ?array
{
    $lim = abs($R) + $D[0];
    if ((2 * $lim + 1) * count($D) * 2 > FREIGHT_NUDGE_BUDGET) return null;
    $move = [$R => 0];      // 还差多少 => 走到这个状态用的那一步
    $queue = [$R];
    for ($h = 0; $h < count($queue); $h++) {
        $r = $queue[$h];
        $s = $r > 0 ? 1 : -1;
        foreach ($D as $d) {
            foreach ([$s, -$s] as $sg) {
                if (isset($ban[$sg * $d])) continue;
                $nx = $r - $sg * $d;
                if ($nx > $lim || $nx < -$lim || isset($move[$nx])) continue;
                $move[$nx] = $sg * $d;
                if ($nx === 0) {
                    $plan = [];
                    $c = 0;
                    while ($c !== $R) {
                        $mv = $move[$c];
                        $plan[abs($mv)] = ($plan[abs($mv)] ?? 0) + ($mv > 0 ? 1 : -1);
                        $c += $mv;
                    }
                    return $plan;
                }
                $queue[] = $nx;
            }
        }
    }
    return null;
}

/**
 * 算法 2 的凑平：把差额 $diff 变成个别行单价的微调，直接改 $out 里的含运费单价和小计。
 * 凑不平的部分不动，留给调用方当尾差处理。
 */
function _freightNudge(array &$out, array $lines, array $goods, float $diff, float $unit): void
{
    $R = (int) round($diff / $unit);
    if ($R === 0) return;
    // 只有数量是正整数的行才调得动（调 1 个单位，小计正好变「数量」那么多）
    $byQty = [];
    foreach ($lines as $i => $l) {
        $qty = (float) ($l['qty'] ?? 0);
        $q = (int) round($qty);
        if ($q < 1 || abs($qty - $q) > 1e-9) continue;
        $byQty[$q][] = $i;
    }
    if (!$byQty) return;
    $R0 = $R;
    $ban = [];      // 试过不行的方向：键是「±数量」
    // 一轮没成（有的行要调得太多 / 会低于原单价）就禁掉那个数量的那个方向再找一遍；最多找「数量种类 × 2」轮
    while (true) {
        $D = [];
        foreach ($byQty as $d => $_) {
            if (!isset($ban[$d]) || !isset($ban[-$d])) $D[] = $d;
        }
        if (!$D) return;
        rsort($D);
        // 能凑出来的差额一定是各数量最大公约数的倍数；除不尽就凑到最近的倍数，剩下的留作尾差
        $g = 0;
        foreach ($D as $d) $g = _freightGcd($g, $d);
        $R = $R0;
        $m = (($R % $g) + $g) % $g;
        if ($m !== 0) $R = $m * 2 <= $g ? $R - $m : $R + ($g - $m);
        if ($R === 0) return;
        $plan = _freightNudgePlan($R, $D, $ban);
        if ($plan === null) return;

        $delta = [];    // 行号 => 单价调几个最小单位
        foreach ($plan as $d => $cnt) {
            if ($cnt === 0) continue;
            // 同一个数量有好几行：按金额占比分（最大余数法），金额大的先拿
            $rows = $byQty[$d];
            usort($rows, fn ($a, $b) => ($goods[$b] <=> $goods[$a]) ?: ($a <=> $b));
            $c = abs($cnt);
            $W = 0.0;
            foreach ($rows as $i) $W += $goods[$i];
            $base = [];
            $frac = [];
            $left = $c;
            foreach ($rows as $k => $i) {
                $x = $W > 0 ? $c * $goods[$i] / $W : ($k === 0 ? (float) $c : 0.0);
                $base[$k] = (int) floor($x);
                $frac[$k] = $x - $base[$k];
                $left -= $base[$k];
            }
            $order = array_keys($rows);
            usort($order, fn ($a, $b) => ($frac[$b] <=> $frac[$a]) ?: ($a <=> $b));
            for ($k = 0; $left > 0; $k++, $left--) $base[$order[$k % count($order)]]++;
            for ($k = count($rows) - 1; $left < 0 && $k >= 0; $k--) {   // 浮点误差多分了（理论上不会），从金额小的行收回
                $t = min($base[$k], -$left);
                $base[$k] -= $t;
                $left += $t;
            }
            foreach ($rows as $k => $i) {
                if ($base[$k] > 0) $delta[$i] = ($cnt > 0 ? 1 : -1) * $base[$k];
            }
        }
        // 两条底线：① 一行最多调「1 个最小单位」或「单价的 1%」（取大的），不然便宜的小件会被调得面目全非；
        //          ② 往下调不能低于原单价（那等于这行运费是负的）。
        $newU = [];
        $bad = [];
        foreach ($delta as $i => $dl) {
            $u0 = (int) round($out[$i]['price_with_freight'] / $unit);
            $u = $u0 + $dl;
            if (abs($dl) > max(1, intdiv($u0, 100)) || ($dl < 0 && $u * $unit < (float) ($lines[$i]['price'] ?? 0) - 1e-9)) {
                $bad[($dl > 0 ? 1 : -1) * (int) round((float) $lines[$i]['qty'])] = true;
            }
            $newU[$i] = $u;
        }
        if (!$bad) {
            foreach ($newU as $i => $u) {
                $q = (int) round((float) $lines[$i]['qty']);
                $out[$i]['price_with_freight'] = round($u * $unit, 2);
                $out[$i]['subtotal'] = round($u * $q * $unit, 2);
            }
            return;
        }
        $ban += $bad;
    }
}

/**
 * @param array $lines  [['qty' => float, 'price' => float], ...]（price = 原单价）
 * @param int   $algo   分摊算法版本（见文件头）。新算 / 预览用现行版；核对已有单子必须传单子自己的 freight_algo
 * @param bool  $roundLines  每行金额先取整到盾 / 分再相加（按含税价报的单用：客户拿计算器一行行加，和合计必须一样）
 * @return array ['lines' => [[goods, share, alloc, price_with_freight, subtotal, tail]], 'goods_total', 'freight', 'total', 'tail_index', 'rounding']
 *               alloc：算法 1 是按占比算出来的理论值；算法 2 / 3 / 4 是这一行实际带的运费（小计 − 货品金额）
 *               rounding：总价比「货品 + 运费」多出来的（只有算法 3 会有，凑整多收的部分；其他算法恒为 0）
 */
function freightAllocate(array $lines, float $freight, string $currency = 'IDR', int $algo = FREIGHT_ALGO_CURRENT, bool $roundLines = false): array
{
    $lines = array_values($lines);
    $unit = freightRoundUnit($currency);
    $goods = [];
    $G = 0.0;
    foreach ($lines as $i => $l) {
        $g = (float) ($l['qty'] ?? 0) * (float) ($l['price'] ?? 0);
        if ($roundLines) $g = _freightRound($g, $unit);
        $goods[$i] = $g;
        $G += $g;
    }
    $G = round($G, 2);
    $freight = max(0.0, round($freight, 2));

    $out = [];
    // 没有运费（或没有货值可分）：原样返回，小计不取整，和以前的算法完全一致
    if ($freight <= 0 || $G <= 0) {
        foreach ($lines as $i => $l) {
            $out[$i] = [
                'goods' => $goods[$i],
                'share' => $G > 0 ? $goods[$i] / $G : 0.0,
                'alloc' => 0.0,
                'price_with_freight' => (float) ($l['price'] ?? 0),
                'subtotal' => $goods[$i],
                'tail' => 0.0,
            ];
        }
        return ['lines' => $out, 'goods_total' => $G, 'freight' => $G > 0 ? 0.0 : $freight, 'total' => $G, 'tail_index' => null,
            'unallocated' => $G <= 0 && $freight > 0, 'rounding' => 0.0];
    }
    if ($algo === FREIGHT_ALGO_ROUND) return _freightAllocateRound($lines, $goods, $G, $freight, $unit);
    if ($algo >= FREIGHT_ALGO_EXACT) return _freightAllocateExact($lines, $goods, $G, $freight, $unit);

    $sum = 0.0;
    $maxIdx = null;
    foreach ($lines as $i => $l) {
        $qty = (float) ($l['qty'] ?? 0);
        $price = (float) ($l['price'] ?? 0);
        $share = $goods[$i] / $G;
        $alloc = $freight * $share;
        $pwf = $qty > 0 ? _freightRound($price + $alloc / $qty, $unit) : $price;
        $sub = _freightRound($pwf * $qty, $unit);
        $out[$i] = [
            'goods' => $goods[$i],
            'share' => $share,
            'alloc' => round($alloc, 2),
            'price_with_freight' => $pwf,
            'subtotal' => $sub,
            'tail' => 0.0,
        ];
        $sum += $sub;
        // 行金额最大的那行吃尾差；并列时取靠前的
        if ($maxIdx === null || $goods[$i] > $goods[$maxIdx]) $maxIdx = $i;
    }
    $target = round($G + $freight, 2);
    $diff = round($target - $sum, 2);
    if ($algo >= FREIGHT_ALGO_NUDGE && abs($diff) > 0.0001) {
        _freightNudge($out, $lines, $goods, $diff, $unit);
        $sum = 0.0;
        foreach ($out as $o) $sum += $o['subtotal'];
        $diff = round($target - $sum, 2);
    }
    if ($maxIdx !== null && abs($diff) > 0.0001) {
        $out[$maxIdx]['subtotal'] = round($out[$maxIdx]['subtotal'] + $diff, 2);
        $out[$maxIdx]['tail'] = $diff;
    }
    if ($algo >= FREIGHT_ALGO_NUDGE) {
        foreach ($out as $i => $o) $out[$i]['alloc'] = round($o['subtotal'] - $goods[$i], 2);
    }
    return ['lines' => $out, 'goods_total' => $G, 'freight' => $freight, 'total' => $target,
        'tail_index' => abs($diff) > 0.0001 ? $maxIdx : null, 'unallocated' => false, 'rounding' => 0.0];
}

/**
 * 按报价单当前的运费方式重算明细的分摊字段和总价，并同步订单金额。
 * 重算一律用现行分摊算法，同时把版本记到 customer_quotes.freight_algo（对账按它核对）。
 * 按含税价报的单：先按含税的数算（客户怎么算就怎么算），再换成不含税入库，见 price_basis.php。
 * 返回新的 total（不含税）。调用方负责事务。
 */
function quoteApplyFreight(PDO $pdo, int $qid): float
{
    $st = $pdo->prepare("SELECT id, currency, freight_mode, freight_amount, price_incl_tax, tax_rate, tax_included FROM customer_quotes WHERE id = ?");
    $st->execute([$qid]);
    $q = $st->fetch();
    if (!$q) return 0.0;

    $stI = $pdo->prepare("SELECT id, qty, sell_price FROM customer_quote_items WHERE quote_id = ? ORDER BY id ASC");
    $stI->execute([$qid]);
    $items = $stI->fetchAll();
    $calc = quoteMoneyCalc($q, $items);
    $f = $calc['factor'];
    $up = $pdo->prepare("UPDATE customer_quote_items SET freight_alloc = ?, price_with_freight = ?, line_total = ?, freight_tail = ? WHERE id = ?");
    foreach ($items as $i => $it) {
        $l = $calc['shown']['lines'][$i];
        $up->execute([priceStored($l['alloc'], $f), priceStored($l['price_with_freight'], $f), priceStored($l['subtotal'], $f), priceStored($l['tail'], $f), (int) $it['id']]);
    }
    $total = $calc['total'];
    $pdo->prepare("UPDATE customer_quotes SET total = ?, freight_algo = ?, updated_at = datetime('now','localtime') WHERE id = ?")
        ->execute([$total, FREIGHT_ALGO_CURRENT, $qid]);
    $pdo->prepare("UPDATE orders SET total_amount = ?, updated_at = datetime('now','localtime') WHERE quote_id = ?")
        ->execute([$total, $qid]);
    return $total;
}
