<?php
/**
 * AI 认图、认报价单（20261230）
 *
 * 起因：同事说填成本价用 AI 识别错得离谱（单位「个」认成「米」、单价认错），只好手填。拿编的 24 行报价单在线上实测：
 *   清楚的截图漏 1 行、品名错一大半；拍照的图单价只对 2 行，单位几乎全成了「米」。原因有三个：
 *   ① 系统设置里存的还是 gpt-4o-mini（2024 年的小模型）。代码里的默认值早就升级过，但设置里有值就一直用旧的；
 *   ② 那一代模型收图时先把短边压到 768 像素，报价单上的小字糊成一团，「个」和「米」分不出来；
 *   ③ 印尼写法的 12.500 在「表格直读」里被当成 12.5，少三个零（这条和 AI 无关，是程序错）。
 *
 * 现在的做法：
 *   1. 认图 / 认报价单 / 认清单统一用 AI_READ_MODEL，原图原尺寸送（系统设置里可以换模型，留空就用这里的）；
 *   2. 同一张图让 AI_CHECK_MODEL 独立再读一遍（和第一遍同时发，不多等），两遍不一样的行标出来给人看；
 *      两遍的单价 / 数量对不上（图糊）时，才请 AI_JUDGE_MODEL 看第三遍，三遍里两遍一样的算数，照样标出来；
 *   3. 数字和单位让 AI 照抄原文，换算由代码做：_aiNum() / _aiQty()。不许 AI 自己把 12.500 改写成数字；
 *   4. 单价 × 数量 = 金额、各行相加 = 总价、单位口径、数量和询价是否一致，逐行核对，见 _aiCheckQuoteRows()。
 * 🔴 AI 不可能次次全对。要守住的是：拿不准的行一定标出来，绝不闷声填一个错的成本价。改这里时别把核对拿掉。
 *
 * 测试：backend/tests/ai_read_test.php（纯函数，不联网）
 */

/**
 * 识别用的模型。系统设置「识别模型」留空时用它；以后出了更好的，改这一行就行（参数差别见 _aiBuildPayload）。
 *
 * 抄字这件事最贵的不是最准的。20261230～31 在线上拿编的单子比过，每次有几行认错：
 *                     普通手机照片 128 行   很糊的小图 112 行   一张图多少钱（美元）
 *   gpt-6.2-sol            0                12～13            0.010
 *   gpt-6.1-terra          2                16～18            0.005
 *   gpt-6.3-astra          1（另一组图）    18                0.035～0.06
 *   gpt-6-luna             6                45                0.001
 * 想得更久（:medium）、图放大、锐化都没有用。换模型以后照这个办法再比一次（请求头 X-Ai-Try，见 _aiParseTry），别只看名气和价钱。
 */
const AI_READ_MODEL = 'gpt-6.2-sol';
/** 复核用的模型：另一个模型独立再读一遍。和上面同一个就没有复核的意义了 */
const AI_CHECK_MODEL = 'gpt-6.1-terra';
/**
 * 第三遍：前两遍的单价 / 数量对不上（图糊）时才请最贵的这个再看一遍，三遍里两遍一样的算数。
 * 普通照片用不着它（6 张试下来一张都没用），一张图约 1.5 美分；很糊的图加上它，填错又没标出来的从 4～6 行降到 0～1 行（112 行里），
 * 和每张图都让它复核一样稳，钱只在糊的那几张上花。
 */
const AI_JUDGE_MODEL = 'gpt-6.3-astra';
/**
 * 文字用的模型：翻译物品名、合同条款、发票条款，写短视频文案。系统设置「文字模型」留空时用它。
 * 20261231 拿 90 行编的物品和 6 条合同在线上比过（45 行翻一次的钱，美元）：
 *   gpt-6.3-astra 0.11、gpt-6.2-sol 0.03、gpt-6.1-terra 0.012、gpt-6-luna 0.001。
 * terra 和 astra 一样用印尼五金店的叫法（Water Mur、Check Valve、Jidar、Paranet），便宜九成；sol 更像直译；luna 会把「全铜」翻成纯铜、
 * 「内爆」翻成 Dynabolt Internal。以前的 gpt-4o-mini 翻印尼语只翻了 9 行就停。
 */
const AI_TEXT_MODEL = 'gpt-6.1-terra';
/**
 * 想用的模型账号没开通 / 太忙时，依次往下换（识别时换了会告诉前端）。
 * 只放够用的：再往下的旧模型（gpt-5.4、gpt-4o）会把单价、单位认错，宁可报错让人重试，也不要闷声给一个错的
 */
const AI_FALLBACK_MODELS = ['gpt-6.2-sol', 'gpt-6.3-astra', 'gpt-6.1-terra'];
/** 一次识别最多花多少秒。网站服务器一般到 100 秒就掐断，留点余地 */
const AI_READ_BUDGET = 88;
/** 第一遍已经回来了，复核最多再等多少秒 */
const AI_CHECK_GRACE = 20;
/** 识别客户清单时提醒 AI 的几个形近字 */
const AI_LOOKALIKE = "\n容易看错的字：竖骨（不是坚骨）、天地骨（不是地骨）、石膏板（不是石羔板）、锯片（不是切片）、自攻螺丝（不是自枚螺丝）";

/* ================= 一、调模型 ================= */

/** GPT-5 以后、o 系列：输出上限换了参数名，不让传 temperature，多了 reasoning_effort */
function _aiIsNewModel(string $model): bool
{
    return (bool) preg_match('/^(gpt-([5-9]|\d{2,})([.\-]|$)|o\d|chat-latest)/i', $model);
}

/** 能收原尺寸图片的模型（5.4 起）。其余的只有 high，会先把图压小 */
function _aiTakesOriginal(string $model): bool
{
    return (bool) preg_match('/^gpt-(5\.([4-9]|\d{2,})|[6-9]|\d{2,})([.\-]|$)/i', $model);
}

/** 按模型和能力拼请求体。$off：上一次被接口退回来的参数，这次不带 */
function _aiBuildPayload(string $model, array $messages, array $opts = [], array $off = []): array
{
    // 设置里可以写「gpt-6.2-sol:medium」：冒号后面是让它想多久（low / medium / high），不写就是 low
    if (preg_match('/^([^:]+):(minimal|low|medium|high|xhigh)$/', $model, $x)) {
        $model = $x[1];
        $opts['effort'] = $x[2];
    }
    $detail = _aiTakesOriginal($model) && !isset($off['detail']) ? 'original' : 'high';
    foreach ($messages as &$m) {
        if (!is_array($m['content'] ?? null)) continue;
        foreach ($m['content'] as &$part) {
            if (($part['type'] ?? '') === 'image_url') $part['image_url']['detail'] = $detail;
        }
        unset($part);
    }
    unset($m);
    $max = (int) ($opts['max_tokens'] ?? 16000);
    $p = ['model' => $model, 'messages' => $messages];
    if (!isset($off['response_format'])) $p['response_format'] = ['type' => 'json_object'];
    if (_aiIsNewModel($model)) {
        $p['max_completion_tokens'] = $max + 8000;      // 新模型「想」的过程也算在输出里，多留一截
        if (!isset($off['reasoning_effort'])) $p['reasoning_effort'] = (string) ($opts['effort'] ?? 'low');
    } else {
        $p['max_tokens'] = min($max, 16000);
        if (!isset($off['temperature'])) $p['temperature'] = (float) ($opts['temperature'] ?? 0);
    }
    return $p;
}

/**
 * 接口报错归类。kind：
 *   param 这个模型不认某个参数（param 里是哪个）→ 去掉再试　　model 账号用不了这个模型 → 换一个
 *   rate 太忙 / 限流、server 对方出错 → 换一个　　quota 没余额、auth 密钥不对、timeout 超时、other 其他 → 直接告诉人
 */
