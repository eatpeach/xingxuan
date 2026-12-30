<?php
/**
 * 运费分摊单元测试：php backend/tests/freight_alloc_test.php
 * 前端同一套算法的测试在 frontend/tests/freight.test.ts，两边用例保持一致。
 *
 * 分三部分：
 *   一、算法 1（老单子）：已经发给客户的单子是按它算的，结果一个数都不能变
 *   二、算法 2（20261216 ~ 20261221）：每行 单价 × 数量 = 小计，总价 = 货品 + 运费
 *       算法 3（20261221 ~ 20261230）：含运费单价凑整百，总价会多一点
 *       算法 4（20261230 起现行）：总价一盾不差，单价在这个前提下尽量凑整
 *   三、对拍：tests/freight_cases.json 里 125 张合成单子（不含真实单据），前后端每种算法的结果必须和文件里逐个数相同。
 *       这个文件是「已上线算法的定格」——以后要改分摊规则，加新的算法版本号，不要改这个文件里已有版本的期望值。
 */
require __DIR__ . '/../includes/freight.php';

$fail = 0;
$eq = function ($name, $got, $want) use (&$fail) {
    $ok = is_float($want) || is_int($want) ? abs((float) $got - (float) $want) < 0.0001 : $got === $want;
    echo ($ok ? '  ✓ ' : '  ✗ ') . $name . ($ok ? '' : '  期望 ' . var_export($want, true) . '，实际 ' . var_export($got, true)) . "\n";
    if (!$ok) $fail++;
};
$sumSub = fn ($r) => array_sum(array_column($r['lines'], 'subtotal'));
$L = fn (array $rows) => array_map(fn ($x) => ['qty' => $x[0], 'price' => $x[1]], $rows);
/** 有几行 单价 × 数量 ≠ 小计 */
$broken = function (array $rows, array $r): int {
    $n = 0;
    foreach ($r['lines'] as $i => $l) {
        if (abs($l['price_with_freight'] * $rows[$i][0] - $l['subtotal']) > 0.0001) $n++;
    }
    return $n;
};

echo "一、算法 1（老单子，结果不能变）\n";

echo "1. 需求里的例子：运费 1,000,000；A 100×50,000，B 10×500,000\n";
$r = freightAllocate([['qty' => 100, 'price' => 50000], ['qty' => 10, 'price' => 500000]], 1000000, 'IDR', FREIGHT_ALGO_TAIL);
$eq('A 分到运费 500,000', $r['lines'][0]['alloc'], 500000);
$eq('B 分到运费 500,000', $r['lines'][1]['alloc'], 500000);
$eq('A 含运费单价 55,000', $r['lines'][0]['price_with_freight'], 55000);
$eq('B 含运费单价 550,000', $r['lines'][1]['price_with_freight'], 550000);
$eq('总价 = 货品 10,000,000 + 运费 = 11,000,000', $r['total'], 11000000);
$eq('各行小计合计 = 总价', $sumSub($r), 11000000);
$eq('没有尾差', $r['tail_index'], null);

echo "2. 只有一行：3 × 33,333，运费 10,000\n";
$r = freightAllocate([['qty' => 3, 'price' => 33333]], 10000, 'IDR', FREIGHT_ALGO_TAIL);
$eq('分到全部运费 10,000', $r['lines'][0]['alloc'], 10000);
$eq('含运费单价 36,666（33,333 + 3,333.33 取整）', $r['lines'][0]['price_with_freight'], 36666);
$eq('小计 109,999（109,998 + 尾差 1）', $r['lines'][0]['subtotal'], 109999);
$eq('尾差 +1', $r['lines'][0]['tail'], 1.0);
$eq('总价 = 99,999 + 10,000', $r['total'], 109999);

