<?php
/**
 * 客户进度页 + 发货跟踪（20261218）—— 像淘宝 / 拼多多的订单物流页
 *
 * 两条免登录链接（都靠一串 32 位随机 token，猜不到）：
 *   - 客户链接 /p/track/<token>：一个商机一条。报价（哪些已出价、哪些还在问）→ 付款（是否确认到账）→ 备货 → 配送
 *     （司机、车牌、位置）→ 签收。中文 / 印尼语。
 *   - 司机链接 /p/drive/<token>：一车货一条，发给供应商或司机。手机打开就能填车牌、点进度、共享位置、拍照，
 *     不用装 App，默认印尼语。货拉拉的车、供应商自己的车、我们的车都用这一条，不依赖货拉拉的跟踪链接。
 *     司机不点的话，跟单在后台「发货跟踪」里手动更新。
 *
 * 🔴 客户链接是公开的，下面这几条是红线（backend/tests/track_test.php 守着）：
 *   1. 客户看不到：成本、毛利、供应商、内部备注、收款账户、税号。报价单只有「已发送」后才显示价格，草稿不显示。
 *      价格的算法和报价单 PDF 同一个口径（_quoteCustomerLine）。
 *   2. 防止客户找到供应商：司机离开第一次定位的地方 3 公里以后，客户才看得到位置；到了 / 签收了就不再给位置。
 *      拉拉木（货拉拉 / Lalamove）链接、装货照片（发车前拍的）默认只给自己人看。司机电话默认不给客户，后台勾了才给。
 *      例外（20261225）：跟单点了「让客户直接看到司机位置」（shipments.live_map = 1），这一车在「运输中」的时候，
 *      客户页直接嵌拉拉木的实时地图。地图上有取货点的图标，所以要人点了才开，默认不开；页面只露出地图那一块，
 *      取货点名字、发货人名字不露出来（见 TrackPage.tsx 的 LiveMap）。链接本身会到客户的浏览器里，懂技术的人翻得到。
 *   3. 付款状态只读「确认到账」（orders.deal_confirmed_at），这个功能不改报价、订单、收款的任何数据。
 *   4. 不连企业微信。发给客户 / 司机的话术只是复制，由人自己发。
 *
 * 已知限制：司机手机锁屏或切到别的 App，浏览器就不再上报位置，客户看到的是「最后更新时间」。
 *
 * 为什么是嵌拉拉木的页面，不是服务器去读位置（20261225 查过）：拉拉木的位置接口要带它网页自己算的签名和浏览器指纹，
 * 服务器直接去读会被拒（Gateway signature error），这是它防爬虫的措施，不要去破解。分享链接本来就是给收货人看的，
 * 嵌进来就是它自己的页面在客户手机上跑，位置是实时的。想要「只拿司机坐标、连取货点图标都不出现」，要走拉拉木的
 * 官方接口（开发者账号 + 用接口下单）。
 */

const TRACK_HIDE_LOCATION_KM = 3.0;
const TRACK_SHIPMENT_STATUSES = ['preparing', 'loaded', 'departed', 'arrived', 'signed', 'cancelled'];
/** 司机能点的状态（只能往前走，签收只能客户 / 跟单点） */
const TRACK_DRIVER_STATUSES = ['loaded', 'departed', 'arrived'];
const TRACK_MAX_PHOTOS = 40;

function _trackToken(): string
{
    return bin2hex(random_bytes(16));
}

