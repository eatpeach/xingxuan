<?php
/**
 * AI 识别里不靠 AI 的那部分：数字换算、单位、两遍对读、逐行核对、按模型配参数（20261230）。不联网。
 * php backend/tests/ai_read_test.php　　数据都是编的
 */
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../includes/helpers.php';
require __DIR__ . '/../api/handlers/ai.php';

$fail = 0;
$eq = function (string $name, $got, $want) use (&$fail) {
    $same = is_float($got) && is_numeric($want) ? abs($got - $want) < 1e-6 : $got === $want;
    echo ($same ? '  ✓ ' : '  ✗ ') . $name . ($same ? '' : '  —— 得到 ' . json_encode($got, JSON_UNESCAPED_UNICODE) . '，应为 ' . json_encode($want, JSON_UNESCAPED_UNICODE)) . "\n";
    if (!$same) $fail++;
};
$has = fn (array $a, string $x) => (bool) array_filter($a, fn ($s) => str_contains($s, $x));

echo "1. 价格：印尼写法、中文写法都要读对\n";
foreach ([
    ['12.500', 12500], ['Rp 12.500', 12500], ['Rp. 12.500', 12500], ['12,500', 12500], ['12500', 12500], ['1.250.000', 1250000], ['1,250,000', 1250000],
    ['Rp1.250.000,00', 1250000], ['1,250,000.00', 1250000], ['350.000,-', 350000], ['8.750/btg', 8750], ['85rb', 85000], ['45 ribu', 45000], ['45k', 45000],
    ['1,2 jt', 1200000], ['1.25 juta', 1250000], ['3.5万', 35000], ['12 500 000', 12500000], ['１２．５００', 12500], ['12.5', 12.5], ['85,00', 85], ['0.125', 0.125],
    ['125 karung', 125], ['安全带 22 条', 22], ['5千克', 5], ['1.25E6', 1250000], ['Rp 412.380.000', 412380000],
] as [$s, $want]) $eq("印尼盾「{$s}」", _aiNum($s), (float) $want);
foreach ([['12.500', 12.5], ['12,500', 12500], ['¥12.50', 12.5], ['1,250.75', 1250.75]] as [$s, $want]) $eq("人民币「{$s}」", _aiNum($s, 'CNY'), (float) $want);
foreach (['', '?', '面议', '12?00'] as $s) $eq("「{$s}」认不出就是认不出，不猜", _aiNum($s), null);

echo "\n2. 数量：1.250 是一千二百五还是一点二五\n";
$eq('有金额：按 单价 × 数量 = 金额 定（1.250）', _aiQty('1.250', '根', 10000.0, 12500000.0), 1250.0);
$eq('有金额：按 单价 × 数量 = 金额 定（1.25）', _aiQty('1.250', '根', 10000.0, 12500.0), 1.25);
$eq('没金额、按根卖：一千二百五', _aiQty('1.250', 'btg'), 1250.0);
$eq('没金额、按吨卖：一点二五', _aiQty('1.250', 'ton'), 1.25);
$eq('没金额、按立方卖：一点一五二', _aiQty('1.152', 'm3'), 1.152);
$eq('带单位也认', _aiQty('35 个'), 35.0);

echo "\n3. 单位\n";
foreach ([['pcs', '个'], ['PCS.', '个'], ['bh', '个'], ['個', '个'], ['btg', '根'], ['Mtr', '米'], ['m', '米'], ["M'", '米'], ['lbr', '张'], ['sak', '包'], ['Lonjor', '根'], ['tabung', '瓶'], ['', '件'], ['个', '个'], ['把', '把']] as [$a, $b]) $eq("「{$a}」→「{$b}」", _aiNormalizeUnit($a), $b);
$eq('个 和 米 口径不同', [_aiUnitClass('个'), _aiUnitClass('m')], ['件数', '长度']);
$eq('个 和 盒 口径不同', [_aiUnitClass('pcs'), _aiUnitClass('盒')], ['件数', '包装']);
$eq('件 / 没写 / 看不清：说明不了什么', [_aiUnitClass('件'), _aiUnitClass(''), _aiUnitClass('?')], ['', '', '']);
$eq('公斤 就是 kg', _aiSameUnit('公斤', 'kg'), true);