echo "3. 数量是小数：2.5 × 12,000 和 7.25 × 8,000，运费 50,000\n";
$r = freightAllocate([['qty' => 2.5, 'price' => 12000], ['qty' => 7.25, 'price' => 8000]], 50000, 'IDR', FREIGHT_ALGO_TAIL);
$eq('A 金额占比 30,000 / 88,000', $r['lines'][0]['share'], 30000 / 88000);
$eq('A 分到运费 17,045.45', $r['lines'][0]['alloc'], 17045.45);
$eq('A 含运费单价 18,818', $r['lines'][0]['price_with_freight'], 18818);
$eq('B 含运费单价 12,545', $r['lines'][1]['price_with_freight'], 12545);
$eq('总价 = 88,000 + 50,000', $r['total'], 138000);
$eq('各行小计合计 = 总价', $sumSub($r), 138000);
$eq('尾差落在金额最大的 B 行', $r['tail_index'], 1);

echo "4. 存在尾差：三行各 1 × 100，运费 100\n";
$r = freightAllocate([['qty' => 1, 'price' => 100], ['qty' => 1, 'price' => 100], ['qty' => 1, 'price' => 100]], 100, 'IDR', FREIGHT_ALGO_TAIL);
$eq('每行含运费单价 133', $r['lines'][1]['price_with_freight'], 133);
$eq('金额并列时尾差给第一行', $r['tail_index'], 0);
$eq('第一行尾差 +1', $r['lines'][0]['tail'], 1.0);
$eq('第一行小计 134', $r['lines'][0]['subtotal'], 134);
$eq('总价 = 300 + 100', $r['total'], 400);
$eq('各行小计合计 = 总价', $sumSub($r), 400);

echo "5. 运费为 0\n";
$r = freightAllocate([['qty' => 3, 'price' => 1234.5], ['qty' => 2, 'price' => 10]], 0, 'IDR', FREIGHT_ALGO_TAIL);
$eq('含运费单价 = 原单价', $r['lines'][0]['price_with_freight'], 1234.5);
$eq('小计不取整 = 3703.5', $r['lines'][0]['subtotal'], 3703.5);
$eq('总价 = 货品总额 3,723.5', $r['total'], 3723.5);
$eq('没有尾差', $r['tail_index'], null);

echo "6. 人民币取整到分：3 × 10.00，运费 1.00\n";
$r = freightAllocate([['qty' => 3, 'price' => 10]], 1, 'CNY', FREIGHT_ALGO_TAIL);
$eq('含运费单价 10.33', $r['lines'][0]['price_with_freight'], 10.33);
$eq('小计 31.00（30.99 + 尾差 0.01）', $r['lines'][0]['subtotal'], 31.0);

echo "\n二、算法 2（20261216）：每行 单价 × 数量 = 小计\n";

echo "7. 不传版本号 = 现行算法（20261221 起是 3）\n";
$eq('现行算法是 4', FREIGHT_ALGO_CURRENT, 4);
$rows = [[1, 100], [1, 100], [1, 100]];
$eq('默认结果 = 算法 3 的结果', freightAllocate($L($rows), 100, 'IDR', FREIGHT_ALGO_NUDGE) == freightAllocate($L($rows), 100, 'IDR', FREIGHT_ALGO_ROUND), true);
$eq('freightAlgo() 认得 1 / 2 / 3 / 4，别的按 1', [freightAlgo(null), freightAlgo(2), freightAlgo('3'), freightAlgo(4), freightAlgo(9)], [1, 2, 3, 4, 1]);

echo "8. 多行、取整后差 57：旧算法第一行对不上，新算法每行都对得上\n";
$rows = [[200, 25000], [1, 1100000], [1, 590000], [25, 24000], [2, 40000], [500, 2700], [30, 5800], [60, 4600]];
$old = freightAllocate($L($rows), 1300000, 'IDR', FREIGHT_ALGO_TAIL);
$eq('旧算法：第一行 200 × 28,544 = 5,708,800，小计却是 5,708,743', $old['lines'][0]['subtotal'], 5708743);
$eq('旧算法：有 1 行 单价 × 数量 ≠ 小计', $broken($rows, $old), 1);
$r = freightAllocate($L($rows), 1300000, 'IDR', FREIGHT_ALGO_NUDGE);
$eq('新算法：没有哪一行 单价 × 数量 ≠ 小计', $broken($rows, $r), 0);
$eq('没有尾差', $r['tail_index'], null);
$eq('总价 = 9,170,000 + 1,300,000', $r['total'], 10470000);
$eq('各行小计合计 = 总价', $sumSub($r), 10470000);
$eq('各行运费合计正好 = 总运费', array_sum(array_column($r['lines'], 'alloc')), 1300000);
$eq('含运费单价', array_column($r['lines'], 'price_with_freight') == [28544, 1255944, 673642, 27402, 45672, 3083, 6622, 5251], true);
$eq('第 1 行小计 200 × 28,544', $r['lines'][0]['subtotal'], 5708800);
$eq('第 1 行运费是整数 708,800', $r['lines'][0]['alloc'], 708800);