function _aiErrorInfo(int $code, string $body, string $curlErr = ''): array
{
    $j = json_decode($body, true);
    $e = is_array($j) ? ($j['error'] ?? []) : [];
    $msg = (string) (is_array($e) ? ($e['message'] ?? '') : $e);
    $ec = (string) (is_array($e) ? ($e['code'] ?? '') : '');
    $et = (string) (is_array($e) ? ($e['type'] ?? '') : '');
    $param = (string) (is_array($e) ? ($e['param'] ?? '') : '');
    $low = strtolower($msg);
    if ($code === 0) {
        return ['kind' => stripos($curlErr, 'timed out') !== false ? 'timeout' : 'net', 'param' => '',
            'msg' => stripos($curlErr, 'timed out') !== false ? 'AI 太久没回应，请再试一次；图很长的话分两次截' : '连不上 AI 服务：' . $curlErr];
    }
    if ($ec === 'insufficient_quota' || $et === 'insufficient_quota' || str_contains($low, 'exceeded your current quota') || str_contains($low, 'billing')) {
        return ['kind' => 'quota', 'param' => '', 'msg' => 'OpenAI 账户没有余额了，要先充值，AI 识别才能用'];
    }
    if ($code === 401) return ['kind' => 'auth', 'param' => '', 'msg' => 'OpenAI 的 API Key 不对或者失效了，到「系统设置 → AI」重新填一次'];
    if ($ec === 'model_not_found' || ($code === 404 && str_contains($low, 'model')) || str_contains($low, 'does not exist')
        || str_contains($low, 'have access to') || str_contains($low, 'must be verified')) {
        return ['kind' => 'model', 'param' => '', 'msg' => $msg];
    }
    if ($code === 400 && ($param !== '' || str_contains($low, 'unsupported') || str_contains($low, 'not supported'))) {
        // param 可能是 "messages[1].content[1].image_url.detail" 这种长路径，只认最后一段
        $p = $param !== '' ? preg_replace('/^.*[.\]]/', '', $param) : '';
        foreach (['detail', 'reasoning_effort', 'temperature', 'response_format', 'max_completion_tokens', 'max_tokens'] as $k) {
            if ($p === $k || ($p === '' && str_contains($low, $k))) return ['kind' => 'param', 'param' => $k, 'msg' => $msg];
        }
    }
    if ($code === 429) return ['kind' => 'rate', 'param' => '', 'msg' => 'AI 服务现在太忙，过一会儿再试'];
    if ($code >= 500) return ['kind' => 'server', 'param' => '', 'msg' => 'AI 服务那边出错了，过一会儿再试'];
    return ['kind' => 'other', 'param' => $param, 'msg' => $msg !== '' ? $msg : ('HTTP ' . $code)];
}

/** 换下一个能试的模型；没有了返回 null */
function _aiNextModel(array $tried): ?string
{
    foreach (AI_FALLBACK_MODELS as $m) if (!in_array($m, $tried, true)) return $m;
    return null;
}

/**
 * 换模型以前先在线上比一比：管理员的请求头 X-Ai-Try 可以临时指定这一次用哪几个模型，
 * 比如 "read=gpt-6.1-terra; check=off; text=gpt-6-luna"。只管这一次请求，不动设置，同事照常用。
 * 各用了多少 token 回在响应头 X-Ai-Usage 里，好算钱。
 */
function _aiParseTry(string $h): array
{
    $keys = ['read' => 'vision_model', 'check' => 'check_model', 'judge' => 'judge_model', 'text' => 'model'];
    $out = [];
    foreach (explode(';', $h) as $part) {
        [$k, $v] = array_map('trim', array_pad(explode('=', $part, 2), 2, ''));
        if (!isset($keys[$k]) || !preg_match('/^(off|gpt-[\w.\-]+(:\w+)?)$/', $v)) continue;
        if ($v === 'off' && $k !== 'check' && $k !== 'judge') continue;
        $out[$keys[$k]] = $v === 'off' ? '' : $v;
    }
    return $out;
}

/** 这一次请求各模型用了多少 token，写进响应头（只在比较模型时） */
function _aiUsageHeader(array $results): void
{
    static $sum = [];
    foreach ($results as $r) {
        if (!$r['ok']) continue;
        $u = $r['data']['usage'] ?? [];
        $sum[$r['model']]['in'] = ($sum[$r['model']]['in'] ?? 0) + (int) ($u['prompt_tokens'] ?? 0);
        $sum[$r['model']]['cached'] = ($sum[$r['model']]['cached'] ?? 0) + (int) ($u['prompt_tokens_details']['cached_tokens'] ?? 0);
        $sum[$r['model']]['out'] = ($sum[$r['model']]['out'] ?? 0) + (int) ($u['completion_tokens'] ?? 0);
    }
    if (!headers_sent()) header('X-Ai-Usage: ' . json_encode($sum));
}

/**
 * 同时发几个请求，谁先回来先处理，出错的当场换参数 / 换模型重试，不用等别人。
 * @param array $jobs 每个：messages、model、opts（max_tokens / effort / temperature）、optional（复核用：回不来就算了，不换模型）
 * @param float $deadline microtime(true) 到这个点为止
 * @return array 下标对应：ok、data（接口返回）、model（实际用的）、wanted（本来想用的）、sec、kind、msg
 */
function _aiRunJobs(array $cfg, array $jobs, float $deadline): array
{
    $out = [];
    $st = [];
    foreach ($jobs as $i => $j) {
        $st[$i] = ['model' => (string) $j['model'], 'off' => [], 'tried' => [(string) $j['model']], 'tries' => 0, 't0' => microtime(true)];
        $out[$i] = ['ok' => false, 'data' => [], 'model' => (string) $j['model'], 'wanted' => (string) $j['model'], 'sec' => 0.0, 'kind' => 'timeout', 'msg' => 'AI 太久没回应，请再试一次；图很长的话分两次截'];
    }
    $mh = curl_multi_init();
    $live = [];
    $start = function (int $i) use (&$st, &$live, $jobs, $cfg, $mh, $deadline) {
        $st[$i]['tries']++;
        $ch = curl_init($cfg['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(_aiBuildPayload($st[$i]['model'], $jobs[$i]['messages'], $jobs[$i]['opts'] ?? [], $st[$i]['off']), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $cfg['api_key']],
            CURLOPT_TIMEOUT => max(5, (int) ceil($deadline - microtime(true))),
            CURLOPT_CONNECTTIMEOUT => 15,
        ]);
        curl_multi_add_handle($mh, $ch);
        $live[spl_object_id($ch)] = [$ch, $i];
    };
    foreach (array_keys($jobs) as $i) $start($i);

    $mainDoneAt = null;
    while ($live) {
        curl_multi_exec($mh, $running);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            [, $i] = $live[spl_object_id($ch)];
            unset($live[spl_object_id($ch)]);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $body = (string) curl_multi_getcontent($ch);
            $err = curl_error($ch) ?: curl_strerror((int) $info['result']);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $data = $code === 200 ? json_decode($body, true) : null;
            $out[$i]['sec'] = round(microtime(true) - $st[$i]['t0'], 1);
            $out[$i]['model'] = $st[$i]['model'];
            if (is_array($data)) {
                $out[$i] = ['ok' => true, 'data' => $data, 'kind' => '', 'msg' => ''] + $out[$i];
                continue;
            }
            $e = _aiErrorInfo($code, $body, $code ? '' : $err);
            $out[$i]['kind'] = $e['kind'];
            $out[$i]['msg'] = $e['msg'];
            if ($st[$i]['tries'] >= 6 || $deadline - microtime(true) < 8) continue;
            if ($e['kind'] === 'param' && !isset($st[$i]['off'][$e['param']])) {
                $st[$i]['off'][$e['param']] = true;
                $start($i);
            } elseif (in_array($e['kind'], ['model', 'rate', 'server'], true) && empty($jobs[$i]['optional']) && empty($jobs[$i]['solo'])) {
                $next = _aiNextModel($st[$i]['tried']);
                if ($next !== null) {
                    $st[$i]['model'] = $next;
                    $st[$i]['tried'][] = $next;
                    $st[$i]['off'] = [];
                    $start($i);
                }
            }
        }
        if (!$live || microtime(true) >= $deadline) break;
        // 要紧的都回来了，剩下的只是复核：再等一小会儿，不为它一直拖着
        $mustWait = array_filter($live, fn ($x) => empty($jobs[$x[1]]['optional']));
        if (!$mustWait) {
            $mainDoneAt ??= microtime(true);
            if (microtime(true) - $mainDoneAt > AI_CHECK_GRACE) break;
        }
        curl_multi_select($mh, 0.3);
    }
    foreach ($live as [$ch, $i]) {
        $out[$i]['sec'] = round(microtime(true) - $st[$i]['t0'], 1);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    if (!empty($cfg['try'])) _aiUsageHeader($out);
    return $out;
}

/** 接口返回 → AI 写的那段 JSON。被截断 / 不是 JSON 返回 null */
function _aiJobJson(array $job): ?array
{
    if (!$job['ok']) return null;
    $c = $job['data']['choices'][0] ?? [];
    if (($c['finish_reason'] ?? '') === 'length') return null;
    $s = trim((string) ($c['message']['content'] ?? ''));
    // 个别模型会包一层 ```json
    if (str_starts_with($s, '```')) $s = trim(preg_replace('/^```[a-z]*\s*|\s*```$/i', '', $s));
    $j = json_decode($s, true);
    return is_array($j) ? $j : null;
}

