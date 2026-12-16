<?php
/**
 * 运费方式 + 按金额权重分摊（20261112；20261216 改成「每行 单价 × 数量 = 小计」）
 *
 * 三种运费方式：
 *   collect  到付     —— 客户收货时自付，不计入订单金额，单据上注明「运费：到付」
 *   in_price 加进单价 —— 总运费按金额权重分摊进各行单价
 *   absorb   我方承担 —— 不加到客户单价，运费记入该单成本（影响毛利），单据上写「运费：免运费」
 *
 * 分摊规则（不是平均分）：
 *   每行分摊运费 = 总运费 × (该行金额 ÷ 所有货品总金额)
 *   含运费单价   = 原单价 + 该行分摊运费 ÷ 该行数量，取整（IDR 到 1，CNY 到 0.01）
 *   每行小计     = 含运费单价 × 数量（同样取整）
 *   取整之后各行小计合计和「货品总额 + 运费」会差一点（尾差），怎么处理分两版：
 *
 *   算法 1（20261112，老单子）：尾差直接加到行金额最大那一行的小计上。
 *     总价对，但那一行 单价 × 数量 ≠ 小计，客户拿计算器一按就觉得算错了。
 *   算法 2（20261216 起，现行）：尾差不进小计，改成把个别行的含运费单价调 1 个最小单位来凑平
 *     （找步数最少的调法；同数量的几行按金额占比分）。这样每一行 单价 × 数量 = 小计，
 *     总价仍然完全等于 货品总额 + 运费。只有实在凑不平时（数量带小数、数量的最大公约数除不尽差额、
 *     或者会把某行调到低于原单价）才把剩下的尾差照算法 1 放到金额最大那一行，编辑页会标「含尾差」。
 *
 * 🔴 报价单用的是哪一版存在 customer_quotes.freight_algo 上（老数据默认 1，重算一次就升到现行版）。
 *    对账 / 出门前检查必须按单子自己的版本重算，不能拿新算法去核老单子——否则老单子会被误报金额不对、开不了票。
 *
 * 顺序：先分摊运费，再算 PPN（打印页按 total 算税）；运费不参与加点（加点只作用在原单价上）。
 *
 * 前端 frontend/src/utils/freight.ts 是同一套算法（编辑页实时预览用），改一边必须改另一边，
 * 两边各有单元测试：backend/tests/freight_alloc_test.php、frontend/tests/freight.test.ts
 */

const FREIGHT_MODES = ['collect', 'in_price', 'absorb'];
const FREIGHT_ALGO_TAIL = 1;      // 尾差加到金额最大那行的小计（老单子）
const FREIGHT_ALGO_NUDGE = 2;     // 微调个别行单价凑平，每行 单价 × 数量 = 小计
const FREIGHT_ALGO_CURRENT = FREIGHT_ALGO_NUDGE;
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
    return (int) $v === FREIGHT_ALGO_NUDGE ? FREIGHT_ALGO_NUDGE : FREIGHT_ALGO_TAIL;
}

function _freightGcd(int $a, int $b): int
{
    while ($b !== 0) {
        [$a, $b] = [$b, $a % $b];
    }
    return $a;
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
 * @return array ['lines' => [[goods, share, alloc, price_with_freight, subtotal, tail]], 'goods_total', 'freight', 'total', 'tail_index']
 *               alloc：算法 1 是按占比算出来的理论值；算法 2 是这一行实际带的运费（小计 − 货品金额），各行相加正好等于总运费
 */
function freightAllocate(array $lines, float $freight, string $currency = 'IDR', int $algo = FREIGHT_ALGO_CURRENT): array
{
    $lines = array_values($lines);
    $unit = freightRoundUnit($currency);
    $goods = [];
    $G = 0.0;
    foreach ($lines as $i => $l) {
        $g = (float) ($l['qty'] ?? 0) * (float) ($l['price'] ?? 0);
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
            'unallocated' => $G <= 0 && $freight > 0];
    }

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
        'tail_index' => abs($diff) > 0.0001 ? $maxIdx : null, 'unallocated' => false];
}

/**
 * 按报价单当前的运费方式重算明细的分摊字段和总价，并同步订单金额。
 * 重算一律用现行分摊算法，同时把版本记到 customer_quotes.freight_algo（对账按它核对）。
 * 返回新的 total。调用方负责事务。
 */
function quoteApplyFreight(PDO $pdo, int $qid): float
{
    $st = $pdo->prepare("SELECT id, currency, freight_mode, freight_amount FROM customer_quotes WHERE id = ?");
    $st->execute([$qid]);
    $q = $st->fetch();
    if (!$q) return 0.0;
    $mode = freightMode($q['freight_mode'] ?? 'collect');
    $freight = (float) ($q['freight_amount'] ?? 0);

    $stI = $pdo->prepare("SELECT id, qty, sell_price FROM customer_quote_items WHERE quote_id = ? ORDER BY id ASC");
    $stI->execute([$qid]);
    $items = $stI->fetchAll();
    $lines = array_map(fn ($it) => ['qty' => (float) $it['qty'], 'price' => (float) $it['sell_price']], $items);

    // 只有「加进单价」才把运费摊进客户价格；到付 / 我方承担客户看到的就是原单价
    $res = freightAllocate($lines, $mode === 'in_price' ? $freight : 0.0, (string) $q['currency'], FREIGHT_ALGO_CURRENT);
    $up = $pdo->prepare("UPDATE customer_quote_items SET freight_alloc = ?, price_with_freight = ?, line_total = ?, freight_tail = ? WHERE id = ?");
    foreach ($items as $i => $it) {
        $l = $res['lines'][$i];
        $up->execute([$l['alloc'], $l['price_with_freight'], $l['subtotal'], $l['tail'], (int) $it['id']]);
    }
    $total = $res['total'];
    $pdo->prepare("UPDATE customer_quotes SET total = ?, freight_algo = ?, updated_at = datetime('now','localtime') WHERE id = ?")
        ->execute([$total, FREIGHT_ALGO_CURRENT, $qid]);
    $pdo->prepare("UPDATE orders SET total_amount = ?, updated_at = datetime('now','localtime') WHERE quote_id = ?")
        ->execute([$total, $qid]);
    return $total;
}
