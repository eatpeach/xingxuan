<?php

/**
 * 进线客户跟进（20261001）
 *
 * 老板的原话：目的不是记录客户，而是
 * 「客户进来了 → 系统留下记录 → 每一步都有状态 → 没完成就一直提醒 → 超时主动提醒 → 每次反馈都有历史」。
 *
 * 所以这个模块的核心不是台账，是【红色待办】：
 * 当前步骤没点完成，这条线索就一直顶在待办里，超过阈值标超时。
 * 待办是**算出来的**，不是存字段 —— 存字段必然和实际步骤对不上（有人改了步骤忘了改待办）。
 *
 * 【20261218 改版】上面这套九步流程 + 红色待办实际没人用（团队一直在共享表格里记进线），
 * 页面改成了和那张表格一样的「进线表格」：见本文件最下面「进线表格」一节。
 * 九步流程的函数、接口、表和数据都还在（没删，想恢复随时可以），只是：
 *   - 已经进了表格的进线（leads.sheet 不为空）不再算九步的待办，所以周报、每天 9 点的超时提醒都不会再拿它们报「待办」；
 *   - 表格是全员共用的（同一个分公司内大家都能看、能改），不再是「销售只看自己名下的」。
 */

/** 九步流程的固定文案 */
function _leadSteps(): array
{
    return [
        1 => '客户进线',
        2 => '已了解客户需求',
        3 => '已拿到需求清单/具体规格',
        4 => '报价资料准备完成',
        5 => '报价完成',
        6 => '报价已发送客户',
        7 => '客户已确认收到',
        8 => '已获得客户反馈',
        9 => '已完成下一次跟进',
    ];
}

/** 卡在第 N 步时，红色待办显示什么 */
function _leadTodoText(int $nextStep): string
{
    $map = [
        1 => '待联系客户',
        2 => '待了解客户需求',
        3 => '待获取需求清单',
        4 => '待完成报价',
        5 => '待完成报价',
        6 => '报价完成，待发送客户',
        7 => '已报价，待客户反馈',
        8 => '已报价，待客户反馈',
        9 => '客户暂无反馈，待再次跟进',
    ];
    return $map[$nextStep] ?? '';
}

/** 超时阈值（天）。老板定的是 1 天，可在系统设置改 */
function _leadOverdueDays(PDO $pdo): int
{
    $d = (int) getSetting($pdo, 'lead.overdue_days', '1');
    return $d > 0 ? $d : 1;
}

/**
 * 算出一条线索的进度和待办。
 * 「卡了多久」从**最后一次推进**算起，而不是进线日 —— 昨天刚推进过的不该算超时。
 */
function _leadProgress(PDO $pdo, int $leadId, array $lead, int $overdueDays): array
{
    // 【20261218】进了表格的进线不走九步流程，没有待办、不算超时（调用方没查 sheet 这一列时补查一次）
    if (!array_key_exists('sheet', $lead)) {
        $stS = $pdo->prepare("SELECT sheet FROM leads WHERE id = ?");
        $stS->execute([$leadId]);
        $lead['sheet'] = (string) $stS->fetchColumn();
    }
    if ((string) ($lead['sheet'] ?? '') !== '') {
        return [
            'done_steps' => [], 'done_at' => [], 'done_count' => 0, 'progress' => 0, 'next_step' => 0,
            'finished' => 1, 'no_quote' => 1, 'todo' => '', 'stalled_days' => 0, 'overdue' => 0, 'last_step_at' => '',
            'sheet_mode' => 1,
        ];
    }

    // 【20261001】暂无需求的客户不进报价流程，也就不该有红色待办。
    // 这类人（转介绍/资源客户）被天天标成「待报价、已超时」，提醒就废了 ——
    // 真正该催的单会被噪音淹掉，最后所有红色提醒都没人看。
    if ((string) ($lead['demand_status'] ?? 'has') === 'none') {
        $st = $pdo->prepare("SELECT step_no, done_at FROM lead_steps WHERE lead_id = ?");
        $st->execute([$leadId]);
        $doneRows = $st->fetchAll();
        $doneAt = [];
        foreach ($doneRows as $r) $doneAt[(int) $r['step_no']] = (string) $r['done_at'];
        return [
            'done_steps' => array_keys($doneAt),
            'done_at' => $doneAt,
            'done_count' => count($doneAt),
            'progress' => 0,
            'next_step' => 0,
            'finished' => 1,        // 对「有没有待办」而言等同于走完：不催
            'no_quote' => 1,        // 前端据此显示「无需报价 · 保持联系」
            'todo' => '',
            'stalled_days' => 0,
            'overdue' => 0,
            'last_step_at' => '',
        ];
    }

    $st = $pdo->prepare("SELECT step_no, done_at FROM lead_steps WHERE lead_id = ? ORDER BY step_no ASC");
    $st->execute([$leadId]);
    $done = [];
    $lastAt = '';
    foreach ($st->fetchAll() as $r) {
        $done[(int) $r['step_no']] = (string) $r['done_at'];
        if ($r['done_at'] > $lastAt) $lastAt = (string) $r['done_at'];
    }

    // 下一个没完成的步骤 = 当前卡点
    $next = 0;
    for ($i = 1; $i <= 9; $i++) {
        if (!isset($done[$i])) { $next = $i; break; }
    }
    $finished = $next === 0;

    // 没推进过就从进线日算起
    $since = $lastAt !== '' ? $lastAt : ((string) ($lead['lead_date'] ?? '') . ' 00:00:00');
    $stalledDays = 0;
    if (!$finished && $since !== ' 00:00:00') {
        $ts = strtotime($since);
        if ($ts) $stalledDays = (int) floor((time() - $ts) / 86400);
    }

    return [
        'done_steps' => array_keys($done),
        'done_at' => $done,
        'done_count' => count($done),
        'no_quote' => 0,
        'progress' => (int) round(count($done) / 9 * 100),
        'next_step' => $next,
        'finished' => $finished ? 1 : 0,
        'todo' => $finished ? '' : _leadTodoText($next),
        'stalled_days' => $stalledDays,
        'overdue' => (!$finished && $stalledDays >= $overdueDays) ? 1 : 0,
        'last_step_at' => $lastAt,
    ];
}