/**
 * 后面几页是带着第 1 页一起给 AI 看的（好让它知道哪一列是单价），它有时会把第 1 页的行又抄一遍，
 * 合计就多出一截、行数也对不上（20261230 用两页的 PDF 试出来的）。
 * 抄重的总在最前面、顺序也一样：开头这些行有一半以上和第 1 页同一位置的对得上，就把这一段去掉。
 */
function _aiDropRepeated(?array $first, ?array $page): ?array
{
    $a = array_values(array_filter((array) ($first['items'] ?? []), 'is_array'));
    $b = array_values(array_filter((array) ($page['items'] ?? []), 'is_array'));
    if (!$a || !$b) return $page;
    $dig = fn ($v) => preg_replace('/\D/', '', is_scalar($v) ? (string) $v : '');
    $same = function (array $x, array $y) use ($dig): bool {
        $n = _mtNorm(($x['n'] ?? '') . ($x['s'] ?? '')) === _mtNorm(($y['n'] ?? '') . ($y['s'] ?? '')) ? 1 : 0;
        foreach (['q', 'p'] as $k) if ($dig($x[$k] ?? '') !== '' && $dig($x[$k] ?? '') === $dig($y[$k] ?? '')) $n++;
        return $n >= 2;      // 品名规格、数量、单价三样里两样一样：图糊的时候两次读出来的字会差一点
    };
    $hit = 0;
    $last = -1;
    foreach (array_slice($b, 0, count($a) + 2) as $i => $x) {
        foreach (array_slice($a, max(0, $i - 2), 5) as $y) {
            if (!$same($x, $y)) continue;
            $hit++;
            $last = $i;
            break;
        }
    }
    if ($hit * 2 < count($a)) return $page;
    $page['items'] = array_slice($b, $last + 1);
    $page['rows_seen'] = max(count($page['items']), (int) ($page['rows_seen'] ?? 0) - $last - 1);
    return $page;
}

/**
 * 请最好的模型（AI_JUDGE_MODEL）照原来的问法再看一遍这几页。返回 [页 => 解析好的 JSON]。两种时候用：
 *   前两遍的数字对不上；复核那遍没回来（太忙、超时），补一遍，免得只读一遍、错了也标不出来。
 * 没回来、来不及就算了。$res 是 _aiReadPages() 的结果，用时、用量、看过哪几页记回去；看过的页不再看第二次。
 */
function _aiThirdLook(array $cfg, array &$res, array $pages): array
{
    $m = (string) ($cfg['judge_model'] ?? '');
    $pages = array_values(array_diff($pages, $res['judged'] ?? []));
    $left = min(AI_READ_BUDGET - (float) $res['info']['seconds'], 45);
    if (!$pages || $m === '' || $m === $cfg['vision_model'] || $m === $cfg['check_model'] || $left < 20) return [];
    $t0 = microtime(true);
    $jobs = [];
    foreach ($pages as $k) $jobs[$k] = ['messages' => $res['msgs'][$k], 'model' => $m, 'opts' => [], 'solo' => true];
    $out = [];
    foreach (_aiRunJobs($cfg, $jobs, $t0 + $left) as $k => $r) {
        $res['info']['usage']['in'] += (int) ($r['data']['usage']['prompt_tokens'] ?? 0);
        $res['info']['usage']['out'] += (int) ($r['data']['usage']['completion_tokens'] ?? 0);
        $j = _aiJobJson($r);
        if ($j !== null) $out[$k] = $k > 0 ? _aiDropRepeated($res['main'][0], $j) : $j;
    }
    $res['judged'] = array_merge($res['judged'] ?? [], array_keys($out));
    $res['info']['seconds'] = round($res['info']['seconds'] + microtime(true) - $t0, 1);
    if ($out) $res['info'] = ['judge_model' => $m, 'judge_pages' => count($res['judged'])] + $res['info'];
    return $out;
}

/** 有几页只读到一遍（复核没回来，补的那遍也没有）：没有第二遍可对，错了标不出来，要说一声。没有这种页返回空 */
function _aiSingleNote(array $res): string
{
    if (empty($res['single'])) return '';
    $p = count($res['main']) > 1 ? '第 ' . implode('、', array_map(fn ($k) => $k + 1, $res['single'])) . ' 页' : '这张图';
    return "{$p}这次只读到一遍，没有第二遍可以对，认错了也标不出来。逐行对一下原图，或者再识别一次";
}

/**
 * 几遍读出来的同一格，两遍以上一样的算数。空着的不算。
 * 返回 [用第几遍的（都空 = null），大家是不是都一样（只有一遍看清的不算）]
 */
function _aiVote(array $vals, callable $same): array
{
    $have = array_filter($vals, fn ($v) => $v !== null && $v !== '');
    if (!$have) return [null, true];
    foreach ($have as $i => $v) {
        $n = count(array_filter($have, fn ($w) => $same($v, $w)));
        if ($n >= 2) return [$i, $n === count($have)];
    }
    return [array_key_first($have), false];
}

/**
 * 读一份资料（几页图 / 一段文字）。每页单独问、同时问，所以页数多也不会更慢；图片再让复核模型独立读一遍。
 *
 * @param array $pages  每页的内容：图片传 ['image' => dataUrl]，文字传 ['text' => '…']
 * @param string $ask   交代给模型的那句话（会放在图前面）
 * @return array main：每页的 JSON（读失败的页是 null）；check：同上，没有复核就是 null；single：该复核、但只读到一遍的页；
 *               msgs：每页的问法（看第三遍时照着问）；info：用了什么模型、几秒、错误
 */
function _aiReadPages(array $cfg, string $sys, array $pages, string $ask, bool $withCheck = true, string $checkSys = ''): array
{
    $t0 = microtime(true);
    $n = count($pages);
    $msgs = [];
    foreach (array_values($pages) as $k => $pg) {
        if (isset($pg['image'])) {
            $c = [['type' => 'text', 'text' => $ask]];
            if (!empty($pg['text'])) $c[] = ['type' => 'text', 'text' => $pg['text']];
            if ($n > 1 && $k > 0) {
                // 后面几页常常没有表头，把第一页一起给它看，才知道哪一列是单价
                $c[] = ['type' => 'text', 'text' => "这份资料一共 {$n} 张图。下面第一张是第 1 页，**只用来看表头是哪几列。它的行已经有人抄过了，再抄就重复了，一行都不要抄**："];
                $c[] = ['type' => 'image_url', 'image_url' => ['url' => $pages[0]['image']]];
                $c[] = ['type' => 'text', 'text' => '下面这张才是要抄的第 ' . ($k + 1) . ' 页，只抄**这一张图**上的行，全部抄下来（rows_seen 也只数这一张的）：'];
            } elseif ($n > 1) {
                $c[] = ['type' => 'text', 'text' => "这份资料一共 {$n} 张图，这是第 1 页，只抄这一页上的行："];
            }
            $c[] = ['type' => 'image_url', 'image_url' => ['url' => $pg['image']]];
            $msgs[] = [['role' => 'system', 'content' => $sys], ['role' => 'user', 'content' => $c]];
        } else {
            $msgs[] = [['role' => 'system', 'content' => $sys], ['role' => 'user', 'content' => $ask . "\n\n" . (string) $pg['text']]];
        }
    }
    $jobs = [];
    foreach ($msgs as $m) $jobs[] = ['messages' => $m, 'model' => $cfg['vision_model'], 'opts' => []];
    $check = $withCheck && $cfg['check_model'] !== '' && $cfg['check_model'] !== $cfg['vision_model'];
    if ($check) foreach ($msgs as $m) {
        if ($checkSys !== '') $m[0]['content'] = $checkSys;
        $jobs[] = ['messages' => $m, 'model' => $cfg['check_model'], 'opts' => [], 'optional' => true];
    }
    $res = _aiRunJobs($cfg, $jobs, $t0 + AI_READ_BUDGET);

    $main = array_map('_aiJobJson', array_slice($res, 0, $n));
    $chk = $check ? array_map('_aiJobJson', array_slice($res, $n)) : null;
    $usedCheckAsMain = false;
    $err = '';
    foreach ($main as $k => $v) {
        if ($v !== null) continue;
        // 第一遍没回来（超时、被截断），复核那遍有就先用复核的
        if ($chk !== null && $chk[$k] !== null) {
            $main[$k] = $chk[$k];
            $chk[$k] = null;
            $usedCheckAsMain = true;
        } elseif ($err === '') {
            $err = $res[$k]['ok'] ? '这份资料太长，AI 一次没写完。请分成两次截图 / 上传' : $res[$k]['msg'];
        }
    }
    for ($k = 1; $k < $n; $k++) {
        $main[$k] = _aiDropRepeated($main[0], $main[$k]);
        if ($chk !== null) $chk[$k] = _aiDropRepeated($chk[0] ?? $main[0], $chk[$k]);
    }
    $usage = ['in' => 0, 'out' => 0];
    foreach ($res as $r) {
        $usage['in'] += (int) ($r['data']['usage']['prompt_tokens'] ?? 0);
        $usage['out'] += (int) ($r['data']['usage']['completion_tokens'] ?? 0);
    }
    $first = $res[0];
    $out = [
        'main' => $main,
        'check' => $chk,
        'single' => [],
        'msgs' => $msgs,
        'error' => $err,
        'info' => [
            'model' => $usedCheckAsMain ? $cfg['check_model'] : $first['model'],
            // 本来想用的模型没用上（账号没开通、太忙、超时），前端要告诉人
            'fallback_model' => $usedCheckAsMain ? $cfg['check_model'] : ($first['model'] !== $first['wanted'] ? $first['model'] : null),
            'check_model' => $chk !== null && array_filter($chk) ? $cfg['check_model'] : null,
            'seconds' => round(microtime(true) - $t0, 1),
            'usage' => $usage,
        ],
    ];
    if ($check) {
        $one = array_keys(array_filter($main, fn ($p, $k) => $p !== null && $chk[$k] === null, ARRAY_FILTER_USE_BOTH));
        foreach (_aiThirdLook($cfg, $out, $one) as $k => $p) {
            $out['check'][$k] = $p;
            $out['info']['check_model'] ??= $cfg['judge_model'];
        }
        $out['single'] = array_values(array_filter($one, fn ($k) => $out['check'][$k] === null));
    }
    return $out;
}