echo "9. 三行各 1 × 100，运费 100：金额最大（并列取靠前）的那行单价 +1\n";
$r = freightAllocate($L([[1, 100], [1, 100], [1, 100]]), 100, 'IDR', FREIGHT_ALGO_NUDGE);
$eq('单价 134 / 133 / 133', array_column($r['lines'], 'price_with_freight') == [134, 133, 133], true);
$eq('没有尾差', $r['tail_index'], null);
$eq('各行小计合计 = 400', $sumSub($r), 400);

echo "10. 要一行加、一行减才凑得平：30 × 1,000 和 50 × 2,013，运费 10,000\n";
$rows = [[30, 1000], [50, 2013]];
$r = freightAllocate($L($rows), 10000, 'IDR', FREIGHT_ALGO_NUDGE);
$eq('单价 1,075 / 2,168', array_column($r['lines'], 'price_with_freight') == [1075, 2168], true);
$eq('每行都对得上', $broken($rows, $r), 0);
$eq('各行小计合计 = 140,650', $sumSub($r), 140650);

echo "11. 凑不平的：只有一行 3 个，运费 10,000 除不尽 → 还是留尾差 1\n";
$r = freightAllocate($L([[3, 33333]]), 10000, 'IDR', FREIGHT_ALGO_NUDGE);
$eq('含运费单价 36,666', $r['lines'][0]['price_with_freight'], 36666);
$eq('小计 109,999', $r['lines'][0]['subtotal'], 109999);
$eq('尾差 +1（编辑页会标出来）', $r['lines'][0]['tail'], 1.0);

echo "12. 小数数量的行不参与微调，由整数数量的行凑平\n";
$rows = [[2.5, 12000], [7.25, 8000], [4, 15000]];
$r = freightAllocate($L($rows), 50000, 'IDR', FREIGHT_ALGO_NUDGE);
$eq('单价 16,054 / 10,703 / 20,067', array_column($r['lines'], 'price_with_freight') == [16054, 10703, 20067], true);
$eq('没有尾差', $r['tail_index'], null);
$eq('各行小计合计 = 198,000', $sumSub($r), 198000);

echo "13. 人民币：3 × 10.00 和 1 × 5.00，运费 1.00\n";
$rows = [[3, 10], [1, 5]];
$r = freightAllocate($L($rows), 1, 'CNY', FREIGHT_ALGO_NUDGE);
$eq('单价 10.29 / 5.13', array_column($r['lines'], 'price_with_freight') == [10.29, 5.13], true);
$eq('每行都对得上', $broken($rows, $r), 0);
$eq('各行小计合计 = 36.00', $sumSub($r), 36.0);

echo "14. 底线一：一行最多调 1%（或 1 个最小单位）——大数量行的差额不能压到便宜小件上\n";
$r = freightAllocate($L([[20000, 23969], [1, 1700]]), 250000, 'IDR', FREIGHT_ALGO_NUDGE);
$eq('1,700 的小件只到 1,701，没有被调成一万多', $r['lines'][1]['price_with_freight'], 1701);
$eq('差额留作尾差，放在金额最大那行', $r['tail_index'], 0);
$eq('总价不变 = 479,631,700', $sumSub($r), 479631700);

echo "15. 底线二：往下调不能低于原单价——换个方向凑\n";
$rows = [[3, 1700], [1, 7700], [300, 2550000], [2000, 86583], [1000, 19600], [250, 131000]];
$r = freightAllocate($L($rows), 1551000, 'IDR', FREIGHT_ALGO_NUDGE);
$below = 0;
foreach ($r['lines'] as $i => $l) {
    if ($l['price_with_freight'] < $rows[$i][1]) $below++;
}
$eq('没有哪一行含运费单价低于原单价', $below, 0);
$eq('每行都对得上', $broken($rows, $r), 0);
$eq('没有尾差', $r['tail_index'], null);
$eq('各行小计合计 = 总价', $sumSub($r), 992079800);