function handle_listLeads(PDO $pdo, array $input, array $user): void
{
    $where = '1=1';
    $params = [];
    if (!empty($input['keyword'])) {
        $kw = '%' . trim((string) $input['keyword']) . '%';
        $where .= " AND (l.name LIKE ? OR l.contact LIKE ? OR l.demand LIKE ?)";
        array_push($params, $kw, $kw, $kw);
    }
    foreach (['source', 'level', 'status', 'demand_status', 'lead_type'] as $f) {
        if (!empty($input[$f])) { $where .= " AND l.{$f} = ?"; $params[] = (string) $input[$f]; }
    }
    if (!empty($input['owner_id'])) { $where .= " AND l.owner_id = ?"; $params[] = (int) $input['owner_id']; }
    if (!empty($input['date_from'])) { $where .= " AND l.lead_date >= ?"; $params[] = (string) $input['date_from']; }
    if (!empty($input['date_to'])) { $where .= " AND l.lead_date <= ?"; $params[] = (string) $input['date_to']; }
    // 销售只看自己名下的线索
    if (isSalesScoped($user)) { $where .= " AND l.owner_id = ?"; $params[] = (int) $user['id']; }
    // 分公司隔离（20261203）：进线不挂客户，按负责人所在分公司
    $where .= branchUserSql('l.owner_id', $user);

    if (!empty($input['referrer_lead_id'])) {
        $where .= " AND l.referrer_lead_id = ?";
        $params[] = (int) $input['referrer_lead_id'];
    }

    $st = $pdo->prepare("SELECT l.*, u.name AS owner_name, u.username AS owner_username,
            rl.name AS referrer_name,
            (SELECT COUNT(*) FROM leads x WHERE x.referrer_lead_id = l.id) AS referred_count
        FROM leads l
        LEFT JOIN users u ON u.id = l.owner_id
        LEFT JOIN leads rl ON rl.id = l.referrer_lead_id
        WHERE {$where} ORDER BY l.lead_date DESC, l.id DESC");
    $st->execute($params);
    $rows = $st->fetchAll();

    $overdueDays = _leadOverdueDays($pdo);
    $items = [];
    foreach ($rows as $r) {
        $p = _leadProgress($pdo, (int) $r['id'], $r, $overdueDays);
        $items[] = array_merge($r, $p);
    }

    // 「只看有红色待办的」——老板每天开工第一眼要看的就是这个
    if (!empty($input['todo_only'])) {
        $items = array_values(array_filter($items, fn ($x) => $x['finished'] === 0));
    }
    if (!empty($input['overdue_only'])) {
        $items = array_values(array_filter($items, fn ($x) => $x['overdue'] === 1));
    }

    jsonOk(['items' => $items, 'total' => count($items), 'overdue_days' => $overdueDays]);
}

function handle_getLead(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $st = $pdo->prepare("SELECT l.*, u.name AS owner_name, rl.name AS referrer_name
        FROM leads l
        LEFT JOIN users u ON u.id = l.owner_id
        LEFT JOIN leads rl ON rl.id = l.referrer_lead_id
        WHERE l.id = ?");
    $st->execute([$id]);
    $lead = $st->fetch();
    if (!$lead) jsonError('线索不存在', 404);
    if (isSalesScoped($user) && (int) $lead['owner_id'] !== (int) $user['id']) {
        jsonError('这条线索不属于你', 403);
    }

    $p = _leadProgress($pdo, $id, $lead, _leadOverdueDays($pdo));

    $st = $pdo->prepare("SELECT f.*, u.name AS created_by_name FROM lead_follows f
        LEFT JOIN users u ON u.id = f.created_by
        WHERE f.lead_id = ? ORDER BY f.id DESC");
    $st->execute([$id]);

    $follows = $st->fetchAll();

    // 他介绍过哪些客户 —— 资源客户的价值就体现在这张表上
    $stR = $pdo->prepare("SELECT id, name, lead_date, status, demand_status FROM leads
        WHERE referrer_lead_id = ? ORDER BY id DESC");
    $stR->execute([$id]);

    jsonOk([
        'data' => array_merge($lead, $p),
        'steps' => _leadSteps(),
        'follows' => $follows,
        'referrals' => $stR->fetchAll(),
    ]);
}

function handle_saveLead(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $name = trim((string) ($input['name'] ?? ''));
    if ($name === '') jsonError('请填写客户名称');

    $fields = [
        'lead_date' => (string) ($input['lead_date'] ?? date('Y-m-d')),
        'name' => $name,
        'contact' => (string) ($input['contact'] ?? ''),
        'source' => (string) ($input['source'] ?? ''),
        'level' => (string) ($input['level'] ?? 'normal'),
        'demand' => (string) ($input['demand'] ?? ''),
        'demand_list' => (string) ($input['demand_list'] ?? ''),
        'demand_status' => in_array((string) ($input['demand_status'] ?? 'has'), ['has', 'none', 'pending'], true)
            ? (string) $input['demand_status'] : 'has',
        'no_demand_reason' => (string) ($input['no_demand_reason'] ?? ''),
        'lead_type' => (string) ($input['lead_type'] ?? ''),
        'referrer_lead_id' => (int) ($input['referrer_lead_id'] ?? 0),
        'status' => (string) ($input['status'] ?? 'new'),
        'next_follow_at' => (string) ($input['next_follow_at'] ?? ''),
        'remark' => (string) ($input['remark'] ?? ''),
    ];
    // 暂无需求的，当前状态固定为「保持联系」—— 让人另选一个「待报价」只会自相矛盾
    if ($fields['demand_status'] === 'none') $fields['status'] = 'keep_touch';
    // 反过来，从「保持联系」转成有需求时，状态要回到流程里
    if ($fields['demand_status'] !== 'none' && $fields['status'] === 'keep_touch') {
        $fields['status'] = 'understanding';
    }

    // 销售只能把线索挂自己名下，不能塞给别人
    $fields['owner_id'] = isSalesScoped($user)
        ? (int) $user['id']
        : (int) ($input['owner_id'] ?? $user['id']);

    if ($id) {
        $st = $pdo->prepare("SELECT owner_id, demand_status FROM leads WHERE id = ?");
        $st->execute([$id]);
        $cur = $st->fetch();
        if (!$cur) jsonError('线索不存在', 404);
        if (isSalesScoped($user) && (int) $cur['owner_id'] !== (int) $user['id']) {
            jsonError('这条线索不属于你', 403);
        }
        $sets = implode(', ', array_map(fn ($k) => "{$k} = ?", array_keys($fields)));
        $st = $pdo->prepare("UPDATE leads SET {$sets}, updated_at = datetime('now','localtime') WHERE id = ?");
        $st->execute(array_merge(array_values($fields), [$id]));

        // 需求状态变了是大事（决定要不要催单），自动记一条跟进，不覆盖任何旧记录
        $oldDs = (string) ($cur['demand_status'] ?? 'has');
        if ($oldDs !== $fields['demand_status']) {
            $label = ['has' => '有明确需求', 'none' => '暂无需求', 'pending' => '需求待确认'];
            $pdo->prepare("INSERT INTO lead_follows (lead_id, content, created_by) VALUES (?, ?, ?)")
                ->execute([$id, sprintf('需求状态：%s → %s',
                    $label[$oldDs] ?? $oldDs, $label[$fields['demand_status']] ?? $fields['demand_status']),
                    (int) $user['id']]);
        }
        opLog($pdo, 'lead', $id, 'update', $name, (int) $user['id']);
        jsonOk(['id' => $id]);
    }

    $cols = implode(', ', array_keys($fields));
    $ph = implode(', ', array_fill(0, count($fields), '?'));
    $st = $pdo->prepare("INSERT INTO leads ({$cols}, created_by) VALUES ({$ph}, ?)");
    $st->execute(array_merge(array_values($fields), [(int) $user['id']]));
    $newId = (int) $pdo->lastInsertId();

    // 建档即第 ① 步完成 —— 客户已经进线了，不该让人再点一次。
    // 暂无需求的不开流程：开了就等于承认有报价任务，和「不催」自相矛盾
    if ($fields['demand_status'] !== 'none') {
        $pdo->prepare("INSERT OR IGNORE INTO lead_steps (lead_id, step_no, done_by) VALUES (?, 1, ?)")
            ->execute([$newId, (int) $user['id']]);
    }

    opLog($pdo, 'lead', $newId, 'create', $name, (int) $user['id']);
    jsonOk(['id' => $newId]);
}

function handle_deleteLead(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $st = $pdo->prepare("SELECT owner_id, name FROM leads WHERE id = ?");
    $st->execute([$id]);
    $lead = $st->fetch();
    if (!$lead) jsonError('线索不存在', 404);
    if (isSalesScoped($user) && (int) $lead['owner_id'] !== (int) $user['id']) {
        jsonError('这条线索不属于你', 403);
    }
    $pdo->prepare("DELETE FROM leads WHERE id = ?")->execute([$id]);
    opLog($pdo, 'lead', $id, 'delete', (string) $lead['name'], (int) $user['id']);
    jsonOk();
}

/**
 * 点完成某一步。
 * 自动补齐前面的步骤：直接点第 ⑤ 步，说明 ②③④ 实际上已经做了，
 * 不该逼人回头补点四次 —— 那种表没人会好好填。
 */
function handle_completeLeadStep(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $step = (int) ($input['step_no'] ?? 0);
    if (!$id || $step < 1 || $step > 9) jsonError('参数错误');

    $st = $pdo->prepare("SELECT owner_id, name FROM leads WHERE id = ?");
    $st->execute([$id]);
    $lead = $st->fetch();
    if (!$lead) jsonError('线索不存在', 404);
    if (isSalesScoped($user) && (int) $lead['owner_id'] !== (int) $user['id']) {
        jsonError('这条线索不属于你', 403);
    }

    $ins = $pdo->prepare("INSERT OR IGNORE INTO lead_steps (lead_id, step_no, done_by) VALUES (?, ?, ?)");
    for ($i = 1; $i <= $step; $i++) $ins->execute([$id, $i, (int) $user['id']]);

    // 状态跟着步骤自动走，不用人再选一次
    $statusByStep = [1 => 'new', 2 => 'understanding', 3 => 'wait_list', 4 => 'wait_quote',
        5 => 'wait_quote', 6 => 'quoted', 7 => 'wait_feedback', 8 => 'wait_feedback', 9 => 'following'];
    $newStatus = $step >= 9 ? 'following' : ($statusByStep[$step + 1] ?? 'following');
    $pdo->prepare("UPDATE leads SET status = ?, updated_at = datetime('now','localtime') WHERE id = ?")
        ->execute([$newStatus, $id]);

    opLog($pdo, 'lead', $id, 'step_done', "第{$step}步 " . (_leadSteps()[$step] ?? ''), (int) $user['id']);
    jsonOk(_leadProgress($pdo, $id, ['lead_date' => ''], _leadOverdueDays($pdo)));
}

/** 点错了要能撤销：撤销这一步连同它之后的所有步骤 */
function handle_undoLeadStep(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['id'] ?? 0);
    $step = (int) ($input['step_no'] ?? 0);
    if (!$id || $step < 1 || $step > 9) jsonError('参数错误');

    $st = $pdo->prepare("SELECT owner_id FROM leads WHERE id = ?");
    $st->execute([$id]);
    $lead = $st->fetch();
    if (!$lead) jsonError('线索不存在', 404);
    if (isSalesScoped($user) && (int) $lead['owner_id'] !== (int) $user['id']) {
        jsonError('这条线索不属于你', 403);
    }
    // 第 ③ 步撤了，④⑤⑥ 就不可能还成立
    $pdo->prepare("DELETE FROM lead_steps WHERE lead_id = ? AND step_no >= ?")->execute([$id, $step]);
    opLog($pdo, 'lead', $id, 'step_undo', "撤销第{$step}步及之后", (int) $user['id']);
    jsonOk(_leadProgress($pdo, $id, ['lead_date' => ''], _leadOverdueDays($pdo)));
}

/** 新增一条跟进记录。只增不改 —— 历史被覆盖就看不出这单怎么走到今天的 */
function handle_addLeadFollow(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['lead_id'] ?? 0);
    $content = trim((string) ($input['content'] ?? ''));
    if (!$id || $content === '') jsonError('请填写跟进内容');

    $st = $pdo->prepare("SELECT owner_id FROM leads WHERE id = ?");
    $st->execute([$id]);
    $lead = $st->fetch();
    if (!$lead) jsonError('线索不存在', 404);
    if (isSalesScoped($user) && (int) $lead['owner_id'] !== (int) $user['id']) {
        jsonError('这条线索不属于你', 403);
    }

    $pdo->prepare("INSERT INTO lead_follows (lead_id, content, created_by) VALUES (?, ?, ?)")
        ->execute([$id, $content, (int) $user['id']]);
    // 记了跟进就顺手更新下次跟进日期
    if (!empty($input['next_follow_at'])) {
        $pdo->prepare("UPDATE leads SET next_follow_at = ?, updated_at = datetime('now','localtime') WHERE id = ?")
            ->execute([(string) $input['next_follow_at'], $id]);
    }
    opLog($pdo, 'lead', $id, 'follow', mb_substr($content, 0, 40), (int) $user['id']);
    jsonOk(['id' => (int) $pdo->lastInsertId()]);
}

/** 顶部统计：今日/本月进线、各状态计数、超时数、按来源 */
function handle_leadStats(PDO $pdo, array $input, array $user): void
{
    $scope = isSalesScoped($user) ? ' AND l.owner_id = ' . (int) $user['id'] : '';
    $scope .= branchUserSql('l.owner_id', $user);
    $today = date('Y-m-d');
    $monthStart = date('Y-m-01');

    $q = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
    $todayIn = $q("SELECT COUNT(*) FROM leads l WHERE l.lead_date = '{$today}'{$scope}");
    $monthIn = $q("SELECT COUNT(*) FROM leads l WHERE l.lead_date >= '{$monthStart}'{$scope}");
    $precise = $q("SELECT COUNT(*) FROM leads l WHERE l.level = 'precise'{$scope}");
    $won = $q("SELECT COUNT(*) FROM leads l WHERE l.status = 'won'{$scope}");
    // 暂无需求但保持联系的（转介绍/资源客户多在这里），单独给个数，
    // 否则它们从所有统计里消失，看着像没录进系统
    $keepTouch = $q("SELECT COUNT(*) FROM leads l WHERE l.demand_status = 'none'{$scope}");

    // 待报价/已报价/待反馈按【实际步骤】算，不按 status —— status 可能被人手改歪
    $st = $pdo->query("SELECT l.id, l.lead_date, l.source, l.level, l.status, l.demand_status, l.sheet FROM leads l WHERE 1=1{$scope}");
    $overdueDays = _leadOverdueDays($pdo);
    $waitQuote = $waitSend = $waitFeedback = $overdue = $todoTotal = 0;
    $bySource = [];
    foreach ($st->fetchAll() as $r) {
        $p = _leadProgress($pdo, (int) $r['id'], $r, $overdueDays);
        if (!$p['finished']) {
            $todoTotal++;
            if ($p['overdue']) $overdue++;
            if ($p['next_step'] <= 5) $waitQuote++;
            elseif ($p['next_step'] === 6) $waitSend++;
            else $waitFeedback++;
        }
        $src = (string) ($r['source'] ?: 'other');
        if (!isset($bySource[$src])) $bySource[$src] = ['source' => $src, 'total' => 0, 'precise' => 0, 'won' => 0];
        $bySource[$src]['total']++;
        if ($r['level'] === 'precise') $bySource[$src]['precise']++;
        if ($r['status'] === 'won') $bySource[$src]['won']++;
    }

    jsonOk([
        'today_in' => $todayIn,
        'month_in' => $monthIn,
        'precise' => $precise,
        'wait_quote' => $waitQuote,
        'wait_send' => $waitSend,
        'wait_feedback' => $waitFeedback,
        'won' => $won,
        'keep_touch' => $keepTouch,
        'overdue' => $overdue,
        'todo_total' => $todoTotal,
        'by_source' => array_values($bySource),
        'overdue_days' => $overdueDays,
    ]);
}


/* ==================================================================================
 * 进线表格（20261218）
 *
 * 和团队原来那张共享表格一个格式：一个负责人一个标签页（「小李客户」「小王客户」…），
 * 每行一个进线，固定列之后是 状态1、状态2…（一次跟进写一格，往右加）。
 *
 * 规则：
 *   - 全员共用：同一个分公司里谁都能看、能改、能加（原来那张表就是这样用的）。分公司之间照旧隔开（按负责人的分公司）。
 *   - 一次只改一格（saveLeadCell），两个人同时改同一行的不同格子不会互相盖掉。
 *   - 每次改动都记操作日志（谁、哪一行、哪一列、从什么改成什么）。
 *   - 客户资料不进代码仓库：历史数据走页面上的「导入」（importLeadRows，仅管理员）。
 * ================================================================================== */

/** 表格里能直接改的列（leads 表的字段名 => 页面上的列名） */
const LEAD_SHEET_FIELDS = [
    'lead_date' => '日期', 'src_channel' => '进线来源', 'handler' => '对接人', 'name' => '名称', 'contact' => '联系方式',
    'lead_type' => '需求标签', 'demand' => '需求描述', 'source' => '进线平台', 'remark' => '备注', 'row_mark' => '标记',
];
const LEAD_SHEET_MARKS = ['', 'gray', 'red'];
const LEAD_SHEET_MAX_NOTES = 60;

function _leadNotes($json): array
{
    $a = json_decode((string) $json, true);
    return is_array($a) ? array_values(array_map(fn ($x) => (string) $x, $a)) : [];
}

/** 状态列存库：去掉末尾的空格子，全空就存空串 */
function _leadNotesJson(array $notes): string
{
    $notes = array_values(array_map(fn ($x) => trim((string) $x), $notes));
    while ($notes && end($notes) === '') array_pop($notes);
    return $notes ? json_encode($notes, JSON_UNESCAPED_UNICODE) : '';
}

function _leadCleanDate(string $v): string
{
    $v = trim($v);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return '';
    return $v;
}

/**
 * 老的九步流程里的进线并进表格（幂等）：按负责人归到「某某客户」标签页，跟进记录抄进状态列。
 * 只填新加的这几列，原来的字段、步骤、跟进记录一个不动。
 */
function _leadAdoptLegacy(PDO $pdo): int
{
    $rows = $pdo->query("SELECT l.id, COALESCE(NULLIF(u.name, ''), u.username) AS owner_name, l.status_notes
        FROM leads l LEFT JOIN users u ON u.id = l.owner_id WHERE COALESCE(l.sheet, '') = ''")->fetchAll();
    if (!$rows) return 0;
    $stF = $pdo->prepare("SELECT content, created_at FROM lead_follows WHERE lead_id = ? ORDER BY id ASC");
    $stU = $pdo->prepare("UPDATE leads SET sheet = ?, status_notes = ? WHERE id = ?");
    foreach ($rows as $r) {
        $sheet = trim((string) $r['owner_name']) !== '' ? trim((string) $r['owner_name']) . '客户' : '进线客户';
        $notes = _leadNotes($r['status_notes']);
        if (!$notes) {
            $stF->execute([(int) $r['id']]);
            foreach ($stF->fetchAll() as $f) {
                $d = strtotime((string) $f['created_at']);
                $notes[] = ($d ? date('n.j', $d) . ' ' : '') . trim((string) $f['content']);
            }
        }
        $stU->execute([$sheet, _leadNotesJson(array_slice($notes, 0, LEAD_SHEET_MAX_NOTES)), (int) $r['id']]);
    }
    return count($rows);
}

function _leadRowOut(array $r): array
{
    return [
        'id' => (int) $r['id'],
        'sheet' => (string) ($r['sheet'] ?? ''),
        'lead_date' => (string) ($r['lead_date'] ?? ''),
        'src_channel' => (string) ($r['src_channel'] ?? ''),
        'handler' => (string) ($r['handler'] ?? ''),
        'name' => (string) ($r['name'] ?? ''),
        'contact' => (string) ($r['contact'] ?? ''),
        'lead_type' => (string) ($r['lead_type'] ?? ''),
        'demand' => (string) ($r['demand'] ?? ''),
        'source' => (string) ($r['source'] ?? ''),
        'remark' => (string) ($r['remark'] ?? ''),
        'row_mark' => (string) ($r['row_mark'] ?? ''),
        'notes' => _leadNotes($r['status_notes'] ?? ''),
        'owner_id' => (int) ($r['owner_id'] ?? 0),
        'updated_at' => (string) ($r['updated_at'] ?? ''),
    ];
}

function _leadSheetRow(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare("SELECT * FROM leads WHERE id = ?");
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ?: null;
}

/**
 * 这个标签页里新加的行算谁的：
 * 标签页里已经有数据 → 跟着大多数行的负责人；没有 → 「小李客户」找名字叫「小李」的账号；都没有 → 算录入的人。
 * 负责人决定这一行属于哪个分公司、周报里算谁的进线。
 */
function _leadSheetOwner(PDO $pdo, string $sheet, array $user): int
{
    $st = $pdo->prepare("SELECT l.owner_id FROM leads l WHERE l.sheet = ? AND l.owner_id > 0" . branchUserSql('l.owner_id', $user)
        . " GROUP BY l.owner_id ORDER BY COUNT(*) DESC, l.owner_id ASC LIMIT 1");
    $st->execute([$sheet]);
    $o = (int) $st->fetchColumn();
    if ($o > 0) return $o;
    $who = preg_replace('/客户$/u', '', $sheet);
    if ($who !== '' && $who !== $sheet) {
        $st = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND (name = ? OR username = ?)" . branchColSql('branch_id', $user) . " ORDER BY id ASC LIMIT 1");
        $st->execute([$who, $who]);
        $o = (int) $st->fetchColumn();
        if ($o > 0) return $o;
    }
    return (int) $user['id'];
}

function _leadCleanSheet(string $v): string
{
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $v)), 0, 30);
}