echo "\n4. 从 Excel 复制来的印尼表格（以前 12.500 读成 12.5）\n";
$cat = [
    ['id' => 11, 'line_no' => 1, 'product_name' => 'PVC弯头', 'spec' => '4寸', 'unit' => '个', 'qty' => 35.0],
    ['id' => 12, 'line_no' => 2, 'product_name' => '镀锌方管', 'spec' => '40*40*1.8', 'unit' => '根', 'qty' => 62.0],
    ['id' => 13, 'line_no' => 3, 'product_name' => '网线', 'spec' => 'CAT6', 'unit' => '米', 'qty' => 610.0],
];
$cfg = ['vision_model' => 'x', 'check_model' => '', 'endpoint' => 'http://127.0.0.1:9', 'api_key' => 'x'];
$t = "No\t产品名称\t规格\tQty\tSat\tHarga Satuan\tJumlah\n1\tPVC弯头\t4寸\t35\tpcs\t12.500\t437.500\n2\t镀锌方管\t40*40*1.8\t62\tbtg\t187.000\t11.594.000\n3\t网线\tCAT6\t610\tm\t5.650\t3.446.500\n\t合计\t\t\t\t\t15.478.000";
$r = _aiReadSupplierQuote($cfg, $cat, ['images' => [], 'text' => $t, 'src' => $t], ['currency' => 'IDR']);
$eq('走逐行直读', $r['mode'], 'table');
$eq('单价 12.500 / 187.000 / 5.650', array_column($r['items'], 'supplier_price'), [12500.0, 187000.0, 5650.0]);
$eq('总价对得上，没有疑点', [$r['total_ok'], $r['doubts'], $r['notes']], [true, [], []]);
$eq('「Harga Satuan」是单价、「Jumlah」是金额', _tblFieldMap(['No', 'Nama Barang', 'Ukuran', 'Qty', 'Satuan', 'Harga Satuan', 'Jumlah']), ['product_name' => 1, 'spec' => 2, 'qty' => 3, 'unit' => 4, 'price' => 5, 'amount' => 6]);
$bad = str_replace("187.000\t11.594.000", "18.700\t11.594.000", $t);
$r = _aiReadSupplierQuote($cfg, $cat, ['images' => [], 'text' => $bad, 'src' => $bad], ['currency' => 'IDR']);
$eq('单价 × 数量 ≠ 金额 → 这一行标出来', $has($r['doubts'][12] ?? [], '不等于报价单上的金额'), true);
$eq('只有这一行被标', array_keys($r['doubts']), [12]);

echo "\n5. AI 抄下来的行：换算和自证\n";
$row = fn (array $a) => _aiQuoteRows(['items' => [$a]])[0];
$x = $row(['id' => 11, 'n' => 'PVC弯头', 's' => '4寸', 'u' => '个', 'q' => '35', 'p' => '12.500', 'a' => '437.500']);
$eq('单价 12500，和金额互相证明', [$x['price'], $x['proved']], [12500.0, true]);
$x = $row(['id' => 11, 'n' => '弯头', 'q' => '35', 'p' => '45', 'a' => '1.575.000']);
$eq('单价栏按「千」写的 45 → 45,000', [$x['price'], $x['proved']], [45000.0, true]);
$x = $row(['id' => 11, 'n' => '弯头', 'q' => '35 个', 'a' => '437.500']);
$eq('没写单价：按金额 ÷ 数量，单位从数量格拆', [$x['price'], $x['unit'], $x['proved']], [12500.0, '个', false]);
$x = $row(['id' => 12, 'n' => '方管', 'p' => 'Rp 187.000/btg']);
$eq('单价后面写着 /btg', [$x['price'], $x['unit']], [187000.0, 'btg']);