/* ================= 二、数字和单位 ================= */

/** 只含数字、点、逗号的一段 → 数字。$dot3：「12.500」这种点后面正好三位的，当千分位 */
function _aiNumToken(string $t, bool $dot3): ?float
{
    $t = trim($t, '.,');
    if ($t === '' || !preg_match('/^\d[\d.,]*$/', $t)) return null;
    $dots = substr_count($t, '.');
    $commas = substr_count($t, ',');
    if ($dots && $commas) {
        // 两种都有：靠后的那个是小数点。1.250.000,00 / 1,250,000.00
        $dec = strrpos($t, '.') > strrpos($t, ',') ? '.' : ',';
        $t = str_replace([$dec === '.' ? ',' : '.', $dec], ['', '.'], $t);
        return substr_count($t, '.') > 1 ? null : (float) $t;
    }
    if (!$dots && !$commas) return (float) $t;
    $sep = $dots ? '.' : ',';
    $parts = explode($sep, $t);
    // 三位一组：1.250.000、12,500。以 0 开头的（0.125）一定是小数
    $grouped = $parts[0] !== '' && $parts[0][0] !== '0' && strlen($parts[0]) <= 3
        && !array_filter(array_slice($parts, 1), fn ($x) => strlen($x) !== 3);
    if (count($parts) > 2) return (float) implode('', $parts);
    if ($grouped && ($sep === ',' || $dot3)) return (float) implode('', $parts);
    return (float) str_replace(',', '.', $t);
}

/**
 * 报价单上写的钱 → 数字；认不出返回 null。
 * 印尼盾：12.500 = 一万二千五；人民币：12.500 = 十二块五。
 * 「Rp 12.500」「1.250.000,00」「12,500」「350.000,-」「85rb」「45k」「1,2 jt」「8.750/btg」都认
 */
function _aiNum($v, string $currency = 'IDR'): ?float
{
    if (is_int($v) || is_float($v)) return (float) $v;
    $s = trim(mb_convert_kana((string) $v, 'as'));
    if ($s === '' || str_contains($s, '?')) return null;
    if (preg_match('/^-?\d+(\.\d+)?e[+\-]?\d+$/i', $s)) return (float) $s;     // Excel 里的 1.25E6
    $s = str_replace(["\u{00A0}", "'", '’', '，', '。', '、'], [' ', '', '', ',', '.', ' '], $s);
    $s = preg_replace('/(?<=\d) (?=\d{3}(?!\d))/', '', $s);                     // 12 500 000
    // 「千克」「千瓦」不是一千；「条」在单据上是单位（安全带 22 条），不当一百万算
    if (!preg_match('/(\d[\d.,]*)\s*(?:(百万|万|千(?![克瓦米]))|(ribu|rb|juta|jt|k)(?![a-z]))?/iu', $s, $m)) return null;
    $n = _aiNumToken($m[1], strtoupper($currency) !== 'CNY');
    if ($n === null) return null;
    $unit = strtolower(($m[2] ?? '') . ($m[3] ?? ''));
    $mul = ['百万' => 1e6, 'juta' => 1e6, 'jt' => 1e6, '万' => 1e4, '千' => 1e3, 'ribu' => 1e3, 'rb' => 1e3, 'k' => 1e3][$unit] ?? 1;
    if ($mul !== 1) {
        // 「1.250 jt」「45.5rb」：带了单位的，点就是小数点；「12.500 ribu」没人这么写
        $n = _aiNumToken($m[1], false) ?? $n;
    }
    return round($n * $mul, 4);
}

/**
 * 数量 → 数字。「1.250」有两种读法（一千二百五 / 一点二五）：先看哪种能让 单价 × 数量 = 金额，
 * 看不出来就按单位：吨、立方按小数，其余按千分位
 */
function _aiQty($v, string $unit = '', ?float $price = null, ?float $amount = null): ?float
{
    $a = _aiNum($v, 'IDR');
    $b = _aiNum($v, 'CNY');
    if ($a === null || $b === null || abs($a - $b) < 1e-9) return $a;
    if ($price > 0 && $amount > 0) {
        $tol = max(1, $amount * 0.005);
        $okA = abs($a * $price - $amount) <= $tol;
        $okB = abs($b * $price - $amount) <= $tol;
        if ($okA !== $okB) return $okA ? $a : $b;
    }
    return in_array(_aiNormalizeUnit($unit), ['吨', '立方'], true) ? $b : $a;
}

/** 单位归一：印尼文缩写、繁体、英文写法都换成系统里用的那一种。认不出的原样留着 */
function _aiNormalizeUnit(string $unit): string
{
    $u = trim(mb_convert_kana($unit, 'as'));
    if ($u === '') return '件';
    static $map = [
        'btg' => '根', 'batang' => '根', 'length' => '根', 'lgth' => '根',
        'lbr' => '张', 'lembar' => '张', 'sheet' => '张', 'sheets' => '张', 'sht' => '张', '張' => '张',
        'pcs' => '个', 'pc' => '个', 'pce' => '个', 'buah' => '个', 'bh' => '个', 'biji' => '个', 'ea' => '个', 'each' => '个', '個' => '个',
        'sak' => '包', 'zak' => '包', 'bag' => '包', 'bags' => '包', 'pack' => '包', 'pak' => '包', 'pck' => '包', 'bks' => '包', 'bungkus' => '包',
        'krg' => '袋', 'karung' => '袋',
        'dus' => '箱', 'box' => '箱', 'karton' => '箱', 'ctn' => '箱', 'carton' => '箱',
        'kotak' => '盒', 'ktk' => '盒',
        'roll' => '卷', 'rol' => '卷', 'rolls' => '卷',
        'set' => '套', 'sets' => '套', 'unit' => '台', 'units' => '台',
        'kg' => 'KG', 'kgs' => 'KG', 'kilo' => 'KG', 'ton' => '吨', 'tons' => '吨', 'mt' => '吨', '噸' => '吨',
        'm' => '米', "m'" => '米', 'm1' => '米', 'mtr' => '米', 'mtrs' => '米', 'meter' => '米', 'meters' => '米', 'metre' => '米', '公尺' => '米',
        'm2' => '㎡', 'm²' => '㎡', 'sqm' => '㎡', 'm3' => '立方', 'm³' => '立方', 'cbm' => '立方',
        'btl' => '瓶', 'botol' => '瓶', 'klg' => '罐', 'kaleng' => '罐', 'pail' => '桶', 'ember' => '桶', 'drum' => '桶', 'galon' => '桶',
        'ltr' => '升', 'liter' => '升', 'litre' => '升', 'psg' => '对', 'pasang' => '对', 'pair' => '对', 'pairs' => '对', 'prs' => '对',
        'lsn' => '打', 'lusin' => '打', 'ikat' => '捆', '條' => '条',
        'lonjor' => '根', 'ljr' => '根', 'tabung' => '瓶', 'tbg' => '瓶', 'gulung' => '卷', 'keping' => '片', 'stel' => '套',
        'dos' => '箱', 'jerigen' => '桶', 'kubik' => '立方', 'rit' => '车', 'lot' => '批',
    ];
    $k = rtrim(mb_strtolower($u), '. ');
    return $map[$k] ?? $u;
}