/** 整张表：所有标签页 + 所有行（几百行，一次给完，前端自己分标签页、搜索） */
function handle_listLeadSheet(PDO $pdo, array $input, array $user): void
{
    _leadAdoptLegacy($pdo);
    $st = $pdo->query("SELECT l.* FROM leads l WHERE 1=1" . branchUserSql('l.owner_id', $user) . " ORDER BY l.lead_date DESC, l.id DESC");
    $items = [];
    $sheets = [];   // 标签页顺序：按各自最早那一行的 id（先有的在前）
    foreach ($st->fetchAll() as $r) {
        $row = _leadRowOut($r);
        $items[] = $row;
        $s = $row['sheet'];
        if (!isset($sheets[$s])) $sheets[$s] = ['name' => $s, 'count' => 0, 'first_id' => $row['id']];
        $sheets[$s]['count']++;
        if ($row['id'] < $sheets[$s]['first_id']) $sheets[$s]['first_id'] = $row['id'];
    }
    $sheets = array_values($sheets);
    usort($sheets, fn ($a, $b) => $a['first_id'] <=> $b['first_id']);
    jsonOk([
        'items' => $items,
        'sheets' => $sheets,
        'can_import' => ($user['role'] ?? '') === 'admin',
        'me' => trim((string) ($user['name'] ?? '')) ?: (string) ($user['username'] ?? ''),
    ]);
}