echo "\n6. 两遍对读\n";
$A = fn (array $list) => _aiQuoteRows(['items' => $list]);
$chk = fn (array $m, ?array $c, array $meta = []) => (function () use ($m, $c, $meta, $cat) {
    [$rows, $d] = _aiMergeQuoteReads($m, $c);
    return _aiCheckQuoteRows($rows, $cat, $d, $meta + ['rows_seen' => count($rows)]);
})();
$three = [['id' => 11, 'n' => 'PVC弯头', 's' => '4寸', 'u' => '个', 'q' => '35', 'p' => '12.500'], ['id' => 12, 'n' => '镀锌方管', 's' => '40*40*1.8', 'u' => '根', 'q' => '62', 'p' => '187.000'], ['id' => 13, 'n' => '网线', 's' => 'CAT6', 'u' => '米', 'q' => '610', 'p' => '5.650']];
$o = $chk($A($three), $A($three));
$eq('两遍一样 → 没有疑点', [$o['doubts'], $o['notes']], [[], []]);
$v = $three; $v[1]['p'] = '137.000'; $v[0]['u'] = '米';
$o = $chk($A($three), $A($v));
$eq('单价两遍不一样 → 标出来，两个数都给人看', $has($o['doubts'][12] ?? [], 'Rp 187,000 / Rp 137,000'), true);
$eq('单位 个 / 米 两遍不一样 → 标出来', $has($o['doubts'][11] ?? [], '单位两遍读的不一样：个 / 米'), true);
$eq('没问题的行不标', isset($o['doubts'][13]), false);
$o = $chk($A($three), $A($v), ['total' => '15.478.000']);
$eq('总价一分不差 → 单价那点疑问放下，单位的还留着', [isset($o['doubts'][12]), isset($o['doubts'][11]), $o['total_ok']], [false, true, true]);
$m = $three; $m[1]['p'] = '18.700'; $c = $three; $c[1]['a'] = '11.594.000';
$o = $chk($A($m), $A($c));
$eq('第二遍的单价和金额对得上 → 用第二遍的，并说明', [$o['items'][1]['supplier_price'], $has($o['doubts'][12], '和金额对得上')], [187000.0, true]);
$np = array_map(function ($x) { unset($x['a']); return $x; }, $three);
$m = $np; $m[1]['p'] = '137.000';
$o = $chk($A($m), $A($np));
$eq('没有金额可以验算、两遍单价不一样 → 提醒整张图不够清楚', $has($o['notes'], '这张图不够清楚'), true);
$o = $chk($A($np), $A($np));
$eq('两遍一样 → 不提醒', [$o['doubts'], $o['notes']], [[], []]);
$o = $chk($A(array_slice($three, 0, 2)), $A($three));
$eq('第一遍漏的行，第二遍有 → 补进来并标出来', [count($o['items']), $has($o['doubts'][13] ?? [], '只有一遍对上')], [3, true]);

echo "\n6b. 图糊、两遍对不上才看第三遍\n";
$same = fn ($a, $b) => $a === $b;
$eq('几遍里两遍一样的算数', array_map(fn ($v) => _aiVote($v, $same), [[7, 7, 7], [1, 7, 7], [7, 7, 1], [1, 2, 3], [null, 7, 7], [null, 7, null], [null, null, null]]),
    [[0, true], [1, false], [0, false], [0, false], [1, true], [1, false], [null, true]]);