echo "16. 运费为 0：和算法 1 一样，原样返回\n";
$r = freightAllocate($L([[3, 1234.5], [2, 10]]), 0, 'IDR', FREIGHT_ALGO_NUDGE);
$eq('含运费单价 = 原单价', $r['lines'][0]['price_with_freight'], 1234.5);
$eq('总价 = 3,723.5', $r['total'], 3723.5);

echo "\n二之二、算法 3（20261221 ~ 20261230，已经开出去的单子还按它核对）：含运费单价凑整百，不少收运费\n";
$round100 = fn ($r) => count(array_filter($r['lines'], fn ($l) => $l['price_with_freight'] >= 10000 && fmod($l['price_with_freight'], 100) != 0));
echo "a. 跟单 12-21 那张单（BJ20261221006，运费 3,700,000）\n";
$rows = [[10, 693000], [20, 83600], [200, 11400], [250, 52000], [4, 40000], [20, 150000], [89, 350000]];
$r = freightAllocate($L($rows), 3700000, 'IDR', FREIGHT_ALGO_ROUND);
$eq('含运费单价都是整百', array_column($r['lines'], 'price_with_freight') == [737000, 88900, 12200, 55300, 42500, 159500, 372200], true);
$eq('每行 单价 × 数量 = 小计', $broken($rows, $r), 0);
$eq('不少收：总价 61,898,800 = 货品 58,192,000 + 运费 3,700,000 + 凑整 6,800', [$r['total'], $r['rounding']], [61898800.0, 6800.0]);
$eq('各行小计合计 = 总价', $sumSub($r), 61898800);
$eq('各行运费合计 = 总价 − 货品', array_sum(array_column($r['lines'], 'alloc')), 3706800);
$eq('没有尾差', [$r['tail_index'], array_sum(array_map('abs', array_column($r['lines'], 'tail')))], [null, 0.0]);
echo "b. 凑整后正好不多不少（BJ20261221003）\n";
$rows = [[4, 5820900], [2, 3416900], [1, 2202300], [2, 691900], [4, 290300], [4, 260300], [16, 20100], [16, 22100], [16, 40100], [2, 16100]];
$r = freightAllocate($L($rows), 800000, 'IDR', FREIGHT_ALGO_ROUND);
$eq('总价 = 货品 + 运费，凑整 0', [$r['total'], $r['rounding']], [38054900.0, 0.0]);
$eq('一万以上的单价都是整百', $round100($r), 0);
$eq('1 万以下的凑到整十：16,100 → 16,400；这单没有', $r['lines'][9]['price_with_freight'], 16400.0);
echo "c. 档位：不超过单价的 1%\n";
$eq('一万以上整百 / 一千到一万整十 / 一千以下 1 盾', [_freightRoundStep(12126, 1, 1, 1e9), _freightRoundStep(9999, 1, 1, 1e9), _freightRoundStep(999, 1, 1, 1e9), _freightRoundStep(10000, 1, 1, 1e9)], [100.0, 10.0, 1.0, 100.0]);
$r = freightAllocate($L([[10, 5000], [10, 800]]), 2000, 'IDR', FREIGHT_ALGO_ROUND);
$eq('5,000 → 5,180（整十，四舍五入是 5,170，少收了就进一档）、800 → 827（1 盾）', array_column($r['lines'], 'price_with_freight') == [5180.0, 827.0], true);
echo "d. 档位：数量特别大的行进一档不能多收超过运费的 5%\n";
$eq('20,000 个、运费 250,000：整百一档 2,000,000、整十 200,000 都超了，只能到 1 盾', _freightRoundStep(23981.5, 1, 20000, 250000), 1.0);
$r = freightAllocate($L([[20000, 23969], [1, 1700]]), 250000, 'IDR', FREIGHT_ALGO_ROUND);
$eq('不少收、也没多收一大截（≤ 运费的 5%）', $r['rounding'] >= 0 && $r['rounding'] <= 12500, true);
$eq('每行 单价 × 数量 = 小计', $broken([[20000, 23969], [1, 1700]], $r), 0);
echo "e. 凑完不能低于原单价\n";
$r = freightAllocate($L([[1, 16140], [1000, 50000]]), 10000, 'IDR', FREIGHT_ALGO_ROUND);
$eq('16,140 只分到几盾运费，四舍五入会变成 16,100 → 改进一档到 16,200', $r['lines'][0]['price_with_freight'] >= 16140, true);
echo "f. 没有运费 / 人民币\n";
$r = freightAllocate($L([[3, 1234.5], [2, 10]]), 0, 'IDR', FREIGHT_ALGO_ROUND);
$eq('没运费：原样', [$r['total'], $r['rounding'], $r['lines'][0]['price_with_freight']], [3723.5, 0.0, 1234.5]);
$r = freightAllocate($L([[3, 10], [1, 5]]), 1, 'CNY', FREIGHT_ALGO_ROUND);
$eq('人民币到分，不少收', $r['rounding'] >= 0 && $r['rounding'] < 0.05 && $broken([[3, 10], [1, 5]], $r) === 0, true);