/** 改一格：{lead_id, field, value} 改固定列；{lead_id, note_index, value} 改第 N 个状态格（从 0 数） */
function handle_saveLeadCell(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['lead_id'] ?? 0);
    $cur = _leadSheetRow($pdo, $id);
    if (!$cur) jsonError('这一行已经不在了（可能被别人删了），请刷新', 404);
    $value = trim((string) ($input['value'] ?? ''));
    $uid = (int) $user['id'];

    if (isset($input['note_index']) && $input['note_index'] !== '') {
        $idx = (int) $input['note_index'];
        if ($idx < 0 || $idx >= LEAD_SHEET_MAX_NOTES) jsonError('状态列最多 ' . LEAD_SHEET_MAX_NOTES . ' 格');
        $notes = _leadNotes($cur['status_notes'] ?? '');
        $old = (string) ($notes[$idx] ?? '');
        if ($old !== $value) {
            while (count($notes) <= $idx) $notes[] = '';
            $notes[$idx] = mb_substr($value, 0, 2000);
            $pdo->prepare("UPDATE leads SET status_notes = ?, updated_at = datetime('now','localtime') WHERE id = ?")
                ->execute([_leadNotesJson($notes), $id]);
            opLog($pdo, 'lead', $id, 'update', mb_substr((string) $cur['name'] . '｜状态' . ($idx + 1) . '：' . $old . ' → ' . $value, 0, 200), $uid);
        }
        jsonOk(['row' => _leadRowOut(_leadSheetRow($pdo, $id))]);
    }

    $field = (string) ($input['field'] ?? '');
    if (!isset(LEAD_SHEET_FIELDS[$field])) jsonError('这一列不能改');
    if ($field === 'name' && $value === '') jsonError('名称不能为空（不要这一行了请用「删除」）');
    if ($field === 'lead_date') {
        $value = _leadCleanDate($value);
        if ($value === '') jsonError('日期要写成 2026-12-18 这样');
    }
    if ($field === 'row_mark' && !in_array($value, LEAD_SHEET_MARKS, true)) jsonError('标记不对');
    $value = mb_substr($value, 0, 2000);
    $old = (string) ($cur[$field] ?? '');
    if ($old !== $value) {
        $pdo->prepare("UPDATE leads SET {$field} = ?, updated_at = datetime('now','localtime') WHERE id = ?")->execute([$value, $id]);
        opLog($pdo, 'lead', $id, 'update', mb_substr((string) $cur['name'] . '｜' . LEAD_SHEET_FIELDS[$field] . '：' . $old . ' → ' . $value, 0, 200), $uid);
    }
    jsonOk(['row' => _leadRowOut(_leadSheetRow($pdo, $id))]);
}