// 三遍合起来：m / c / t 是三遍里第 2 行的单价
$vote = function (string $m, string $c, string $t, array $meta = []) use ($A, $np, $cat): array {
    $r = array_map(function ($p) use ($np) { $np[1]['p'] = $p; return $np; }, [$m, $c, $t]);
    [$rows, $d] = _aiMergeQuoteReads($A($r[0]), $A($r[1]));
    [$rows, $d] = _aiVotePrices($rows, $d, array_map($A, $r), 'IDR');
    $o = _aiCheckQuoteRows($rows, $cat, $d, $meta + ['rows_seen' => 3]);
    return [$o['items'][1]['supplier_price'], $o['doubts'], $o['notes']];
};
[$p, $d, $n] = $vote('137.000', '187.000', '187.000');
$eq('后两遍一样 → 用它，三个数都给人看', [$p, $d], [187000.0, [12 => ['三遍读的单价不一样：Rp 137,000 / Rp 187,000 / Rp 187,000，填的是 Rp 187,000，看一眼原图']]]);
$eq('照样提醒整张图不够清楚', $has($n, '这张图不够清楚'), true);
[$p, $d] = $vote('137.000', '137.000', '187.000');
$eq('前两遍一样、第三遍不一样 → 不改，但标出来（前两遍会一起看错）', [$p, $has($d[12] ?? [], '三遍读的单价不一样')], [137000.0, true]);
[$p, $d, $n] = $vote('?', '187.000', '187.000');
$eq('一遍没看清、另外两遍一样 → 不用标', [$p, $d, $n], [187000.0, [], []]);
[$p, $d] = $vote('187.000', '?', '137.000');
$eq('两遍看清的又不一样 → 标', [$p, $d[12] ?? []], [187000.0, ['三遍读的单价不一样：Rp 187,000 / 没看清 / Rp 137,000，填的是 Rp 187,000，看一眼原图']]);
[$p, $d] = $vote('137.000', '187.000', '187.000', ['total' => '15.478.000']);
$eq('总价一分不差 → 三遍的疑问也放下', [$p, $d], [187000.0, []]);
$q = $np; $q[1]['p'] = '?';
$o = $chk($A($np), $A($q));
$eq('第一遍看清、第二遍没看清 → 也要标', [$o['doubts'][12] ?? [], $has($o['notes'], '这张图不够清楚')], [['两遍里只有一遍看清了单价，核对一下'], true]);
$eq('要不要看第三遍：只看单价，单位、对行的疑问不算', array_map(fn ($x) => _aiPriceUnsure([$x]), ['两遍读的单价不一样：Rp 1 / Rp 2，看一眼原图', '两遍里只有一遍看清了单价，核对一下', '两遍读的单价不一样：Rp 1 / Rp 2，填的是和金额对得上的那个', '单位两遍读的不一样：个 / 米', '两遍里只有一遍对上了这一行，看一眼是不是它']),
    [true, true, false, false, false]);

echo "\n7. 逐行核对\n";
$o = $chk($A([['id' => 11, 'n' => 'PVC弯头', 'u' => '米', 'q' => '35', 'p' => '12.500'], ['id' => 12, 'n' => '方管', 'u' => '根', 'q' => '62', 'p' => '12.5'], ['id' => 13, 'n' => '网线', 'q' => '61', 'p' => '?']]), null);
$eq('报价按米、询价按个 → 提醒换算', $has($o['doubts'][11], '询价是 35 个，单价要换算'), true);
$eq('单价 12.5 盾 → 像是少了三个零', $has($o['doubts'][12], '少了三个零'), true);
$eq('没看清单价 → 要手填，不猜', [$o['items'][2]['supplier_price'], $has($o['doubts'][13], '要手填')], [0, true]);
$eq('数量和询价不一样 → 提醒是不是对错行', $has($o['doubts'][13], '对错行'), true);
$o = $chk($A($three), null, ['total' => '15.000.000']);
$eq('总价对不上 → 整体提示', $has($o['notes'], '各行加起来是 15,478,000'), true);
$o = $chk($A($three), null, ['total' => '17.180.580']);
$eq('总价是加了 11% 税的，也算对上', [$o['total_ok'], $o['notes']], [true, []]);
$o = $chk($A($three), null, ['tax' => '不含税', 'incl' => true]);
$eq('报价单不含税、这张单填含税价 → 提醒差 11%', $has($o['notes'], '差 11%'), true);
$o = $chk($A(array_slice($three, 0, 1)), null, ['rows_seen' => 5]);
$eq('没对上的询价行、漏抄的行都说出来', [$has($o['notes'], '没对上的'), $has($o['notes'], '数到 5 行')], [true, true]);
$o = $chk($A(array_merge($three, [['id' => 0, 'n' => '水泥', 'q' => '10', 'p' => '65.000']])), null);
$eq('报价单上多出来的行列出来，不丢', [$o['unmatched'][0]['product_name'], $o['unmatched'][0]['supplier_price']], ['水泥', 65000.0]);

$o = $chk($A(array_merge($three, [['id' => 11, 'n' => 'PVC弯头', 'q' => '35', 'p' => '12.500']])), null);
$eq('同一样东西写了两次、价一样 → 不标', [$o['doubts'], $o['unmatched']], [[], []]);
$o = $chk($A(array_merge($three, [['id' => 11, 'n' => 'PVC弯头', 'q' => '35', 'p' => '13.500']])), null);
$eq('写了两次、价不一样 → 标出来', $has($o['doubts'][11] ?? [], '两行都像是它'), true);

