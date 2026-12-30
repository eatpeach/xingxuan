<?php

function _loadCustomerQuote(PDO $pdo, int $id): array
{
    $st = $pdo->prepare("SELECT q.*,
                                c.name AS customer_name, c.short_name AS customer_short_name,
                                c.code AS customer_code, c.company AS customer_company, c.phone AS customer_phone,
                                c.tax_no AS customer_tax_no, c.address AS customer_address,
                                i.no AS inquiry_no, i.title AS inquiry_title
                         FROM customer_quotes q
                         LEFT JOIN customers c ON c.id = q.customer_id
                         LEFT JOIN inquiries i ON i.id = q.inquiry_id
                         WHERE q.id = ?");
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) jsonError('报价单不存在', 404);
    // total 是不含税的；客户一共要付的（含税）直接给出来，别的工具不用自己乘 1.11
    $row['gross_total'] = _orderGrossOf((float) $row['total'], $row['tax_rate'], $row['tax_included'], (string) $row['currency']);
    $row['markup_strategy'] = $row['markup_strategy'] ? json_decode($row['markup_strategy'], true) : null;
    $st = $pdo->prepare("SELECT * FROM customer_quote_items WHERE quote_id = ? ORDER BY id ASC");
    $st->execute([$id]);
    $row['items'] = $st->fetchAll();
    // 多供应商拆分：长清单常常一半 A 家一半 B 家，详情页要直接看得到
    $row['suppliers'] = _quoteSupplierBreakdown($pdo, $id);
    $row['supplier_count'] = count(array_filter($row['suppliers'], fn ($g) => $g['supplier_id'] !== null));
    // 开单时选定的收款账户（报价单 PDF 上要印）；客户直付工厂一律不带
    $row['payment_account'] = null;
    if (!empty($row['payment_account_id']) && ($row['payment_channel'] ?? '') !== 'factory') {
        $st = $pdo->prepare("SELECT a.id, a.type, a.bank_name, a.account_name, a.account_number, a.branch, a.swift, a.currency,
                e.name AS entity_name FROM payment_accounts a LEFT JOIN payment_entities e ON e.id = a.entity_id WHERE a.id = ?");
        $st->execute([(int) $row['payment_account_id']]);
        $row['payment_account'] = $st->fetch() ?: null;
    }
    return $row;
}

/**
 * 一张对客报价涉及哪几家供应商（20260824）
 *
 * 报价本来就是【逐行选供应商】的（customer_quote_items.source_supplier_quote_item_id），
 * 长清单经常一半走 A 家一半走 B 家，但之前界面上完全看不出来，
 * 订单上也只有一个 supplier_name 文本框，导致「这单该给谁下单、各下多少」全靠脑子记。
 *
 * 这里按来源行反查供应商并汇总：行数 / 数量 / 成本小计 / 售价小计 / 毛利。
 * 没选供应商的行（手填成本价）归到「未指定供应商」一组，不丢行。
 */
function _quoteSupplierBreakdown(PDO $pdo, int $quoteId): array
{
    $st = $pdo->prepare("
        SELECT ci.id AS item_id, ci.product_name, ci.spec, ci.unit, ci.qty,
               ci.cost_price, ci.sell_price,
               sq.supplier_id,
               sp.name AS supplier_name
        FROM customer_quote_items ci
        LEFT JOIN supplier_quote_items sqi ON sqi.id = ci.source_supplier_quote_item_id
        LEFT JOIN supplier_quotes sq ON sq.id = sqi.quote_id
        LEFT JOIN suppliers sp ON sp.id = sq.supplier_id
        WHERE ci.quote_id = ?
        ORDER BY ci.id ASC
    ");
    $st->execute([$quoteId]);

    $groups = [];
    foreach ($st->fetchAll() as $r) {
        $sid = $r['supplier_id'] !== null ? (int) $r['supplier_id'] : 0;
        $sname = $sid ? (string) ($r['supplier_name'] ?: ('供应商#' . $sid)) : '未指定供应商';
        if (!isset($groups[$sid])) {
            $groups[$sid] = [
                'supplier_id' => $sid ?: null,
                'supplier_name' => $sname,
                'lines' => 0,
                'qty_total' => 0.0,
                'cost_total' => 0.0,
                'sell_total' => 0.0,
                'items' => [],
            ];
        }
        $qty = (float) $r['qty'];
        $cost = (float) $r['cost_price'] * $qty;
        $sell = (float) $r['sell_price'] * $qty;
        $groups[$sid]['lines']++;
        $groups[$sid]['qty_total'] += $qty;
        $groups[$sid]['cost_total'] += $cost;
        $groups[$sid]['sell_total'] += $sell;
        $groups[$sid]['items'][] = [
            'item_id' => (int) $r['item_id'],
            'product_name' => (string) $r['product_name'],
            'spec' => (string) $r['spec'],
            'unit' => (string) $r['unit'],
            'qty' => $qty,
            'cost_price' => (float) $r['cost_price'],
            'sell_price' => (float) $r['sell_price'],
            'line_cost' => $cost,
            'line_sell' => $sell,
        ];
    }
    // 金额大的排前面，「未指定」永远垫底（方便一眼看出还有多少行没定供应商）
    $out = array_values($groups);
    usort($out, function ($a, $b) {
        if (($a['supplier_id'] === null) !== ($b['supplier_id'] === null)) {
            return $a['supplier_id'] === null ? 1 : -1;
        }
        return $b['cost_total'] <=> $a['cost_total'];
    });
    foreach ($out as &$g) {
        $g['profit_total'] = $g['sell_total'] - $g['cost_total'];
    }
    return $out;
}

/** 多供应商摘要文本，用于订单的 supplier_name 字段和列表展示 */
function _supplierSummaryText(array $breakdown): string
{
    $names = [];
    foreach ($breakdown as $g) {
        if ($g['supplier_id'] === null) continue;
        $names[] = $g['supplier_name'];
    }
    return implode(' / ', $names);
}

function handle_getQuoteSupplierBreakdown(PDO $pdo, array $input): void
{
    $qid = (int) ($input['quote_id'] ?? $input['id'] ?? 0);
    if (!$qid) jsonError('请指定报价单');
    $st = $pdo->prepare("SELECT currency FROM customer_quotes WHERE id = ?");
    $st->execute([$qid]);
    $cur = (string) ($st->fetchColumn() ?: 'IDR');
    $bd = _quoteSupplierBreakdown($pdo, $qid);
    jsonOk([
        'currency' => $cur,
        'suppliers' => $bd,
        'supplier_count' => count(array_filter($bd, fn ($g) => $g['supplier_id'] !== null)),
        'summary' => _supplierSummaryText($bd),
    ]);
}

/**
 * 快速开发票：跳过派单/供应商报价环节，直接客户+明细 → 询价(won)+报价(draft)+发票
 * 输入：customer_id, currency, tax_included, tax_rate, items[{product_name, spec, qty, unit, sell_price, brand, model}]
 */
function handle_quickCreateInvoice(PDO $pdo, array $input, array $user): void
{
    $cid = (int) ($input['customer_id'] ?? 0);
    if ($cid <= 0) jsonError('请选择客户');
    $st = $pdo->prepare("SELECT id, name FROM customers WHERE id = ?");
    $st->execute([$cid]);
    $cust = $st->fetch();
    if (!$cust) jsonError('客户不存在');

    $items = $input['items'] ?? [];
    if (!is_array($items) || empty($items)) jsonError('请至少填一行明细');

    $valid = [];
    foreach ($items as $it) {
        $name = trim((string) ($it['product_name'] ?? ''));
        $qty = (float) ($it['qty'] ?? 0);
        $sell = (float) ($it['sell_price'] ?? 0);
        if ($name === '' || $qty <= 0 || $sell <= 0) continue;
        $valid[] = [
            'product_name' => $name,
            'spec' => (string) ($it['spec'] ?? ''),
            'unit' => (string) ($it['unit'] ?? '件') ?: '件',
            'qty' => $qty,
            'sell_price' => $sell,
            'brand' => (string) ($it['brand'] ?? ''),
            'model' => (string) ($it['model'] ?? ''),
            'show_brand' => isset($it['show_brand']) ? (int) (bool) $it['show_brand'] : 1,
            'lead_time' => (string) ($it['lead_time'] ?? ''),
            'remark' => (string) ($it['remark'] ?? ''),
        ];
    }
    if (empty($valid)) jsonError('明细行需有产品名 / 数量 / 单价');

    $taxIncluded = isset($input['tax_included']) ? (int) (bool) $input['tax_included'] : 1;
    $taxRate = isset($input['tax_rate']) ? (float) $input['tax_rate'] : 0.11;
    $currency = strtoupper((string) ($input['currency'] ?? 'IDR'));
    if (!in_array($currency, ['IDR', 'CNY'], true)) $currency = 'IDR';

    $pdo->beginTransaction();
    try {
        // 1. 创建一个最小询价单（标记 won 状态，表示无需后续流程）
        $inqNo = nextInquiryNo($pdo);
        $title = '直接开票 - ' . $cust['name'] . ' - ' . date('Y-m-d');
        $pdo->prepare("INSERT INTO inquiries
            (no, customer_id, title, status, remark, created_by, tax_included, tax_rate, currency)
            VALUES (?, ?, ?, 'won', ?, ?, ?, ?, ?)")
            ->execute([$inqNo, $cid, $title, '快速开票自动创建', (int) $user['id'], $taxIncluded, $taxRate, $currency]);
        $iid = (int) $pdo->lastInsertId();

        // 2. 询价明细
        $insIi = $pdo->prepare("INSERT INTO inquiry_items
            (inquiry_id, line_no, product_name, spec, unit, qty, remark)
            VALUES (?, ?, ?, ?, ?, ?, ?)");
        $iiIds = [];
        foreach ($valid as $idx => $v) {
            $insIi->execute([$iid, $idx + 1, $v['product_name'], $v['spec'], $v['unit'], $v['qty'], $v['remark']]);
            $iiIds[] = (int) $pdo->lastInsertId();
        }

        // 3. 客户报价
        $cqNo = nextCustomerQuoteNo($pdo);
        $total = 0.0;
        foreach ($valid as $v) $total += $v['sell_price'] * $v['qty'];
        $validUntil = !empty($input['valid_until'])
            ? (string) $input['valid_until']
            : date('Y-m-d H:i:s', strtotime('+30 days'));
        $productionCycle = (string) ($input['production_cycle'] ?? '');
        $pdo->prepare("INSERT INTO customer_quotes
            (no, inquiry_id, customer_id, status, markup_strategy, total, valid_until, remark, created_by,
             tax_included, tax_rate, currency, production_cycle)
            VALUES (?, ?, ?, 'draft', ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $cqNo, $iid, $cid,
                json_encode(['type' => 'direct'], JSON_UNESCAPED_UNICODE),
                $total, $validUntil,
                (string) ($input['remark'] ?? ''),
                (int) $user['id'],
                $taxIncluded, $taxRate, $currency, $productionCycle,
            ]);
        $qid = (int) $pdo->lastInsertId();

        // 4. 客户报价明细（cost_price = sell_price，markup = 0；品牌按 show_brand 决定是否展示）
        $insCq = $pdo->prepare("INSERT INTO customer_quote_items
            (quote_id, inquiry_item_id, source_supplier_quote_item_id, show_brand, brand_display, model_display,
             product_name, spec, unit, qty, cost_price, sell_price, markup_amount, remark)
            VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)");
        foreach ($valid as $idx => $v) {
            $insCq->execute([
                $qid, $iiIds[$idx], $v['show_brand'],
                $v['brand'], $v['model'],
                $v['product_name'], $v['spec'], $v['unit'], $v['qty'],
                $v['sell_price'], $v['sell_price'],
                $v['remark'],
            ]);
        }

        // 5. 开发票（可选覆盖收款账户）
        $invNo = _nextInvoiceNo($pdo);
        $dueDays = max(0, (int) getSetting($pdo, 'invoice_due_days', '7'));
        $issuedAt = date('Y-m-d H:i:s');
        $dueAt = date('Y-m-d 23:59:59', strtotime("+{$dueDays} days"));
        // 第三条会写 invoice_no 的路径，同样接快照（20260809-08）。
        // 路由在 handler.php:141 是通的，虽然 UI 入口随 Quotes.tsx 下线了。
        $snap = _buildInvoiceSnapshot($pdo, (int) ($input['account_id'] ?? 0), [
            'bank_name' => (string) ($input['bank_name'] ?? ''),
            'bank_account_no' => (string) ($input['bank_account_no'] ?? ''),
            'bank_account_name' => (string) ($input['bank_account_name'] ?? ''),
            'bank_swift' => (string) ($input['bank_swift'] ?? ''),
        ]);
        $pdo->prepare("UPDATE customer_quotes
            SET invoice_no = ?, invoice_issued_at = ?, invoice_due_at = ?,
                invoice_bank_name = ?, invoice_bank_account_no = ?,
                invoice_bank_account_name = ?, invoice_bank_swift = ?,
                invoice_bank_branch = ?,
                invoice_entity_id = ?, invoice_entity_name = ?, invoice_entity_tax_no = ?,
                invoice_entity_address = ?, invoice_entity_phone = ?, invoice_entity_logo_path = ?,
                invoice_account_id = ?,
                updated_at = datetime('now','localtime')
            WHERE id = ?")
            ->execute([
                $invNo, $issuedAt, $dueAt,
                $snap['invoice_bank_name'], $snap['invoice_bank_account_no'],
                $snap['invoice_bank_account_name'], $snap['invoice_bank_swift'],
                $snap['invoice_bank_branch'],
                $snap['invoice_entity_id'], $snap['invoice_entity_name'], $snap['invoice_entity_tax_no'],
                $snap['invoice_entity_address'], $snap['invoice_entity_phone'], $snap['invoice_entity_logo_path'],
                $snap['invoice_account_id'],
                $qid,
            ]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonError('生成失败：' . $e->getMessage(), 500);
    }

    opLog($pdo, 'customer_quote', $qid, 'quick_create_invoice', $invNo, (int) $user['id']);
    jsonOk([
        'quote_id' => $qid,
        'quote_no' => $cqNo,
        'invoice_no' => $invNo,
        'invoice_due_at' => $dueAt,
        'total' => $total,
    ]);
}

/**
 * 一键转换供应商报价 → 星选报价单
 * 输入：file（image/PDF/Excel）+ customer_id + 货币/税点 + 加价% + 供应商名
 * 输出：建好的客户报价 quote_id，可立即打印为星选抬头的报价单
 */
function handle_convertSupplierQuote(PDO $pdo, array $input, array $user): void
{
    $cid = (int) ($_POST['customer_id'] ?? 0);
    if (!$cid) jsonError('请选择客户');
    $st = $pdo->prepare("SELECT id, name FROM customers WHERE id = ?");
    $st->execute([$cid]);
    $cust = $st->fetch();
    $st->closeCursor();   // 下面要等 AI 几十秒，不关游标会占着读事务，等完再写库就报 database is locked
    if (!$cust) jsonError('客户不存在');

    // 两种输入：① 文件上传 ② 直接粘贴文本
    $hasFile = !empty($_FILES['file']) && is_uploaded_file($_FILES['file']['tmp_name']);
    $pastedText = trim((string) ($_POST['text'] ?? ''));
    if (!$hasFile && $pastedText === '') {
        jsonError('请上传文件或粘贴报价文本');
    }
    $f = null;
    $mime = '';
    $name = '文本输入';
    $isImage = false;
    $isPdf = false;
    if ($hasFile) {
        $f = $_FILES['file'];
        if ((int) $f['error'] !== UPLOAD_ERR_OK) jsonError('上传失败');
        if ((int) $f['size'] > 30 * 1024 * 1024) jsonError('文件不能超过 30MB');
        $mime = _aiDetectMime($f['tmp_name'], (string) $f['name']);
        $name = (string) $f['name'];
        $isImage = in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true);
        $isPdf = $mime === 'application/pdf' || str_ends_with(strtolower($name), '.pdf');
        if (!$isImage && !$isPdf && !str_ends_with(strtolower($name), '.xlsx') && !str_ends_with(strtolower($name), '.csv')) {
            jsonError('请上传图片 / PDF / Excel / CSV');
        }
    }

    $cfg = _aiOpenaiCfg($pdo);
    if (!$cfg) jsonError('AI 未配置，请到「系统设置」填 OpenAI API Key', 503);

    $sysPrompt = "你是建材报价单识别助手。请把供应商发来的报价单逐行提取出来。\n\n"
        . "**输出严格 JSON**：{\"items\":[{...},...], \"remark\":\"\", \"supplier_name\":\"\", \"currency\":\"IDR/CNY\", \"tax_included\":1或0, \"tax_rate\":0-1之间的小数}\n\n"
        . "每行 item 字段：\n"
        . "- product_name: 产品名称\n"
        . "- spec: 规格/型号/尺寸/颜色等参数（如 'NYA -0.6/1kv-1*25' / '526 米' / '0.4，颜色白灰'）\n"
        . "- qty: 数量（数字）\n"
        . "- unit: 单位（米/支/件/套/包/卷/张/PCS 等）\n"
        . "- unit_price: 单价（数字，按报价单原本含/不含税口径，不区分。下面 tax_included 字段会标明）\n"
        . "- total_price: 行金额（数字 = qty × unit_price）\n"
        . "- remark: 行备注（如 '岩棉80克'）\n\n"
        . "顶层字段：\n"
        . "- remark: 整体备注（付款、交货、有效期、收款账户等）\n"
        . "- supplier_name: 报价方（公司名）\n"
        . "- currency: 默认 IDR；若价格符号是 ¥ 或 RMB，则 CNY\n"
        . "- tax_included: 单价是否含税（'含税价' 'inc tax' 'PPN included' → 1；'不含税' 'ex tax' 'PPN belum' → 0；不明确默认 1）\n"
        . "- tax_rate: 印尼通常 0.11，其他常见 0.13 / 0.06；不明确填 0.11\n\n"
        . "规则：千分位逗号去掉；跳过表头、合计、PPN、税额、总计行；备注里如果有产品颜色/厚度/材质等参数，可写到 spec 里。\n"
        . "不输出 markdown 或解释，只输出 JSON。";

    // 提取（按输入类型分流）
    if (!$hasFile) {
        // 纯文本输入
        $text = $pastedText;
        if (mb_strlen($text) > 30000) $text = mb_substr($text, 0, 30000);
        $resp = _aiCallOpenAI($cfg, [
            ['role' => 'system', 'content' => $sysPrompt],
            ['role' => 'user', 'content' => "供应商粘贴的报价文本：\n{$text}"],
        ], ['model' => $cfg['vision_model']]);
    } elseif ($isImage) {
        $bin = file_get_contents($f['tmp_name']);
        $dataUrl = 'data:' . $mime . ';base64,' . base64_encode($bin);
        $resp = _aiCallOpenAI($cfg, [
            ['role' => 'system', 'content' => $sysPrompt],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => '请识别这张供应商报价单'],
                ['type' => 'image_url', 'image_url' => ['url' => $dataUrl, 'detail' => 'high']],
            ]],
        ], ['model' => $cfg['vision_model']]);
    } elseif ($isPdf) {
        // PDF：优先转图走 vision（最准确）；转图失败 fallback 文字抽取
        require_once __DIR__ . '/order.php';
        $imgDiag = '';
        $imgUrls = _pdfToImageDataUrls($f['tmp_name'], 4, $imgDiag);
        if (!empty($imgUrls)) {
            $content = [['type' => 'text', 'text' => '这是 PDF 转出的图，请逐行识别报价单内的产品。']];
            foreach ($imgUrls as $u) {
                $content[] = ['type' => 'image_url', 'image_url' => ['url' => $u, 'detail' => 'high']];
            }
            $resp = _aiCallOpenAI($cfg, [
                ['role' => 'system', 'content' => $sysPrompt],
                ['role' => 'user', 'content' => $content],
            ], ['model' => $cfg['vision_model']]);
        } else {
            // 转图失败 → 走文字抽取
            $text = _aiReadPdfAsText($f['tmp_name']);
            if (trim($text) === '') {
                jsonError('PDF 解析失败（vision 和文字抽取都没成功）。诊断：' . $imgDiag . '。请截图后上传，或转为 Excel。', 500);
            }
            $resp = _aiCallOpenAI($cfg, [
                ['role' => 'system', 'content' => $sysPrompt],
                ['role' => 'user', 'content' => "供应商报价单文本（PDF 抽取）：\n{$text}"],
            ], ['model' => $cfg['vision_model']]);
        }
    } else {
        // Excel / CSV
        $text = _aiExtractTextFromUpload($f['tmp_name'], $mime, $name);
        if (trim($text) === '') jsonError('无法解析该文件');
        if (mb_strlen($text) > 30000) $text = mb_substr($text, 0, 30000);
        $resp = _aiCallOpenAI($cfg, [
            ['role' => 'system', 'content' => $sysPrompt],
            ['role' => 'user', 'content' => "供应商报价单文本：\n{$text}"],
        ], ['model' => $cfg['vision_model']]);
    }

    $content = (string) ($resp['choices'][0]['message']['content'] ?? '');
    $parsed = json_decode($content, true);
    if (!is_array($parsed) || empty($parsed['items'])) {
        jsonError('AI 没识别到产品行：' . substr($content, 0, 300), 500);
    }

    // 提取 PDF 嵌入图片（若是 PDF）
    $extractedImages = [];
    if ($isPdf) {
        $extractedImages = _extractPdfImages($f['tmp_name']);
    }

    // 字段标准化
    $items = [];
    foreach ($parsed['items'] as $it) {
        $itemName = trim((string) ($it['product_name'] ?? ''));
        if ($itemName === '') continue;
        $items[] = [
            'product_name' => $itemName,
            'spec' => (string) ($it['spec'] ?? ''),
            'qty' => (float) ($it['qty'] ?? 1) ?: 1,
            'unit' => (string) ($it['unit'] ?? '件') ?: '件',
            'unit_price' => (float) ($it['unit_price'] ?? 0),
            'total_price' => (float) ($it['total_price'] ?? 0),
            'remark' => (string) ($it['remark'] ?? ''),
        ];
    }
    if (empty($items)) jsonError('识别后没有有效产品行');

    // 货币 / 税点（用户可在前端覆盖）
    $currency = strtoupper((string) ($_POST['currency'] ?? $parsed['currency'] ?? 'IDR'));
    if (!in_array($currency, ['IDR', 'CNY'], true)) $currency = 'IDR';
    $taxIncluded = isset($_POST['tax_included']) ? (int) (bool) $_POST['tax_included']
                  : (int) (bool) ($parsed['tax_included'] ?? 1);
    $taxRate = isset($_POST['tax_rate']) ? (float) $_POST['tax_rate']
              : (float) ($parsed['tax_rate'] ?? 0.11);
    $markupPct = (float) ($_POST['markup_pct'] ?? 0);
    $supplierName = (string) ($_POST['supplier_name'] ?? $parsed['supplier_name'] ?? '');

    // 应用加价（按行加价 markupPct%）
    $totalAmount = 0;
    foreach ($items as &$it) {
        $sellPrice = $it['unit_price'] * (1 + $markupPct / 100);
        $it['sell_price'] = $sellPrice;
        $lineTotal = $sellPrice * $it['qty'];
        $totalAmount += $lineTotal;
    }
    unset($it);

    $pdo->beginTransaction();
    try {
        // 1) 询价
        $inqNo = nextInquiryNo($pdo);
        $now = date('Y-m-d H:i:s');
        $inqTitle = '转换供应商报价' . ($supplierName ? ' - ' . $supplierName : '');
        $pdo->prepare("INSERT INTO inquiries
            (no, customer_id, title, status, remark, created_by, tax_included, tax_rate, currency, created_at, updated_at)
            VALUES (?, ?, ?, 'quoted', ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $inqNo, $cid, $inqTitle,
                (string) ($_POST['remark'] ?? $parsed['remark'] ?? ''),
                (int) $user['id'],
                $taxIncluded, $taxRate, $currency,
                $now, $now,
            ]);
        $iid = (int) $pdo->lastInsertId();

        $insIi = $pdo->prepare("INSERT INTO inquiry_items
            (inquiry_id, line_no, product_name, spec, unit, qty, remark)
            VALUES (?, ?, ?, ?, ?, ?, ?)");
        $iiIds = [];
        foreach ($items as $idx => $it) {
            $insIi->execute([$iid, $idx + 1, $it['product_name'], $it['spec'], $it['unit'], $it['qty'], $it['remark']]);
            $iiIds[] = (int) $pdo->lastInsertId();
        }

        // 2) 客户报价
        $cqNo = nextCustomerQuoteNo($pdo);
        $validUntil = date('Y-m-d 23:59:59', strtotime('+7 days'));
        $pdo->prepare("INSERT INTO customer_quotes
            (no, inquiry_id, customer_id, status, markup_strategy, total, valid_until, remark, created_by,
             tax_included, tax_rate, currency, production_cycle, created_at, updated_at)
            VALUES (?, ?, ?, 'draft', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $cqNo, $iid, $cid,
                json_encode(['type' => 'converted_from_supplier', 'markup_pct' => $markupPct, 'supplier' => $supplierName], JSON_UNESCAPED_UNICODE),
                $totalAmount, $validUntil,
                (string) ($_POST['remark'] ?? $parsed['remark'] ?? ''),
                (int) $user['id'],
                $taxIncluded, $taxRate, $currency,
                (string) ($_POST['production_cycle'] ?? ''),
                $now, $now,
            ]);
        $qid = (int) $pdo->lastInsertId();

        $insCq = $pdo->prepare("INSERT INTO customer_quote_items
            (quote_id, inquiry_item_id, source_supplier_quote_item_id, show_brand, brand_display, model_display,
             product_name, spec, unit, qty, cost_price, sell_price, markup_amount, remark)
            VALUES (?, ?, NULL, 1, '', '', ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($items as $idx => $it) {
            $insCq->execute([
                $qid, $iiIds[$idx],
                $it['product_name'], $it['spec'], $it['unit'], $it['qty'],
                $it['unit_price'], $it['sell_price'],
                $it['sell_price'] - $it['unit_price'],
                $it['remark'],
            ]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonError('生成失败：' . $e->getMessage(), 500);
    }

    opLog($pdo, 'customer_quote', $qid, 'convert_supplier_quote',
        $cqNo . ' from ' . $name . ' (' . count($items) . ' 行, 加价 ' . $markupPct . '%)',
        (int) $user['id']);

    jsonOk([
        'quote_id' => $qid,
        'quote_no' => $cqNo,
        'inquiry_id' => $iid,
        'inquiry_no' => $inqNo,
        'total' => $totalAmount,
        'items_count' => count($items),
        'extracted_images' => $extractedImages,
        'detected' => [
            'supplier_name' => $supplierName,
            'currency' => $currency,
            'tax_included' => $taxIncluded,
            'tax_rate' => $taxRate,
        ],
    ]);
}

/** 从 PDF 提取嵌入图片（pdfimages -j），返回公开 URL 数组 */
function _extractPdfImages(string $pdfPath): array
{
    $bin = _findShellCommand('pdfimages');
    if ($bin === '') return [];
    $tmpDir = sys_get_temp_dir() . '/xx_pdfimg_' . substr(md5($pdfPath . microtime(true)), 0, 8);
    @mkdir($tmpDir, 0775, true);
    $prefix = $tmpDir . '/img';
    @exec(escapeshellarg($bin) . ' -j -png ' . escapeshellarg($pdfPath) . ' ' . escapeshellarg($prefix) . ' 2>/dev/null', $out, $code);

    $files = array_merge(
        glob($prefix . '*.jpg') ?: [],
        glob($prefix . '*.png') ?: []
    );
    if (empty($files)) {
        @rmdir($tmpDir);
        return [];
    }
    sort($files);

    $publicBase = __DIR__ . '/../../storage/converted/' . date('Ymd');
    if (!is_dir($publicBase)) @mkdir($publicBase, 0775, true);
    $publicUrls = [];
    foreach ($files as $i => $src) {
        if ($i >= 20) break; // 最多 20 张
        $size = @filesize($src);
        if ($size === false || $size < 2048) { @unlink($src); continue; } // 小于 2KB 多半是噪声
        $ext = pathinfo($src, PATHINFO_EXTENSION);
        $destName = date('His') . '_' . substr(md5($src . rand()), 0, 8) . '.' . $ext;
        $dest = $publicBase . '/' . $destName;
        if (@rename($src, $dest)) {
            $publicUrls[] = '/storage/converted/' . date('Ymd') . '/' . $destName;
        }
    }
    // 清理临时目录
    foreach (glob($tmpDir . '/*') ?: [] as $r) @unlink($r);
    @rmdir($tmpDir);

    return $publicUrls;
}

function _nextInvoiceNo(PDO $pdo): string
{
    $prefix = trim((string) getSetting($pdo, 'invoice_no_prefix', 'INV')) ?: 'INV';
    $datePart = date('Ymd');
    $like = $prefix . $datePart . '%';
    $st = $pdo->prepare("SELECT invoice_no FROM customer_quotes
        WHERE invoice_no LIKE ? ORDER BY invoice_no DESC LIMIT 1");
    $st->execute([$like]);
    $last = (string) $st->fetchColumn();
    $seq = 1;
    if ($last !== '') {
        $tail = substr($last, strlen($prefix . $datePart));
        $seq = (int) $tail + 1;
    }
    return $prefix . $datePart . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
}

/**
 * 系统里是否存在「可选」的收款账户 = 启用账户 + 其所属主体也启用。
 * 口径必须和前端开票弹窗一致：前端只列启用主体下的启用账户，
 * 若这里只看 payment_accounts.status，会出现「账户启用但主体停用 → 前端选不到、后端又硬拦」的死锁。
 */
function _hasSelectablePaymentAccount(PDO $pdo): bool
{
    $n = $pdo->query("SELECT COUNT(*) FROM payment_accounts a
        JOIN payment_entities e ON e.id = a.entity_id
        WHERE a.status = 'active' AND e.status = 'active'")->fetchColumn();
    return (int) $n > 0;
}

/**
 * 组装发票的「收款主体 + 银行账户」快照（20260809-08）。
 *
 * 所有会产生 invoice_no 的路径都必须过这里，口径才一致：
 *   - issueInvoice（正常开票，06 号单的闸门要求有可选账户时必须选）
 *   - importHistoricalOrder / importHistoricalOrdersBatch（补录历史订单）
 *
 * 取值优先级：选中的收款账户 > 调用方显式传的银行字段 > 当前 system_settings。
 *
 * **为什么没选账户也要落库而不是留空**：留空的话打印页会回落到读当前
 * system_settings（InvoicePrint 的 `data.invoice_entity_name || settings.company_name`），
 * 于是这张发票会跟着设置漂——改一次公司抬头，历史发票重打就变样，
 * 客户手上那份对不上。发票是对外正式单据，必须从出生就冻结。
 * 这正是 07 号单在补的历史债，本函数保证不再产生新的。
 *
 * @param int   $accountId payment_accounts.id，0 表示没选
 * @param array $override  调用方显式给的银行字段（bank_name / bank_account_no /
 *                         bank_account_name / bank_swift），空串视为没给
 * @return array 键名与 customer_quotes 的快照列一一对应
 */
/**
 * 发票的「买方 + 金额」快照（与卖方的 _buildInvoiceSnapshot 对称）。
 *
 * - amount：调用方传 invoice_amount 就按它开（部分开票，如首款 50%），
 *   不传 / 非正数 / 超过报价单总额，一律回落成全额，避免开出比合同还大的发票。
 * - customer：调用方传了就用传的，否则取客户档案当前值。
 *   发票是对外正式单据，抬头必须冻结在开票那一刻（06/07/08 号单的老教训）。
 */
function _buildInvoiceCustomerSnapshot(PDO $pdo, array $quote, array $input): array
{
    $total = (float) ($quote['total'] ?? 0);
    // 回落顺序：本次传入 > 这张票已有的快照 > 报价单总额。
    // 中间那层不能省：重开发票只为了换银行账户时，不传金额不该把原来的部分开票金额冲回全额。
    // 但只在「这张发票还有效」时才沿用快照：作废后重开必须按新的报价总额（20261113 事故：
    // 改了 5 次明细，每次重开都沿用第一次的 4,300,000，客户收到的发票少开了一半多）
    $stored = !empty($quote['invoice_no']) ? (float) ($quote['invoice_amount'] ?? 0) : 0.0;
    $amount = isset($input['invoice_amount']) ? (float) $input['invoice_amount'] : $stored;
    if ($amount <= 0 || ($total > 0 && $amount > $total + 0.005)) $amount = $total;

    $st = $pdo->prepare("SELECT name, company, tax_no, address, phone FROM customers WHERE id = ?");
    $st->execute([(int) ($quote['customer_id'] ?? 0)]);
    $c = $st->fetch() ?: [];

    // 同理：传入 > 已有快照 > 客户档案当前值
    $pick = function (string $key, string $snapKey, string $fallback) use ($input, $quote, $c): string {
        if (array_key_exists($key, $input)) return trim((string) $input[$key]);
        $snap = trim((string) ($quote[$snapKey] ?? ''));
        if ($snap !== '') return $snap;
        return (string) ($c[$fallback] ?? '');
    };

    return [
        'amount' => $amount,
        'customer' => [
            'name' => $pick('customer_name', 'invoice_customer_name', 'company') ?: (string) ($c['name'] ?? ''),
            'tax_no' => $pick('customer_tax_no', 'invoice_customer_tax_no', 'tax_no'),
            'address' => $pick('customer_address', 'invoice_customer_address', 'address'),
            'phone' => $pick('customer_phone', 'invoice_customer_phone', 'phone'),
        ],
    ];
}

function _buildInvoiceSnapshot(PDO $pdo, int $accountId, array $override = []): array
{
    // 1) 选了账户：以账户 + 其所属主体为准，最高优先级
    if ($accountId > 0) {
        $st = $pdo->prepare("SELECT a.*, e.name AS e_name, e.tax_no AS e_tax_no, e.address AS e_address,
                                    e.phone AS e_phone, e.logo_path AS e_logo_path
                             FROM payment_accounts a
                             LEFT JOIN payment_entities e ON e.id = a.entity_id
                             WHERE a.id = ?");
        $st->execute([$accountId]);
        $acc = $st->fetch();
        if (!$acc) jsonError('收款账户不存在', 404);
        return [
            'invoice_entity_id' => (int) $acc['entity_id'],
            'invoice_entity_name' => (string) ($acc['e_name'] ?? ''),
            'invoice_entity_tax_no' => (string) ($acc['e_tax_no'] ?? ''),
            'invoice_entity_address' => (string) ($acc['e_address'] ?? ''),
            'invoice_entity_phone' => (string) ($acc['e_phone'] ?? ''),
            'invoice_entity_logo_path' => (string) ($acc['e_logo_path'] ?? ''),
            'invoice_account_id' => $accountId,
            'invoice_bank_name' => (string) $acc['bank_name'],
            'invoice_bank_account_no' => (string) $acc['account_number'],
            'invoice_bank_account_name' => (string) $acc['account_name'],
            'invoice_bank_swift' => (string) $acc['swift'],
            'invoice_bank_branch' => (string) $acc['branch'],
        ];
    }

    // 2) 没选账户：调用方给什么用什么，剩下的从当前系统设置冻结进来
    $pick = fn(string $k) => trim((string) ($override[$k] ?? ''));
    return [
        'invoice_entity_id' => null,
        'invoice_entity_name' => getSetting($pdo, 'company_name', ''),
        'invoice_entity_tax_no' => '',
        'invoice_entity_address' => getSetting($pdo, 'company_address', ''),
        'invoice_entity_phone' => getSetting($pdo, 'company_phone', ''),
        'invoice_entity_logo_path' => getSetting($pdo, 'pdf_logo_path', ''),
        'invoice_account_id' => null,
        'invoice_bank_name' => $pick('bank_name') ?: getSetting($pdo, 'bank_name', ''),
        'invoice_bank_account_no' => $pick('bank_account_no') ?: getSetting($pdo, 'bank_account_no', ''),
        'invoice_bank_account_name' => $pick('bank_account_name') ?: getSetting($pdo, 'bank_account_name', ''),
        'invoice_bank_swift' => $pick('bank_swift') ?: getSetting($pdo, 'bank_swift', ''),
        'invoice_bank_branch' => '',
    ];
}

function handle_issueInvoice(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('请指定报价单');
    $st = $pdo->prepare("SELECT * FROM customer_quotes WHERE id = ?");
    $st->execute([$id]);
    $q = $st->fetch();
    if (!$q) jsonError('报价单不存在', 404);

    // 已开过就直接返回原发票号（幂等），但允许更新银行账户快照
    $alreadyIssued = !empty($q['invoice_no']);

    // 可选覆盖收款账户（不传则用系统默认，留空快照即可）
    $bankName = (string) ($input['bank_name'] ?? '');
    $bankNo = (string) ($input['bank_account_no'] ?? '');
    $bankHolder = (string) ($input['bank_account_name'] ?? '');
    $bankSwift = (string) ($input['bank_swift'] ?? '');

    $accountId = (int) ($input['account_id'] ?? 0);

    /* 收款渠道（20261001）：这笔钱走哪条线，开票时必须说清楚。
     * factory = 客户直接打款给工厂/供应商（我们不过账）
     * private = 对私付款    company = 对公付款
     *
     * factory 这条最要紧：发票上印了我们的收款账号，客户可能真打过来，
     * 就变成我们代收了，和当初谈好的不是一回事。所以这种情况下面会清掉账户快照。
     */
    // 20261112：对私拆成 private_idr / private_cny；老值 private 按币种归
    $payChannel = normPaymentChannel($input['payment_channel'] ?? ($q['payment_channel'] ?? ''), (string) ($q['currency'] ?? 'IDR'));
    // 没传账户就用开单时选定的那个
    // 只在首次开票时补：重开 / 幂等读不能因为这里补了账户就触发整套快照重写
    if (!$accountId && !$alreadyIssued && $payChannel !== 'factory' && !empty($q['payment_account_id'])) $accountId = (int) $q['payment_account_id'];

    // 兜底闸门（20260808-06）：系统里有可选账户时，不许开出没有主体快照的发票。
    // 前端弹窗是第一道，这里是第二道——只靠前端，换个调用方就绕过去了。
    // 只拦「会写库」的调用：纯幂等读（已开票且什么都没传）保持原样返回，不产生副作用。
    $willWrite = !$alreadyIssued
        || $bankName !== '' || $bankNo !== '' || $bankHolder !== '' || $bankSwift !== '';
    // 客户直接打款给工厂：这笔钱不经我们的手，自然不需要也不应该选我们的收款账户
    if (!$accountId && $willWrite && $payChannel !== 'factory' && _hasSelectablePaymentAccount($pdo)) {
        jsonError('请选择收款账户：系统已配置启用的收款主体 / 账户，开票必须指定其中一个，否则发票上的抬头、税号、银行信息会是空的。');
    }

    // 快照统一走公共函数（20260809-08）：选了账户以账户为准，没选则用调用方传的银行字段，
    // 再兜底到当前 system_settings——不留空，避免这张发票以后跟着设置漂。
    $snap = _buildInvoiceSnapshot($pdo, $accountId, [
        'bank_name' => $bankName,
        'bank_account_no' => $bankNo,
        'bank_account_name' => $bankHolder,
        'bank_swift' => $bankSwift,
    ]);
    $bankName = $snap['invoice_bank_name'];
    $bankNo = $snap['invoice_bank_account_no'];
    $bankHolder = $snap['invoice_bank_account_name'];
    $bankSwift = $snap['invoice_bank_swift'];

    // 客户直接打款给工厂：发票上绝不能出现我们的收款账号。
    // 印了，客户十有八九就打过来了 —— 那就成了我们代收，和谈好的不是一回事，
    // 还会多出一笔要退给工厂的钱。主体抬头保留（发票还是我们开的），只清账户。
    if ($payChannel === 'factory') {
        $bankName = $bankNo = $bankHolder = $bankSwift = '';
    }
    $entitySnap = [
        'entity_id' => $snap['invoice_entity_id'],
        'name' => $snap['invoice_entity_name'],
        'tax_no' => $snap['invoice_entity_tax_no'],
        'address' => $snap['invoice_entity_address'],
        'phone' => $snap['invoice_entity_phone'],
        'logo_path' => $snap['invoice_entity_logo_path'],
        'account_id' => $snap['invoice_account_id'],
        'branch' => $snap['invoice_bank_branch'],
    ];

    // 开票金额 + 买方抬头快照。
    // 金额：不传＝按报价单全额；传了就是部分开票（首款 50% 只开 50% 那种）。
    // 买方：卖方主体早就快照了，买方一直现读 customers——客户改名后历史发票会跟着漂，这里一并冻结。
    // 开票前先对账：报价总额和明细、订单金额对不上，一律不许开（写库之前）
    moneyAuditRequireClean($pdo, $id);
    $invSnap = _buildInvoiceCustomerSnapshot($pdo, $q, $input);
    // 部分开票必须明确确认：开票金额小于报价总额时，没带 confirm_partial 一律拒绝（写库之前）
    $qTotal = (float) ($q['total'] ?? 0);
    if (isset($input['invoice_amount']) && $qTotal > 0 && $invSnap['amount'] < $qTotal - 0.005 && empty($input['confirm_partial'])) {
        jsonError(sprintf('开票金额 %s 小于报价总额 %s（只开 %.1f%%）。确认是部分开票（比如只开定金）吗？',
            number_format($invSnap['amount']), number_format($qTotal), $invSnap['amount'] / $qTotal * 100), 409);
    }

    /* PPh 23 预扣（20261101）：开票时可选「不扣 / 扣 2%」。
     * 按 DPP（不含 PPN 的金额）算 —— 价内含税时先把 PPN 剥掉。
     * 只在本次请求带了 pph_rate 时才写，避免「只改个银行账户」的重开把已选的 PPh 冲掉。
     */
    if (array_key_exists('pph_rate', $input)) {
        $pphRate = (float) $input['pph_rate'];
        if (!in_array($pphRate, [0.0, 0.02], true)) $pphRate = 0.0;
        $base = (float) $invSnap['amount'];
        $tr = (float) ($q['tax_rate'] ?? 0);
        $dpp = ($tr > 0 && (int) ($q['tax_included'] ?? 1)) ? $base / (1 + $tr) : $base;
        $pphAmount = round($dpp * $pphRate, 2);
        $pdo->prepare("UPDATE customer_quotes SET invoice_pph_rate = ?, invoice_pph_amount = ? WHERE id = ?")
            ->execute([$pphRate, $pphAmount, $id]);
    }

    // 记下这张票是不是「确认过的部分开票」：对账时没确认过的部分票会报警
    $isPartial = $qTotal > 0 && $invSnap['amount'] < $qTotal - 0.005 ? 1 : 0;
    $pdo->prepare("UPDATE customer_quotes SET invoice_partial = ? WHERE id = ?")->execute([$isPartial, $id]);
    // 发票语言：中文 cn / 英文 en / 印尼文 id
    if (in_array($input['invoice_lang'] ?? '', ['cn', 'en', 'id'], true)) {
        $pdo->prepare("UPDATE customer_quotes SET invoice_lang = ? WHERE id = ?")->execute([$input['invoice_lang'], $id]);
    }

    if ($alreadyIssued) {
        // 已开过，仅更新银行账户字段（如果传了）
        // 重开：银行/主体、开票金额、买方抬头，改了任意一项都要落库
        $touchedInvoice = array_key_exists('invoice_amount', $input)
            || array_key_exists('customer_name', $input)
            || array_key_exists('customer_tax_no', $input)
            || array_key_exists('customer_address', $input)
            || array_key_exists('customer_phone', $input);
        if ($bankName !== '' || $bankNo !== '' || $bankHolder !== '' || $bankSwift !== '' || $accountId || $touchedInvoice) {
            $pdo->prepare("UPDATE customer_quotes SET payment_channel = ? WHERE id = ?")
                ->execute([$payChannel, $id]);
            $pdo->prepare("UPDATE customer_quotes
                SET invoice_bank_name = ?, invoice_bank_account_no = ?,
                    invoice_bank_account_name = ?, invoice_bank_swift = ?,
                    invoice_entity_id = ?, invoice_entity_name = ?, invoice_entity_tax_no = ?,
                    invoice_entity_address = ?, invoice_entity_phone = ?, invoice_entity_logo_path = ?,
                    invoice_account_id = ?, invoice_bank_branch = ?,
                    invoice_amount = ?, invoice_customer_name = ?, invoice_customer_tax_no = ?,
                    invoice_customer_address = ?, invoice_customer_phone = ?,
                    updated_at = datetime('now','localtime')
                WHERE id = ?")->execute([
                    $bankName, $bankNo, $bankHolder, $bankSwift,
                    $entitySnap['entity_id'], $entitySnap['name'], $entitySnap['tax_no'],
                    $entitySnap['address'], $entitySnap['phone'], $entitySnap['logo_path'],
                    $entitySnap['account_id'], $entitySnap['branch'],
                    $invSnap['amount'], $invSnap['customer']['name'], $invSnap['customer']['tax_no'],
                    $invSnap['customer']['address'], $invSnap['customer']['phone'],
                    $id,
                ]);
            opLog($pdo, 'customer_quote', $id, 'update_invoice_bank', $bankName . '/' . $bankNo, (int) $user['id']);
        }
        jsonOk([
            'invoice_no' => $q['invoice_no'],
            'invoice_issued_at' => $q['invoice_issued_at'],
            'invoice_due_at' => $q['invoice_due_at'],
            'already_issued' => true,
        ]);
        return;
    }

    $no = _nextInvoiceNo($pdo);
    $dueDays = max(0, (int) getSetting($pdo, 'invoice_due_days', '7'));
    $invAmount = $invSnap['amount'];
    $custSnap = $invSnap['customer'];
    $issuedAt = date('Y-m-d H:i:s');
    $dueAt = date('Y-m-d 23:59:59', strtotime("+{$dueDays} days"));

    $pdo->prepare("UPDATE customer_quotes
        SET invoice_no = ?, invoice_issued_at = ?, invoice_due_at = ?,
            payment_channel = ?,
            invoice_bank_name = ?, invoice_bank_account_no = ?,
            invoice_bank_account_name = ?, invoice_bank_swift = ?,
            invoice_entity_id = ?, invoice_entity_name = ?, invoice_entity_tax_no = ?,
            invoice_entity_address = ?, invoice_entity_phone = ?, invoice_entity_logo_path = ?,
            invoice_account_id = ?, invoice_bank_branch = ?,
            invoice_amount = ?, invoice_customer_name = ?, invoice_customer_tax_no = ?,
            invoice_customer_address = ?, invoice_customer_phone = ?,
            updated_at = datetime('now','localtime')
        WHERE id = ?")->execute([
            $no, $issuedAt, $dueAt,
            $payChannel,
            $bankName, $bankNo, $bankHolder, $bankSwift,
            $entitySnap['entity_id'], $entitySnap['name'], $entitySnap['tax_no'],
            $entitySnap['address'], $entitySnap['phone'], $entitySnap['logo_path'],
            $entitySnap['account_id'], $entitySnap['branch'],
            $invAmount, $custSnap['name'], $custSnap['tax_no'],
            $custSnap['address'], $custSnap['phone'],
            $id,
        ]);

    opLog($pdo, 'customer_quote', $id, 'issue_invoice', $no, (int) $user['id']);
    jsonOk([
        'invoice_no' => $no,
        'invoice_issued_at' => $issuedAt,
        'invoice_due_at' => $dueAt,
    ]);
}

function handle_markInvoicePaid(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('请指定报价单');
    $paid = !empty($input['paid']);
    $pdo->prepare("UPDATE customer_quotes SET paid_at = ?, updated_at = datetime('now','localtime') WHERE id = ?")
        ->execute([$paid ? date('Y-m-d H:i:s') : null, $id]);
    opLog($pdo, 'customer_quote', $id, $paid ? 'mark_paid' : 'unmark_paid', '', (int) $user['id']);
    jsonOk();
}

function handle_listQuoteFollowLogs(PDO $pdo, array $input): void
{
    $qid = (int) ($input['quote_id'] ?? 0);
    if (!$qid) jsonError('请指定报价单');
    $st = $pdo->prepare("SELECT * FROM quote_follow_logs WHERE quote_id = ? ORDER BY id DESC");
    $st->execute([$qid]);
    jsonOk(['items' => $st->fetchAll()]);
}

function handle_addQuoteFollowLog(PDO $pdo, array $input, array $user): void
{
    $qid = (int) ($input['quote_id'] ?? 0);
    $content = trim((string) ($input['content'] ?? ''));
    if (!$qid) jsonError('请指定报价单');
    if ($content === '') jsonError('跟进内容不能为空');
    if (mb_strlen($content) > 2000) jsonError('内容过长（最多 2000 字）');
    $st = $pdo->prepare("INSERT INTO quote_follow_logs (quote_id, user_id, user_name, content) VALUES (?, ?, ?, ?)");
    $st->execute([
        $qid,
        (int) ($user['id'] ?? 0),
        (string) ($user['name'] ?? ''),
        $content,
    ]);
    jsonOk(['id' => (int) $pdo->lastInsertId()]);
}

function handle_deleteQuoteFollowLog(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('参数缺失');
    $st = $pdo->prepare("SELECT user_id FROM quote_follow_logs WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) jsonError('记录不存在', 404);
    // 只允许本人或 admin 删除
    if ((int) $row['user_id'] !== (int) ($user['id'] ?? 0) && ($user['role'] ?? '') !== 'admin') {
        jsonError('无权删除他人的跟进记录', 403);
    }
    $pdo->prepare("DELETE FROM quote_follow_logs WHERE id = ?")->execute([$id]);
    jsonOk();
}

function handle_listCustomerQuotes(PDO $pdo, array $input, array $user): void
{
    $where = 'q.id IS NOT NULL' . branchCustSql('q.customer_id', $user);   // 分公司隔离（20261203）
    // 20261006：销售要自己录报价、自己生成订单，报价单全部可见；mine=1 只看自己的
    if (!empty($input['mine'])) {
        $where .= " AND q.customer_id IN (SELECT id FROM customers WHERE owner_id = " . (int) ($user['id'] ?? 0) . ")";
    }
    $params = [];
    if (!empty($input['customer_id'])) {
        $where .= " AND q.customer_id = ?";
        $params[] = (int) $input['customer_id'];
    }
    if (!empty($input['inquiry_id'])) {
        $where .= " AND q.inquiry_id = ?";
        $params[] = (int) $input['inquiry_id'];
    }
    if (!empty($input['status'])) {
        $where .= " AND q.status = ?";
        $params[] = $input['status'];
    }
    if (!empty($input['keyword'])) {
        $kw = '%' . trim((string) $input['keyword']) . '%';
        $where .= " AND (q.no LIKE ? OR c.name LIKE ? OR c.short_name LIKE ?
                        OR c.code LIKE ? OR c.company LIKE ? OR c.phone LIKE ?)";
        for ($i = 0; $i < 6; $i++) $params[] = $kw;
    }
    $page = pageInt($input['page'] ?? 1, 1);
    $size = pageInt($input['page_size'] ?? 20, 20, 1, 200);
    $sql = "SELECT q.*, c.name as customer_name, c.short_name as customer_short_name,
                   c.code as customer_code, c.company as customer_company, c.phone as customer_phone
            FROM customer_quotes q
            LEFT JOIN customers c ON c.id = q.customer_id
            WHERE {$where} ORDER BY q.id DESC";
    $countSql = "SELECT COUNT(*) FROM customer_quotes q LEFT JOIN customers c ON c.id = q.customer_id WHERE {$where}";
    jsonOk(paginate($pdo, $sql, $params, $page, $size, $countSql));
}

function handle_getCustomerQuote(PDO $pdo, array $input, array $user): void
{
    $q = _loadCustomerQuote($pdo, (int) ($input['id'] ?? 0));
    // 20261006：销售要自己录报价、自己生成订单，报价单不再按归属拦
    // 客户版（20261217）：报价单 / 发票的打印导出页带 view=customer 来取数，成本、毛利、供货来源在这里就去掉，
    // 不是靠前端不显示。见 includes/costing.php 的 quoteCustomerView()
    if (($input['view'] ?? '') === 'customer') $q = quoteCustomerView($q);
    jsonOk(['data' => $q]);
}

/**
 * 扫描某商机下的旧对客报价，判断能不能被覆盖（20260808-05）。
 *
 * 返回 ['quotes' => [...每条旧报价的概况], 'blockers' => [...拦截原因文案]]
 * blockers 非空 = 覆盖会造成资金数据丢失，必须拒绝。
 * 硬拦（buildCustomerQuote）和前端预检（previewQuoteOverwrite）共用这一份判断，
 * 避免两处规则各写一遍写歪。
 */
function _scanQuoteOverwrite(PDO $pdo, int $iid): array
{
    $st = $pdo->prepare(
        "SELECT q.id, q.no, q.invoice_no,
                (SELECT COUNT(*) FROM orders o WHERE o.quote_id = q.id) AS order_cnt,
                (SELECT o.no FROM orders o WHERE o.quote_id = q.id ORDER BY o.id LIMIT 1) AS order_no,
                (SELECT COUNT(*) FROM payments p
                   JOIN orders o ON o.id = p.order_id
                  WHERE o.quote_id = q.id) AS pay_cnt,
                (SELECT COUNT(*) FROM commissions c
                   JOIN orders o ON o.id = c.order_id
                  WHERE o.quote_id = q.id) AS commission_cnt
           FROM customer_quotes q
          WHERE q.inquiry_id = ?
          ORDER BY q.id"
    );
    $st->execute([$iid]);
    $quotes = $st->fetchAll();

    // 分两档：
    // - blockers  = 真会丢钱（收款 / 返佣），一律拒绝，这是 05 号单事故的底线
    // - warnings  = 只是空订单或发票号会重开，删了不丢资金，让操作者确认后放行
    //   （原先只要有订单就拦，连一笔钱都没有的空订单也改不动，只能作废重来，代价太大）
    $blockers = [];
    $warnings = [];
    foreach ($quotes as $q) {
        $payCnt = (int) $q['pay_cnt'];
        $commCnt = (int) $q['commission_cnt'];
        $hasMoney = $payCnt > 0 || $commCnt > 0;
        if ($hasMoney) {
            $detail = [];
            if ($payCnt > 0) $detail[] = "收款 {$payCnt} 笔";
            if ($commCnt > 0) $detail[] = "返佣 {$commCnt} 条";
            $blockers[] = "报价 {$q['no']} 的订单 {$q['order_no']} 下已有" . implode('、', $detail);
            continue;
        }
        if ((int) $q['order_cnt'] > 0) {
            $warnings[] = "报价 {$q['no']} 已生成订单 {$q['order_no']}（无收款无返佣），覆盖后该订单会一并删除并重新开单";
        }
        if (!empty($q['invoice_no'])) {
            $warnings[] = "报价 {$q['no']} 已开票 {$q['invoice_no']}，覆盖后发票作废、需要重新开具";
        }
    }
    return ['quotes' => $quotes, 'blockers' => $blockers, 'warnings' => $warnings];
}

/** 生成前预检：告诉前端会覆盖掉哪些旧报价、或为什么不能覆盖（20260808-05） */
function handle_previewQuoteOverwrite(PDO $pdo, array $input): void
{
    $iid = (int) ($input['inquiry_id'] ?? 0);
    if (!$iid) jsonError('请指定商机');
    $scan = _scanQuoteOverwrite($pdo, $iid);
    jsonOk([
        'blocked' => !empty($scan['blockers']),
        'reason' => implode('；', $scan['blockers']),
        // 不丢钱但要确认的（空订单 / 已开票）：前端据此弹二次确认，带 confirm_overwrite 重试
        'needs_confirm' => !empty($scan['warnings']),
        'warning' => implode('；', $scan['warnings']),
        'quotes' => array_map(fn($q) => [
            'no' => (string) $q['no'],
            'order_no' => (string) ($q['order_no'] ?? ''),
            'invoice_no' => (string) ($q['invoice_no'] ?? ''),
            'pay_cnt' => (int) $q['pay_cnt'],
        ], $scan['quotes']),
    ]);
}

function handle_buildCustomerQuote(PDO $pdo, array $input, array $user): void
{
    $iid = (int) ($input['inquiry_id'] ?? 0);
    if (!$iid) jsonError('请指定询价单');
    $st = $pdo->prepare("SELECT * FROM inquiries WHERE id = ?");
    $st->execute([$iid]);
    $inq = $st->fetch();
    if (!$inq) jsonError('询价单不存在', 404);

    // 已提交（锁定）的报价单不能被「重新生成」覆盖掉 —— 那等于绕过锁定直接改货品
    if (($user['role'] ?? '') !== 'admin') {
        $stL = $pdo->prepare("SELECT * FROM customer_quotes WHERE inquiry_id = ?");
        $stL->execute([$iid]);
        foreach ($stL->fetchAll() as $oldQ) {
            if (quoteIsLocked($pdo, $oldQ)) {
                jsonError("报价单 {$oldQ['no']} 已提交，已锁定，不能重新生成。客户要加产品：在报价单上「追加物料」（需审批），或新建商机重新报价");
            }
        }
    }
    $items = $input['items'] ?? [];
    if (!is_array($items) || empty($items)) jsonError('请至少选择一行');
    $strategy = $input['markup'] ?? ['type' => 'flat_pct', 'value' => (float) getSetting($pdo, 'default_markup_pct', '15')];
    // 请求里的成本价 / 加价金额 / 运费是含税还是不含税（20261230）。$pf = 1.11 或 1；下面加价一律在「填的那种口径」里算，入库再换成不含税
    [$incl, $pf] = priceInclFromInput($input, $inq);

    $hideDefault = getSettingBool($pdo, 'hide_supplier_brand_default', true);

    // 询价明细
    $st = $pdo->prepare("SELECT * FROM inquiry_items WHERE inquiry_id = ?");
    $st->execute([$iid]);
    $inqItems = [];
    foreach ($st->fetchAll() as $it) $inqItems[(int) $it['id']] = $it;

    // 来源供应商行
    $srcIds = array_filter(array_map(fn ($x) => (int) ($x['source_supplier_quote_item_id'] ?? 0), $items));
    $srcMap = [];
    if ($srcIds) {
        $ph = implode(',', array_fill(0, count($srcIds), '?'));
        $st = $pdo->prepare("SELECT * FROM supplier_quote_items WHERE id IN ({$ph})");
        $st->execute(array_values($srcIds));
        foreach ($st->fetchAll() as $r) $srcMap[(int) $r['id']] = $r;
    }

    // 准备计算行
    $calcLines = [];
    $lineMeta = [];
    foreach ($items as $li) {
        $iiid = (int) ($li['inquiry_item_id'] ?? 0);
        if (!isset($inqItems[$iiid])) jsonError("明细 {$iiid} 不属于该询价单");
        $src = isset($li['source_supplier_quote_item_id']) ? ($srcMap[(int) $li['source_supplier_quote_item_id']] ?? null) : null;
        $cost = isset($li['cost_price']) && $li['cost_price'] !== '' ? (float) $li['cost_price']
              : ($src ? priceShown((float) $src['supplier_price'], $pf) : 0.0);
        $qty = isset($li['qty']) && $li['qty'] !== '' ? (float) $li['qty'] : (float) $inqItems[$iiid]['qty'];
        $calcLines[] = [
            'inquiry_item_id' => $iiid,
            'cost_price' => $cost,
            'qty' => $qty,
            'sell_price_override' => $li['sell_price_override'] ?? null,
        ];
        $showBrand = isset($li['show_brand']) ? (bool) $li['show_brand'] : !$hideDefault;
        $lineMeta[] = [
            'source_id' => $src['id'] ?? null,
            'show_brand' => $showBrand ? 1 : 0,
            'brand_display' => (string) ($li['brand_display'] ?? ($src && $showBrand ? $src['brand'] : '')),
            'model_display' => (string) ($li['model_display'] ?? ($src && $showBrand ? $src['model'] : '')),
            'product_name' => (string) ($li['product_name'] ?? $inqItems[$iiid]['product_name']),
            'spec' => (string) ($li['spec'] ?? $inqItems[$iiid]['spec']),
            'unit' => (string) ($li['unit'] ?? $inqItems[$iiid]['unit']),
            'qty' => $qty,
            // 单行交期：销售没改就直接继承供应商在这行填的交期——
            // 供应商本来就是逐行报的，没理由到对客环节被压成一个整单周期
            'lead_time' => (string) ($li['lead_time'] ?? ($src ? (string) $src['lead_time'] : '')),
            'remark' => (string) ($li['remark'] ?? ''),
            'inquiry_item_id' => $iiid,
        ];
    }

    $total = applyMarkup($calcLines, $strategy);

    $validUntil = $input['valid_until'] ?? null;
    if (!$validUntil) {
        $days = max(1, (int) getSetting($pdo, 'default_quote_valid_days', '7'));
        $validUntil = date('Y-m-d H:i:s', strtotime("+{$days} days"));
    }

    // 货币/税点：直接沿用询价单（销售派单前已统一定）
    $taxIncluded = (int) ($inq['tax_included'] ?? 1);
    $taxRate = (float) ($inq['tax_rate'] ?? 0.11);
    $currency = strtoupper((string) ($inq['currency'] ?? 'IDR'));
    if (!in_array($currency, ['IDR', 'CNY'], true)) $currency = 'IDR';

    $productionCycle = (string) ($input['production_cycle'] ?? '');

    // 一个商机只保留一份对客报价：生成新的之前清掉该商机下所有旧报价。
    // 但 orders.quote_id 是 ON DELETE CASCADE，且 database.php 开了 PRAGMA foreign_keys=ON，
    // 所以删旧报价会真的连带删掉订单 → 合同 / 收款 / 返佣。收款和返佣是资金数据，
    // 删了不可逆，因此这里先硬拦（20260808-05 号单）。
    $scan = _scanQuoteOverwrite($pdo, $iid);
    if (!empty($scan['blockers'])) {
        // 必须在任何删除动作之前返回，保证拒绝路径零副作用
        jsonError(implode('；', $scan['blockers'])
            . '，不能覆盖——删报价会连带删掉这些收款/返佣记录。请先退款或删除相关记录，或另开商机。');
    }
    // 空订单 / 已开票：不丢钱但会重开单号，必须操作者点头才继续
    if (!empty($scan['warnings']) && empty($input['confirm_overwrite'])) {
        jsonError(implode('；', $scan['warnings']) . '。确认要覆盖请再点一次。', 409);
    }

    $freightModeIn = array_key_exists('freight_mode', $input) ? freightMode($input['freight_mode']) : freightMode($inq['freight_mode'] ?? 'collect');
    $freightAmountIn = $freightModeIn === 'collect' ? 0.0
        : (array_key_exists('freight_amount', $input) ? priceStored(max(0.0, (float) $input['freight_amount']), $pf) : max(0.0, (float) ($inq['freight_amount'] ?? 0)));
    // 记回商机，下次重新生成时默认还是这个
    $pdo->prepare("UPDATE inquiries SET freight_mode = ?, freight_amount = ?, price_incl_tax = ? WHERE id = ?")->execute([$freightModeIn, $freightAmountIn, $incl, $iid]);
    if ($incl) $strategy['price_incl_tax'] = 1;   // 加价模板里的固定金额是含税的，留个记号

    $replacedNos = array_column($scan['quotes'], 'no');
    $pdo->prepare("DELETE FROM customer_quotes WHERE inquiry_id = ?")->execute([$iid]);

    $no = nextCustomerQuoteNo($pdo);
    $st = $pdo->prepare("INSERT INTO customer_quotes
        (no, inquiry_id, customer_id, status, markup_strategy, total, valid_until, remark, created_by, tax_included, tax_rate, currency, production_cycle,
         freight_mode, freight_amount, price_incl_tax, payment_channel, payment_account_id)
        VALUES (?, ?, ?, 'draft', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $st->execute([
        $no,
        $iid,
        (int) $inq['customer_id'],
        json_encode($strategy, JSON_UNESCAPED_UNICODE),
        $total,
        $validUntil,
        (string) ($input['remark'] ?? ''),
        (int) $user['id'],
        $taxIncluded,
        $taxRate,
        $currency,
        $productionCycle,
        // 运费在「供应商报价」页生成报价时选（前端带 freight_mode / freight_amount）；没带就沿用商机上存的
        $freightModeIn,
        $freightAmountIn,
        $incl,
        (string) ($inq['payment_channel'] ?? ''),
        !empty($inq['payment_account_id']) ? (int) $inq['payment_account_id'] : null,
    ]);
    $qid = (int) $pdo->lastInsertId();

    $insLine = $pdo->prepare("INSERT INTO customer_quote_items
        (quote_id, inquiry_item_id, source_supplier_quote_item_id, show_brand, brand_display, model_display,
         product_name, spec, unit, qty, cost_price, sell_price, markup_amount, lead_time, remark)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    foreach ($calcLines as $i => $cl) {
        $m = $lineMeta[$i];
        $insLine->execute([
            $qid,
            $cl['inquiry_item_id'],
            $m['source_id'],
            $m['show_brand'],
            $m['brand_display'],
            $m['model_display'],
            $m['product_name'],
            $m['spec'],
            $m['unit'],
            $cl['qty'],
            priceStored((float) $cl['cost_price'], $pf),
            priceStored((float) $cl['sell_price'], $pf),
            priceStored((float) $cl['markup_amount'], $pf),
            $m['lead_time'],
            $m['remark'],
        ]);
    }

    // 先加点（applyMarkup 已算好原单价），再分摊运费：运费不参与加点
    $total = quoteApplyFreight($pdo, $qid);

    if (in_array($inq['status'], ['dispatching', 'quoted'], true)) {
        _setInquiryStatus($pdo, $iid, 'quoted', (int) $user['id']);
    }
    opLog($pdo, 'customer_quote', $qid, 'build', $no . ($replacedNos ? ' 覆盖:' . implode(',', $replacedNos) : ''), (int) $user['id']);
    jsonOk([
        'id' => $qid,
        'no' => $no,
        'total' => $total,            // 不含税
        'gross_total' => _orderGrossOf($total, $taxRate, $taxIncluded, $currency),   // 客户一共要付的（含税）
        'price_incl_tax' => $incl,
        'replaced' => $replacedNos,   // 被本次覆盖掉的旧报价单号
    ]);
}

function handle_updateQuoteTerms(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    if (!$id) jsonError('参数缺失');
    $sets = [];
    $params = [];
    foreach (['production_cycle', 'valid_until', 'remark'] as $f) {
        if (array_key_exists($f, $input)) {
            $sets[] = "{$f} = ?";
            $params[] = $input[$f];
        }
    }
    if (empty($sets)) jsonError('无字段更新');
    $sets[] = "updated_at = datetime('now','localtime')";
    $params[] = $id;
    $pdo->prepare("UPDATE customer_quotes SET " . implode(',', $sets) . " WHERE id = ?")->execute($params);
    opLog($pdo, 'customer_quote', $id, 'update_terms', '', (int) $user['id']);
    jsonOk();
}

/**
 * 修改报价单明细（含成交/付款之后）——20260824
 *
 * 业务背景：客户付款后经常还会变数量/加减产品。以前没有任何改单入口，
 * 只能删单重开，导致发票号、订单、收款记录全断链。
 *
 * 这里【不删单重开】，而是原地改明细并重算总额，同时：
 *  1. 改动前后完整快照写入 quote_revisions（金额已收过款的单尤其必须留痕）
 *  2. 若该报价已生成订单，同步 orders.total_amount，否则收款进度/应收会算错
 *  3. 不动发票号、不动 paid_at、不动收款记录 —— 那些是财务凭证，只由财务动作改
 *
 * 输入：quote_id, items[{product_name,spec,unit,qty,sell_price,cost_price?,brand_display?,
 *       model_display?,show_brand?,remark?}], reason
 */
function handle_updateQuoteItems(PDO $pdo, array $input, array $user): void
{
    $qid = (int) ($input['quote_id'] ?? $input['id'] ?? 0);
    if (!$qid) jsonError('请指定报价单');

    $items = $input['items'] ?? [];
    if (!is_array($items) || empty($items)) jsonError('至少保留一行明细');

    $st = $pdo->prepare("SELECT * FROM customer_quotes WHERE id = ?");
    $st->execute([$qid]);
    $q = $st->fetch();
    if (!$q) jsonError('报价单不存在', 404);

    // 提交后锁定（20261112）：销售只能「追加物料」走审批；管理员可直接改（下面强制写原因）
    quoteRequireEditable($pdo, $q, $user);

    // 填的是含税价还是不含税价（20261230）。改完这张单就按这个口径走；下面入库前先换成不含税
    [$incl, $pf] = priceInclFromInput($input, $q);

    // 校验并标准化明细
    $valid = [];
    foreach ($items as $it) {
        $name = trim((string) ($it['product_name'] ?? ''));
        $qty = (float) ($it['qty'] ?? 0);
        $sell = (float) ($it['sell_price'] ?? 0);
        if ($name === '') continue;
        if ($qty <= 0) jsonError("「{$name}」数量必须大于 0");
        if ($sell < 0) jsonError("「{$name}」单价不能为负");
        $cost = isset($it['cost_price']) && $it['cost_price'] !== '' ? (float) $it['cost_price'] : 0.0;
        $sell = priceStored($sell, $pf);
        $cost = priceStored($cost, $pf);
        $valid[] = [
            'inquiry_item_id' => (int) ($it['inquiry_item_id'] ?? 0),
            'product_name' => $name,
            'spec' => (string) ($it['spec'] ?? ''),
            'unit' => (string) ($it['unit'] ?? '件') ?: '件',
            'qty' => $qty,
            'cost_price' => $cost,
            'sell_price' => $sell,
            'markup_amount' => $sell - $cost,
            'brand_display' => (string) ($it['brand_display'] ?? ''),
            'model_display' => (string) ($it['model_display'] ?? ''),
            'show_brand' => isset($it['show_brand']) ? (int) (bool) $it['show_brand'] : 1,
            // 原来漏了这一项，下面 INSERT 用的 $v['lead_time'] 一直是空的：改一次报价单，每行的货期就没了
            'lead_time' => (string) ($it['lead_time'] ?? ''),
            'remark' => (string) ($it['remark'] ?? ''),
        ];
    }
    if (empty($valid)) jsonError('至少保留一行有产品名的明细');

    // 改前快照
    $stOld = $pdo->prepare("SELECT * FROM customer_quote_items WHERE quote_id = ? ORDER BY id ASC");
    $stOld->execute([$qid]);
    $oldItems = $stOld->fetchAll();
    $totalBefore = (float) $q['total'];

    // 运费方式 / 总运费：前端带了就改，没带沿用报价单上的
    $freightMode = array_key_exists('freight_mode', $input) ? freightMode($input['freight_mode']) : freightMode($q['freight_mode'] ?? 'collect');
    $freightAmount = array_key_exists('freight_amount', $input) ? priceStored(max(0.0, (float) $input['freight_amount']), $pf) : (float) ($q['freight_amount'] ?? 0);
    $basisChanged = $incl !== (int) ($q['price_incl_tax'] ?? 0) && (float) ($q['tax_rate'] ?? 0) > 0;

    /* 【20261223】只改了成本 → 只存成本，不重算、不作废发票、不用填原因。
     * 以前在这里改成本（比如当初售价、成本填成一样的，后来才知道真实成本），一保存就把已开的发票作废，
     * 只能重开。成本客户看不到，单据上一个字都不变，没有理由作废。
     * 判断标准：行数、顺序、每行的 产品 / 规格 / 单位 / 数量 / 单价 / 品牌型号 / 货期 / 备注、运费方式和金额全都没变。
     * 有任何一项变了，照旧走下面的完整修改（重算运费、作废发票、要填原因）。
     * 含税价 / 不含税价换了一种（20261230）：单据上印的单价全变了，也算完整修改。 */
    $costOnly = $basisChanged ? null : quoteCostOnlyChanges($q, $oldItems, $valid, $freightMode, $freightAmount);
    if ($costOnly !== null) {
        quoteSaveCosts($pdo, $qid, $costOnly, $user, '在「修改报价单」里');
        jsonOk([
            'cost_only' => true,
            'changed' => count($costOnly),
            'invoice_voided' => '',
            'total_before' => $totalBefore,
            'total_after' => $totalBefore,
            'diff' => 0,
            'items_count' => count($valid),
        ]);
    }

    // 已收款 / 已成交的单，强制要求写修改原因（审计要求）
    $wasPaid = !empty($q['paid_at']) ? 1 : 0;
    $isWon = ($q['deal_status'] ?? '') === 'won' || quoteIsLocked($pdo, $q);
    $reason = trim((string) ($input['reason'] ?? ''));
    if (($wasPaid || $isWon) && $reason === '') {
        jsonError('这张报价单已成交/已收款，修改必须填写原因');
    }
    // 关联订单（若已成交）
    $stO = $pdo->prepare("SELECT id, no, total_amount FROM orders WHERE quote_id = ? LIMIT 1");
    $stO->execute([$qid]);
    $order = $stO->fetch();

    // inquiry_item_id 是 NOT NULL，缺省时借用第一条老明细的，实在没有就用 0 兜底
    $fallbackIiid = 0;
    if (!empty($oldItems)) $fallbackIiid = (int) $oldItems[0]['inquiry_item_id'];

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM customer_quote_items WHERE quote_id = ?")->execute([$qid]);
        $ins = $pdo->prepare("INSERT INTO customer_quote_items
            (quote_id, inquiry_item_id, source_supplier_quote_item_id, show_brand, brand_display, model_display,
             product_name, spec, unit, qty, cost_price, sell_price, markup_amount, lead_time, remark)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        // 原有行的供货来源（哪家供应商的哪一行报价）要保留：原来这里一律写 NULL，
        // 改一次报价单，「这单该找谁下单」的记录就全没了
        $srcByIiid = [];
        foreach ($oldItems as $o) {
            if (!empty($o['source_supplier_quote_item_id'])) $srcByIiid[(int) $o['inquiry_item_id']] = (int) $o['source_supplier_quote_item_id'];
        }
        foreach ($valid as $v) {
            $src = $v['inquiry_item_id'] && isset($srcByIiid[$v['inquiry_item_id']]) ? $srcByIiid[$v['inquiry_item_id']] : null;
            unset($srcByIiid[$v['inquiry_item_id']]); // 一个来源只给一行，避免重复行都挂同一条
            $ins->execute([
                $qid,
                // 新加的行先记 0，下面 quoteSyncInquiryItems 会给它在商机明细里建一行并回填。
                // 原来借用第一行的 id，商机明细就永远看不到新加的货品
                $v['inquiry_item_id'] ?: 0,
                $src,
                $v['show_brand'], $v['brand_display'], $v['model_display'],
                $v['product_name'], $v['spec'], $v['unit'], $v['qty'],
                $v['cost_price'], $v['sell_price'], $v['markup_amount'], $v['lead_time'], $v['remark'],
            ]);
        }

        $pdo->prepare("UPDATE customer_quotes SET freight_mode = ?, freight_amount = ?, price_incl_tax = ? WHERE id = ?")
            ->execute([$freightMode, $freightAmount, $incl, $qid]);
        if ($basisChanged) $pdo->prepare("UPDATE inquiries SET price_incl_tax = ? WHERE id = ?")->execute([$incl, (int) $q['inquiry_id']]);
        // 按新明细重新分摊运费，写回含运费单价 / 小计 / 总价，并同步订单金额
        // （不同步的话收款进度 / 应收预警全是错的）
        $totalAfter = quoteApplyFreight($pdo, $qid);
        // 商机详情的明细跟着报价单走：新增 / 删除 / 改数量规格都同步过去（20261116）
        // 只删「原来在报价单里、这次被删掉」的行；商机里本来就没报价的行不动
        quoteSyncInquiryItems($pdo, $qid, array_map(fn ($o) => (int) $o['inquiry_item_id'], $oldItems));

        /* 【20261001】已开票的单改了明细 → 旧发票当场作废，必须重开。
         *
         * 金额和货品都变了还挂着原发票号，账对不上，税务上也站不住；
         * 更要命的是客户手上那张纸还是旧的，付款时按旧金额打。
         * 所以这里主动作废并清空发票号，逼着重新开一张 —— 不能只靠人记得。
         * 收款记录和 paid_at 不动：钱是真收了，那是既成事实。
         */
        $invoiceVoided = '';
        if (!empty($q['invoice_no'])) {
            $invoiceVoided = (string) $q['invoice_no'];
            $pdo->prepare("UPDATE customer_quotes SET
                    invoice_void_at = datetime('now','localtime'),
                    invoice_void_reason = ?,
                    invoice_rev = COALESCE(invoice_rev, 0) + 1,
                    invoice_no = '', invoice_amount = NULL, invoice_issued_at = NULL, invoice_due_at = NULL
                WHERE id = ?")
                ->execute([sprintf('明细变更作废原发票 %s：%s', $invoiceVoided, $reason ?: '未填原因'), $qid]);
        }

        // 修订留痕
        $stRev = $pdo->prepare("SELECT COALESCE(MAX(rev_no), 0) FROM quote_revisions WHERE quote_id = ?");
        $stRev->execute([$qid]);
        $revNo = ((int) $stRev->fetchColumn()) + 1;
        $pdo->prepare("INSERT INTO quote_revisions
            (quote_id, rev_no, reason, total_before, total_after, items_before, items_after,
             was_paid, order_id, user_id, user_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $qid, $revNo, $reason, $totalBefore, $totalAfter,
                json_encode($oldItems, JSON_UNESCAPED_UNICODE),
                json_encode($valid, JSON_UNESCAPED_UNICODE),
                $wasPaid, $order ? (int) $order['id'] : null,
                (int) ($user['id'] ?? 0), (string) ($user['name'] ?? ''),
            ]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonError('修改失败：' . $e->getMessage(), 500);
    }

    opLog($pdo, 'customer_quote', $qid, 'update_items',
        sprintf('v%d %s→%s (%d行) %s', $revNo,
            number_format($totalBefore), number_format($totalAfter), count($valid), $reason),
        (int) ($user['id'] ?? 0));

    jsonOk([
        'rev_no' => $revNo,
        // 作废了哪张发票 —— 前端要醒目提示「必须重新开票」
        'invoice_voided' => $invoiceVoided,
        'total_before' => $totalBefore,
        'total_after' => $totalAfter,
        'diff' => $totalAfter - $totalBefore,
        // 客户一共要付的（含税）：改前 / 改后
        'gross_before' => _orderGrossOf($totalBefore, $q['tax_rate'] ?? 0, $q['tax_included'] ?? 0, (string) ($q['currency'] ?? 'IDR')),
        'gross_after' => _orderGrossOf($totalAfter, $q['tax_rate'] ?? 0, $q['tax_included'] ?? 0, (string) ($q['currency'] ?? 'IDR')),
        'items_count' => count($valid),
        'order_synced' => $order ? $order['no'] : null,
        'was_paid' => $wasPaid,
    ]);
}

/**
 * 「修改报价单」提交的明细和原来比，是不是只改了成本（20261223）。
 * 是 → 返回 [明细 id => 新成本单价]（一行都没改也返回空数组）；客户看得到的任何一项变了 → 返回 null。
 * 按顺序一行一行比：行数、顺序变了也算变了。
 */
function quoteCostOnlyChanges(array $q, array $oldItems, array $valid, string $freightMode, float $freightAmount): ?array
{
    if (count($oldItems) !== count($valid)) return null;
    if (freightMode($q['freight_mode'] ?? 'collect') !== $freightMode) return null;
    // 含税单拿含税数比（2 位小数）：库里是 ÷1.11 不取整的长小数，页面上来回换算过，直接比不含税的会差一丁点
    $f = priceFactor($q);
    $oldFreight = $freightMode === 'collect' ? 0.0 : priceShown((float) ($q['freight_amount'] ?? 0), $f);
    $newFreight = $freightMode === 'collect' ? 0.0 : priceShown($freightAmount, $f);
    if (abs($oldFreight - $newFreight) > 1e-6) return null;
    $str = fn ($v) => trim((string) ($v ?? ''));
    $num = fn ($a, $b) => abs(priceShown((float) $a, $f) - priceShown((float) $b, $f)) < 1e-9;
    $changes = [];
    foreach (array_values($oldItems) as $i => $o) {
        $v = $valid[$i];
        if ((int) $v['inquiry_item_id'] !== (int) $o['inquiry_item_id']) return null;
        foreach (['product_name', 'spec', 'brand_display', 'model_display', 'lead_time', 'remark'] as $k) {
            if ($str($v[$k]) !== $str($o[$k] ?? '')) return null;
        }
        if (($str($v['unit']) ?: '件') !== ($str($o['unit']) ?: '件')) return null;
        if ((int) $v['show_brand'] !== (int) ($o['show_brand'] ?? 1)) return null;
        if (!$num($v['qty'], $o['qty']) || !$num($v['sell_price'], $o['sell_price'])) return null;
        if (!$num($v['cost_price'], $o['cost_price'] ?? 0)) $changes[(int) $o['id']] = (float) $v['cost_price'];
    }
    return $changes;
}

/** 报价单修订历史 */
function handle_listQuoteRevisions(PDO $pdo, array $input): void
{
    $qid = (int) ($input['quote_id'] ?? 0);
    if (!$qid) jsonError('请指定报价单');
    $st = $pdo->prepare("SELECT id, rev_no, reason, total_before, total_after, was_paid,
                                order_id, user_name, created_at
                         FROM quote_revisions WHERE quote_id = ? ORDER BY rev_no DESC");
    $st->execute([$qid]);
    jsonOk(['items' => $st->fetchAll()]);
}

function handle_sendCustomerQuote(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $row = _loadCustomerQuote($pdo, $id);
    $pdo->prepare("UPDATE customer_quotes SET status='sent', sent_at=datetime('now','localtime'),
        updated_at=datetime('now','localtime') WHERE id = ?")->execute([$id]);
    $st = $pdo->prepare("SELECT status FROM inquiries WHERE id = ?");
    $st->execute([(int) $row['inquiry_id']]);
    if ($st->fetchColumn() === 'quoted') {
        _setInquiryStatus($pdo, (int) $row['inquiry_id'], 'delivered', (int) $user['id']);
    }
    opLog($pdo, 'customer_quote', $id, 'send', '', (int) $user['id']);
    jsonOk();
}

function handle_deleteCustomerQuote(PDO $pdo, array $input): void
{
    $id = (int) ($input['id'] ?? 0);
    $row = _loadCustomerQuote($pdo, $id);
    if (!in_array($row['status'], ['draft', 'to_review'], true)) {
        jsonError('已发送或确认的报价不能删除');
    }
    $pdo->prepare("DELETE FROM customer_quotes WHERE id = ?")->execute([$id]);
    jsonOk();
}

/**
 * 只改单行交期（20260824）
 *
 * 单独开一个口子，不走 updateQuoteItems。原因：改交期不动钱。
 * updateQuoteItems 对已成交/已收款的单强制要「修改原因」并写修订快照，
 * 那是给改数量改单价用的；为了把某一行的交期从 15 天改成 20 天就逼着写一遍原因，
 * 销售会嫌烦干脆不改，报价单上的交期就永远是错的。
 *
 * 入参：quote_id + items:[{id, lead_time}]（id = customer_quote_items.id）
 */
function handle_updateQuoteItemLeadTime(PDO $pdo, array $input, array $user): void
{
    $qid = (int) ($input['quote_id'] ?? 0);
    if (!$qid) jsonError('请指定报价单');

    $items = $input['items'] ?? [];
    // 也接受单行写法 {item_id, lead_time}
    if (empty($items) && !empty($input['item_id'])) {
        $items = [['id' => $input['item_id'], 'lead_time' => $input['lead_time'] ?? '']];
    }
    if (!is_array($items) || empty($items)) jsonError('没有要修改的行');

    // 只允许改这张报价单自己的行
    $st = $pdo->prepare("SELECT id FROM customer_quote_items WHERE quote_id = ?");
    $st->execute([$qid]);
    $allowed = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    if (empty($allowed)) jsonError('该报价单没有明细', 404);

    $upd = $pdo->prepare("UPDATE customer_quote_items SET lead_time = ? WHERE id = ? AND quote_id = ?");
    $n = 0;
    $pdo->beginTransaction();
    try {
        foreach ($items as $it) {
            $iid = (int) ($it['id'] ?? 0);
            if (!isset($allowed[$iid])) continue;
            $upd->execute([trim((string) ($it['lead_time'] ?? '')), $iid, $qid]);
            $n++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonError('保存失败：' . $e->getMessage());
    }

    opLog($pdo, 'customer_quote', $qid, 'lead_time', "改交期 {$n} 行", (int) ($user['id'] ?? 0));
    jsonOk(['updated' => $n]);
}


/**
 * 对客报价页单独设置运费（20261112）：改运费方式 / 总运费，按金额权重重新分摊。
 * 锁定规则同改明细：已提交的报价单只有管理员能改；改了金额，已开的发票作废。
 */
function handle_updateQuoteFreight(PDO $pdo, array $input, array $user): void
{
    $qid = (int) ($input['quote_id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM customer_quotes WHERE id = ?");
    $st->execute([$qid]);
    $q = $st->fetch();
    if (!$q) jsonError('报价单不存在', 404);
    quoteRequireEditable($pdo, $q, $user);
    $mode = freightMode($input['freight_mode'] ?? 'collect');
    [, $pf] = priceInclFromInput($input, $q);     // 运费填的是含税还是不含税；这里不改报价单本身的口径
    $amount = $mode === 'collect' ? 0.0 : priceStored(max(0.0, (float) ($input['freight_amount'] ?? 0)), $pf);
    $before = (float) $q['total'];
    $locked = quoteIsLocked($pdo, $q);
    $reason = trim((string) ($input['reason'] ?? ''));
    if ($locked && $reason === '') jsonError('这张报价单已提交，修改运费必须填写原因');

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE customer_quotes SET freight_mode = ?, freight_amount = ? WHERE id = ?")->execute([$mode, $amount, $qid]);
        $pdo->prepare("UPDATE inquiries SET freight_mode = ?, freight_amount = ? WHERE id = ?")->execute([$mode, $amount, (int) $q['inquiry_id']]);
        $after = quoteApplyFreight($pdo, $qid);
        // 「加进单价」和「单独列一行」互换：总价一样，但单据上每行单价都变了，客户手上那张对不上，也要作废重开
        $oldMode = freightMode($q['freight_mode'] ?? 'collect');
        $reshaped = $mode !== $oldMode && in_array($mode, ['in_price', 'separate'], true) && in_array($oldMode, ['in_price', 'separate'], true);
        $voided = abs($after - $before) > 0.001 || $reshaped ? _quoteVoidInvoice($pdo, $q, '运费变更') : '';
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    opLog($pdo, 'customer_quote', $qid, 'update_freight', "{$mode} {$amount} " . number_format($before) . '→' . number_format($after) . ' ' . $reason, (int) $user['id']);
    jsonOk(['total_before' => $before, 'total_after' => $after, 'invoice_voided' => $voided,
        'gross_after' => _orderGrossOf($after, $q['tax_rate'] ?? 0, $q['tax_included'] ?? 0, (string) ($q['currency'] ?? 'IDR'))]);
}


/**
 * 把商机明细（inquiry_items）同步成和报价单明细一致（20261116）
 *
 * 客户加减货品、改数量都是在「修改报价单」里做的，原来只改 customer_quote_items，
 * 商机详情页的「明细」还是建商机时的老样子，两边对不上。
 *
 * 规则（原地改，不删光重建 —— 供应商报价、派单都是按 inquiry_items.id 关联的）：
 *  - 报价行带着有效的 inquiry_item_id → 更新那一行的品名 / 规格 / 单位 / 数量
 *  - 报价行是新加的（id 为 0、指向不存在的行、或和前面的行重复）→ 在商机明细里新建一行并回填
 *  - 原来在报价单里、现在被删掉的行（$wasQuoted 里有、现在没人引用）→ 从商机明细删除（客户不要了）；
 *    商机里本来就没进报价单的行不动（报价单可以只报一部分）
 *  - 行顺序按报价单
 * 只在这个商机只有这一张报价单时才同步（一个商机正常只有一张）。
 */
function quoteSyncInquiryItems(PDO $pdo, int $qid, array $wasQuoted = []): array
{
    $st = $pdo->prepare("SELECT inquiry_id FROM customer_quotes WHERE id = ?");
    $st->execute([$qid]);
    $iid = (int) $st->fetchColumn();
    if (!$iid) return ['skipped' => 'no inquiry'];
    $st = $pdo->prepare("SELECT COUNT(*) FROM customer_quotes WHERE inquiry_id = ?");
    $st->execute([$iid]);
    if ((int) $st->fetchColumn() !== 1) return ['skipped' => 'multi quotes'];

    $st = $pdo->prepare("SELECT id, inquiry_item_id, product_name, spec, unit, qty FROM customer_quote_items WHERE quote_id = ? ORDER BY id ASC");
    $st->execute([$qid]);
    $qItems = $st->fetchAll();
    if (!$qItems) return ['skipped' => 'no items'];
    $st = $pdo->prepare("SELECT id FROM inquiry_items WHERE inquiry_id = ?");
    $st->execute([$iid]);
    $existing = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));

    $upd = $pdo->prepare("UPDATE inquiry_items SET product_name = ?, spec = ?, unit = ?, qty = ?, line_no = ? WHERE id = ?");
    $ins = $pdo->prepare("INSERT INTO inquiry_items (inquiry_id, line_no, product_name, spec, unit, qty, remark) VALUES (?, ?, ?, ?, ?, ?, '报价单新增')");
    $link = $pdo->prepare("UPDATE customer_quote_items SET inquiry_item_id = ? WHERE id = ?");
    $used = [];
    $added = 0;
    $updated = 0;
    foreach ($qItems as $i => $q) {
        $ref = (int) $q['inquiry_item_id'];
        if ($ref > 0 && isset($existing[$ref]) && !isset($used[$ref])) {
            $upd->execute([$q['product_name'], (string) $q['spec'], (string) $q['unit'] ?: '件', (float) $q['qty'], $i + 1, $ref]);
            $used[$ref] = true;
            $updated++;
        } else {
            $ins->execute([$iid, $i + 1, $q['product_name'], (string) $q['spec'], (string) $q['unit'] ?: '件', (float) $q['qty']]);
            $newId = (int) $pdo->lastInsertId();
            $link->execute([$newId, (int) $q['id']]);
            $used[$newId] = true;
            $added++;
        }
    }
    $removed = 0;
    $del = $pdo->prepare("DELETE FROM inquiry_items WHERE id = ?");
    foreach (array_unique(array_filter(array_map('intval', $wasQuoted))) as $id) {
        if (isset($existing[$id]) && !isset($used[$id])) { $del->execute([$id]); $removed++; }
    }
    $pdo->prepare("UPDATE inquiries SET updated_at = datetime('now','localtime') WHERE id = ?")->execute([$iid]);
    return ['updated' => $updated, 'added' => $added, 'removed' => $removed];
}