/**
 * 单价是按什么算的：长度 / 重量 / 面积 / 体积 / 一包装 / 一件。口径不一样，这个单价就不能直接填。
 * 没写单位、或者写「件」（系统的默认值）说明不了什么，返回空
 */
function _aiUnitClass(string $unit): string
{
    $raw = trim($unit);
    if ($raw === '' || $raw === '?' || $raw === '？') return '';
    $u = _aiNormalizeUnit($raw);
    if ($u === '件') return '';
    if (in_array($u, ['米', '公里', '尺', '英尺', '延米'], true)) return '长度';
    if (in_array($u, ['KG', '公斤', '千克', '吨', '斤', '克'], true)) return '重量';
    if (in_array($u, ['㎡', '平方', '平方米', '平米', '平'], true)) return '面积';
    if (in_array($u, ['立方', '立方米', '方', '升'], true)) return '体积';
    if (in_array($u, ['箱', '盒', '包', '袋', '打', '捆', '托'], true)) return '包装';
    return '件数';
}

/** 两个单位是不是同一种（「公斤」和「KG」算同一种） */
function _aiSameUnit(string $a, string $b): bool
{
    $n = fn (string $x) => ['公斤' => 'KG', '千克' => 'KG', '平方' => '㎡', '平方米' => '㎡', '平米' => '㎡', '立方米' => '立方', '方' => '立方'][_aiNormalizeUnit($x)] ?? _aiNormalizeUnit($x);
    return $n($a) === $n($b);
}

/* ================= 三、供应商报价单 ================= */

/** 给模型的说明：照抄 + 对行。$catalog 是询价清单 */
function _aiQuotePrompt(array $catalog): string
{
    $list = implode("\n", array_map(fn ($c) => implode(' | ', [
        $c['id'], $c['line_no'], str_replace(["\n", '|'], ' ', $c['product_name']), str_replace(["\n", '|'], ' ', $c['spec']), rtrim(rtrim(number_format((float) $c['qty'], 3, '.', ''), '0'), '.'), $c['unit'],
    ]), $catalog));
    return <<<TXT
你是建材报价单识别员。把供应商报价单上的产品行一行一行照抄下来，再对到询价清单里的行。

询价清单（id | 行号 | 品名 | 规格 | 数量 | 单位）：
{$list}

只输出 JSON，不要解释：
{"rows_seen":0,"cur":"","total":"","freight":"","tax":"","items":[{"id":0,"n":"","s":"","u":"","q":"","p":"","a":"","b":"","m":"","l":"","r":""}],"remark":""}

每个键的意思：
- rows_seen：报价单上一共有几个产品行（不算表头、合计、运费）。先数，再抄，一行都不能少
- cur：报价单上写明的币种：Rp / IDR 写 "IDR"，¥ / 元 / RMB / 人民币 写 "CNY"，$ / USD 写 "USD"；没写就空着，不要猜
- freight：运费（ongkos kirim / ongkir / 送货费）单独写了一行金额的，照抄那个金额，不要放进 items；没有就空着
- total：报价单上写的货款合计，照抄原文；没写就空着
- tax：报价单上写明单价含税（含税 / inc PPN / sudah PPN）写 "含税"，写明不含税（不含税 / belum PPN / exc PPN，或者合计下面另加一行 PPN）写 "不含税"，没写就空着
- id：对上的询价清单 id，对不上写 0（这一行照样要抄）
- n 品名、s 规格、u 单位、q 数量、p 单价、a 金额、b 品牌、m 型号、l 货期、r 这一行的备注。报价单上没有的键不用写
- remark：付款条件、运费、交货期、有效期这些整体说明，照抄原文；没有就空着

照抄的规矩：
1. u、q、p、a 完全照原文抄，一个点、一个逗号都不改。写着 12.500 就抄 "12.500"，不要换成 12500 或 12.5，不要自己算
2. 每一行只抄同一条横线上的格子，不要串到上一行或下一行。抄完一行，核对一下 数量 × 单价 是不是等于这一行的金额，不等就重新看一遍图
3. 单位一个一个看清楚再抄：个、米、根、支、张、片、只、套、包、卷、件，字形很像。看图上写的是哪个字，不要按产品去猜
4. 看不清的格子写 "?"，不要猜
5. 几乎一样、只有尺寸 / 楼层 / 颜色不同的是不同的行，都要抄，不能合并，不能写「同上」

对行的规矩：
1. 品名是同一样东西，规格里的数字也对得上，才算对上。1*25 和 1*35、50 平方和 35 平方是不同的行。
   报价单上这一行没写规格（聊天里常这样：「直接 9.8」）、清单里这样东西又只有一行的，也算对上；清单里有好几种规格的写 0
2. 品名写法不同、语言不同没关系（pipa = 管，knee / elbow = 弯头，baut = 螺栓）
3. 每个 id 只用一次。行数和顺序都一样时，按顺序对
4. 拿不准就写 0，不要硬对
TXT;
}

/** 模型返回的一页 → 规整的行。数字在这里换算，原文留着给人核对 */
function _aiQuoteRows(?array $parsed, string $currency = 'IDR'): array
{
    $rows = [];
    foreach ((array) ($parsed['items'] ?? []) as $it) {
        if (!is_array($it)) continue;
        $s = fn (string $k) => trim((string) (is_scalar($it[$k] ?? null) ? $it[$k] : ''));
        $r = [
            'id' => (int) ($it['id'] ?? 0), 'name' => $s('n'), 'spec' => $s('s'), 'unit' => $s('u'),
            'qty_text' => $s('q'), 'price_text' => $s('p'), 'amount_text' => $s('a'),
            'brand' => $s('b'), 'model' => $s('m'), 'lead_time' => $s('l'), 'remark' => $s('r'),
        ];
        if ($r['name'] === '' && $r['spec'] === '' && $r['price_text'] === '') continue;
        $rows[] = _aiSettleRow($r, $currency);
    }
    return $rows;
}

/**
 * 一行的 单价 / 数量 / 金额 换成数字，互相验证。
 * proved = 单价 × 数量 正好等于报价单上写的金额，这一行的单价不用再怀疑
 */
function _aiSettleRow(array $r, string $currency = 'IDR'): array
{
    // 「35 个」写在一格里：单位从数量格里拆出来
    if ($r['unit'] === '' && preg_match('/^[\d.,\s]+\s*([^\d.,\s].*)$/u', $r['qty_text'], $m)) $r['unit'] = trim($m[1]);
    // 「12.500/btg」：单位写在单价后面
    if ($r['unit'] === '' && preg_match('/\d\s*\/\s*([a-z\x{4e00}-\x{9fa5}][a-z\x{4e00}-\x{9fa5}²³\d]{0,7})\s*$/iu', $r['price_text'], $m)) $r['unit'] = $m[1];
    $price = _aiNum($r['price_text'], $currency);
    $amount = _aiNum($r['amount_text'], $currency);
    $qty = _aiQty($r['qty_text'], $r['unit'], $price, $amount);
    $r['price_note'] = '';
    $fits = fn (?float $p, ?float $q, ?float $a) => $p > 0 && $q > 0 && $a > 0 && abs($p * $q - $a) <= max(1, $a * 0.001);
    $idr = strtoupper($currency) !== 'CNY';
    if (!($price > 0) && $amount > 0 && $qty > 0) {
        $price = round($amount / $qty, 4);
        $r['price_note'] = '报价单上没写单价，按 金额 ÷ 数量 算的';
    } elseif ($idr && $price > 0 && $price < 10000 && !$fits($price, $qty, $amount) && $fits($price * 1000, $qty, $amount)) {
        $price *= 1000;       // 单价栏按「千」写的：45 × 35 = 1.575.000
    } elseif ($fits($price, $qty, $amount !== null ? $amount * 1000 : null)) {
        $amount *= 1000;      // 金额栏按「千」写的
    }
    $r['price'] = $price > 0 ? $price : null;
    $r['qty'] = $qty;
    $r['amount'] = $amount;
    $r['proved'] = $r['price_note'] === '' && $fits($r['price'], $qty, $amount);
    return $r;
}

/** 报价单上写的币种 → CNY / IDR / USD，没写或认不出 = 空 */
function _aiCurrency(string $s): string
{
    $u = strtoupper(trim($s));
    if ($u === '') return '';
    if (preg_match('/IDR|RP|盾/u', $u)) return 'IDR';
    if (preg_match('/CNY|RMB|¥|￥|元|人民币/u', $u)) return 'CNY';
    return preg_match('/USD|\$|美/u', $u) ? 'USD' : '';
}