$o = $chk($A([['id' => 13, 'n' => 'Kabel LAN CAT6 (305m)', 'u' => 'roll', 'q' => '2', 'p' => '1.525.000', 'a' => '3.050.000']]), null);
$eq('按卷卖、按米询价 → 只说一句，顺便摊到询价数量上', $o['doubts'][13], ['报价单按「roll」报价（2 roll），询价是 610 米，单价要换算；这一行一共 3,050,000，按 610 米摊是 5,000 / 米']);
$o = $chk($A([['id' => 11, 'n' => '弯头', 'p' => '12.500'], ['id' => 12, 'n' => '方管', 'q' => '62', 'p' => '187.000']]), null);
$eq('没写规格的行 → 提醒看规格；数量对得上的不提', [$has($o['doubts'][11] ?? [], '没写规格'), isset($o['doubts'][12])], [true, false]);
$one = $three; foreach ($one as &$x) { $x['q'] = '1'; unset($x['a']); } unset($x);
$o = $chk($A($one), null);
$eq('价目表（数量全写 1）→ 不每行都说对错行', $o['doubts'], []);
$o = $chk($A($three), null, ['total' => '15.828.000', 'freight' => 'Rp 350.000']);
$eq('总价里含运费 → 也算对上，并说明运费另算', [$o['total_ok'], $has($o['notes'], '运费 Rp 350,000')], [true, true]);

echo "\n7b. 按「千」写的、别的币种的报价单\n";
$k = [['id' => 11, 'n' => '弯头', 'q' => '35', 'p' => '12.5'], ['id' => 12, 'n' => '方管', 'q' => '62', 'p' => '187'], ['id' => 13, 'n' => '网线', 'q' => '610', 'p' => '5,65']];
[$r, $did] = _aiScaleThousands($A($k), 'IDR');
$eq('12.5 / 187 / 5,65 → 整张乘 1000', [$did, array_column($r, 'price')], [true, [12500.0, 187000.0, 5650.0]]);
$o = $chk($r, null, ['thousand' => true]);
$eq('要说明乘过 1000，不再每行说少了三个零', [$has($o['notes'], '按「千」写的'), $o['doubts']], [true, []]);
[$r, $did] = _aiScaleThousands($A([['id' => 11, 'q' => '35', 'p' => '12,5', 'a' => '437,5'], ['id' => 12, 'q' => '62', 'p' => '18,7', 'a' => '1.159,4']]), 'IDR');
$eq('金额也按千写 → 一起乘', [$did, $r[0]['price'], $r[0]['amount']], [true, 12500.0, 437500.0]);
[$r, $did] = _aiScaleThousands($A([['id' => 11, 'q' => '35', 'p' => '150'], ['id' => 12, 'q' => '62', 'p' => '187.000'], ['id' => 13, 'q' => '610', 'p' => '5.650']]), 'IDR');
$eq('螺丝 150 盾一个是正常的 → 不乘', [$did, $r[0]['price']], [false, 150.0]);
$eq('人民币的 12.5 → 不乘', _aiScaleThousands($A([['id' => 11, 'q' => '35', 'p' => '12.5']]), 'CNY')[1], false);
$eq('币种写法', array_map('_aiCurrency', ['Rp', 'IDR', '¥', '人民币', 'RMB', '元', 'USD', '$', '', '件']), ['IDR', 'IDR', 'CNY', 'CNY', 'CNY', 'CNY', 'USD', 'USD', '', '']);
$o = $chk(_aiQuoteRows(['items' => [['id' => 11, 'n' => '弯头', 'q' => '35', 'p' => '3.50']]], 'CNY'), null, ['quote_cur' => 'CNY']);
$eq('人民币报价单、印尼盾的单 → 每行都要求换算', [$o['items'][0]['supplier_price'], $o['doubts'][11], $has($o['notes'], '报价单写的是人民币')], [3.5, ['单价是人民币，要换算'], true]);