/** 往一行里写入表格的各列（新增、导入共用）。返回新行 id */
function _leadInsertSheetRow(PDO $pdo, string $sheet, array $in, int $ownerId, int $uid): int
{
    $date = _leadCleanDate((string) ($in['lead_date'] ?? '')) ?: date('Y-m-d');
    $mark = in_array((string) ($in['row_mark'] ?? ''), LEAD_SHEET_MARKS, true) ? (string) ($in['row_mark'] ?? '') : '';
    $txt = fn (string $k) => mb_substr(trim((string) ($in[$k] ?? '')), 0, 2000);
    $notes = is_array($in['notes'] ?? null) ? array_slice($in['notes'], 0, LEAD_SHEET_MAX_NOTES) : [];
    $st = $pdo->prepare("INSERT INTO leads (lead_date, name, contact, source, level, demand, owner_id, status, remark, created_by,
            demand_status, lead_type, sheet, src_channel, handler, status_notes, row_mark)
        VALUES (?, ?, ?, ?, 'normal', ?, ?, 'new', ?, ?, 'has', ?, ?, ?, ?, ?, ?)");
    $st->execute([$date, $txt('name'), $txt('contact'), $txt('source'), $txt('demand'), $ownerId, $txt('remark'), $uid,
        $txt('lead_type'), $sheet, $txt('src_channel'), $txt('handler'), _leadNotesJson($notes), $mark]);
    return (int) $pdo->lastInsertId();
}