/**
 * 微信里报价常常省掉三个零：「弯头 12.5，直接 9.8，方管 187」。印尼盾没有十几盾的东西，
 * 一张单子里一半以上的单价不到 50，就是按「千」写的 → 整张乘 1000，外面要说一声。
 * 返回 [行, 乘过没有]。
 */
function _aiScaleThousands(array $rows, string $currency): array
{
    if (strtoupper($currency) !== 'IDR') return [$rows, false];
    $p = array_filter(array_column($rows, 'price'), fn ($x) => $x !== null);
    $tiny = count(array_filter($p, fn ($x) => $x < 50));
    if (!$p || $tiny * 2 < count($p)) return [$rows, false];
    foreach ($rows as &$r) {
        if ($r['price'] === null || $r['price'] >= 10000) continue;
        // 金额栏也是按千写的（12.5 × 35 = 437.5）就一起乘；金额是全数的，_aiSettleRow 已经把单价补成千了
        if ($r['amount'] > 0 && $r['qty'] > 0 && abs($r['price'] * $r['qty'] - $r['amount']) <= max(1, $r['amount'] * 0.001)) $r['amount'] *= 1000;
        $r['price'] = round($r['price'] * 1000, 2);
    }
    unset($r);
    return [$rows, true];
}

/**
 * 两遍对读：以第一遍为准，和第二遍不一样的地方记下来。
 * 返回 [行, 疑点]，疑点按询价行 id 记：[id => ['…', '…']]
 */
function _aiMergeQuoteReads(array $main, ?array $check, string $currency = 'IDR'): array
{
    $doubts = [];
    if ($check === null) return [$main, $doubts];
    $sym = strtoupper($currency) === 'CNY' ? '¥' : 'Rp ';
    $f = fn (float $n) => $sym . number_format($n, $n == floor($n) ? 0 : 2);
    $at = [];
    foreach ($main as $k => $r) if ($r['id'] && !isset($at[$r['id']])) $at[$r['id']] = $k;
    foreach ($check as $c) {
        $id = $c['id'];
        if (!$id) continue;
        if (!isset($at[$id])) {
            // 第一遍抄了这一行但没对上清单 → 用第二遍的对法；第一遍压根没有 → 补进来
            foreach ($main as $k => $r) {
                if ($r['id'] === 0 && $r['price'] !== null && $r['price'] === $c['price'] && _mtSim($r['name'] . $r['spec'], $c['name'] . $c['spec']) > 0.8) {
                    unset($main[$k]);
                    break;
                }
            }
            $main[] = $c;
            $at[$id] = array_key_last($main);
            $doubts[$id][] = '两遍里只有一遍对上了这一行，看一眼是不是它';
            continue;
        }
        $m = $main[$at[$id]];
        if ($m['price'] === null && $c['price'] !== null) {
            $main[$at[$id]] = $c;
            if (!$c['proved']) $doubts[$id][] = '两遍里只有一遍看清了单价，核对一下';
        } elseif ($m['price'] !== null && $c['price'] === null && !$m['proved']) {
            $doubts[$id][] = '两遍里只有一遍看清了单价，核对一下';
        } elseif ($m['price'] !== null && $c['price'] !== null && abs($m['price'] - $c['price']) > 0.005 && !$m['proved']) {
            if ($c['proved']) {
                $main[$at[$id]] = $c;
                $doubts[$id][] = '两遍读的单价不一样：' . $f($m['price']) . ' / ' . $f($c['price']) . '，填的是和金额对得上的那个';
            } else {
                $doubts[$id][] = '两遍读的单价不一样：' . $f($m['price']) . ' / ' . $f($c['price']) . '，看一眼原图';
            }
        }
        if (_aiUnitClass($m['unit']) !== '' && _aiUnitClass($c['unit']) !== '' && !_aiSameUnit($m['unit'], $c['unit'])) {
            $doubts[$id][] = "单位两遍读的不一样：{$m['unit']} / {$c['unit']}";
        }
    }
    return [array_values($main), $doubts];
}

/** 这一行的单价是不是几遍没读到一块去（和金额对得上、已经能定的不算） */
function _aiPriceUnsure(array $ds): bool
{
    return (bool) preg_grep('/^[两三]遍.*单价.*看一眼原图|^两遍里只有一遍看清了单价/u', $ds);
}

/**
 * 看了第三遍以后重新定单价：三遍里两遍一样的算数。$rows、$doubts 是前两遍合好的，$reads = [第一遍, 第二遍, 第三遍]。
 * 和金额对得上的行（proved）不用投票。前两遍一样、第三遍不一样的也标出来：图糊的时候前两遍会一起看错。
 */
function _aiVotePrices(array $rows, array $doubts, array $reads, string $currency): array
{
    $sym = strtoupper($currency) === 'CNY' ? '¥' : 'Rp ';
    $f = fn (?float $n) => $n === null ? '没看清' : $sym . number_format($n, $n == floor($n) ? 0 : 2);
    $by = array_map(function (array $rs) {
        $o = [];
        foreach ($rs as $r) if ($r['id'] && !isset($o[$r['id']])) $o[$r['id']] = $r;
        return $o;
    }, array_values($reads));
    foreach ($rows as $k => $r) {
        $id = $r['id'];
        if (!$id || $r['proved'] || !isset($by[2][$id])) continue;
        $p = array_map(fn ($b) => $b[$id]['price'] ?? null, $by);
        [$w, $all] = _aiVote($p, fn (float $a, float $b) => abs($a - $b) <= 0.005);
        if ($w === null) continue;
        if ($r['price'] === null || abs($r['price'] - $p[$w]) > 0.005) $rows[$k] = $by[$w][$id];
        // 前两遍关于单价的话不要了，换成三遍合起来的说法
        $d = array_values(preg_grep('/单价(不一样|，核对一下)/u', $doubts[$id] ?? [], PREG_GREP_INVERT));
        if (!$all) $d[] = '三遍读的单价不一样：' . implode(' / ', array_map($f, $p)) . '，填的是 ' . $f($p[$w]) . '，看一眼原图';
        if ($d) $doubts[$id] = $d; else unset($doubts[$id]);
    }
    return [$rows, $doubts];
}

/**
 * 逐行核对，把结果整理成前端要的样子（20261123 起就有，20261230 重写）。
 * AI 认错没法杜绝，错了必须能被发现：数量、行金额、总价、单位口径、原文数字，互相对。
 *
 * @param array $rows    _aiQuoteRows / _aiMergeQuoteReads 出来的行
 * @param array $doubts  两遍对读的疑点
 * @param array $meta    rows_seen 报价单上几行；total 总价原文；tax 含税 / 不含税；incl 这张单填的是不是含税价；currency；src 原文文字（有的话）
 * @return array items 填表用；doubts 按行；notes 整体的提示；warnings 两样合在一起的文字（给还没刷新的旧页面用）；unmatched 没对上清单的行；subtotal / calc_total
 */