echo "\n二之三、算法 4（20261230 起，现行）：总价一盾不差，单价在这个前提下尽量凑整\n";
$P = fn ($r) => array_map(fn ($v) => (float) $v, array_column($r['lines'], 'price_with_freight'));
$F2 = fn (array $a) => array_map(fn ($v) => (float) $v, $a);
echo "a. 含税价 4 行 + 运费 18,400,000（客户自己算的是 242,750,000 + 18,400,000 = 261,150,000）\n";
$rows = [[2800, 38000], [1500, 52500], [400, 66000], [400, 78000]];
$r = freightAllocate($L($rows), 18400000);
$eq('总价一盾不差 = 261,150,000', $r['total'], 261150000);
$eq('各行小计合计 = 总价', $sumSub($r), 261150000);
$eq('各行运费合计 = 18,400,000', array_sum(array_column($r['lines'], 'alloc')), 18400000);
$eq('每行 单价 × 数量 = 小计', $broken($rows, $r), 0);
$eq('单价都凑到整百 40,900 / 56,500 / 70,900 / 83,800', $P($r) == $F2([40900, 56500, 70900, 83800]), true);
$eq('没有多收、没有尾差', [$r['rounding'], $r['tail_index']], [0.0, null]);
echo "b. 12-21 那种结构：单价还是整百，但总价不再多 6,800\n";
$rows = [[10, 693000], [20, 83600], [200, 11400], [250, 52000], [4, 40000], [20, 150000], [89, 350000]];
$r = freightAllocate($L($rows), 3700000);
$eq('总价 = 货品 58,192,000 + 运费 3,700,000', $r['total'], 61892000);
$eq('单价都是整百', $P($r) == $F2([736700, 88900, 12100, 55300, 42600, 159400, 372400]), true);
$eq('每行 单价 × 数量 = 小计', $broken($rows, $r), 0);
echo "c. 整百凑不出来就退到整 50 / 整 10\n";
$r = freightAllocate($L([[800, 36000]]), 4056000);
$eq('800 个 36,000 + 4,056,000 → 单价 41,070', $P($r) == $F2([41070]), true);
$eq('总价 32,856,000', $r['total'], 32856000);
$rows = [[200, 25000], [1, 1100000], [1, 590000], [25, 24000], [2, 40000], [500, 2700], [30, 5800], [60, 4600]];
$r = freightAllocate($L($rows), 1300000);
$eq('便宜小件自动用小档：3,100 / 6,650 / 5,250', array_slice($P($r), 5) == $F2([3100, 6650, 5250]), true);
$eq('总价 = 9,170,000 + 1,300,000', $r['total'], 10470000);
$eq('每行 单价 × 数量 = 小计', $broken($rows, $r), 0);
echo "d. 数学上凑不出来的：尾差留在金额最大那行，总价照样不差\n";
$r = freightAllocate($L([[3, 36000]]), 100000);
$eq('3 个 36,000 + 100,000：单价 69,333，尾差 1，总价 208,000', [$P($r), $r['lines'][0]['tail'], $r['total']], [[69333.0], 1.0, 208000.0]);
$r = freightAllocate($L([[20000, 23969], [1, 1700]]), 250000);
$eq('大数量行的零头不会压到便宜小件上（1,700 最多 +1%）', $P($r)[1] <= 1717.0, true);
$eq('总价 = 479,381,700 + 250,000', [$r['total'], $sumSub($r)], [479631700.0, 479631700.0]);
echo "e. 含运费单价不能低于原单价\n";
$r = freightAllocate($L([[1, 16140], [1000, 50000]]), 10000);
$eq('16,140 没有变成 16,100', $P($r) == $F2([16140, 50010]), true);
echo "f. 没有运费 / 人民币 / 数量带小数\n";
$r = freightAllocate($L([[3, 1234.5], [2, 10]]), 0);
$eq('没运费：原样', [$r['total'], $r['lines'][0]['price_with_freight'], $r['lines'][0]['subtotal']], [3723.5, 1234.5, 3703.5]);
$r = freightAllocate($L([[3, 1234.5], [2, 10]]), 0, 'IDR', FREIGHT_ALGO_EXACT, true);
$eq('按含税价报的单：每行先取整到盾（3,704 + 20），合计 = 各行相加', [$r['lines'][0]['subtotal'], $r['total']], [3704.0, 3724.0]);
$r = freightAllocate($L([[30, 45.5], [12, 120], [7, 33.33]]), 200, 'CNY');
$eq('人民币：总价 3,238.31，单价 48.50 / 128.00 / 35.33', [$r['total'], $P($r)], [3238.31, [48.5, 128.0, 35.33]]);
$r = freightAllocate($L([[2.5, 12000], [7.25, 8000], [4, 15000]]), 50000);
$eq('数量带小数的行不参与微调，整数行凑平', [$r['total'], $r['tail_index'], $sumSub($r)], [198000.0, null, 198000.0]);
echo "g. 没数量 / 没单价的行原样，不影响别的行\n";
$r = freightAllocate($L([[0, 5000], [10, 0], [10, 50000]]), 100000);
$eq('运费全在有金额的那行：60,000', $P($r) == $F2([5000, 0, 60000]), true);
$eq('总价 600,000', $sumSub($r), 600000);