/** 新增一行：{sheet, name, lead_date?, …其它列, notes?} */
function handle_addLeadRow(PDO $pdo, array $input, array $user): void
{
    $sheet = _leadCleanSheet((string) ($input['sheet'] ?? ''));
    if ($sheet === '') jsonError('没说加到哪个标签页');
    if (trim((string) ($input['name'] ?? '')) === '') jsonError('请先填名称');
    $id = _leadInsertSheetRow($pdo, $sheet, $input, _leadSheetOwner($pdo, $sheet, $user), (int) $user['id']);
    opLog($pdo, 'lead', $id, 'create', mb_substr($sheet . '｜' . trim((string) $input['name']), 0, 200), (int) $user['id']);
    jsonOk(['row' => _leadRowOut(_leadSheetRow($pdo, $id))]);
}

/** 删一行 */
function handle_deleteLeadRow(PDO $pdo, array $input, array $user): void
{
    $id = (int) ($input['lead_id'] ?? 0);
    $cur = _leadSheetRow($pdo, $id);
    if (!$cur) jsonOk();   // 已经没了，当删成功
    $pdo->prepare("DELETE FROM lead_steps WHERE lead_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM lead_follows WHERE lead_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM leads WHERE id = ?")->execute([$id]);
    // 删掉的内容留在日志里，误删了还能照着补回来
    opLog($pdo, 'lead', $id, 'delete', mb_substr(json_encode(_leadRowOut($cur), JSON_UNESCAPED_UNICODE), 0, 4000), (int) $user['id']);
    jsonOk();
}