function _aiCheckQuoteRows(array $rows, array $catalog, array $doubts, array $meta): array
{
    $cur = strtoupper((string) ($meta['currency'] ?? 'IDR'));
    $sym = $cur === 'CNY' ? '¥' : 'Rp ';
    $fmt = fn (float $n) => number_format($n, $n == floor($n) ? 0 : 2);
    $byId = [];
    foreach ($catalog as $c) $byId[(int) $c['id']] = $c;
    $label = fn (array $c) => "第 {$c['line_no']} 行「{$c['product_name']}" . ((string) $c['spec'] !== '' ? " {$c['spec']}" : '') . "」";

    $srcNums = [];
    if ((string) ($meta['src'] ?? '') !== '') {
        preg_match_all('/\d[\d.,]*\d|\d/', (string) $meta['src'], $m);
        foreach ($m[0] as $x) {
            $n = _aiNum($x, $cur);
            if ($n !== null) $srcNums[(string) round($n, 2)] = true;
        }
    }

    // 报价单写的不是这张单的币种：数字照样认出来，但每一行都要换算过才能存
    $cn = ['IDR' => '印尼盾', 'CNY' => '人民币', 'USD' => '美元'];
    $qc = (string) ($meta['quote_cur'] ?? '');
    $otherCur = $qc !== '' && $qc !== $cur ? ($cn[$qc] ?? $qc) : '';

    // 价目表那种报价单，数量一栏全写 1：不是对错行，别每行都标
    $qs = array_filter(array_column($rows, 'qty'), fn ($q) => $q > 0);
    $allOne = count($qs) >= 2 && !array_filter($qs, fn ($q) => abs($q - 1) > 0.0001);

    $items = [];
    $unmatched = [];
    $seen = [];
    $sum = 0.0;         // 报价单上所有行（包括没对上清单的）加起来，用来和报价单写的总价对
    $sumOk = $rows !== [];
    foreach ($rows as $r) {
        $line = $r['proved'] ? $r['amount'] : ($r['price'] !== null && $r['qty'] > 0 ? $r['price'] * $r['qty'] : null);
        if ($line === null) $sumOk = false;
        else $sum += $line;

        $id = $r['id'];
        if (!isset($byId[$id]) || isset($seen[$id])) {
            // 同一样东西报价单上写了两次、价也一样：不用操心
            if (isset($seen[$id]) && $r['price'] !== null && abs($r['price'] - $seen[$id]) < 0.005) continue;
            if ($r['price'] !== null || $r['name'] !== '') {
                $unmatched[] = ['product_name' => $r['name'], 'spec' => $r['spec'], 'unit' => $r['unit'], 'qty' => $r['qty'], 'supplier_price' => $r['price']];
            }
            if (isset($seen[$id])) $doubts[$id][] = '报价单上有两行都像是它（另一行 ' . ($r['price'] !== null ? $sym . $fmt($r['price']) : '没认出单价') . '），只填了第一行';
            continue;
        }
        $seen[$id] = $r['price'] ?? -1.0;
        $c = $byId[$id];
        $d = [];
        if ($r['price'] === null) {
            $d[] = '没认出单价，要手填';
        } else {
            if ($otherCur !== '') $d[] = "单价是{$otherCur}，要换算";
            if ($r['price_note'] !== '') $d[] = $r['price_note'];
            if ($r['qty'] > 0 && $r['amount'] > 0 && !$r['proved'] && $r['price_note'] === '') {
                $d[] = '单价 ' . $fmt($r['price']) . ' × 数量 ' . $fmt($r['qty']) . ' 不等于报价单上的金额 ' . $fmt($r['amount']) . '，单价可能认错了';
            }
            if ($cur !== 'CNY' && $r['price'] < 50 && $otherCur === '') $d[] = '单价只有 ' . $fmt($r['price']) . '，像是少了三个零';
            if ($srcNums && !$r['proved'] && $r['price_note'] === '' && !isset($srcNums[(string) round($r['price'], 2)]) && !isset($srcNums[(string) round($r['price'] / 1000, 2)])) {
                $d[] = '单价 ' . $fmt($r['price']) . ' 在报价单原文里找不到';
            }
        }
        $uq = _aiUnitClass($r['unit']);
        $uc = _aiUnitClass((string) $c['unit']);
        $cq = (float) $c['qty'];
        $sameQty = !($r['qty'] > 0) || abs($r['qty'] - $cq) <= 0.0001;
        if ($uq !== '' && $uc !== '' && $uq !== $uc) {
            // 按根卖、按米询价这种：把这一行的总价摊到询价数量上，给人参考，不替他改
            $line = $r['amount'] > 0 ? $r['amount'] : ($r['price'] > 0 && $r['qty'] > 0 ? $r['price'] * $r['qty'] : 0);
            $d[] = "报价单按「{$r['unit']}」报价" . ($sameQty || !($r['qty'] > 0) ? '' : "（{$fmt($r['qty'])} {$r['unit']}）") . "，询价是 {$fmt($cq)} {$c['unit']}，单价要换算"
                . (!$sameQty && $line > 0 && $cq > 0 ? '；这一行一共 ' . $fmt($line) . "，按 {$fmt($cq)} {$c['unit']}摊是 " . $fmt(round($line / $cq, $cur === 'CNY' ? 2 : 0)) . " / {$c['unit']}" : '');
        } elseif (!$sameQty && !$allOne) {
            $d[] = '询价数量是 ' . $fmt($cq) . '，报价单这一行写的是 ' . $fmt($r['qty']) . '，看看是不是对错行了';
        }
        // 聊天里常省掉规格：「直接 9.8」。清单里只有一行直接就对上了，但规格要人看一眼（数量写了而且一样的就不用）
        if (preg_match('/\d/', (string) $c['spec']) && !preg_match('/\d/', $r['name'] . $r['spec'] . $r['model']) && !($r['qty'] > 0 && $sameQty)) {
            $d[] = "报价单上没写规格，看看是不是「{$c['spec']}」的";
        }
        if ($d) $doubts[$id] = array_merge($doubts[$id] ?? [], $d);
        $items[] = [
            'inquiry_item_id' => $id,
            'brand' => $r['brand'], 'model' => $r['model'],
            'supplier_price' => $r['price'] ?? 0,
            'lead_time' => $r['lead_time'], 'remark' => $r['remark'],
            // 报价单上的原文，给人核对用
            'src' => trim($r['name'] . ' ' . $r['spec']),
            'src_price' => $r['price_text'] !== '' ? $r['price_text'] : $r['amount_text'],
            'src_unit' => $r['unit'], 'src_qty' => $r['qty_text'],
        ];
    }

    $notes = [];
    $total = _aiNum($meta['total'] ?? '', $cur) ?? 0.0;
    $freight = _aiNum($meta['freight'] ?? '', $cur) ?? 0.0;
    if (!empty($meta['thousand'])) {
        $notes[] = '这张报价单的单价是按「千」写的（12.5 就是 12,500），已经乘了 1,000，看一眼对不对';
        if ($total > 0 && $total < $sum / 100) $total *= 1000;
        if ($freight > 0 && $freight < 10000) $freight *= 1000;
    }
    $totalOk = false;
    if ($total > 0 && $sumOk) {
        // 总价栏有时加了 11% 税、有时加了运费，都算对得上
        foreach ([$sum, $sum * 1.11, $sum + $freight, ($sum + $freight) * 1.11, $sum * 1.11 + $freight] as $x) {
            if (abs($x - $total) <= max(1, $total * 0.0005)) $totalOk = true;
        }
        if (!$totalOk) {
            $notes[] = '各行加起来是 ' . $fmt($sum) . '，报价单上写的总价是 ' . $fmt($total) . '，差 ' . $fmt(abs($sum - $total)) . '：有行认错或者漏了，保存前逐行核对';
        }
    }
    if ($totalOk) {
        // 总价一分不差，说明每一行的单价都没读错，两遍不一样的那点疑问可以放下
        foreach ($doubts as $id => $ds) {
            $doubts[$id] = array_values(preg_grep('/^[两三]遍(读的单价不一样|里只有一遍看清了单价)/u', $ds, PREG_GREP_INVERT));
            if (!$doubts[$id]) unset($doubts[$id]);
        }
    }
    if ($freight > 0) $notes[] = '报价单上另外写了运费 ' . $sym . $fmt($freight) . '，没有算进下面的单价';
    if ($otherCur !== '') array_unshift($notes, "报价单写的是{$otherCur}，这张单的成本价是" . ($cn[$cur] ?? $cur) . '，要先换算再保存');
    // 两遍读出来的数字不一样 = 这张图到了看不清的边上：两遍也可能一起看错，那种行标不出来，要提醒整张对一遍
    $fuzzy = count(array_filter($doubts, '_aiPriceUnsure'));
    if ($fuzzy) $notes[] = "有 {$fuzzy} 行单价几遍读出来不一样，说明这张图不够清楚，没标黄的行也对一眼。有原图、PDF 或 Excel 就传那个";
    $missing = array_values(array_filter($catalog, fn ($c) => !isset($seen[(int) $c['id']])));
    $rowsSeen = (int) ($meta['rows_seen'] ?? 0);
    if ($missing) {
        $names = implode('、', array_map($label, array_slice($missing, 0, 6))) . (count($missing) > 6 ? ' 等' : '');
        $notes[] = '询价 ' . count($catalog) . ' 行，对上了 ' . count($items) . ' 行' . ($rowsSeen ? "（报价单上有 {$rowsSeen} 行）" : '') . "。没对上的：{$names}";
    }
    if ($rowsSeen > count($rows) + 1) $notes[] = "报价单上数到 {$rowsSeen} 行，只抄下来 " . count($rows) . ' 行，可能漏了';
    $tax = (string) ($meta['tax'] ?? '');
    if (isset($meta['incl']) && ($tax === '含税') !== (bool) $meta['incl'] && in_array($tax, ['含税', '不含税'], true)) {
        $notes[] = "报价单上写的是{$tax}价，这张单的成本价要填" . ($meta['incl'] ? '含税' : '不含税') . '价，差 11%，保存前先换算';
    }

    $warnings = $notes;
    foreach ($items as $it) {
        foreach ($doubts[$it['inquiry_item_id']] ?? [] as $x) $warnings[] = $label($byId[$it['inquiry_item_id']]) . ' ' . $x;
    }
    return [
        'items' => $items, 'doubts' => $doubts, 'notes' => $notes, 'warnings' => $warnings, 'unmatched' => $unmatched,
        'subtotal' => $total, 'calc_total' => $sumOk ? round($sum, 2) : 0.0, 'total_ok' => $totalOk,
    ];
}

