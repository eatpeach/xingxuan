<?php

/**
 * 发票下方的三条可改条款：结算方式 / 交货期 / 交货地（20261209）
 *
 * 以前是写死的「付清全款后发货 / 现货 / 工厂自提」，可实际常常是「先付 30% 定金，发货前结清尾款」、
 * 送货到客户地址。现在每张单可以单独改，存在 customer_quotes.doc_terms：
 *   {"payment":{"cn":"…","en":"…","id":"…"},"lead":{…},"place":{…}}
 * 某一项没存 = 用默认。发票有中 / 英 / 印尼三种语言：
 *   常用写法（定金比例、付款后几天交货、送货到某地址）用固定译法；
 *   自己写的句子交给 AI 翻，翻不出来就先存中文并提示（打印英文 / 印尼文版时那一条会显示中文）。
 *
 * 回滚：删掉本文件和路由；doc_terms 列留着不影响任何功能，发票回到默认条款。
 */

const DOC_TERM_DEFAULT_CN = ['payment' => '付清全款后发货', 'lead' => '现货', 'place' => '工厂自提'];

/** 常用写法的固定译法；不认识的返回 null（交给 AI） */
function _docTermPreset(string $key, string $cn): ?array
{
    $t = trim(rtrim(trim($cn), '。.'));
    $n = '(\d+(?:\.\d+)?)';
    if ($key === 'payment') {
        if ($t === '付清全款后发货') return ['en' => 'full payment before shipment.', 'id' => 'dilunasi sebelum pengiriman.'];
        if ($t === '货到付款') return ['en' => 'payment upon delivery.', 'id' => 'pembayaran saat barang diterima.'];
        if (preg_match("/^先?(?:支?付|预付)\s*{$n}\s*%\s*定金[，,、\s]*发货前(?:结清|付清)(?:尾款|余款)$/u", $t, $m)) {
            return ['en' => "{$m[1]}% deposit in advance, balance to be settled before shipment.",
                'id' => "uang muka {$m[1]}%, sisa pembayaran dilunasi sebelum pengiriman."];
        }
        if (preg_match("/^先?(?:支?付|预付)\s*{$n}\s*%\s*定金[，,、\s]*(?:货到|到货后?|收货后)(?:结清|付清)(?:尾款|余款)$/u", $t, $m)) {
            return ['en' => "{$m[1]}% deposit in advance, balance to be settled upon delivery.",
                'id' => "uang muka {$m[1]}%, sisa pembayaran dilunasi saat barang diterima."];
        }
    } elseif ($key === 'lead') {
        if ($t === '现货') return ['en' => 'ready stock.', 'id' => 'barang ready stock.'];
        if (preg_match("/^(?:付款|收到定金|收款|下单)后\s*{$n}\s*(?:-|~|–|至|到)\s*{$n}\s*(天|个工作日)内?(?:交货|发货)?$/u", $t, $m)) {
            $u = $m[3] === '天' ? ['days', 'hari'] : ['working days', 'hari kerja'];
            return ['en' => "{$m[1]}-{$m[2]} {$u[0]} after payment.", 'id' => "{$m[1]}-{$m[2]} {$u[1]} setelah pembayaran."];
        }
        if (preg_match("/^(?:付款|收到定金|收款|下单)后\s*{$n}\s*(天|个工作日)内?(?:交货|发货)?$/u", $t, $m)) {
            $u = $m[2] === '天' ? ['days', 'hari'] : ['working days', 'hari kerja'];
            return ['en' => "within {$m[1]} {$u[0]} after payment.", 'id' => "dalam {$m[1]} {$u[1]} setelah pembayaran."];
        }
    } elseif ($key === 'place') {
        if ($t === '工厂自提') return ['en' => 'pick-up at the factory.', 'id' => 'diambil sendiri di pabrik.'];
        // 地址本身不翻（印尼地址本来就是拉丁字母）；里面有中文就交给 AI
        if (preg_match('/^送货(?:到|至)(?:客户)?(?:指定)?地址[：:]\s*(.+)$/u', $t, $m) && !preg_match('/\p{Han}/u', $m[1])) {
            return ['en' => "delivered to the customer's address: {$m[1]}", 'id' => "dikirim ke alamat pelanggan: {$m[1]}"];
        }
        if (preg_match('/^送货(?:到|至)客户(?:指定)?(?:地址|地点|工地|项目现场)$/u', $t)) {
            return ['en' => "delivered to the customer's designated address.", 'id' => 'dikirim ke alamat yang ditentukan pelanggan.'];
        }
    }
    return null;
}

