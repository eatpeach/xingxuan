<?php
/**
 * 供应商成交（20261224）：每家供应商成交了多少钱、什么品类、最大的一单是什么货；点进去看每一单；查一种货以前买过什么价。
 *
 * 用来做两件事：年底拿数字跟供应商谈明年的条件；供应商报价时当场知道这个价贵不贵。
 *
 * 口径：
 *  1. 成交额 = 我们实际付给这家的钱（银行流水，含税、含供应商收的运费），供应商退回来的扣掉。
 *     不用系统里的成本去加：早期的单没录真实成本，而且很多货记在「什么都能找」的那家供应商名下，看不出真正是谁家的。
 *  2. 「客户直付工厂」的单没经过我们账户，也算这家的成交，单独标出来（按订单含税金额；一单几家的按货款比例分）。
 *  3. 「一单」= 对到同一张报价单的几笔付款（定金 + 尾款、超过银行单笔上限拆成几笔）。没对上单的：一笔付款就是一单；
 *     同一天里有一笔正好顶到银行单笔上限的，当天付给这家的几笔算一单；手工填了同一个「合并标记」（deal_no）的算一单。
 *     月结的供应商一笔付款含很多张单，明细放在 parts 里，按明细算单。
 *  4. 单价一律不含税。
 *  5. 没把握的要标出来：按金额和日期推的单 link_mode = guess；没对上单、只知道这家平时卖什么的，goods 留空由页面写明。
 *
 * 🔴 流水里有工资、税、账户余额：这些【不进系统】。流水在浏览器里解析（frontend/src/utils/bankStatement.ts），
 *    只把供应商的行发上来；不算供应商的户名只记一个「不算」的标记（下次导入自动跳过），不记金额。
 * 🔴 仓库是公开的：户名对照、金额只在数据库里，不写进代码、测试、提交说明。测试里用的都是编的。
 *
 * 只写自己的四张表（supplier_payees / supplier_payments / supplier_purchase_lines / supplier_deal_batches），
 * 不改订单、报价、收款、成本的任何数据。
 * 权限：管理员；其他角色要在「系统设置 → 权限管理」里明确勾上「供应商成交」才看得到（默认不给，见 _sdGuard）。导入、修改只许管理员。
 * 分公司：付款对到哪个分公司客户的单，就算哪个分公司的；没对上单的算总部。
 */

const SD_KINDS = ['supplier' => '供应商', 'customer' => '退给客户', 'staff' => '员工', 'tax' => '税、银行费', 'other' => '其他（服务费、运费）'];
/** 供应商 suppliers.category 填「全部」的那家：什么都能找，货记在它名下时看不出真正是谁家的 */
const SD_AGENT_CATEGORY = '全部';
/** 银行单笔转账上限：大单会被拆成几笔付 */
const SD_TRANSFER_CAP = 250000000;
/** 银行把长户名截到 24 个字符；够这么长的名字才可能是被截断的 */
const SD_TRUNCATED_LEN = 22;

function _sdGuard(PDO $pdo, array $user, bool $write = false): void
{
    $role = (string) ($user['role'] ?? '');
    if ($role === 'admin') return;
    if (!$write) {
        // 和别的模块不同：没配过权限矩阵的角色默认【看不到】，这一页全是进货价
        $m = json_decode((string) getSetting($pdo, 'role_permissions', ''), true);
        if (is_array($m) && in_array('supplier_deals', (array) ($m[$role] ?? []), true)) return;
    }
    jsonError($write ? '只有管理员可以导入和修改供应商成交' : '你的账号看不到供应商成交，要看请找管理员开', 403);
}

/* ==================== 收款公司（户名）归一 ==================== */

/** 户名归一：去标点、去 PT / CV，剩下的连起来 */
function sdPayeeNorm(string $name): string
{
    $s = preg_replace('/[^A-Z0-9\x{4e00}-\x{9fff}]+/u', ' ', mb_strtoupper($name)) ?? '';
    $w = array_filter(explode(' ', trim($s)), fn ($x) => $x !== '' && !in_array($x, ['PT', 'CV', 'UD', 'TBK'], true));
    return implode('', $w);
}

/** 这个户名以前认过没有。先找一样的；没有再看是不是被银行截断了（短的那个够长，而且是另一个的开头） */
function _sdFindPayee(array $payees, string $name): ?array
{
    $norm = sdPayeeNorm($name);
    if ($norm === '') return null;
    foreach ($payees as $p) if ($p['norm'] === $norm) return $p;
    foreach ($payees as $p) {
        $pn = (string) $p['norm'];
        [$short, $raw, $long] = strlen($pn) <= strlen($norm) ? [$pn, (string) $p['name'], $norm] : [$norm, $name, $pn];
        if (mb_strlen(trim($raw)) >= SD_TRUNCATED_LEN && strlen($short) >= 12 && strncmp($long, $short, strlen($short)) === 0) return $p;
    }
    return null;
}

function _sdPayeeRows(PDO $pdo): array
{
    return $pdo->query("SELECT p.*, s.name AS supplier_name, s.code AS supplier_code, s.category AS supplier_category
        FROM supplier_payees p LEFT JOIN suppliers s ON s.id = p.supplier_id ORDER BY p.id")->fetchAll();
}

function _sdDisplayName(array $p): string
{
    foreach (['title', 'supplier_name', 'name'] as $k) if (trim((string) ($p[$k] ?? '')) !== '') return trim((string) $p[$k]);
    return '';
}

/** 同一家供应商可能有几个收款户名：对到系统里同一家的合在一起 */
function _sdKey(array $p): string
{
    return (int) ($p['supplier_id'] ?? 0) > 0 ? 's' . (int) $p['supplier_id'] : 'p' . (int) $p['id'];
}

/** 「什么都能找」的那家供应商 [id, 显示用的短名] */
function _sdAgent(PDO $pdo): array
{
    $st = $pdo->prepare("SELECT id, name FROM suppliers WHERE TRIM(category) = ? ORDER BY id LIMIT 1");
    $st->execute([SD_AGENT_CATEGORY]);
    $r = $st->fetch();
    if (!$r) return [0, ''];
    $n = (string) $r['name'];
    $i = mb_strrpos($n, '-');
    return [(int) $r['id'], trim($i !== false ? mb_substr($n, $i + 1) : $n)];
}

/** 系统供应商的品类有时是一长串，只取第一样当短品类 */
function _sdShortCategory(string $c): string
{
    $c = trim($c);
    if ($c === '' || $c === SD_AGENT_CATEGORY) return '';
    return mb_substr(trim(preg_split('/[,，、\/;；\s]+/u', $c)[0] ?? ''), 0, 12);
}

/* ==================== 付款 → 单 ==================== */

/** @return array{0: string, 1: string} 起止日期（含当天） */
function _sdRange(array $input): array
{
    $ok = fn ($s) => is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s);
    $from = $ok($input['from'] ?? null) ? $input['from'] : '2000-01-01';
    $to = $ok($input['to'] ?? null) ? $input['to'] : '2999-12-31';
    return $from <= $to ? [$from, $to] : [$to, $from];
}