echo "\n三、对拍：合成单子逐个数核对（前端测试读的是同一个文件）\n";
$cases = json_decode((string) file_get_contents(__DIR__ . '/freight_cases.json'), true);
$eq('读到 125 张合成单子', is_array($cases) ? count($cases) : 0, 125);
$bad = [];
$rowsOk = 0;
foreach ((array) $cases as $c) {
    // 4 = 算法 4；4r = 算法 4 + 每行先取整（按含税价报的单）
    foreach (['1', '2', '3', '4', '4r'] as $ak) {
        $algo = (int) $ak;
        $r = freightAllocate($L($c['lines']), (float) $c['freight'], $c['currency'], $algo, $ak === '4r');
        $e = $c['expect'][$ak];
        if ($algo === FREIGHT_ALGO_ROUND && abs($r['rounding'] - $e['rounding']) > 0.0001) $bad[] = "{$c['name']}（算法 3）凑整多收";
        $got = ['total' => $r['total'], 'tail_index' => $r['tail_index'],
            'lines' => array_map(fn ($l) => [$l['price_with_freight'], $l['subtotal'], $l['tail'], $l['alloc']], $r['lines'])];
        $same = abs($got['total'] - $e['total']) < 0.0001 && $got['tail_index'] === $e['tail_index'] && count($got['lines']) === count($e['lines']);
        foreach ($got['lines'] as $i => $gl) {
            foreach ($gl as $k => $v) {
                if (!$same || abs($v - $e['lines'][$i][$k]) > 0.0001) { $same = false; break 2; }
            }
        }
        if (!$same) $bad[] = "{$c['name']}（算法 {$algo}）";
        if ($algo === FREIGHT_ALGO_EXACT) {
            // 性质：总价一盾不差；不低于原单价；除了留尾差的那行，单价 × 数量 = 小计（数量带小数的行取整到盾 / 分）
            $u = freightRoundUnit($c['currency']);
            if (abs($r['total'] - $r['goods_total'] - ($r['goods_total'] > 0 ? (float) $c['freight'] : 0)) > 0.001) $bad[] = "{$c['name']}（算法 4）总价 ≠ 货品 + 运费";
            foreach ($r['lines'] as $i => $l) {
                [$q, $p] = [(float) $c['lines'][$i][0], (float) $c['lines'][$i][1]];
                if ($l['price_with_freight'] < $p - 1e-9) $bad[] = "{$c['name']}（算法 4）第 " . ($i + 1) . ' 行低于原单价';
                if ((float) $c['freight'] > 0 && abs($l['price_with_freight'] * $q - ($l['subtotal'] - $l['tail'])) > $u * 0.5 + 1e-6) $bad[] = "{$c['name']}（算法 4）第 " . ($i + 1) . ' 行 单价 × 数量 ≠ 小计';
            }
            if (abs(array_sum(array_column($r['lines'], 'subtotal')) - $r['total']) > 0.0001) $bad[] = "{$c['name']}（算法 4）小计合计 ≠ 总价";
            continue;
        }
        // 性质：两种算法总价都 = 货品 + 运费；算法 2 没留尾差的整数数量行必须 单价 × 数量 = 小计
        if (abs(array_sum(array_column($r['lines'], 'subtotal')) - $r['total']) > 0.0001) $bad[] = "{$c['name']}（算法 {$algo}）小计合计 ≠ 总价";
        if ($algo === FREIGHT_ALGO_ROUND) {
            // 性质：不少收；没有尾差；不低于原单价；单价是档位的整数倍；整数数量行 单价 × 数量 = 小计
            if ($r['rounding'] < -0.0001) $bad[] = "{$c['name']}（算法 3）少收了运费";
            if (abs($r['total'] - $r['goods_total'] - ($r['goods_total'] > 0 ? (float) $c['freight'] : 0) - $r['rounding']) > 0.01) $bad[] = "{$c['name']}（算法 3）总价 ≠ 货品 + 运费 + 凑整";
            foreach ($r['lines'] as $i => $l) {
                [$q, $p] = [(float) $c['lines'][$i][0], (float) $c['lines'][$i][1]];
                if (abs($l['tail']) > 0) $bad[] = "{$c['name']}（算法 3）有尾差";
                if ($l['price_with_freight'] < $p - 1e-9) $bad[] = "{$c['name']}（算法 3）第 " . ($i + 1) . ' 行低于原单价';
                if ($q <= 0 || (float) $c['freight'] <= 0) continue;
                $u = freightRoundUnit($c['currency']);
                if ($u >= 1) {
                    $exact = $p + (float) $c['freight'] * ($l['goods'] / $r['goods_total']) / $q;
                    $st = _freightRoundStep($exact, $u, $q, (float) $c['freight']);
                    if (abs(fmod($l['price_with_freight'], $st)) > 1e-6) $bad[] = "{$c['name']}（算法 3）第 " . ($i + 1) . ' 行没凑到档位';
                }
                if (abs($q - round($q)) < 1e-9 && abs($l['price_with_freight'] * $q - $l['subtotal']) > 0.0001) $bad[] = "{$c['name']}（算法 3）第 " . ($i + 1) . ' 行 单价 × 数量 ≠ 小计';
            }
            continue;
        }
        if ($algo === FREIGHT_ALGO_NUDGE) {
            foreach ($r['lines'] as $i => $l) {
                $q = (float) $c['lines'][$i][0];
                if (abs($q - round($q)) > 1e-9 || abs($l['tail']) > 0.0001) continue;
                if (abs($l['price_with_freight'] * $q - $l['subtotal']) > 0.0001) $bad[] = "{$c['name']} 第 " . ($i + 1) . ' 行 单价 × 数量 ≠ 小计';
                else $rowsOk++;
            }
        }
    }
}
$eq('每种算法的结果和文件里逐个数相同', implode('；', array_slice($bad, 0, 5)), '');
$eq('算法 2：核对过的整数数量行都 单价 × 数量 = 小计（' . $rowsOk . ' 行）', $rowsOk > 300, true);

echo $fail ? "\n✗ {$fail} 项失败\n" : "\n✓ 全部通过\n";
exit($fail ? 1 : 0);