/** 自己写的句子：AI 翻成英文和印尼文。返回 [key => ['en','id']]，翻不了的 key 不在结果里 */
function _docTermAiTranslate(PDO $pdo, array $todo): array
{
    if (!$todo) return [];
    $cfg = _aiOpenaiCfg($pdo);
    if (!$cfg) return [];
    $sys = <<<'P'
You translate short commercial invoice terms for an Indonesian building-materials trading company.
Each item is a Chinese phrase that follows a fixed label (payment = payment terms, lead = delivery time, place = place of delivery).
Translate each phrase into English and into formal Bahasa Indonesia. Do NOT repeat the label; translate only the phrase.
Rules: copy numbers, percentages, addresses, company names and person names exactly. Fixed terms: 定金 = deposit / uang muka, 尾款 / 余款 = balance / sisa pembayaran, 发货 = shipment / pengiriman, 自提 = self pick-up / diambil sendiri, 现货 = ready stock.
No Chinese characters may remain. Start with a lowercase letter unless it is a proper name. End with a period.
Return JSON: {"items":[{"key":"<same key>","en":"...","id":"..."}]}
P;
    $items = [];
    foreach ($todo as $k => $cn) $items[] = ['key' => $k, 'cn' => $cn];
    try {
        $resp = _aiCallOpenAI($cfg, [
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => json_encode(['items' => $items], JSON_UNESCAPED_UNICODE)],
        ], ['max_tokens' => 1500]);
        $parsed = _aiDecodeJson($resp);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ((array) ($parsed['items'] ?? []) as $it) {
        $k = (string) ($it['key'] ?? '');
        $en = trim((string) ($it['en'] ?? ''));
        $id = trim((string) ($it['id'] ?? ''));
        if (!isset($todo[$k]) || $en === '' || $id === '') continue;
        if (preg_match('/\p{Han}/u', $en . $id)) continue;                      // 还带中文的不要
        if (_transMissingNumbers($todo[$k], $en) || _transMissingNumbers($todo[$k], $id)) continue;   // 数字丢了的不要
        $out[$k] = ['en' => $en, 'id' => $id];
    }
    return $out;
}

/** 入参：quote_id, payment, lead, place（中文；留空或和默认一样 = 恢复默认） */
function handle_saveQuoteDocTerms(PDO $pdo, array $input, array $user): void
{
    $qid = (int) ($input['quote_id'] ?? 0);
    $st = $pdo->prepare("SELECT id, doc_terms FROM customer_quotes WHERE id = ?");
    $st->execute([$qid]);
    $q = $st->fetch();
    if (!$q) jsonError('单据不存在', 404);
    $old = json_decode((string) ($q['doc_terms'] ?? ''), true) ?: [];

    $terms = [];
    $todo = [];
    foreach (DOC_TERM_DEFAULT_CN as $key => $defCn) {
        $cn = trim(preg_replace('/\s+/u', ' ', (string) ($input[$key] ?? '')));
        if (mb_strlen($cn) > 300) jsonError('条款太长了，每条最多 300 个字');
        if ($cn === '' || rtrim($cn, '。.') === $defCn) continue;          // 用默认
        // 没改过的沿用上次的译文（不重复花钱翻，也保住人工核对过的结果）
        if (($old[$key]['cn'] ?? null) === $cn && !empty($old[$key]['en']) && !empty($old[$key]['id'])) {
            $terms[$key] = $old[$key];
            continue;
        }
        $preset = _docTermPreset($key, $cn);
        $terms[$key] = ['cn' => $cn, 'en' => $preset['en'] ?? '', 'id' => $preset['id'] ?? ''];
        if (!$preset) $todo[$key] = $cn;
    }
    foreach (_docTermAiTranslate($pdo, $todo) as $k => $tr) {
        $terms[$k]['en'] = $tr['en'];
        $terms[$k]['id'] = $tr['id'];
        unset($todo[$k]);
    }
    $pdo->prepare("UPDATE customer_quotes SET doc_terms = ?, updated_at = datetime('now','localtime') WHERE id = ?")
        ->execute([$terms ? json_encode($terms, JSON_UNESCAPED_UNICODE) : '', $qid]);
    opLog($pdo, 'customer_quote', $qid, 'update_doc_terms',
        implode('；', array_map(fn ($k) => $k . '=' . $terms[$k]['cn'], array_keys($terms))) ?: '恢复默认', (int) $user['id']);
    jsonOk(['doc_terms' => $terms ?: null, 'untranslated' => array_keys($todo)]);
}