/* ================= 四、客户的清单（新建商机） ================= */

function _aiListPrompt(string $vocab = ''): string
{
    return <<<TXT
你是建材询价清单识别员。客户发来的可能是文字、聊天截图、表格、扫描件、手写单、照片。把要买的东西一行一行照抄成明细。

只输出 JSON，不要解释：
{"rows_seen":0,"items":[{"n":"","s":"","q":"","u":""}],"remark":""}

- rows_seen：一共有几样东西（不算表头、合计）。先数，再抄，一行都不能少
- n 品名、s 规格（型号、尺寸、功率、颜色）、q 数量、u 单位。没有的键不用写
- remark：标题、品牌要求、颜色要求、安装要求、交期这些整体说明，几条用「；」隔开；没有就空着

规矩：
1. 全部照原文抄，字不改、不翻译。中外文都写了的取中文
2. 品名和规格写在一起的拆开：「15W 嵌入式筒灯」→ n「嵌入式筒灯」s「15W」；「木工锯片 4寸」→ n「木工锯片」s「4寸」。拆不开就全放 n
3. 数量只能来自数量那一格。规格里的数字（4寸、12*150、355、1240W、两米）不是数量，这是最要命的错，会直接下错单
4. q 照原文抄，一个点、一个逗号都不改
5. 单位一个一个看清楚再抄：个、米、根、支、张、片、只、套、包、卷、件，字形很像。看图上写的是哪个字，不要按产品去猜
6. 看不清的格子写 "?"，这一行照样要抄，不能整行丢掉
7. 只差一点（尺寸、颜色、楼层）的是不同的行，不能合并，不能写「同上」
{$vocab}
TXT;
}

/** 模型返回的一页清单 → 规整的行 */
function _aiListRows(?array $parsed): array
{
    $rows = [];
    foreach ((array) ($parsed['items'] ?? []) as $it) {
        if (!is_array($it)) continue;
        $s = fn (string $k) => trim((string) (is_scalar($it[$k] ?? null) ? $it[$k] : ''));
        $name = $s('n');
        if ($name === '') continue;
        $q = $s('q');
        $u = $s('u');
        // 「35 个」写在一格里
        if ($u === '' && preg_match('/^[\d.,\s]+\s*([^\d.,\s].*)$/u', $q, $m)) $u = trim($m[1]);
        $rows[] = ['name' => $name, 'spec' => $s('s') === '?' ? '' : $s('s'), 'qty_text' => $q, 'unit_text' => $u,
            'qty' => _aiQty($q, $u), 'unit' => $u === '?' ? '' : $u];
    }
    return $rows;
}

/**
 * 两遍抄的清单对齐（顺序一样，中间可能多一行少一行）。返回 [[a 下标|null, b 下标|null], …]
 */
function _aiAlignRows(array $a, array $b): array
{
    $n = count($a);
    $m = count($b);
    $sim = function (int $i, int $j) use ($a, $b): float {
        $s = _mtSim($a[$i]['name'] . $a[$i]['spec'], $b[$j]['name'] . $b[$j]['spec']);
        // 数量一样、位置也挨着，就算品名读得完全不同也是同一行（「油漆 58」和「雨靴 58」）：不配成一对会变成两行
        return $s + ($a[$i]['qty'] !== null && $a[$i]['qty'] === $b[$j]['qty'] ? 0.5 : 0.0) - 0.45;
    };
    $S = array_fill(0, $n + 1, array_fill(0, $m + 1, 0.0));
    $B = array_fill(0, $n + 1, array_fill(0, $m + 1, ''));
    for ($i = 1; $i <= $n; $i++) for ($j = 1; $j <= $m; $j++) {
        $best = [$S[$i - 1][$j], 'a'];
        if ($S[$i][$j - 1] > $best[0]) $best = [$S[$i][$j - 1], 'b'];
        $x = $S[$i - 1][$j - 1] + $sim($i - 1, $j - 1);
        if ($x >= $best[0]) $best = [$x, 'x'];
        [$S[$i][$j], $B[$i][$j]] = $best;
    }
    $out = [];
    for ($i = $n, $j = $m; $i > 0 || $j > 0;) {
        $d = $i === 0 ? 'b' : ($j === 0 ? 'a' : $B[$i][$j]);
        if ($d === 'x') { $out[] = [--$i, --$j]; }
        elseif ($d === 'a') { $out[] = [--$i, null]; }
        else { $out[] = [null, --$j]; }
    }
    return array_reverse($out);
}

/** 两遍对读清单：以第一遍为准，不一样的记在这一行的 doubt 里；第一遍漏的行按位置补回来 */
function _aiMergeListReads(array $main, ?array $check, ?array $third = null): array
{
    foreach ($main as &$r) $r['doubt'] = [];
    unset($r);
    if ($check !== null) {
        $times = $third === null ? '两遍' : '三遍';
        $at3 = [];      // 第三遍的行对到第一遍的第几行
        $ck3 = [];      // 同上，对到第二遍的第几行（第一遍漏掉的行用）
        if ($third !== null) {
            foreach (_aiAlignRows($main, $third) as [$i, $j]) if ($i !== null && $j !== null) $at3[$i] = $third[$j];
            foreach (_aiAlignRows($check, $third) as [$i, $j]) if ($i !== null && $j !== null) $ck3[$i] = $third[$j];
        }
        $out = [];
        foreach (_aiAlignRows($main, $check) as [$i, $j]) {
            // 同一行的几遍读法；某一遍没有这一行就空着
            $rd = [$i === null ? null : $main[$i], $j === null ? null : $check[$j]];
            if ($third !== null) $rd[] = $i === null ? ($ck3[$j] ?? null) : ($at3[$i] ?? null);
            $r = ($rd[0] ?? $rd[1]) + ['doubt' => []];
            if (count(array_filter($rd)) < 2) {
                $r['doubt'][] = $times . '里只有一遍认出了这一行，看看原图上有没有';
                $out[] = $r;
                continue;
            }
            if ($third !== null && in_array(null, $rd, true)) $r['doubt'][] = '三遍里有一遍没有这一行，看看原图上有没有';
            $col = fn (string $k) => array_map(fn ($x) => $x[$k] ?? null, $rd);
            $said = fn (array $v) => implode(' / ', array_map(fn ($x) => (string) $x, array_filter($v, fn ($x) => $x !== null && $x !== '')));

            [$w, $all] = _aiVote($col('qty'), fn ($a, $b) => abs($a - $b) <= 1e-6);
            if ($w !== null) {
                $r['qty'] = $rd[$w]['qty'];
                $r['qty_text'] = $rd[$w]['qty_text'];
                if (!$all) $r['doubt'][] = count(array_filter($col('qty'), fn ($x) => $x !== null)) === 1 ? $times . '里只有一遍看清了数量'
                    : "数量{$times}读的不一样：" . $said($col('qty_text')) . ($third === null ? '' : "，填的是 {$r['qty_text']}");
            }
            [$w, $all] = _aiVote($col('unit'), '_aiSameUnit');
            if ($w !== null) {
                $r['unit'] = $rd[$w]['unit'];
                if (!$all && count(array_filter($col('unit'))) > 1) $r['doubt'][] = "单位{$times}读的不一样：" . $said($col('unit')) . ($third === null ? '' : "，填的是 {$r['unit']}");
            }
            // 品名和规格的分界几遍可能不同，合起来比；只差空格、括号、全角半角不算
            $nm = array_map(fn ($x) => $x === null ? null : _mtNorm($x['name'] . $x['spec']), $rd);
            [$w, $all] = _aiVote($nm, fn (string $a, string $b) => $a === $b);
            if ($w) {
                $r['name'] = $rd[$w]['name'];
                $r['spec'] = $rd[$w]['spec'];
            }
            if (!$all) {
                $other = [];
                foreach ($rd as $k => $x) if ($x !== null && $nm[$k] !== $nm[$w ?? 0]) $other[$nm[$k]] = trim($x['name'] . ' ' . $x['spec']);
                if ($other) $r['doubt'][] = '另一遍读成：' . implode('；', $other);
            }
            $out[] = $r;
        }
        $main = $out;
    }
    foreach ($main as &$r) {
        if ($r['qty'] === null || $r['qty'] <= 0) { $r['qty'] = 1.0; $r['doubt'][] = '没认出数量，先填了 1'; }
    }
    unset($r);
    return $main;
}

/** 这一行的数量是不是几遍没读到一块去 */
function _aiQtyUnsure(array $ds): bool
{
    return (bool) preg_grep('/^数量[两三]遍读的不一样|^[两三]遍里只有一遍看清了数量|^没认出数量/u', $ds);
}