/**
 * 批量导入（仅管理员）：{sheet, rows: [{lead_date, name, contact, …, notes: []}, …]}
 * 重复导入不会翻倍：同一个标签页里「日期 + 名称 + 联系方式」都一样的，库里已有几条就跳过几条。
 */
function handle_importLeadRows(PDO $pdo, array $input, array $user): void
{
    if (($user['role'] ?? '') !== 'admin') jsonError('只有管理员可以批量导入', 403);
    $sheet = _leadCleanSheet((string) ($input['sheet'] ?? ''));
    if ($sheet === '') jsonError('没说导到哪个标签页');
    $rows = $input['rows'] ?? null;
    if (!is_array($rows) || !$rows) jsonError('没有要导入的行');
    if (count($rows) > 3000) jsonError('一次最多导 3000 行');

    $key = fn (array $r) => (string) ($r['lead_date'] ?? '') . "\x1f" . trim((string) ($r['name'] ?? '')) . "\x1f" . trim((string) ($r['contact'] ?? ''));
    $have = [];
    $st = $pdo->prepare("SELECT lead_date, name, contact FROM leads WHERE sheet = ?");
    $st->execute([$sheet]);
    foreach ($st->fetchAll() as $r) { $k = $key($r); $have[$k] = ($have[$k] ?? 0) + 1; }

    $owner = _leadSheetOwner($pdo, $sheet, $user);
    $inserted = $skipped = $bad = 0;
    $seen = [];
    $todo = [];
    foreach ($rows as $r) {
        if (!is_array($r) || trim((string) ($r['name'] ?? '')) === '') { $bad++; continue; }
        $r['lead_date'] = _leadCleanDate((string) ($r['lead_date'] ?? ''));
        if ($r['lead_date'] === '') { $bad++; continue; }
        $k = $key($r);
        $seen[$k] = ($seen[$k] ?? 0) + 1;
        if ($seen[$k] <= ($have[$k] ?? 0)) { $skipped++; continue; }
        $todo[] = $r;
    }
    $pdo->beginTransaction();
    try {
        // 倒着插：同一天的行，表格里排在上面的 id 更大，页面按「日期倒序、id 倒序」排出来就和原表顺序一致
        foreach (array_reverse($todo) as $r) {
            _leadInsertSheetRow($pdo, $sheet, $r, $owner, (int) $user['id']);
            $inserted++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonError('导入失败，一行都没有写入：' . $e->getMessage(), 500);
    }
    opLog($pdo, 'lead', null, 'import', "{$sheet}：导入 {$inserted} 行，重复跳过 {$skipped} 行，缺名称或日期不对 {$bad} 行", (int) $user['id']);
    jsonOk(['inserted' => $inserted, 'skipped' => $skipped, 'bad' => $bad]);
}