/** 时间段内付给供应商的每一笔 */
function _sdPayments(PDO $pdo, string $from, string $to, int $branch, string $key = ''): array
{
    $where = "p.kind = 'supplier' AND date(m.paid_at) >= ? AND date(m.paid_at) <= ?";
    $args = [$from, $to];
    if ($branch) { $where .= ' AND m.branch_id = ?'; $args[] = $branch; }
    if ($key !== '') {
        $where .= $key[0] === 's' ? ' AND p.supplier_id = ?' : ' AND p.id = ? AND COALESCE(p.supplier_id, 0) = 0';
        $args[] = (int) substr($key, 1);
    }
    $st = $pdo->prepare("SELECT m.*, p.supplier_id, p.settle,
            q.inquiry_id, c.code AS customer_code, COALESCE(NULLIF(c.short_name, ''), c.name) AS customer_name
        FROM supplier_payments m
        JOIN supplier_payees p ON p.id = m.payee_id
        LEFT JOIN customer_quotes q ON q.id = m.quote_id
        LEFT JOIN customers c ON c.id = q.customer_id
        WHERE {$where} ORDER BY m.paid_at, m.id");
    $st->execute($args);
    return $st->fetchAll();
}

/**
 * 把付款合成「单」。返回 [供应商 key => [单, ...]]。
 * 每单：date 第一笔付款那天 / goods / amount / quote_no / source_no / inquiry_id / customer / factory / link / whole / pays
 * whole = false：月结的一笔付款，里面其实有很多张单，不能当「一单」去比大小
 * split = true：这一单是从一笔付款里拆出来的；rest = true：拆完以后剩下的差额
 */
function _sdDeals(PDO $pdo, array $pays): array
{
    // 一笔付款拆成几张单的（月结、两张单一起付）：里面写的是我们自己的报价单号，就带上客户和商机
    $nos = $mine = [];
    foreach ($pays as $m) foreach (json_decode((string) $m['parts'], true) ?: [] as $x) if (!empty($x['no'])) $nos[(string) $x['no']] = true;
    foreach (array_chunk(array_keys($nos), 300) as $c) {
        $st = $pdo->prepare("SELECT q.no, q.inquiry_id, COALESCE(NULLIF(c.short_name, ''), c.name) AS customer_name, c.code AS customer_code
            FROM customer_quotes q LEFT JOIN customers c ON c.id = q.customer_id WHERE q.no IN (" . implode(',', array_fill(0, count($c), '?')) . ')');
        $st->execute($c);
        foreach ($st->fetchAll() as $q) $mine[$q['no']] = $q;
    }
    // 没对上单、又正好顶到银行单笔上限的那天：当天付给这家的几笔是一单
    $capDay = [];
    foreach ($pays as $m) {
        if ((float) $m['amount'] === (float) SD_TRANSFER_CAP && trim((string) $m['quote_no']) === '' && trim((string) $m['deal_no']) === '') {
            $capDay[$m['payee_id'] . '|' . substr((string) $m['paid_at'], 0, 10)] = true;
        }
    }
    $g = [];
    foreach ($pays as $m) {
        $key = _sdKey(['supplier_id' => $m['supplier_id'], 'id' => $m['payee_id']]);
        $day = substr((string) $m['paid_at'], 0, 10);
        $amt = (float) $m['amount'];
        $blank = ['quote_no' => '', 'source_no' => '', 'inquiry_id' => null, 'customer' => '', 'factory' => false, 'link' => (string) $m['link_mode'], 'whole' => true];
        $parts = json_decode((string) $m['parts'], true);
        if (is_array($parts) && $parts) {
            // 一笔付了好几张单（月结多半这样）：拆成里面的每张单；加起来和付款不一样的差额单独列一行，总数不会错
            $sum = 0.0;
            foreach (array_values($parts) as $i => $x) {
                $a = (float) ($x['amount'] ?? 0);
                $sum += $a;
                $no = (string) ($x['no'] ?? '');
                $q = $mine[$no] ?? null;
                $g[$key]['m' . $m['id'] . '-' . $i] = ['date' => (string) (($x['date'] ?? '') ?: $day), 'goods' => (string) ($x['goods'] ?? ''), 'amount' => $a,
                    'pays' => [['id' => (int) $m['id'], 'date' => $day, 'amount' => $a, 'note' => (string) $m['note']]], 'split' => true]
                    + ($q ? ['quote_no' => $no, 'inquiry_id' => (int) $q['inquiry_id'], 'customer' => trim($q['customer_name'] . ' ' . $q['customer_code'])] : ['source_no' => $no]) + $blank;
            }
            $rest = $amt - $sum;
            if (abs($rest) >= 1) {
                $g[$key]['m' . $m['id'] . '-r'] = ['date' => $day, 'goods' => '这笔里没找到单的部分', 'amount' => $rest, 'whole' => false, 'rest' => true, 'split' => true,
                    'pays' => [['id' => (int) $m['id'], 'date' => $day, 'amount' => $rest, 'note' => (string) $m['note']]]] + $blank;
            }
            continue;
        }
        $no = trim((string) $m['quote_no']);
        $dn = trim((string) $m['deal_no']);
        $k = $no !== '' ? 'q' . $no : ($dn !== '' ? 'd' . $dn : (isset($capDay[$m['payee_id'] . '|' . $day]) ? 'c' . $m['payee_id'] . '|' . $day : 'm' . $m['id']));
        if (!isset($g[$key][$k])) {
            $g[$key][$k] = ['date' => $day, 'goods' => '', 'amount' => 0.0, 'quote_no' => $no,
                'inquiry_id' => $m['inquiry_id'] !== null ? (int) $m['inquiry_id'] : null,
                'customer' => $m['customer_name'] !== null ? trim($m['customer_name'] . ' ' . $m['customer_code']) : '',
                'whole' => $m['settle'] !== 'monthly' || $no !== '' || $dn !== '', 'pays' => []] + $blank;
        }
        $d = &$g[$key][$k];
        $d['amount'] += $amt;
        if ($d['goods'] === '' && trim((string) $m['goods']) !== '') $d['goods'] = trim((string) $m['goods']);
        if ($m['link_mode'] === 'guess') $d['link'] = 'guess';
        $d['pays'][] = ['id' => (int) $m['id'], 'date' => $day, 'amount' => $amt, 'note' => (string) $m['note']];
        unset($d);
    }
    return array_map('array_values', $g);
}

/** 客户直接付给工厂的单：没经过我们账户，按订单含税金额算这家的成交；一单几家的按货款比例分 */
function _sdFactoryDeals(PDO $pdo, string $from, string $to, array $user, string $key = ''): array
{
    if ($key !== '' && $key[0] !== 's') return [];
    $st = $pdo->prepare("SELECT o.id, o.quote_id, o.total_amount, o.deal_confirmed_at, q.no AS quote_no, q.inquiry_id, q.tax_rate, q.tax_included,
            c.code AS customer_code, COALESCE(NULLIF(c.short_name, ''), c.name) AS customer_name
        FROM orders o JOIN customer_quotes q ON q.id = o.quote_id LEFT JOIN customers c ON c.id = o.customer_id
        WHERE " . dealWonSql('o') . " AND q.payment_channel = 'factory' AND COALESCE(NULLIF(o.currency, ''), 'IDR') = 'IDR'
          AND date(o.deal_confirmed_at) >= ? AND date(o.deal_confirmed_at) <= ?" . branchCustSql('o.customer_id', $user) . "
        ORDER BY o.deal_confirmed_at");
    $st->execute([$from, $to]);
    $out = [];
    foreach ($st->fetchAll() as $o) {
        $bd = _quoteSupplierBreakdown($pdo, (int) $o['quote_id']);
        $all = array_sum(array_column($bd, 'sell_total'));
        if ($all <= 0) continue;
        $gross = _orderGrossOf((float) $o['total_amount'], $o['tax_rate'], $o['tax_included'], 'IDR');
        foreach ($bd as $s) {
            if (!$s['supplier_id']) continue;
            $k = 's' . $s['supplier_id'];
            if ($key !== '' && $k !== $key) continue;
            $items = $s['items'];
            usort($items, fn ($a, $b) => $b['line_sell'] <=> $a['line_sell']);
            $out[$k][] = ['date' => substr((string) $o['deal_confirmed_at'], 0, 10), 'goods' => _sdGoodsText($items),
                'amount' => round($gross * $s['sell_total'] / $all), 'quote_no' => (string) $o['quote_no'], 'source_no' => '', 'inquiry_id' => (int) $o['inquiry_id'],
                'customer' => trim($o['customer_name'] . ' ' . $o['customer_code']), 'factory' => true, 'link' => 'order', 'whole' => true, 'pays' => [],
                'supplier_name' => $s['supplier_name']];
        }
    }
    return $out;
}

/** 几行明细写成一句：头两样 + 「等 N 样」 */
function _sdGoodsText(array $items): string
{
    $names = [];
    foreach ($items as $it) {
        $n = trim((string) ($it['product_name'] ?? ''));
        if ($n !== '' && !in_array($n, $names, true)) $names[] = $n;
    }
    if (!$names) return '';
    return implode('、', array_slice($names, 0, 2)) . (count($names) > 2 ? ' 等 ' . count($names) . ' 样' : '');
}

/** 最大的一单：先在能当「一单」的里面找；只有月结的整笔付款时就用它（whole = false，页面写明是月结） */
function _sdBiggest(array $deals): ?array
{
    $cand = array_filter($deals, fn ($d) => $d['amount'] > 0 && empty($d['rest']));
    $whole = array_filter($cand, fn ($d) => $d['whole']);
    $pool = array_values($whole ?: $cand);
    usort($pool, fn ($a, $b) => $b['amount'] <=> $a['amount']);
    return $pool[0] ?? null;
}

/* ==================== 总表 / 一家的明细 ==================== */

function _sdOverview(PDO $pdo, string $from, string $to, array $user): array
{
    $byKey = [];
    foreach (_sdPayeeRows($pdo) as $p) if ($p['kind'] === 'supplier') $byKey[_sdKey($p)][] = $p;
    $pays = _sdPayments($pdo, $from, $to, branchScopeId($user));
    $deals = _sdDeals($pdo, $pays);
    $factory = _sdFactoryDeals($pdo, $from, $to, $user);
    $cnt = $back = [];
    foreach ($pays as $m) {
        $k = _sdKey(['supplier_id' => $m['supplier_id'], 'id' => $m['payee_id']]);
        if ((float) $m['amount'] > 0) $cnt[$k] = ($cnt[$k] ?? 0) + 1;
        else $back[$k] = ($back[$k] ?? 0) - (float) $m['amount'];
    }
    $supCat = $pdo->query("SELECT id, category FROM suppliers")->fetchAll(PDO::FETCH_KEY_PAIR);

    $rows = [];
    foreach (array_unique(array_merge(array_keys($deals), array_keys($factory))) as $k) {
        $ps = $byKey[$k] ?? [];
        $mine = $deals[$k] ?? [];
        $fac = $factory[$k] ?? [];
        $all = array_merge($mine, $fac);
        $paid = array_sum(array_column($mine, 'amount'));
        $facAmt = array_sum(array_column($fac, 'amount'));
        $pick = function (string $f) use ($ps) {
            foreach ($ps as $x) if (trim((string) $x[$f]) !== '') return trim((string) $x[$f]);
            return '';
        };
        $dates = array_column($fac, 'date');
        foreach ($mine as $d) foreach ($d['pays'] as $x) $dates[] = $x['date'];
        $cat = $pick('category');
        $goods = $pick('main_goods');
        $sid = $k[0] === 's' ? (int) substr($k, 1) : 0;
        $rows[] = [
            'key' => $k,
            'name' => $ps ? _sdDisplayName($ps[0]) : (string) $fac[0]['supplier_name'],
            'bank_names' => array_values(array_column($ps, 'name')),
            'category' => $cat !== '' ? $cat : _sdShortCategory((string) ($supCat[$sid] ?? '')),
            'main_goods' => $goods,
            'via_agent' => (bool) array_filter($ps, fn ($x) => (int) $x['via_agent'] === 1),
            // 认不出：没对到系统供应商，也没写买什么
            'unknown' => $ps && !$sid && $cat === '' && $goods === '',
            'amount' => $paid + $facAmt,
            'factory_amount' => $facAmt,
            'refund' => $back[$k] ?? 0,
            'pay_count' => $cnt[$k] ?? 0,
            'deal_count' => count(array_filter($all, fn ($d) => $d['amount'] > 0)),
            'biggest' => _sdBiggest($all),
            'last_date' => $dates ? max($dates) : '',
            'rebate' => $pick('rebate'),
        ];
    }
    usort($rows, fn ($a, $b) => $b['amount'] <=> $a['amount']);
    $total = array_sum(array_column($rows, 'amount'));
    foreach ($rows as &$r) $r['share'] = $total > 0 ? $r['amount'] / $total : 0;
    unset($r);
    return ['rows' => $rows, 'total' => $total, 'factory_total' => array_sum(array_column($rows, 'factory_amount')), 'refund_total' => array_sum(array_column($rows, 'refund'))];
}

/** 流水导到哪天了 [最早, 最晚]；还没导过 = 空 */
function _sdCoverage(PDO $pdo): array
{
    $r = $pdo->query("SELECT MIN(NULLIF(date_from, '')) AS a, MAX(NULLIF(date_to, '')) AS b FROM supplier_deal_batches")->fetch() ?: [];
    return [(string) ($r['a'] ?? ''), (string) ($r['b'] ?? '')];
}

/** 总表：一家一行 */
function handle_supplierDeals(PDO $pdo, array $input, array $user): void
{
    _sdGuard($pdo, $user);
    [$from, $to] = _sdRange($input);
    [$a, $b] = _sdCoverage($pdo);
    jsonOk(_sdOverview($pdo, $from, $to, $user) + [
        'data_from' => $a,
        'data_to' => $b,
        'agent_label' => _sdAgent($pdo)[1],
        'can_edit' => ($user['role'] ?? '') === 'admin',
    ]);
}

/** 点进一家：每月金额、每一单、买过的货 */
function handle_supplierDealDetail(PDO $pdo, array $input, array $user): void
{
    _sdGuard($pdo, $user);
    [$from, $to] = _sdRange($input);
    jsonOk(_sdDetail($pdo, (string) ($input['key'] ?? ''), $from, $to, $user) + ['can_edit' => ($user['role'] ?? '') === 'admin']);
}

function _sdDetail(PDO $pdo, string $key, string $from, string $to, array $user): array
{
    if (!preg_match('/^[sp]\d{1,9}$/', $key)) jsonError('没说是哪家供应商');
    $payees = array_values(array_filter(_sdPayeeRows($pdo), fn ($p) => $p['kind'] === 'supplier' && _sdKey($p) === $key));
    $sup = null;
    if ($key[0] === 's') {
        $st = $pdo->prepare("SELECT id, code, name, category FROM suppliers WHERE id = ?");
        $st->execute([(int) substr($key, 1)]);
        $sup = $st->fetch() ?: null;
    }
    if (!$payees && !$sup) jsonError('没有这家供应商', 404);
    $deals = array_merge(
        _sdDeals($pdo, _sdPayments($pdo, $from, $to, branchScopeId($user), $key))[$key] ?? [],
        _sdFactoryDeals($pdo, $from, $to, $user, $key)[$key] ?? []
    );
    // 每月按钱付出去的那天算（不是按单的日期），和银行对得上
    $monthly = [];
    foreach ($deals as $x) {
        foreach ($x['pays'] ?: [['date' => $x['date'], 'amount' => $x['amount']]] as $y) {
            $m = substr($y['date'], 0, 7);
            $monthly[$m] = ($monthly[$m] ?? 0) + $y['amount'];
        }
    }
    ksort($monthly);
    usort($deals, fn ($a, $b) => [$b['date'], $b['amount']] <=> [$a['date'], $a['amount']]);
    return [
        'key' => $key,
        'name' => $payees ? _sdDisplayName($payees[0]) : (string) $sup['name'],
        'supplier' => $sup,
        'payees' => $payees,
        'total' => array_sum(array_column($deals, 'amount')),
        'monthly' => array_map(fn ($m, $a) => ['month' => $m, 'amount' => $a], array_keys($monthly), array_values($monthly)),
        'deals' => $deals,
        'goods' => _sdGoodsSummary(_sdLines($pdo, $user, $key)),
    ];
}

/* ==================== 买过的货、历史价 ==================== */

/**
 * 买过的每一行货（不含税单价）。两个来源合起来：
 *  - supplier_purchase_lines：按付款推出来的老单、供应商商城订单、自动对上的单（这里的供应商是真正收钱的那家）
 *  - 系统里开过单、录了真实成本的报价明细
 * 同一张报价单的同一样货两边都有时，用前者。
 * @param string[] $words 品名 / 规格里要同时含有的词；空 = 不限
 */
function _sdLines(PDO $pdo, array $user, string $key = '', array $words = []): array
{
    $payees = [];
    foreach (_sdPayeeRows($pdo) as $p) if ($p['kind'] === 'supplier') $payees[(int) $p['id']] = $p;
    $bySup = [];
    foreach ($payees as $p) if ((int) $p['supplier_id']) $bySup[(int) $p['supplier_id']] ??= $p;
    // 有自己商城订单的供应商：那段时间以商城的为准，系统里的同一批货不再列一遍
    $mallUntil = [];
    foreach ($pdo->query("SELECT payee_id, MAX(bought_at) AS d FROM supplier_purchase_lines WHERE source = 'mall' GROUP BY payee_id")->fetchAll() as $r) {
        if (isset($payees[(int) $r['payee_id']])) $mallUntil[_sdKey($payees[(int) $r['payee_id']])] = (string) $r['d'];
    }
    $like = fn (string $w) => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $w) . '%';
    $norm = fn ($n) => mb_strtolower(preg_replace('/\s+/u', '', (string) $n) ?? '');
    $match = function (string $col, array &$args) use ($words, $like) {
        $sql = '';
        foreach ($words as $w) { $sql .= " AND {$col} LIKE ? ESCAPE '\\'"; $args[] = $like($w); }
        return $sql;
    };
    $who = fn (array $r) => trim(($r['customer_name'] ?? '') . ' ' . ($r['customer_code'] ?? ''));

    $out = $covered = $args = [];
    $sql = $match("(l.product_name || ' ' || l.spec)", $args);
    $st = $pdo->prepare("SELECT l.*, q.no AS quote_no, q.inquiry_id, COALESCE(NULLIF(c.short_name, ''), c.name) AS customer_name, c.code AS customer_code, c.branch_id
        FROM supplier_purchase_lines l LEFT JOIN customer_quotes q ON q.id = l.quote_id LEFT JOIN customers c ON c.id = q.customer_id WHERE 1=1{$sql}");
    $st->execute($args);
    $branch = branchScopeId($user);
    foreach ($st->fetchAll() as $r) {
        $p = $payees[(int) $r['payee_id']] ?? null;
        if (!$p) continue;
        if ($r['quote_id']) $covered[$r['quote_id'] . '|' . $norm($r['product_name']) . '|' . (float) $r['qty']] = true;
        if ($branch && ((int) ($r['branch_id'] ?? 0) ?: BRANCH_HQ) !== $branch) continue;
        $out[] = ['date' => (string) $r['bought_at'], 'product_name' => (string) $r['product_name'], 'spec' => (string) $r['spec'], 'unit' => (string) $r['unit'],
            'qty' => (float) $r['qty'], 'unit_price' => (float) $r['unit_price'], 'key' => _sdKey($p), 'supplier' => _sdDisplayName($p),
            'quote_no' => (string) ($r['quote_no'] ?? ''), 'source_no' => (string) $r['source_no'], 'inquiry_id' => $r['inquiry_id'] !== null ? (int) $r['inquiry_id'] : null, 'customer' => $who($r)];
    }

    $args = [];
    $sql = $match("(ci.product_name || ' ' || COALESCE(ci.spec, ''))", $args);
    $st = $pdo->prepare("SELECT ci.product_name, ci.spec, ci.unit, ci.qty, ci.cost_price, ci.sell_price, ci.source_supplier_quote_item_id, ci.quote_id,
            q.no AS quote_no, q.inquiry_id, q.markup_strategy, sq.supplier_id, s.name AS supplier_name,
            COALESCE(o.deal_confirmed_at, o.created_at) AS at, COALESCE(NULLIF(c.short_name, ''), c.name) AS customer_name, c.code AS customer_code
        FROM customer_quote_items ci
        JOIN customer_quotes q ON q.id = ci.quote_id
        JOIN orders o ON o.quote_id = q.id
        LEFT JOIN customers c ON c.id = o.customer_id
        LEFT JOIN supplier_quote_items si ON si.id = ci.source_supplier_quote_item_id
        LEFT JOIN supplier_quotes sq ON sq.id = si.quote_id
        LEFT JOIN suppliers s ON s.id = sq.supplier_id
        WHERE COALESCE(NULLIF(q.currency, ''), 'IDR') = 'IDR' AND o.status != 'cancelled' AND ci.cost_price > 0" . branchCustSql('o.customer_id', $user) . $sql);
    $st->execute($args);
    foreach ($st->fetchAll() as $r) {
        if (!costingHasCost($r, costingQuoteType($r['markup_strategy']))) continue;
        $sid = (int) ($r['supplier_id'] ?? 0);
        // 成本 = 售价：多半是没录真实成本，不能当进货价。真的按卖价拿货的（返点供应商），付款对得上时已经记进 supplier_purchase_lines 了
        if (abs((float) $r['cost_price'] - (float) $r['sell_price']) < 0.005) continue;
        if ($sid && substr((string) $r['at'], 0, 10) <= ($mallUntil['s' . $sid] ?? '')) continue;
        if (isset($covered[$r['quote_id'] . '|' . $norm($r['product_name']) . '|' . (float) $r['qty']])) continue;
        $out[] = ['date' => substr((string) $r['at'], 0, 10), 'product_name' => (string) $r['product_name'], 'spec' => (string) $r['spec'], 'unit' => (string) $r['unit'],
            'qty' => (float) $r['qty'], 'unit_price' => (float) $r['cost_price'], 'key' => $sid ? 's' . $sid : '',
            'supplier' => $sid ? (isset($bySup[$sid]) ? _sdDisplayName($bySup[$sid]) : (string) $r['supplier_name']) : '没写供应商',
            'quote_no' => (string) $r['quote_no'], 'source_no' => '', 'inquiry_id' => (int) $r['inquiry_id'], 'customer' => $who($r)];
    }
    if ($key !== '') $out = array_values(array_filter($out, fn ($x) => $x['key'] === $key));
    usort($out, fn ($a, $b) => [$b['date'], $a['product_name']] <=> [$a['date'], $b['product_name']]);
    return $out;
}

/** 同一样货（品名 + 规格 + 单位）合成一行：买过几次、第一次和最近一次的价、最低价 */
function _sdGoodsSummary(array $lines): array
{
    $norm = fn ($n) => mb_strtolower(preg_replace('/\s+/u', '', (string) $n) ?? '');
    $g = [];
    foreach (array_reverse($lines) as $l) {   // 旧的在前
        $k = $norm($l['product_name']) . '|' . $norm($l['spec']) . '|' . $norm($l['unit']);
        $g[$k] ??= ['product_name' => $l['product_name'], 'spec' => $l['spec'], 'unit' => $l['unit'], 'times' => 0, 'qty' => 0.0, 'amount' => 0.0,
            'first_date' => $l['date'], 'first_price' => $l['unit_price'], 'min_price' => $l['unit_price']];
        $g[$k]['times']++;
        $g[$k]['qty'] += $l['qty'];
        $g[$k]['amount'] += $l['qty'] * $l['unit_price'];
        $g[$k]['last_date'] = $l['date'];
        $g[$k]['last_price'] = $l['unit_price'];
        $g[$k]['min_price'] = min($g[$k]['min_price'], $l['unit_price']);
    }
    $g = array_values($g);
    usort($g, fn ($a, $b) => $b['amount'] <=> $a['amount']);
    return $g;
}

/** 查历史价：输货名（几个词用空格隔开，都要有） */
function handle_supplierPriceHistory(PDO $pdo, array $input, array $user): void
{
    _sdGuard($pdo, $user);
    $words = array_slice(array_values(array_filter(preg_split('/\s+/u', trim((string) ($input['q'] ?? ''))) ?: [], fn ($w) => $w !== '')), 0, 6);
    if (!$words) jsonError('输入货名再查');
    $lines = _sdLines($pdo, $user, '', $words);
    jsonOk(['total' => count($lines), 'lines' => array_slice($lines, 0, 500)]);
}

/* ==================== 收款公司对照 ==================== */

function handle_listSupplierPayees(PDO $pdo, array $input, array $user): void
{
    _sdGuard($pdo, $user);
    $sum = [];
    foreach ($pdo->query("SELECT payee_id, COUNT(*) AS n, SUM(amount) AS a, MAX(date(paid_at)) AS d FROM supplier_payments GROUP BY payee_id")->fetchAll() as $r) $sum[(int) $r['payee_id']] = $r;
    $items = array_map(function ($p) use ($sum) {
        $s = $sum[(int) $p['id']] ?? [];
        return $p + ['pay_count' => (int) ($s['n'] ?? 0), 'amount' => (float) ($s['a'] ?? 0), 'last_date' => (string) ($s['d'] ?? '')];
    }, _sdPayeeRows($pdo));
    $batches = $pdo->query("SELECT b.*, u.name AS by_name, (SELECT COUNT(*) FROM supplier_payments m WHERE m.batch_no = b.batch_no) AS left_rows
        FROM supplier_deal_batches b LEFT JOIN users u ON u.id = b.created_by ORDER BY b.id DESC LIMIT 20")->fetchAll();
    jsonOk(['items' => $items, 'kinds' => SD_KINDS, 'batches' => $batches]);
}

/** 导入前问一遍：这些户名以前认过没有；流水以前导到哪天 */
function handle_matchSupplierPayees(PDO $pdo, array $input, array $user): void
{
    _sdGuard($pdo, $user, true);
    $names = array_slice(array_values(array_filter((array) ($input['names'] ?? []), 'is_string')), 0, 3000);
    $payees = _sdPayeeRows($pdo);
    $out = [];
    foreach ($names as $n) {
        $p = _sdFindPayee($payees, $n);
        if ($p) $out[$n] = ['id' => (int) $p['id'], 'kind' => $p['kind'], 'name' => _sdDisplayName($p), 'category' => (string) $p['category']];
    }
    $ranges = $pdo->query("SELECT date_from, date_to FROM supplier_deal_batches WHERE date_from != '' AND date_to != '' ORDER BY date_from")->fetchAll();
    jsonOk(['matched' => (object) $out, 'kinds' => SD_KINDS, 'ranges' => $ranges]);
}

const SD_PAYEE_TEXT = ['title' => 60, 'category' => 20, 'main_goods' => 120, 'settle' => 20, 'rebate' => 120, 'terms' => 200, 'remark' => 300];

/** 写一家收款公司：有就改（只改传了的字段），没有就建。返回 id */
function _sdUpsertPayee(PDO $pdo, array $d, int $uid, ?array $exist = null): int
{
    $name = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($d['name'] ?? '')) ?? ''), 0, 120);
    $norm = sdPayeeNorm($name);
    if (!$exist && $norm === '') return 0;
    $set = [];
    if (isset($d['kind'])) {
        if (!isset(SD_KINDS[$d['kind']])) throw new InvalidArgumentException('类型不对：' . $d['kind']);
        $set['kind'] = $d['kind'];
    }
    foreach (SD_PAYEE_TEXT as $f => $max) if (isset($d[$f])) $set[$f] = mb_substr(trim((string) $d[$f]), 0, $max);
    if (isset($set['settle']) && !in_array($set['settle'], ['', 'monthly'], true)) $set['settle'] = '';
    if (isset($d['via_agent'])) $set['via_agent'] = (int) (bool) $d['via_agent'];
    if (!empty($d['supplier_code'])) {
        $st = $pdo->prepare("SELECT id FROM suppliers WHERE code = ?");
        $st->execute([(string) $d['supplier_code']]);
        $sid = (int) $st->fetchColumn();
        if (!$sid) throw new InvalidArgumentException('系统里没有编号 ' . $d['supplier_code'] . ' 的供应商');
        $set['supplier_id'] = $sid;
    } elseif (array_key_exists('supplier_id', $d)) {
        $sid = (int) $d['supplier_id'];
        if ($sid) {
            $st = $pdo->prepare("SELECT id FROM suppliers WHERE id = ?");
            $st->execute([$sid]);
            if (!$st->fetchColumn()) throw new InvalidArgumentException('系统里没有这家供应商');
        }
        $set['supplier_id'] = $sid ?: null;
    }
    if ($exist) {
        if ($set) {
            $sql = implode(', ', array_map(fn ($k) => "{$k} = ?", array_keys($set)));
            $pdo->prepare("UPDATE supplier_payees SET {$sql}, updated_at = datetime('now','localtime') WHERE id = ?")->execute([...array_values($set), (int) $exist['id']]);
        }
        return (int) $exist['id'];
    }
    $set = ['name' => $name, 'norm' => $norm, 'created_by' => $uid] + $set;
    $cols = array_keys($set);
    $pdo->prepare('INSERT INTO supplier_payees (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute(array_values($set));
    return (int) $pdo->lastInsertId();
}

/** 不算供应商了：它的付款不该留在系统里（可能是工资、退客户的钱）。要加回来，改回「供应商」再导一次流水就行 */
function _sdDropPayments(PDO $pdo, int $payeeId): int
{
    $pdo->prepare("DELETE FROM supplier_purchase_lines WHERE payee_id = ?")->execute([$payeeId]);
    $d = $pdo->prepare("DELETE FROM supplier_payments WHERE payee_id = ?");
    $d->execute([$payeeId]);
    return $d->rowCount();
}

function handle_saveSupplierPayee(PDO $pdo, array $input, array $user): void
{
    _sdGuard($pdo, $user, true);
    $id = (int) ($input['id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM supplier_payees WHERE id = ?");
    $st->execute([$id]);
    $p = $st->fetch();
    if (!$p) jsonError('没有这家收款公司', 404);
    $now = isset($input['kind']) ? (string) $input['kind'] : (string) $p['kind'];
    $gone = 0;
    $pdo->beginTransaction();
    try {
        _sdUpsertPayee($pdo, array_intersect_key($input, SD_PAYEE_TEXT + ['kind' => 1, 'via_agent' => 1, 'supplier_id' => 1]), (int) $user['id'], $p);
        if ($now !== 'supplier') $gone = _sdDropPayments($pdo, $id);
        $pdo->commit();
    } catch (InvalidArgumentException $e) {
        $pdo->rollBack();
        jsonError($e->getMessage());
    }
    opLog($pdo, 'supplier_deal', $id, 'payee', ($p['kind'] !== $now ? "类型 {$p['kind']} → {$now}" : '改资料') . ($gone ? "，去掉 {$gone} 笔付款" : ''), (int) $user['id']);
    jsonOk(['removed' => $gone]);
}

/* ==================== 导入流水 ==================== */

/**
 * 导入。payees：这次要新建 / 更新的收款公司；rows：供应商的付款（负数 = 退回来的）；lines：买过的货（可选）；
 * file_from / file_to：这份流水是哪天到哪天的。
 * 同一笔再导一次会跳过；如果这次带了「对上哪张单」，而那笔不是手工改过的，就补上。
 */
function handle_importSupplierPayments(PDO $pdo, array $input, array $user): void
{
    _sdGuard($pdo, $user, true);
    $rows = (array) ($input['rows'] ?? []);
    $inPayees = (array) ($input['payees'] ?? []);
    $inLines = (array) ($input['lines'] ?? []);
    if (!$rows && !$inPayees && !$inLines) jsonError('没有要导入的内容');
    if (count($rows) > 6000 || count($inPayees) > 3000 || count($inLines) > 6000) jsonError('一次导得太多，请分几次');
    $uid = (int) $user['id'];
    $batch = date('YmdHis') . '-' . $uid . '-' . bin2hex(random_bytes(2));
    $res = ['batch_no' => $batch, 'inserted' => 0, 'refunds' => 0, 'duplicated' => 0, 'updated' => 0, 'skipped' => 0, 'bad' => 0, 'payees_new' => 0, 'lines' => 0, 'removed' => 0, 'auto_linked' => 0];
    $newIds = [];
    $pdo->beginTransaction();
    try {
        $payees = _sdPayeeRows($pdo);
        foreach ($inPayees as $d) {
            if (!is_array($d)) continue;
            $ex = _sdFindPayee($payees, (string) ($d['name'] ?? ''));
            $id = _sdUpsertPayee($pdo, $d, $uid, $ex);
            if (!$id) continue;
            if ($ex && isset($d['kind']) && $d['kind'] !== 'supplier') $res['removed'] += _sdDropPayments($pdo, $id);
            if (!$ex) $res['payees_new']++;
            $payees = _sdPayeeRows($pdo);
        }
        $found = [];
        $payee = function (string $name) use (&$found, $payees) {
            return array_key_exists($name, $found) ? $found[$name] : ($found[$name] = _sdFindPayee($payees, $name));
        };
        $findQuote = $pdo->prepare("SELECT q.id, q.no, c.branch_id FROM customer_quotes q LEFT JOIN customers c ON c.id = q.customer_id WHERE q.no = ?");
        $quote = function ($no) use ($findQuote) {
            $no = trim((string) $no);
            if ($no === '') return null;
            $findQuote->execute([$no]);
            $q = $findQuote->fetch();
            if (!$q) throw new InvalidArgumentException("系统里没有报价单 {$no}");
            return $q;
        };
        $has = $pdo->prepare("SELECT id, link_mode FROM supplier_payments WHERE row_key = ?");
        $ins = $pdo->prepare("INSERT INTO supplier_payments (payee_id, paid_at, amount, row_key, quote_id, quote_no, deal_no, goods, parts, link_mode, note, branch_id, batch_no, created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $upd = $pdo->prepare("UPDATE supplier_payments SET quote_id = ?, quote_no = ?, deal_no = ?, goods = ?, parts = ?, link_mode = ?, note = ?, branch_id = ? WHERE id = ?");
        $seen = [];
        foreach ($rows as $r) {
            $amt = is_array($r) && is_numeric($r['amount'] ?? null) ? round((float) $r['amount'], 2) : 0.0;
            $at = is_array($r) ? trim((string) ($r['at'] ?? '')) : '';
            if (!$amt || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) || !strtotime($at)) { $res['bad']++; continue; }
            $p = $payee((string) ($r['name'] ?? ''));
            if (!$p || $p['kind'] !== 'supplier') { $res['skipped']++; continue; }
            $base = $p['norm'] . '|' . $at . '|' . number_format($amt, 2, '.', '');
            $seen[$base] = ($seen[$base] ?? 0) + 1;   // 同一秒付两笔一样的：第几笔也算进去
            $rk = sha1($base . ($seen[$base] > 1 ? '#' . $seen[$base] : ''));
            $q = $quote($r['quote_no'] ?? '');
            $parts = '';
            if (!empty($r['parts']) && is_array($r['parts'])) {
                $parts = json_encode(array_map(fn ($x) => ['date' => substr((string) ($x['date'] ?? ''), 0, 10), 'no' => mb_substr((string) ($x['no'] ?? ''), 0, 40),
                    'goods' => mb_substr((string) ($x['goods'] ?? ''), 0, 120), 'amount' => round((float) ($x['amount'] ?? 0), 2)], array_values($r['parts'])), JSON_UNESCAPED_UNICODE);
            }
            $goods = mb_substr(trim((string) ($r['goods'] ?? '')), 0, 160);
            $deal = mb_substr(trim((string) ($r['deal_no'] ?? '')), 0, 40);
            $note = mb_substr(trim((string) ($r['note'] ?? '')), 0, 200);
            $link = $q || $goods !== '' || $deal !== '' || $parts !== '' ? (!empty($r['guess']) ? 'guess' : 'import') : '';
            $br = (int) ($q['branch_id'] ?? 0) ?: BRANCH_HQ;
            $has->execute([$rk]);
            $old = $has->fetch();
            if ($old) {
                $res['duplicated']++;
                if ($link !== '' && $old['link_mode'] !== 'manual') {
                    $upd->execute([$q['id'] ?? null, $q['no'] ?? '', $deal, $goods, $parts, $link, $note, $br, (int) $old['id']]);
                    $res['updated']++;
                }
                continue;
            }
            $ins->execute([(int) $p['id'], $at, $amt, $rk, $q['id'] ?? null, $q['no'] ?? '', $deal, $goods, $parts, $link, $note, $br, $batch, $uid]);
            $res['inserted']++;
            if ($amt < 0) $res['refunds']++;
            elseif ($link === '') $newIds[] = (int) $pdo->lastInsertId();
        }
        foreach ($inLines as $l) {
            if (!is_array($l)) continue;
            $p = $payee((string) ($l['name'] ?? ''));
            if (!$p || $p['kind'] !== 'supplier') continue;
            $q = $quote($l['quote_no'] ?? '');
            if (_sdAddLine($pdo, (int) $p['id'], $l, $q ? (int) $q['id'] : null, null, mb_substr((string) ($l['source'] ?? 'import'), 0, 20), $batch)) $res['lines']++;
        }
        $day = fn ($s) => is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? $s : '';
        $pdo->prepare("INSERT INTO supplier_deal_batches (batch_no, date_from, date_to, inserted, duplicated, created_by) VALUES (?,?,?,?,?,?)")
            ->execute([$batch, $day($input['file_from'] ?? ''), $day($input['file_to'] ?? ''), $res['inserted'], $res['duplicated'], $uid]);
        $res['auto_linked'] = _sdAutoLink($pdo, $newIds, $batch);
        $pdo->commit();
    } catch (InvalidArgumentException $e) {
        $pdo->rollBack();
        jsonError('导入失败，一笔都没有写入：' . $e->getMessage());
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonError('导入失败，一笔都没有写入：' . $e->getMessage(), 500);
    }
    opLog($pdo, 'supplier_deal', null, 'import', "新增 {$res['inserted']} 笔（退回 {$res['refunds']} 笔），重复 {$res['duplicated']} 笔，自动对上单 {$res['auto_linked']} 笔", $uid);
    jsonOk($res);
}

function _sdAddLine(PDO $pdo, int $payeeId, array $l, ?int $quoteId, ?int $paymentId, string $source, string $batch): bool
{
    $name = mb_substr(trim((string) ($l['product_name'] ?? '')), 0, 200);
    $price = is_numeric($l['unit_price'] ?? null) ? round((float) $l['unit_price'], 4) : 0.0;
    $qty = is_numeric($l['qty'] ?? null) ? (float) $l['qty'] : 0.0;
    $date = substr((string) ($l['date'] ?? ''), 0, 10);
    if ($name === '' || $price <= 0 || $qty <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
    $spec = mb_substr(trim((string) ($l['spec'] ?? '')), 0, 200);
    $no = mb_substr(trim((string) ($l['source_no'] ?? '')), 0, 60);
    $key = sha1(implode('|', [$payeeId, $date, $no !== '' ? $no : ('q' . (int) $quoteId), $name, $spec, $qty, $price]));
    $st = $pdo->prepare("INSERT OR IGNORE INTO supplier_purchase_lines (payee_id, payment_id, quote_id, bought_at, product_name, spec, unit, qty, unit_price, source, source_no, line_key, batch_no)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $st->execute([$payeeId, $paymentId, $quoteId, $date, $name, $spec, mb_substr(trim((string) ($l['unit'] ?? '')), 0, 20), $qty, $price, $source, $no, $key, $batch]);
    return $st->rowCount() > 0;
}

/**
 * 自动对单：付款 = 系统里录的真实成本 ×(1 + 税率)，或正好等于成本（有的供应商不收税），误差 5 盾以内才算。
 * 比两种：单独一行；同一张报价单里同一家供应商的合计。只有唯一一张单对得上才自动填，对上几张的留给人看。
 * 小金额的整数很容易凑巧相等，所以还要看供应商：付款公司对到系统里 A 家，就只看 A 家的行，和记在「什么都能找」那家 / 没写供应商的行；
 * 没对到系统供应商的，只看后面这两种。已经有付款对上的货不再对第二笔（多付了一次、或者凑巧一样，都要人来看）。
 * 钱付出去的时候商机都还没建，不是这一单。30 万、125 万这种很整的数跟谁都容易凑巧，只有那一行写明是这家供应商的才认。
 */
function _sdAutoLink(PDO $pdo, array $ids, string $batch = ''): int
{
    if (!$ids) return 0;
    [$agentId] = _sdAgent($pdo);
    $lineKey = fn ($qid, $name, $qty) => (int) $qid . '|' . mb_strtolower(preg_replace('/\s+/u', '', (string) $name) ?? '') . '|' . (float) $qty;
    $taken = [];
    foreach ($pdo->query("SELECT quote_id, product_name, qty FROM supplier_purchase_lines WHERE quote_id IS NOT NULL")->fetchAll() as $l) $taken[$lineKey($l['quote_id'], $l['product_name'], $l['qty'])] = true;
    $paid = [];
    foreach ($pdo->query("SELECT payee_id, quote_id, amount FROM supplier_payments WHERE quote_id IS NOT NULL")->fetchAll() as $m) $paid[$m['payee_id'] . '|' . $m['quote_id'] . '|' . (float) $m['amount']] = true;
    $n = 0;
    foreach (array_chunk($ids, 300) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $pdo->prepare("SELECT m.*, p.supplier_id FROM supplier_payments m JOIN supplier_payees p ON p.id = m.payee_id WHERE m.id IN ({$in}) AND m.amount > 0 AND m.quote_no = '' AND m.link_mode = ''");
        $st->execute($chunk);
        $pays = $st->fetchAll();
        if (!$pays) continue;
        $dates = array_map(fn ($m) => substr((string) $m['paid_at'], 0, 10), $pays);
        $st = $pdo->prepare("SELECT ci.quote_id, ci.product_name, ci.spec, ci.unit, ci.qty, ci.cost_price, ci.sell_price, q.no AS quote_no, q.tax_rate, c.branch_id,
                COALESCE(o.deal_confirmed_at, o.created_at) AS at, COALESCE(i.created_at, q.created_at) AS asked_at, sq.supplier_id
            FROM customer_quote_items ci JOIN customer_quotes q ON q.id = ci.quote_id JOIN orders o ON o.quote_id = q.id LEFT JOIN customers c ON c.id = o.customer_id
            LEFT JOIN inquiries i ON i.id = q.inquiry_id
            LEFT JOIN supplier_quote_items si ON si.id = ci.source_supplier_quote_item_id LEFT JOIN supplier_quotes sq ON sq.id = si.quote_id
            WHERE COALESCE(NULLIF(q.currency, ''), 'IDR') = 'IDR' AND o.status != 'cancelled' AND ci.cost_price > 0
              AND date(COALESCE(o.deal_confirmed_at, o.created_at)) BETWEEN ? AND ?");
        $st->execute([date('Y-m-d', strtotime(min($dates) . ' -20 days')), date('Y-m-d', strtotime(max($dates) . ' +12 days'))]);
        $cand = $grp = [];
        foreach ($st->fetchAll() as $l) {
            $one = ['sid' => (int) ($l['supplier_id'] ?? 0), 'quote_id' => (int) $l['quote_id'], 'quote_no' => (string) $l['quote_no'], 'branch' => (int) ($l['branch_id'] ?? 0) ?: BRANCH_HQ,
                'at' => substr((string) $l['at'], 0, 10), 'asked' => strtotime(substr((string) $l['asked_at'], 0, 10) . ' -2 days'), 'cost' => (float) $l['cost_price'] * (float) $l['qty'], 'rate' => (float) $l['tax_rate'] > 0 ? (float) $l['tax_rate'] : 0.11, 'lines' => [$l],
                'real' => abs((float) $l['cost_price'] - (float) $l['sell_price']) > 0.005];
            $cand[] = $one;
            $k = $one['quote_id'] . '|' . $one['sid'];
            if (!isset($grp[$k])) { $grp[$k] = $one; continue; }
            $grp[$k]['cost'] += $one['cost'];
            $grp[$k]['lines'][] = $l;
            $grp[$k]['real'] = $grp[$k]['real'] && $one['real'];
        }
        foreach ($grp as $g) if (count($g['lines']) > 1) $cand[] = $g;
        foreach ($pays as $m) {
            $a = (float) $m['amount'];
            $day = strtotime(substr((string) $m['paid_at'], 0, 10));
            $mine = (int) ($m['supplier_id'] ?? 0);
            $round = strlen(rtrim((string) (int) round($a), '0')) <= 3;
            $hit = [];
            foreach ($cand as $x) {
                if ($x['sid'] !== 0 && $x['sid'] !== $agentId && $x['sid'] !== $mine) continue;
                $named = $mine && $x['sid'] === $mine;
                if (!$named && (!$x['real'] || $round)) continue;   // 成本 = 售价、金额太整：要写明就是这家的，付款又一盾不差，才信
                if ($day < $x['asked']) continue;
                $dd = round(($day - strtotime($x['at'])) / 86400);   // 付款比成交晚几天
                if ($dd < -12 || $dd > 20) continue;
                if (abs($x['cost'] * (1 + $x['rate']) - $a) > 5 && abs($x['cost'] - $a) > 5) continue;
                if (isset($paid[$m['payee_id'] . '|' . $x['quote_id'] . '|' . $a])) continue;
                foreach ($x['lines'] as $l) if (isset($taken[$lineKey($x['quote_id'], $l['product_name'], $l['qty'])])) continue 2;
                if (!isset($hit[$x['quote_id']]) || count($x['lines']) < count($hit[$x['quote_id']]['lines'])) $hit[$x['quote_id']] = $x;
            }
            if (count($hit) !== 1) continue;
            $x = array_values($hit)[0];
            $pdo->prepare("UPDATE supplier_payments SET quote_id = ?, quote_no = ?, goods = ?, link_mode = 'auto', branch_id = ? WHERE id = ?")
                ->execute([$x['quote_id'], $x['quote_no'], _sdGoodsText($x['lines']), $x['branch'], (int) $m['id']]);
            foreach ($x['lines'] as $l) {
                $taken[$lineKey($x['quote_id'], $l['product_name'], $l['qty'])] = true;
                _sdAddLine($pdo, (int) $m['payee_id'], ['product_name' => $l['product_name'], 'spec' => $l['spec'], 'unit' => $l['unit'], 'qty' => $l['qty'],
                    'unit_price' => $l['cost_price'], 'date' => $x['at']], $x['quote_id'], (int) $m['id'], 'auto', $batch);
            }
            $n++;
        }
    }
    return $n;
}

/** 手工改一笔付款：对到哪张报价单、买的什么、备注、和哪几笔算一单 */
function handle_saveSupplierPayment(PDO $pdo, array $input, array $user): void
{
    _sdGuard($pdo, $user, true);
    $id = (int) ($input['id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM supplier_payments WHERE id = ?");
    $st->execute([$id]);
    $m = $st->fetch();
    if (!$m) jsonError('没有这笔付款', 404);
    $no = array_key_exists('quote_no', $input) ? strtoupper(trim((string) $input['quote_no'])) : (string) $m['quote_no'];
    $qid = null;
    $branch = BRANCH_HQ;
    if ($no !== '') {
        $q = $pdo->prepare("SELECT q.id, c.branch_id FROM customer_quotes q LEFT JOIN customers c ON c.id = q.customer_id WHERE q.no = ?");
        $q->execute([$no]);
        $r = $q->fetch();
        if (!$r) jsonError("系统里没有报价单 {$no}");
        $qid = (int) $r['id'];
        $branch = (int) $r['branch_id'] ?: BRANCH_HQ;
    }
    $txt = fn (string $k, int $max) => array_key_exists($k, $input) ? mb_substr(trim((string) $input[$k]), 0, $max) : (string) $m[$k];
    $pdo->prepare("UPDATE supplier_payments SET quote_id = ?, quote_no = ?, goods = ?, note = ?, deal_no = ?, branch_id = ?, link_mode = 'manual' WHERE id = ?")
        ->execute([$qid, $no, $txt('goods', 160), $txt('note', 200), $txt('deal_no', 40), $branch, $id]);
    // 原来按错的单记下的单价跟着作废，免得查历史价时查到
    if ($qid !== ($m['quote_id'] !== null ? (int) $m['quote_id'] : null)) $pdo->prepare("DELETE FROM supplier_purchase_lines WHERE payment_id = ?")->execute([$id]);
    opLog($pdo, 'supplier_deal', $id, 'link', $no !== '' ? "对到 {$no}" : '改买的货 / 备注', (int) $user['id']);
    jsonOk();
}

/** 撤销某一次导入（导错文件时用）：只删这一次新写进去的付款和买过的货，收款公司的对照留着 */
function handle_undoSupplierImport(PDO $pdo, array $input, array $user): void
{
    _sdGuard($pdo, $user, true);
    $b = trim((string) ($input['batch_no'] ?? ''));
    $st = $pdo->prepare("SELECT 1 FROM supplier_deal_batches WHERE batch_no = ?");
    $st->execute([$b]);
    if ($b === '' || !$st->fetchColumn()) jsonError('没有这一次导入', 404);
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM supplier_purchase_lines WHERE batch_no = ?")->execute([$b]);
    $c = $pdo->prepare("DELETE FROM supplier_payments WHERE batch_no = ?");
    $c->execute([$b]);
    $pdo->prepare("DELETE FROM supplier_deal_batches WHERE batch_no = ?")->execute([$b]);
    $pdo->commit();
    opLog($pdo, 'supplier_deal', null, 'undo_import', "撤销导入 {$b}：{$c->rowCount()} 笔", (int) $user['id']);
    jsonOk(['removed' => $c->rowCount()]);
}

/* ==================== 导出 Excel ==================== */

/**
 * 不带 key = 总表；带 key = 一家的明细。
 * view = supplier：可以拿给这家供应商看的版本——只有他自己的日期、货、数量、单价、金额，不带客户名、我们的单号、备注；
 * 按金额推的（guess）只写金额不写货名，免得拿错的东西去跟人谈。
 */
function handle_exportSupplierDeals(PDO $pdo, array $input, array $user): void
{
    _sdGuard($pdo, $user);
    require_once __DIR__ . '/../../includes/xlsx.php';
    [$from, $to] = _sdRange($input);
    // 标题写实际有数据的日期：选了「今年」但流水从 8 月才开始，就写 8 月开始，不能让人以为是全年
    [$a, $b] = _sdCoverage($pdo);
    $span = max($from, $a) . ' 到 ' . min($to, $b !== '' ? $b : date('Y-m-d'));
    $key = (string) ($input['key'] ?? '');
    $C = XlsxBuilder::S_DATA_CENTER;
    $L = XlsxBuilder::S_DATA_LEFT;
    $N = XlsxBuilder::S_NUM;
    $cell = fn ($v, int $s) => ['val' => $v, 'style' => $s];

    if ($key === '') {
        $d = _sdOverview($pdo, $from, $to, $user);
        $x = new XlsxBuilder('供应商成交');
        $x->mergeRange('A1:J1', "供应商成交 {$span}", XlsxBuilder::S_TITLE, 32);
        $x->row(['成交额 = 我们付给供应商的钱（含税、含供应商收的运费），退回来的已扣；客户直接付给工厂的单也算。单位 Rp。'], XlsxBuilder::S_NOTE);
        $x->row(['排名', '供应商', '品类', '主要买什么', '成交额（Rp）', '占比 %', '付款笔数', '最大的一单', '最大一单金额（Rp）', '最近一次'], XlsxBuilder::S_HEADER);
        foreach ($d['rows'] as $i => $r) {
            $b = $r['biggest'];
            $x->row([$cell($i + 1, $C), $cell($r['name'], $L), $cell($r['category'] ?: ($r['unknown'] ? '认不出' : ''), $C), $cell($r['main_goods'], $L), $cell(round($r['amount']), $N),
                $cell(round($r['share'] * 100, 1), XlsxBuilder::S_NUM2), $cell($r['pay_count'], $C),
                $cell($b ? trim(($b['goods'] !== '' ? $b['goods'] : '（没对上单）') . ' ' . $b['quote_no'] . $b['source_no'] . ($b['link'] === 'guess' ? '（按金额推的）' : '')) : '', $L),
                $cell($b ? round($b['amount']) : '', $N), $cell($r['last_date'], $C)]);
        }
        $x->row([$cell('', XlsxBuilder::S_TOTAL), $cell('合计 ' . count($d['rows']) . ' 家', XlsxBuilder::S_TOTAL), $cell('', XlsxBuilder::S_TOTAL), $cell('', XlsxBuilder::S_TOTAL),
            $cell(round($d['total']), XlsxBuilder::S_TOTAL_NUM)]);
        $x->setColWidths([7, 34, 14, 30, 20, 10, 10, 48, 22, 14]);
        $x->emit("供应商成交 {$span}.xlsx");
        return;
    }

    $d = _sdDetail($pdo, $key, $from, $to, $user);
    $out = ($input['view'] ?? '') === 'supplier';
    $lines = array_values(array_filter(_sdLines($pdo, $user, $key), fn ($l) => $l['date'] >= $from && $l['date'] <= $to));
    $x = new XlsxBuilder('成交明细');
    $x->mergeRange($out ? 'A1:D1' : 'A1:F1', "{$d['name']} 成交明细 {$span}", XlsxBuilder::S_TITLE, 32);
    if (!$out) $x->row(['内部用，不要发给供应商或客户'], XlsxBuilder::S_WARN);
    $x->row([$cell('成交总额（Rp，含税）', XlsxBuilder::S_TOTAL), $cell('', XlsxBuilder::S_TOTAL), $cell(round($d['total']), XlsxBuilder::S_TOTAL_NUM)]);
    $x->emptyRow();
    $x->row(array_merge(['日期', '货物', '金额（Rp，含税）', '付款次数'], $out ? [] : ['客户', '单号']), XlsxBuilder::S_HEADER);
    foreach ($d['deals'] as $r) {
        if ($out && abs($r['amount']) < 1) continue;   // 付了又全额退回来的，不用给供应商看
        $c = [$cell($r['date'], $C), $cell($out && $r['link'] === 'guess' ? '' : $r['goods'], $L), $cell(round($r['amount']), $r['amount'] < 0 ? XlsxBuilder::S_NUM_RED : $N),
            $cell($r['factory'] ? '客户直接付' : count($r['pays']), $C)];
        if (!$out) array_push($c, $cell($r['customer'], $L), $cell($r['quote_no'] . $r['source_no'], $L));
        $x->row($c);
    }
    if ($lines) {
        $x->emptyRow();
        $x->row(array_merge(['日期', '品名、规格', '数量', '单价（Rp，不含税）'], $out ? [] : ['客户', '单号']), XlsxBuilder::S_HEADER);
        foreach ($lines as $l) {
            $qty = rtrim(rtrim(number_format($l['qty'], 3, '.', ''), '0'), '.');
            $c = [$cell($l['date'], $C), $cell(trim($l['product_name'] . ' ' . $l['spec']), $L), $cell(trim($qty . ' ' . $l['unit']), $C), $cell($l['unit_price'], $N)];
            if (!$out) array_push($c, $cell($l['customer'], $L), $cell($l['quote_no'] . $l['source_no'], $L));
            $x->row($c);
        }
    }
    $x->setColWidths($out ? [22, 48, 20, 20] : [22, 48, 20, 20, 22, 22]);
    $x->emit(trim(preg_replace('/[\/\\\\:*?"<>|]+/u', ' ', $d['name']) ?? '') . ' 成交明细' . ($out ? '' : '（内部）') . '.xlsx');
}