echo "\n8. 客户清单：两遍对齐\n";
$L = fn (array $list) => _aiListRows(['items' => array_map(fn ($x) => ['n' => $x[0], 's' => $x[1], 'q' => $x[2], 'u' => $x[3]], $list)]);
$a = [['PVC弯头', '4寸', '35', '个'], ['镀锌方管', '40*40', '62', '根'], ['自攻螺丝', '3.5*25', '18', '盒'], ['网线', 'CAT6', '610', '米']];
$o = _aiMergeListReads($L($a), $L($a));
$eq('两遍一样 → 都不标', array_filter(array_column($o, 'doubt')), []);
$b = $a; $b[0][3] = '米'; unset($b[2]);
$o = _aiMergeListReads($L($a), $L(array_values($b)));
$eq('单位 个 / 米 → 标第 1 行', $has($o[0]['doubt'], '个 / 米'), true);
$eq('只有一遍认出来的行 → 标第 3 行', $has($o[2]['doubt'], '只有一遍认出了'), true);
$eq('后面的行没有跟着错位', $o[3]['doubt'], []);
$o = _aiMergeListReads($L(array_values($b)), $L($a));
$eq('第一遍漏的行按原来的位置补回来', array_column($o, 'name'), ['PVC弯头', '镀锌方管', '自攻螺丝', '网线']);
$b = $a; $b[2] = ['油漆', '', '18', '桶'];
$o = _aiMergeListReads($L($b), $L($a));
$eq('品名读得完全不同、数量一样 → 还是同一行，不变成两行', [count($o), $o[2]['name'], $has($o[2]['doubt'], '另一遍读成：自攻螺丝 3.5*25')], [4, '油漆', true]);
$one = array_map(fn ($n) => [$n, '', '1', '台'], ['空调', '冰箱', '洗衣机', '热水器']);
$o = _aiMergeListReads($L([$one[0], $one[2], $one[3]]), $L($one));
$eq('数量全是 1、第一遍漏了一行 → 补回原位，别的行不错位', [array_column($o, 'name'), array_map('count', array_column($o, 'doubt'))], [['空调', '冰箱', '洗衣机', '热水器'], [0, 1, 0, 0]]);
$b = $a; $b[0][3] = '米'; unset($b[2]);
// 第三遍：w(行, 列, 值) 改一格
$w = function (array $rows, int $i, int $k, string $v): array { $rows[$i][$k] = $v; return $rows; };
$o = _aiMergeListReads($L($w($a, 0, 2, '85')), $L($a), $L($a));
$eq('三遍里两遍是 35 → 填 35，标出来', [$o[0]['qty'], $o[0]['doubt']], [35.0, ['数量三遍读的不一样：85 / 35 / 35，填的是 35']]);
$o = _aiMergeListReads($L($a), $L($a), $L($w($a, 0, 2, '85')));
$eq('前两遍一样、第三遍不一样 → 不改，但标出来', [$o[0]['qty'], $has($o[0]['doubt'], '数量三遍读的不一样')], [35.0, true]);
$o = _aiMergeListReads($L($w($a, 1, 0, '镀锌方营')), $L($a), $L($a));
$eq('品名也是两遍一样的算数', [$o[1]['name'], $o[1]['doubt']], ['镀锌方管', ['另一遍读成：镀锌方营 40*40']]);
$o = _aiMergeListReads($L($w($a, 3, 3, '来')), $L($w($a, 3, 3, '')), $L($a));
$eq('单位三遍不一样 → 标', $has($o[3]['doubt'], '单位三遍读的不一样：来 / 米'), true);
$o = _aiMergeListReads($L(array_values($b)), $L($a), $L($a));
$eq('第一遍漏的行，后两遍都有 → 补回原位，提醒看一眼', [array_column($o, 'name')[2], $o[2]['doubt']], ['自攻螺丝', ['三遍里有一遍没有这一行，看看原图上有没有']]);
$o = _aiMergeListReads($L($a), $L($a), $L(array_values($b)));
$eq('第三遍漏了一行 → 那一行提醒，别的行不错位', [$has($o[2]['doubt'], '三遍里有一遍没有这一行'), $o[3]['doubt']], [true, []]);
$eq('要不要看第三遍：只看数量', array_map(fn ($x) => _aiQtyUnsure([$x]), ['数量两遍读的不一样：35 / 85', '两遍里只有一遍看清了数量', '没认出数量，先填了 1', '单位两遍读的不一样：个 / 米', '另一遍读成：弯头']), [true, true, true, false, false]);
$o = _aiMergeListReads($L([['灯', '', '?', '个']]), null);
$eq('数量看不清 → 先填 1 并标出来', [$o[0]['qty'], $has($o[0]['doubt'], '没认出数量')], [1.0, true]);
$eq('「35 个」写在一格里也能拆', [$L([['插座', '', '35 个', '']])[0]['qty'], $L([['插座', '', '35 个', '']])[0]['unit']], [35.0, '个']);