function _trackDistanceKm(?float $lat1, ?float $lng1, ?float $lat2, ?float $lng2): ?float
{
    if ($lat1 === null || $lng1 === null || $lat2 === null || $lng2 === null) return null;
    $r = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/**
 * 从贴进来的文字里取出拉拉木（Lalamove）的分享链接，取不到返回 ''。App 里点「分享」复制出来的常常是一整段话，不用人自己挑。
 * 只认 share.lalamove.com 这一个域名：客户进度页会把它放进内嵌框，别的网址一律不许进。
 */
function _trackLalamoveUrl(string $text): string
{
    if (!preg_match('#https?://share\.lalamove\.com(/?\?[A-Za-z0-9._~%=&+,:@!*\-]+)#i', $text, $m)) return '';
    return 'https://share.lalamove.com/' . ltrim(rtrim($m[1], '.,:!*'), '/');
}

function _trackStatusRank(string $s): int
{
    return ['preparing' => 0, 'loaded' => 1, 'departed' => 2, 'arrived' => 3, 'signed' => 4][$s] ?? -1;
}

function _trackStr($v, int $max): string
{
    return mb_substr(trim((string) ($v ?? '')), 0, $max);
}

function _trackEvent(PDO $pdo, int $shipmentId, string $kind, array $f): void
{
    $pdo->prepare("INSERT INTO shipment_events (shipment_id, kind, status, note, photo_path, visible, actor, user_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)")->execute([
        $shipmentId, $kind, (string) ($f['status'] ?? ''), (string) ($f['note'] ?? ''), (string) ($f['photo_path'] ?? ''),
        !empty($f['visible']) ? 1 : 0, (string) ($f['actor'] ?? 'staff'), $f['user_id'] ?? null,
    ]);
    $pdo->prepare("UPDATE shipments SET updated_at = datetime('now','localtime') WHERE id = ?")->execute([$shipmentId]);
}

function _trackLoadShipment(PDO $pdo, int $id): array
{
    $st = $pdo->prepare("SELECT * FROM shipments WHERE id = ?");
    $st->execute([$id]);
    $s = $st->fetch();
    if (!$s) jsonError('这车货不存在', 404);
    return $s;
}

function _trackEvents(PDO $pdo, array $shipmentIds, bool $customer): array
{
    $ids = array_values(array_filter(array_map('intval', $shipmentIds)));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT id, shipment_id, kind, status, note, photo_path, visible, actor, created_at
        FROM shipment_events WHERE shipment_id IN ({$in})" . ($customer ? ' AND visible = 1' : '') . " ORDER BY id ASC");
    $st->execute($ids);
    $out = [];
    foreach ($st->fetchAll() as $e) {
        $row = ['id' => (int) $e['id'], 'kind' => $e['kind'], 'status' => $e['status'], 'note' => $e['note'],
            'photo' => $e['photo_path'] !== '' ? '/storage/' . $e['photo_path'] : '', 'actor' => $e['actor'], 'at' => $e['created_at']];
        if (!$customer) $row['visible'] = (int) $e['visible'];
        $out[(int) $e['shipment_id']][] = $row;
    }
    return $out;
}

/* ======================= 后台（要登录） ======================= */

/** 后台「发货跟踪」+「客户进度链接」：内部视图，什么都能看 */
function handle_getTrackInfo(PDO $pdo, array $input, array $user): void
{
    $iid = (int) ($input['inquiry_id'] ?? 0);
    if (!$iid) jsonError('请指定商机');
    _loadInquiry($pdo, $iid, false);
    $st = $pdo->prepare("SELECT token, enabled, view_count, last_viewed_at, created_at FROM track_links WHERE inquiry_id = ?");
    $st->execute([$iid]);
    $link = $st->fetch() ?: null;
    $st = $pdo->prepare("SELECT s.*, u.name AS created_by_name FROM shipments s LEFT JOIN users u ON u.id = s.created_by
        WHERE s.inquiry_id = ? ORDER BY s.id ASC");
    $st->execute([$iid]);
    $ships = $st->fetchAll();
    $ev = _trackEvents($pdo, array_column($ships, 'id'), false);
    foreach ($ships as &$s) {
        $s['events'] = $ev[(int) $s['id']] ?? [];
        $s['customer_sees_location'] = _trackCustomerSeesLocation($s);
        $s['can_live_map'] = _trackLalamoveUrl((string) $s['lalamove_url']) !== '' && in_array($s['status'], ['preparing', 'loaded', 'departed'], true);
        $s['customer_sees_live_map'] = _trackCustomerLiveMap($s) !== '';
    }
    unset($s);
    $st = $pdo->prepare("SELECT delivery_receiver, delivery_expected_at FROM inquiries WHERE id = ?");
    $st->execute([$iid]);
    jsonOk(['data' => ['link' => $link, 'shipments' => $ships, 'inquiry' => $st->fetch() ?: null]]);
}

/** 生成客户链接（已有就直接给原来那条）；reset = 1 换一条新的，旧链接立刻失效 */
function handle_createTrackLink(PDO $pdo, array $input, array $user): void
{
    $iid = (int) ($input['inquiry_id'] ?? 0);
    if (!$iid) jsonError('请指定商机');
    _loadInquiry($pdo, $iid, false);
    $st = $pdo->prepare("SELECT token FROM track_links WHERE inquiry_id = ?");
    $st->execute([$iid]);
    $old = $st->fetchColumn();
    if ($old && empty($input['reset'])) jsonOk(['token' => $old]);
    $tok = _trackToken();
    if ($old) {
        $pdo->prepare("UPDATE track_links SET token = ?, enabled = 1, view_count = 0, last_viewed_at = NULL WHERE inquiry_id = ?")->execute([$tok, $iid]);
        opLog($pdo, 'inquiry', $iid, 'track_link_reset', '客户进度链接换了一条，旧链接失效', (int) $user['id']);
    } else {
        $pdo->prepare("INSERT INTO track_links (inquiry_id, token, created_by) VALUES (?, ?, ?)")->execute([$iid, $tok, (int) $user['id']]);
        opLog($pdo, 'inquiry', $iid, 'track_link_create', '生成客户进度链接', (int) $user['id']);
    }
    jsonOk(['token' => $tok]);
}

/** 新建 / 修改一车货 */
function handle_saveShipment(PDO $pdo, array $input, array $user): void
{
    $sid = (int) ($input['shipment_id'] ?? 0);
    $f = [
        'title' => _trackStr($input['title'] ?? '', 60),
        'items_text' => _trackStr($input['items_text'] ?? '', 1000),
        'dest_text' => _trackStr($input['dest_text'] ?? '', 500),
        'driver_name' => _trackStr($input['driver_name'] ?? '', 60),
        'driver_phone' => _trackStr($input['driver_phone'] ?? '', 40),
        'plate_no' => strtoupper(_trackStr($input['plate_no'] ?? '', 20)),
        'vehicle' => _trackStr($input['vehicle'] ?? '', 60),
        'lalamove_url' => _trackStr($input['lalamove_url'] ?? '', 500),
        'eta_text' => _trackStr($input['eta_text'] ?? '', 60),
        'show_driver_phone' => !empty($input['show_driver_phone']) ? 1 : 0,
    ];
    // 从 App 里复制出来的是一整段话也行，只留里面那条链接
    $llm = _trackLalamoveUrl((string) ($input['lalamove_url'] ?? ''));
    if ($llm !== '') $f['lalamove_url'] = _trackStr($llm, 500);
    if ($f['lalamove_url'] !== '' && !preg_match('#^https?://#i', $f['lalamove_url'])) jsonError('拉拉木（货拉拉）链接要以 http 开头');
    if ($llm === '') $f['live_map'] = 0;   // 链接删掉 / 换成别家的，客户页就不能再嵌地图
    if ($sid) {
        $s = _trackLoadShipment($pdo, $sid);
        $sets = implode(', ', array_map(fn ($k) => "{$k} = ?", array_keys($f)));
        $pdo->prepare("UPDATE shipments SET {$sets}, updated_at = datetime('now','localtime') WHERE id = ?")->execute([...array_values($f), $sid]);
        opLog($pdo, 'inquiry', (int) $s['inquiry_id'], 'shipment_update', '修改发货 #' . $sid, (int) $user['id']);
        jsonOk(['id' => $sid]);
    }
    $iid = (int) ($input['inquiry_id'] ?? 0);
    if (!$iid) jsonError('请指定商机');
    _loadInquiry($pdo, $iid, false);
    $st = $pdo->prepare("SELECT o.id FROM orders o JOIN customer_quotes q ON q.id = o.quote_id WHERE q.inquiry_id = ? ORDER BY o.id DESC LIMIT 1");
    $st->execute([$iid]);
    $orderId = (int) $st->fetchColumn() ?: null;
    if ($f['title'] === '') {
        $n = (int) $pdo->query("SELECT COUNT(*) FROM shipments WHERE inquiry_id = {$iid}")->fetchColumn();
        $f['title'] = '第 ' . ($n + 1) . ' 车';
    }
    $cols = array_keys($f);
    $pdo->prepare("INSERT INTO shipments (inquiry_id, order_id, token, status, created_by, " . implode(', ', $cols) . ")
        VALUES (?, ?, ?, 'preparing', ?, " . implode(', ', array_fill(0, count($cols), '?')) . ")")
        ->execute([$iid, $orderId, _trackToken(), (int) $user['id'], ...array_values($f)]);
    $id = (int) $pdo->lastInsertId();
    _trackEvent($pdo, $id, 'status', ['status' => 'preparing', 'visible' => 1, 'actor' => 'staff', 'user_id' => (int) $user['id']]);
    opLog($pdo, 'inquiry', $iid, 'shipment_create', '新建发货 #' . $id, (int) $user['id']);
    jsonOk(['id' => $id]);
}

/** 跟单手动更新进度（司机没点的时候）。status 可空 = 只加一条说明 */
function handle_updateShipmentStatus(PDO $pdo, array $input, array $user): void
{
    $s = _trackLoadShipment($pdo, (int) ($input['shipment_id'] ?? 0));
    $status = (string) ($input['status'] ?? '');
    $note = _trackStr($input['note'] ?? '', 500);
    if ($status !== '' && !in_array($status, TRACK_SHIPMENT_STATUSES, true)) jsonError('状态不对');
    if ($status === '' && $note === '') jsonError('请选状态或写一句说明');
    if ($status !== '') {
        $extra = '';
        $params = [$status];
        if ($status === 'signed') {
            $extra = ", signed_at = datetime('now','localtime'), signed_name = ?";
            $params[] = _trackStr($input['signed_name'] ?? '', 60) ?: '跟单代签';
        }
        $params[] = (int) $s['id'];
        $pdo->prepare("UPDATE shipments SET status = ?{$extra}, updated_at = datetime('now','localtime') WHERE id = ?")->execute($params);
    }
    _trackEvent($pdo, (int) $s['id'], $status !== '' ? 'status' : 'note', [
        'status' => $status, 'note' => $note, 'visible' => !isset($input['visible']) || !empty($input['visible']),
        'actor' => 'staff', 'user_id' => (int) $user['id'],
    ]);
    opLog($pdo, 'inquiry', (int) $s['inquiry_id'], 'shipment_status', "发货 #{$s['id']} " . ($status ?: '说明') . ($note !== '' ? "：{$note}" : ''), (int) $user['id']);
    jsonOk([]);
}

/**
 * 让客户在进度链接里直接看到拉拉木的实时地图（on = 1），或者收回（on = 0）。
 * 客户只有在「运输中」才看得到位置，所以打开的同时把进度推到「运输中」，不用再点一次。
 */
function handle_setShipmentLiveMap(PDO $pdo, array $input, array $user): void
{
    $s = _trackLoadShipment($pdo, (int) ($input['shipment_id'] ?? 0));
    $on = !empty($input['on']) ? 1 : 0;
    $rank = _trackStatusRank((string) $s['status']);
    if ($on) {
        if (_trackLalamoveUrl((string) $s['lalamove_url']) === '') jsonError('这车货还没有拉拉木的分享链接，先点「编辑」贴进去');
        if ($rank < 0 || $rank > 2) jsonError('这车货已经到了、签收了或取消了，不用再给客户看位置');
    }
    $go = $on && $rank < 2;
    $pdo->prepare("UPDATE shipments SET live_map = ?" . ($go ? ", status = 'departed'" : '') . ", updated_at = datetime('now','localtime') WHERE id = ?")
        ->execute([$on, (int) $s['id']]);
    if ($go) _trackEvent($pdo, (int) $s['id'], 'status', ['status' => 'departed', 'visible' => 1, 'actor' => 'staff', 'user_id' => (int) $user['id']]);
    opLog($pdo, 'inquiry', (int) $s['inquiry_id'], 'shipment_live_map',
        "发货 #{$s['id']} " . ($on ? '让客户直接看到司机位置（拉拉木地图）' : '不再给客户看拉拉木地图'), (int) $user['id']);
    jsonOk([]);
}

/** 换一条司机链接（发错人了），旧的立刻失效 */
function handle_resetShipmentToken(PDO $pdo, array $input, array $user): void
{
    $s = _trackLoadShipment($pdo, (int) ($input['shipment_id'] ?? 0));
    $tok = _trackToken();
    $pdo->prepare("UPDATE shipments SET token = ? WHERE id = ?")->execute([$tok, (int) $s['id']]);
    opLog($pdo, 'inquiry', (int) $s['inquiry_id'], 'shipment_token_reset', "发货 #{$s['id']} 换了司机链接", (int) $user['id']);
    jsonOk(['token' => $tok]);
}

/* ======================= 客户链接（公开） ======================= */

function _trackCustomerSeesLocation(array $s): bool
{
    if ($s['status'] !== 'departed' || $s['last_lat'] === null) return false;
    $km = _trackDistanceKm($s['origin_lat'] !== null ? (float) $s['origin_lat'] : null, $s['origin_lng'] !== null ? (float) $s['origin_lng'] : null,
        (float) $s['last_lat'], (float) $s['last_lng']);
    return $km !== null && $km >= TRACK_HIDE_LOCATION_KM;
}

/** 给客户页嵌的拉拉木地图地址；没开、不在路上、链接不对都返回 '' */
function _trackCustomerLiveMap(array $s): string
{
    if ((int) ($s['live_map'] ?? 0) !== 1 || $s['status'] !== 'departed') return '';
    return _trackLalamoveUrl((string) $s['lalamove_url']);
}

/** 客户能看到的报价：最新一张「已发送 / 已确认」的报价单，只给名称、规格、数量、单价、金额、合计 */
function _trackCustomerQuote(PDO $pdo, int $iid): ?array
{
    $st = $pdo->prepare("SELECT id, status FROM customer_quotes WHERE inquiry_id = ? ORDER BY id DESC");
    $st->execute([$iid]);
    $all = $st->fetchAll();
    $shown = null;
    foreach ($all as $q) {
        if (in_array($q['status'], ['sent', 'confirmed'], true)) { $shown = (int) $q['id']; break; }
    }
    if (!$shown) return null;
    // 先过客户版：成本、毛利、供货来源在这里就去掉了
    $q = quoteCustomerView(_loadCustomerQuote($pdo, $shown));
    $items = [];
    foreach ($q['items'] as $it) {
        [$unit, $amount] = _quoteCustomerLine($q, $it);
        $items[] = ['inquiry_item_id' => (int) $it['inquiry_item_id'], 'name' => (string) $it['product_name'], 'spec' => (string) $it['spec'],
            'qty' => (float) $it['qty'], 'unit' => (string) $it['unit'], 'price' => $unit, 'amount' => $amount];
    }
    $total = (float) $q['total'];
    $rate = (float) ($q['tax_rate'] ?? 0);
    $incl = (int) ($q['tax_included'] ?? 0) === 1;
    $tax = $rate <= 0 ? 0.0 : ($incl ? $total - $total / (1 + $rate) : $total * $rate);
    return [
        'no' => (string) $q['no'],
        'currency' => (string) ($q['currency'] ?: 'IDR'),
        'sent_at' => (string) ($q['sent_at'] ?? ''),
        'valid_until' => (string) ($q['valid_until'] ?? ''),
        'items' => $items,
        'total' => $total,
        'tax_rate' => $rate,
        'tax_included' => $incl,
        'tax' => $tax,
        'grand_total' => $rate <= 0 || $incl ? $total : $total + $tax,
        'freight_mode' => (string) ($q['freight_mode'] ?? 'collect'),
        'adjusting' => in_array($all[0]['status'], ['draft', 'to_review'], true) && (int) $all[0]['id'] !== $shown,
    ];
}

/** 一车货给客户看的样子：不带发车点、装货照片；司机电话后台勾了才给；位置离发车点 3 公里后才给；拉拉木地图跟单点开了才给 */
function _trackCustomerShipment(array $s, array $events): array
{
    $see = _trackCustomerSeesLocation($s);
    return [
        'id' => (int) $s['id'],
        'title' => (string) $s['title'],
        'items_text' => (string) $s['items_text'],
        'status' => (string) $s['status'],
        'driver_name' => (string) $s['driver_name'],
        'driver_phone' => (int) $s['show_driver_phone'] === 1 ? (string) $s['driver_phone'] : '',
        'plate_no' => (string) $s['plate_no'],
        'vehicle' => (string) $s['vehicle'],
        'eta_text' => (string) $s['eta_text'],
        'location' => $see ? ['lat' => round((float) $s['last_lat'], 5), 'lng' => round((float) $s['last_lng'], 5), 'at' => (string) $s['last_loc_at']] : null,
        'live_map' => _trackCustomerLiveMap($s),
        'location_hidden_reason' => $see ? '' : ($s['status'] === 'departed' ? ($s['last_lat'] === null ? 'no_signal' : 'near_origin') : ''),
        'signed_name' => (string) ($s['signed_name'] ?? ''),
        'signed_at' => (string) ($s['signed_at'] ?? ''),
        'sign_note' => (string) ($s['sign_note'] ?? ''),
        'sign_issue' => (int) ($s['sign_issue'] ?? 0),
        'events' => $events,
    ];
}

function _trackLinkInquiry(PDO $pdo, string $token): array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) jsonError('链接无效', 404);
    $st = $pdo->prepare("SELECT inquiry_id, enabled FROM track_links WHERE token = ?");
    $st->execute([$token]);
    $l = $st->fetch();
    if (!$l || !(int) $l['enabled']) jsonError('链接无效或已失效，请联系您的跟单获取新链接', 404);
    return $l;
}

function handle_publicTrack(PDO $pdo, array $input): void
{
    $l = _trackLinkInquiry($pdo, (string) ($input['token'] ?? ''));
    $iid = (int) $l['inquiry_id'];
    $st = $pdo->prepare("SELECT i.id, i.no, i.title, i.created_at, i.delivery_expected_at, i.customer_id,
            COALESCE(NULLIF(c.short_name, ''), c.name) AS customer_name
        FROM inquiries i LEFT JOIN customers c ON c.id = i.customer_id WHERE i.id = ?");
    $st->execute([$iid]);
    $inq = $st->fetch();
    if (!$inq) jsonError('链接无效', 404);
    // 页面开着会自己刷新位置，那种不算「客户打开过」
    if (empty($input['poll'])) $pdo->prepare("UPDATE track_links SET view_count = view_count + 1, last_viewed_at = datetime('now','localtime') WHERE inquiry_id = ?")->execute([$iid]);

    // 明细：每一行是不是已经报了价
    $st = $pdo->prepare("SELECT id, product_name, spec, unit, qty FROM inquiry_items WHERE inquiry_id = ? ORDER BY line_no, id");
    $st->execute([$iid]);
    $rows = $st->fetchAll();
    $quote = _trackCustomerQuote($pdo, $iid);
    // 报了价的行用报价单上的名称 / 数量 / 单价（和报价单 PDF 一致）；还没报的行用询价明细，标「报价中」；
    // 报价单上多出来的（追加物料等）接在后面
    $byItem = [];
    foreach ($quote['items'] ?? [] as $qi) $byItem[$qi['inquiry_item_id']][] = $qi;
    $items = [];
    $used = [];
    $row = fn (array $qi) => ['name' => $qi['name'], 'spec' => $qi['spec'], 'qty' => $qi['qty'], 'unit' => $qi['unit'],
        'priced' => true, 'price' => $qi['price'], 'amount' => $qi['amount']];
    foreach ($rows as $r) {
        $rid = (int) $r['id'];
        if (!empty($byItem[$rid])) {
            foreach ($byItem[$rid] as $qi) $items[] = $row($qi);
            $used[$rid] = true;
        } else {
            $items[] = ['name' => (string) $r['product_name'], 'spec' => (string) $r['spec'], 'qty' => (float) $r['qty'],
                'unit' => (string) $r['unit'], 'priced' => false, 'price' => null, 'amount' => null];
        }
    }
    foreach ($byItem as $rid => $list) if (empty($used[$rid])) foreach ($list as $qi) $items[] = $row($qi);
    if ($quote) unset($quote['items']);

    // 付款：只读「确认到账」
    $st = $pdo->prepare("SELECT o.no, o.status, o.deal_confirmed_at, o.created_at FROM orders o JOIN customer_quotes q ON q.id = o.quote_id
        WHERE q.inquiry_id = ? AND o.status != 'cancelled' ORDER BY o.id DESC");
    $st->execute([$iid]);
    $orders = $st->fetchAll();
    $paidAt = '';
    foreach ($orders as $o) if (!empty($o['deal_confirmed_at']) && ($paidAt === '' || $o['deal_confirmed_at'] < $paidAt)) $paidAt = (string) $o['deal_confirmed_at'];
    $payment = ['ordered' => count($orders) > 0, 'ordered_at' => $orders ? (string) end($orders)['created_at'] : '', 'paid' => $paidAt !== '', 'paid_at' => $paidAt];

    // 发货
    $st = $pdo->prepare("SELECT * FROM shipments WHERE inquiry_id = ? AND status != 'cancelled' ORDER BY id ASC");
    $st->execute([$iid]);
    $ships = $st->fetchAll();
    $ev = _trackEvents($pdo, array_column($ships, 'id'), true);
    $shipments = array_map(fn ($s) => _trackCustomerShipment($s, $ev[(int) $s['id']] ?? []), $ships);

    // 五步：报价 → 付款 → 备货 → 配送 → 签收
    $anyGone = false; $allSigned = count($ships) > 0;
    foreach ($ships as $s) {
        if (_trackStatusRank($s['status']) >= 2) $anyGone = true;
        if ($s['status'] !== 'signed') $allSigned = false;
    }
    $allPriced = $items && count(array_filter($items, fn ($i) => $i['priced'])) === count($items);
    $steps = [
        'quote' => $quote ? ($allPriced ? 'done' : 'current') : 'current',
        'payment' => $payment['paid'] ? 'done' : ($quote ? 'current' : 'todo'),
        'prepare' => $anyGone ? 'done' : ($payment['paid'] ? 'current' : 'todo'),
        'delivery' => $allSigned ? 'done' : ($anyGone ? 'current' : 'todo'),
        'signed' => $allSigned ? 'done' : 'todo',
    ];
    // 已经发货的单，前面的步骤都算走过了（先发货后付款的老客户也常见）
    if ($anyGone) foreach (['quote', 'prepare'] as $k) if ($steps[$k] !== 'done') $steps[$k] = 'done';

    jsonOk(['data' => [
        'company' => getSetting($pdo, 'company_name', '星选建材'),
        'inquiry' => ['no' => $inq['no'], 'title' => $inq['title'], 'created_at' => $inq['created_at'],
            'customer_name' => $inq['customer_name'], 'expected_at' => (string) ($inq['delivery_expected_at'] ?? '')],
        'steps' => $steps,
        'items' => $items,
        'quote' => $quote,
        'payment' => $payment,
        'shipments' => $shipments,
        'now' => (string) $pdo->query("SELECT datetime('now','localtime')")->fetchColumn(),
    ]]);
}

/** 客户确认收货（可以写少货 / 破损） */
function handle_publicTrackSign(PDO $pdo, array $input): void
{
    $l = _trackLinkInquiry($pdo, (string) ($input['token'] ?? ''));
    $st = $pdo->prepare("SELECT * FROM shipments WHERE id = ? AND inquiry_id = ?");
    $st->execute([(int) ($input['shipment_id'] ?? 0), (int) $l['inquiry_id']]);
    $s = $st->fetch();
    if (!$s || $s['status'] === 'cancelled') jsonError('找不到这车货', 404);
    if ($s['status'] === 'signed') jsonError('这车货已经签收过了');
    if (_trackStatusRank($s['status']) < 2) jsonError('这车货还没出发，暂时不能签收');
    $name = _trackStr($input['name'] ?? '', 60);
    if ($name === '') jsonError('请填写签收人');
    $note = _trackStr($input['note'] ?? '', 500);
    $issue = !empty($input['issue']) ? 1 : 0;
    $pdo->prepare("UPDATE shipments SET status = 'signed', signed_name = ?, signed_at = datetime('now','localtime'), sign_note = ?, sign_issue = ?,
        updated_at = datetime('now','localtime') WHERE id = ?")->execute([$name, $note, $issue, (int) $s['id']]);
    _trackEvent($pdo, (int) $s['id'], 'sign', ['status' => 'signed', 'note' => ($issue ? '【有问题】' : '') . $note, 'visible' => 1, 'actor' => 'customer']);
    opLog($pdo, 'inquiry', (int) $s['inquiry_id'], 'shipment_signed', "客户签收发货 #{$s['id']}（{$name}）" . ($issue ? "，反馈少货 / 破损：{$note}" : ''), 0);
    jsonOk([]);
}

/* ======================= 司机链接（公开） ======================= */

function _trackDriverShipment(PDO $pdo, string $token): array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) jsonError('Link tidak valid', 404);
    $st = $pdo->prepare("SELECT * FROM shipments WHERE token = ?");
    $st->execute([$token]);
    $s = $st->fetch();
    if (!$s) jsonError('Link tidak valid / 链接无效', 404);
    return $s;
}

function _trackDriverView(PDO $pdo, array $s): array
{
    $ev = _trackEvents($pdo, [(int) $s['id']], false)[(int) $s['id']] ?? [];
    return [
        'company' => getSetting($pdo, 'company_name', '星选建材'),
        'title' => (string) $s['title'],
        'items_text' => (string) $s['items_text'],
        'dest_text' => (string) $s['dest_text'],
        'status' => (string) $s['status'],
        'driver_name' => (string) $s['driver_name'],
        'driver_phone' => (string) $s['driver_phone'],
        'plate_no' => (string) $s['plate_no'],
        'vehicle' => (string) $s['vehicle'],
        'last_loc_at' => (string) ($s['last_loc_at'] ?? ''),
        'locked' => in_array($s['status'], ['signed', 'cancelled'], true),
        // 司机只看到自己拍的照片和进度，不看跟单的内部说明
        'events' => array_values(array_map(fn ($e) => ['kind' => $e['kind'], 'status' => $e['status'], 'photo' => $e['photo'], 'at' => $e['at']],
            array_filter($ev, fn ($e) => $e['actor'] === 'driver' || $e['kind'] === 'status' || $e['kind'] === 'sign'))),
    ];
}

function handle_publicDriverGet(PDO $pdo, array $input): void
{
    $s = _trackDriverShipment($pdo, (string) ($input['token'] ?? ''));
    jsonOk(['data' => _trackDriverView($pdo, $s)]);
}

/** 司机填车牌 / 姓名 / 电话，或者点进度（只能往前点：装好了 → 出发 → 到了） */
function handle_publicDriverUpdate(PDO $pdo, array $input): void
{
    $s = _trackDriverShipment($pdo, (string) ($input['token'] ?? ''));
    if (in_array($s['status'], ['signed', 'cancelled'], true)) jsonError('Pengiriman ini sudah selesai / 这车货已结束');
    $sets = [];
    $params = [];
    foreach (['driver_name' => 60, 'driver_phone' => 40, 'plate_no' => 20, 'vehicle' => 60] as $k => $max) {
        if (!array_key_exists($k, $input)) continue;
        $v = _trackStr($input[$k], $max);
        if ($k === 'plate_no') $v = strtoupper($v);
        $sets[] = "{$k} = ?";
        $params[] = $v;
        $s[$k] = $v;
    }
    $status = (string) ($input['status'] ?? '');
    if ($status !== '') {
        if (!in_array($status, TRACK_DRIVER_STATUSES, true)) jsonError('Status tidak valid');
        if (_trackStatusRank($status) <= _trackStatusRank($s['status'])) jsonError('Status sudah diperbarui / 已经是这个进度了');
        if ($status === 'departed' && trim((string) $s['plate_no']) === '') jsonError('Isi nomor plat dulu / 先填车牌号');
        $sets[] = 'status = ?';
        $params[] = $status;
    }
    if (!$sets) jsonError('Tidak ada perubahan');
    $params[] = (int) $s['id'];
    $pdo->prepare('UPDATE shipments SET ' . implode(', ', $sets) . ", updated_at = datetime('now','localtime') WHERE id = ?")->execute($params);
    if ($status !== '') _trackEvent($pdo, (int) $s['id'], 'status', ['status' => $status, 'visible' => 1, 'actor' => 'driver']);
    jsonOk(['data' => _trackDriverView($pdo, _trackLoadShipment($pdo, (int) $s['id']))]);
}

/** 司机手机上报位置。第一次上报的地方当作发车点（客户在离它 3 公里以后才看得到位置） */
function handle_publicDriverLocation(PDO $pdo, array $input): void
{
    $s = _trackDriverShipment($pdo, (string) ($input['token'] ?? ''));
    if (in_array($s['status'], ['signed', 'cancelled'], true)) jsonOk(['stop' => true]);
    $lat = (float) ($input['lat'] ?? 0);
    $lng = (float) ($input['lng'] ?? 0);
    if (!is_numeric($input['lat'] ?? null) || !is_numeric($input['lng'] ?? null) || abs($lat) > 90 || abs($lng) > 180 || ($lat == 0 && $lng == 0)) jsonError('Lokasi tidak valid');
    // 太频繁的不收（手机一秒好几次回调），15 秒一次足够
    // 用库里的时钟比（和 last_loc_at 同一个时钟），不用 PHP 的 time()，免得两边时区设置不一致
    if (!empty($s['last_loc_at'])) {
        $st = $pdo->prepare("SELECT (julianday('now','localtime') - julianday(?)) * 86400");
        $st->execute([(string) $s['last_loc_at']]);
        if ((float) $st->fetchColumn() < 15) jsonOk(['skipped' => true]);
    }
    $origin = $s['origin_lat'] === null ? ', origin_lat = ?, origin_lng = ?' : '';
    $params = [$lat, $lng];
    if ($origin) { $params[] = $lat; $params[] = $lng; }
    $params[] = (int) $s['id'];
    $pdo->prepare("UPDATE shipments SET last_lat = ?, last_lng = ?, last_loc_at = datetime('now','localtime'){$origin} WHERE id = ?")->execute($params);
    jsonOk([]);
}

/** 司机拍照：发车前拍的（装货照片）只给自己人看；出发以后拍的（到货 / 卸货照片）客户也看得到 */
function handle_publicDriverPhoto(PDO $pdo, array $input): void
{
    $s = _trackDriverShipment($pdo, (string) ($input['token'] ?? ($_POST['token'] ?? '')));
    if (in_array($s['status'], ['signed', 'cancelled'], true)) jsonError('Pengiriman ini sudah selesai');
    $n = (int) $pdo->query("SELECT COUNT(*) FROM shipment_events WHERE shipment_id = " . (int) $s['id'] . " AND photo_path != ''")->fetchColumn();
    if ($n >= TRACK_MAX_PHOTOS) jsonError('Foto sudah terlalu banyak / 照片太多了');
    if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) jsonError('Pilih foto dulu');
    $f = $_FILES['file'];
    if ((int) $f['error'] !== UPLOAD_ERR_OK) jsonError('Upload gagal');
    if ((int) $f['size'] > 10 * 1024 * 1024) jsonError('Foto maksimal 10MB');
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? '';
    if ($ext === '') jsonError('Hanya foto JPG / PNG');
    $rel = 'track/' . date('Ym') . '/' . bin2hex(random_bytes(12)) . '.' . $ext;
    $abs = __DIR__ . '/../../storage/' . $rel;
    if (!is_dir(dirname($abs))) @mkdir(dirname($abs), 0775, true);
    if (!move_uploaded_file($f['tmp_name'], $abs)) jsonError('Simpan gagal', 500);
    $visible = _trackStatusRank($s['status']) >= 2 ? 1 : 0;
    _trackEvent($pdo, (int) $s['id'], 'photo', ['photo_path' => $rel, 'visible' => $visible, 'actor' => 'driver',
        'note' => $visible ? '' : '装货照片']);
    jsonOk(['data' => _trackDriverView($pdo, _trackLoadShipment($pdo, (int) $s['id']))]);
}