echo "\n8b. 几页的资料：第 1 页的行又抄了一遍\n";
$pg = fn (int $from, int $to) => array_map(fn ($i) => ['n' => "货品{$i}", 's' => "{$i}mm", 'q' => (string) ($i * 10), 'p' => $i . '.500'], range($from, $to));
$p1 = ['rows_seen' => 10, 'items' => $pg(1, 10)];
$names = fn (?array $p) => array_column($p['items'], 'n');
$o = _aiDropRepeated($p1, ['rows_seen' => 16, 'items' => array_merge($pg(1, 10), $pg(11, 16))]);
$eq('抄重的一段去掉，行数也改过来', [$names($o), $o['rows_seen']], [$names(['items' => $pg(11, 16)]), 6]);
$blur = $pg(1, 10); $blur[3]['q'] = '48'; $blur[6]['p'] = '7.600'; $blur[8]['n'] = '货晶9';
$eq('图糊、有几个字不一样，照样认得出是抄重了', $names(_aiDropRepeated($p1, ['items' => array_merge($blur, $pg(11, 16))])), $names(['items' => $pg(11, 16)]));
$o = ['rows_seen' => 7, 'items' => array_merge([$p1['items'][0]], $pg(11, 16))];
$eq('只有一行和第 1 页一样（真有两行一样的货）→ 不动', _aiDropRepeated($p1, $o), $o);
$eq('没读出来的页不动', [_aiDropRepeated($p1, null), _aiDropRepeated(null, $o)], [null, $o]);

echo "\n9. 按模型配参数\n";
$img = [['role' => 'user', 'content' => [['type' => 'image_url', 'image_url' => ['url' => 'data:x']]]]];
$p = _aiBuildPayload(AI_READ_MODEL, $img);
$eq('现在用的识别模型：原图原尺寸、不带 temperature', [$p['messages'][0]['content'][0]['image_url']['detail'], isset($p['temperature']), isset($p['max_tokens']), isset($p['max_completion_tokens'])], ['original', false, false, true]);
$p = _aiBuildPayload('gpt-6.2-sol:medium', $img);
$eq('模型名后面可以写想多久', [$p['model'], $p['reasoning_effort'], $p['messages'][0]['content'][0]['image_url']['detail']], ['gpt-6.2-sol', 'medium', 'original']);
$p = _aiBuildPayload('gpt-4o-mini', $img);
$eq('老模型照旧', [$p['messages'][0]['content'][0]['image_url']['detail'], $p['temperature'], $p['max_tokens']], ['high', 0.0, 16000]);
$eq('5.4 起才认原尺寸', array_map('_aiTakesOriginal', ['gpt-4o', 'gpt-5', 'gpt-5.2', 'gpt-5.4-mini', 'gpt-6.2-sol']), [false, false, false, true, true]);
$p = _aiBuildPayload('gpt-6.2-sol', $img, [], ['detail' => true, 'reasoning_effort' => true]);
$eq('接口不认的参数去掉再试', [$p['messages'][0]['content'][0]['image_url']['detail'], isset($p['reasoning_effort'])], ['high', false]);
$e = fn (int $c, array $j) => _aiErrorInfo($c, json_encode(['error' => $j]));
$eq('不认的参数', [$e(400, ['message' => "Unsupported value", 'param' => 'messages[1].content[1].image_url.detail', 'code' => 'invalid_value'])['param'], $e(400, ['message' => "Unsupported parameter: 'temperature'", 'param' => 'temperature'])['kind']], ['detail', 'param']);
$eq('没开通的模型 → 换一个', $e(404, ['message' => 'The model `x` does not exist or you do not have access to it.', 'code' => 'model_not_found'])['kind'], 'model');
$eq('没余额 → 说人话', $has([$e(429, ['message' => 'You exceeded your current quota', 'code' => 'insufficient_quota'])['msg']], '充值'), true);
$eq('太忙 → 换一个', $e(429, ['message' => 'Rate limit reached', 'code' => 'rate_limit_exceeded'])['kind'], 'rate');
$eq('主识别、复核、第三遍是三个不同的模型', count(array_unique([AI_READ_MODEL, AI_CHECK_MODEL, AI_JUDGE_MODEL])), 3);
$eq('主识别换备用的时候，不会换成和复核一样的', _aiNextModel([AI_READ_MODEL]) !== AI_CHECK_MODEL, true);
$cfg = ['vision_model' => AI_READ_MODEL, 'check_model' => AI_CHECK_MODEL, 'judge_model' => AI_JUDGE_MODEL];
$look = function (array $c, array $r) use ($cfg) { $r += ['judged' => [], 'msgs' => [], 'main' => [], 'info' => ['seconds' => 10]]; return _aiThirdLook($c + $cfg, $r, [0]); };
$eq('这几种情况不看第三遍：关掉了、和复核同一个模型、这一页看过了、时间不够', [$look(['judge_model' => ''], []), $look(['check_model' => AI_JUDGE_MODEL], []), $look([], ['judged' => [0]]), $look([], ['info' => ['seconds' => AI_READ_BUDGET - 10]])], [[], [], [], []]);
$eq('只读到一遍的页要说一声', [_aiSingleNote(['single' => [], 'main' => [1]]), $has([_aiSingleNote(['single' => [0], 'main' => [1]])], '这张图这次只读到一遍'), $has([_aiSingleNote(['single' => [1, 2], 'main' => [1, 2, 3]])], '第 2、3 页这次只读到一遍')], ['', true, true]);

$eq('文字模型、备用名单里都没有旧模型', array_values(array_filter([AI_READ_MODEL, AI_CHECK_MODEL, AI_JUDGE_MODEL, AI_TEXT_MODEL, ...AI_FALLBACK_MODELS], fn ($m) => !preg_match('/^gpt-([6-9]|\d{2,})[.\-]/', $m))), []);
// 哪个功能自己写死了一个模型名，以后换模型就会漏掉它
$old = [];
foreach (array_merge(glob(dirname(__DIR__) . '/api/handlers/*.php'), glob(dirname(__DIR__, 2) . '/scripts/*.php')) as $f) {
    foreach (token_get_all((string) file_get_contents($f)) as $t) {
        if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING && preg_match('/^.(gpt-|o\d-|chat-latest)/', $t[1])) $old[] = basename($f) . ' ' . $t[1];
    }
}
$eq('没有哪个功能自己写死模型名', $old, []);

$eq('比较模型时临时指定', [_aiParseTry('read=gpt-6.1-terra; check=off; judge=off; text=gpt-6-luna:medium'), _aiParseTry(''), _aiParseTry('read=off; check=http://x; foo=gpt-6'), _aiParseTry('check=gpt-6.2-sol')],
    [['vision_model' => 'gpt-6.1-terra', 'check_model' => '', 'judge_model' => '', 'model' => 'gpt-6-luna:medium'], [], [], ['check_model' => 'gpt-6.2-sol']]);

echo "\n10. 等 AI 的时候不占着数据库\n";
// 查询只取一行、不关游标，会一直占着读事务。等 AI 的十几秒里只要别人存过东西，这边再写就直接报 database is locked，整次识别白做（20261230 上线时撞到）
$bad = [];
$checked = 0;
foreach (glob(dirname(__DIR__) . '/api/handlers/*.php') as $f) {
    foreach (preg_split('/^(?=function )/m', (string) file_get_contents($f)) as $fn) {
        if (!preg_match('/(_ai(CallOpenAI|CallMany|RunJobs|ReadPages|ReadList|ReadSupplierQuote|MatchLeftover)|_transByAi|_docTermAiTranslate)\(\$/', $fn, $m, PREG_OFFSET_CAPTURE)) continue;
        $checked++;
        $before = substr($fn, 0, $m[0][1]);
        if (preg_match_all('/\$\w+->fetch(Column)?\(/', $before) > preg_match_all('/->closeCursor\(/', $before)) {
            $bad[] = basename($f) . ' ' . strtok(substr($fn, 9), '(');
        }
    }
}
$eq("{$checked} 个用到 AI 的函数，等之前都关了游标", [$checked > 10, $bad], [true, []]);

echo $fail ? "\n✗ {$fail} 项失败\n" : "\n✓ 全部通过\n";
exit($fail ? 1 : 0);
