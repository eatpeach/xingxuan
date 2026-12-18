<?php
/**
 * 进线表格测试（20261218）：php backend/tests/lead_sheet_test.php
 *
 * 要守住的事：
 *   1) 老的九步流程进线并进表格时，原来的数据一个不动；并进来以后不再报「待办 / 超时」
 *   2) 表格全员共用：同一个分公司里不是负责人也能改、能加；分公司之间照旧互相看不到、改不了
 *   3) 一次只改一格；名称不能改空、日期格式不对不收
 *   4) 导入只有管理员能做；重复导入不翻倍；顺序和原表一致
 *
 * 在临时数据库上跑，不碰正式数据。
 */
if (PHP_SAPI !== 'cli') exit;
$db = sys_get_temp_dir() . '/xx_leadsheet_test_' . getmypid() . '.db';
@unlink($db);
putenv("XX_DB_PATH={$db}");
$php = PHP_BINARY;
$call = function (string $fn, array $input, int $uid) use ($php, $db) {
    $cmd = 'XX_DB_PATH=' . escapeshellarg($db) . ' ' . escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/_call.php') . ' '
        . escapeshellarg($fn) . ' ' . escapeshellarg(json_encode($input, JSON_UNESCAPED_UNICODE)) . ' ' . $uid . ' 2>&1';
    $out = (string) shell_exec($cmd);
    $j = json_decode(trim(substr($out, (int) strpos($out, '{'))), true);
    return is_array($j) ? $j : ['success' => false, 'message' => 'RAW: ' . $out];
};

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../includes/helpers.php';
$d = Database::getInstance();
$d->initialize();
$pdo = $d->getConnection();

$fail = 0;
$ok = function (string $name, bool $cond, string $detail = '') use (&$fail) {
    echo ($cond ? '  ✓ ' : '  ✗ ') . $name . ($cond || $detail === '' ? '' : "  —— {$detail}") . "\n";
    if (!$cond) $fail++;
};
$find = function (array $r, int $id) { foreach (($r['items'] ?? []) as $x) if ((int) $x['id'] === $id) return $x; return null; };
$sheetOf = function (array $r, string $name) { return array_values(array_filter($r['items'] ?? [], fn ($x) => $x['sheet'] === $name)); };

// 账号：301 管理员；302 小王、303 小李、304 小赵（都是雅加达销售）；305 三宝垄销售
$pdo->exec("INSERT INTO users (id, username, password_hash, name, role, branch_id) VALUES
    (301, 'adm_l', 'x', '管理员', 'admin', 1),
    (302, 'zj_l', 'x', '小王', 'sales', 1),
    (303, 'xr_l', 'x', '小李', 'sales', 1),
    (304, 'xc_l', 'x', '小赵', 'sales', 1),
    (305, 'smg_l', 'x', '三宝垄销售', 'sales', 2)");
// 一条老流程的进线（小王名下），带两步完成记录和一条跟进
$pdo->exec("INSERT INTO leads (id, lead_date, name, contact, source, level, demand, owner_id, status, remark, created_by, demand_status)
    VALUES (1, '2026-10-07', '老流程客户', 'wx_old', 'douyin', 'potential', '装修', 302, 'understanding', '老备注', 302, 'has')");
$pdo->exec("INSERT INTO lead_steps (lead_id, step_no, done_by) VALUES (1, 1, 302), (1, 2, 302)");
$pdo->exec("INSERT INTO lead_follows (lead_id, content, created_by, created_at) VALUES (1, '客户说下周给清单', 302, '2026-10-08 10:00:00')");

echo "1. 老流程的进线并进表格\n";
$r = $call('handle_listLeadSheet', [], 304);
$old = $find($r, 1);
$ok('小赵（不是负责人）也能看到整张表', !empty($r['success']) && $old !== null, $r['message'] ?? '');
$ok('归到「小王客户」标签页', $old && $old['sheet'] === '小王客户', json_encode($old['sheet'] ?? null, JSON_UNESCAPED_UNICODE));
$ok('跟进记录抄进状态1', $old && ($old['notes'][0] ?? '') === '10.8 客户说下周给清单', json_encode($old['notes'] ?? null, JSON_UNESCAPED_UNICODE));
$row = $pdo->query("SELECT * FROM leads WHERE id = 1")->fetch();
$ok('原来的字段没动', $row['source'] === 'douyin' && $row['level'] === 'potential' && $row['status'] === 'understanding' && $row['remark'] === '老备注' && (int) $row['owner_id'] === 302);
$ok('步骤和跟进记录还在', (int) $pdo->query("SELECT COUNT(*) FROM lead_steps WHERE lead_id = 1")->fetchColumn() === 2
    && (int) $pdo->query("SELECT COUNT(*) FROM lead_follows WHERE lead_id = 1")->fetchColumn() === 1);
$r2 = $call('handle_listLeadSheet', [], 304);
$ok('再打开一次不会重复抄', count($find($r2, 1)['notes'] ?? []) === 1);
$r = $call('handle_leadStats', [], 301);
$ok('并进表格后不再算待办 / 超时', !empty($r['success']) && (int) $r['todo_total'] === 0 && (int) $r['overdue'] === 0, json_encode($r, JSON_UNESCAPED_UNICODE));

echo "2. 新增一行\n";
$r = $call('handle_addLeadRow', ['sheet' => '小王客户', 'name' => '新客户甲', 'lead_date' => '2026-12-16', 'contact' => 'wx_a',
    'src_channel' => '小陈', 'handler' => '小赵', 'lead_type' => '客户', 'source' => '视频号', 'notes' => ['12.18 已加微信']], 304);
$idA = (int) ($r['row']['id'] ?? 0);
$ok('小赵往「小王客户」加一行', !empty($r['success']) && $idA > 0, $r['message'] ?? '');
$ok('这一行算小王的（跟着标签页里原有的负责人）', (int) ($r['row']['owner_id'] ?? 0) === 302, (string) ($r['row']['owner_id'] ?? ''));
$ok('各列都存上了', ($r['row']['handler'] ?? '') === '小赵' && ($r['row']['source'] ?? '') === '视频号' && ($r['row']['notes'][0] ?? '') === '12.18 已加微信');
$r = $call('handle_addLeadRow', ['sheet' => '小李客户', 'name' => '新客户乙', 'lead_date' => '2026-12-18'], 304);
$idB = (int) ($r['row']['id'] ?? 0);
$ok('新标签页「小李客户」的行算小李的（按名字找账号）', !empty($r['success']) && (int) ($r['row']['owner_id'] ?? 0) === 303, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $call('handle_addLeadRow', ['sheet' => '小李客户', 'name' => '  '], 304);
$ok('没填名称不让加', empty($r['success']));

echo "3. 改单元格\n";
$r = $call('handle_saveLeadCell', ['lead_id' => $idA, 'field' => 'demand', 'value' => '电缆 YJV 3*240'], 303);
$ok('小李改小王标签页里的一格', !empty($r['success']) && ($r['row']['demand'] ?? '') === '电缆 YJV 3*240', $r['message'] ?? '');
$r = $call('handle_saveLeadCell', ['lead_id' => $idA, 'note_index' => 3, 'value' => '12.20 没回复'], 304);
$ok('直接写状态4，中间自动空两格', !empty($r['success']) && ($r['row']['notes'] ?? []) === ['12.18 已加微信', '', '', '12.20 没回复'], json_encode($r['row']['notes'] ?? null, JSON_UNESCAPED_UNICODE));
$r = $call('handle_saveLeadCell', ['lead_id' => $idA, 'note_index' => 3, 'value' => ''], 304);
$ok('清空最后一格，末尾的空格子一起收掉', ($r['row']['notes'] ?? null) === ['12.18 已加微信'], json_encode($r['row']['notes'] ?? null, JSON_UNESCAPED_UNICODE));
$ok('只改一格，别的列不受影响', ($r['row']['demand'] ?? '') === '电缆 YJV 3*240' && ($r['row']['contact'] ?? '') === 'wx_a');
$r = $call('handle_saveLeadCell', ['lead_id' => $idA, 'field' => 'name', 'value' => ''], 304);
$ok('名称不能改成空', empty($r['success']));
$r = $call('handle_saveLeadCell', ['lead_id' => $idA, 'field' => 'lead_date', 'value' => '12.18'], 304);
$ok('日期格式不对不收', empty($r['success']));
$r = $call('handle_saveLeadCell', ['lead_id' => $idA, 'field' => 'owner_id', 'value' => '305'], 304);
$ok('不在表格里的列改不了', empty($r['success']));
$r = $call('handle_saveLeadCell', ['lead_id' => $idA, 'field' => 'row_mark', 'value' => 'gray'], 304);
$ok('整行标灰', !empty($r['success']) && ($r['row']['row_mark'] ?? '') === 'gray');
$ok('改动记了操作日志', (int) $pdo->query("SELECT COUNT(*) FROM op_logs WHERE entity = 'lead' AND entity_id = {$idA} AND action = 'update'")->fetchColumn() >= 4);

echo "4. 批量导入\n";
$rows = [
    ['lead_date' => '2026-11-09', 'name' => '导入一', 'contact' => 'c1', 'lead_type' => '客户', 'demand' => '钢管', 'source' => '微信号', 'remark' => '小号', 'notes' => ['11.9 已报价', '11.10 没回复'], 'row_mark' => ''],
    ['lead_date' => '2026-11-09', 'name' => '导入二', 'contact' => 'c2', 'notes' => []],
    ['lead_date' => '2026-11-09', 'name' => '导入二', 'contact' => 'c2', 'notes' => ['同一天同一个人来了两次']],
    ['lead_date' => '2026-11-08', 'name' => '导入三', 'contact' => '', 'row_mark' => 'gray'],
    ['lead_date' => '11.8', 'name' => '日期不对的'],
    ['lead_date' => '2026-11-08', 'name' => ''],
];
$r = $call('handle_importLeadRows', ['sheet' => '小李客户', 'rows' => $rows], 304);
$ok('销售不能批量导入', empty($r['success']));
$r = $call('handle_importLeadRows', ['sheet' => '小李客户', 'rows' => $rows], 301);
$ok('管理员导入：4 行进去，2 行有问题的没进', !empty($r['success']) && (int) $r['inserted'] === 4 && (int) $r['bad'] === 2 && (int) $r['skipped'] === 0, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $call('handle_importLeadRows', ['sheet' => '小李客户', 'rows' => $rows], 301);
$ok('同一份再导一次：全部跳过，不翻倍', !empty($r['success']) && (int) $r['inserted'] === 0 && (int) $r['skipped'] === 4, json_encode($r, JSON_UNESCAPED_UNICODE));
$list = $call('handle_listLeadSheet', [], 303);
$xr = $sheetOf($list, '小李客户');
$names = array_map(fn ($x) => $x['name'], $xr);
$ok('顺序：日期新的在上，同一天的和原表顺序一致', $names === ['新客户乙', '导入一', '导入二', '导入二', '导入三'], json_encode($names, JSON_UNESCAPED_UNICODE));
$ok('导入的行算小李的', count(array_unique(array_map(fn ($x) => $x['owner_id'], $xr))) === 1 && (int) $xr[0]['owner_id'] === 303);
$ok('状态列和标灰带进来了', ($xr[1]['notes'] ?? []) === ['11.9 已报价', '11.10 没回复'] && ($xr[4]['row_mark'] ?? '') === 'gray');
$ok('标签页顺序和条数', array_map(fn ($s) => $s['name'] . ':' . $s['count'], $list['sheets'] ?? []) === ['小王客户:2', '小李客户:5'], json_encode($list['sheets'] ?? null, JSON_UNESCAPED_UNICODE));

echo "5. 分公司之间照旧隔开\n";
$r = $call('handle_listLeadSheet', [], 305);
$ok('三宝垄账号看不到雅加达的进线', !empty($r['success']) && count($r['items']) === 0, (string) count($r['items'] ?? []));
$r = $call('handle_saveLeadCell', ['lead_id' => $idA, 'field' => 'remark', 'value' => '越界'], 305);
$ok('三宝垄账号改雅加达的行：拒绝', empty($r['success']) && strpos((string) ($r['message'] ?? ''), '分公司') !== false, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $call('handle_deleteLeadRow', ['lead_id' => $idA], 305);
$ok('三宝垄账号删雅加达的行：拒绝', empty($r['success']) && strpos((string) ($r['message'] ?? ''), '分公司') !== false);
$r = $call('handle_addLeadRow', ['sheet' => '小李客户', 'name' => '三宝垄自己的', 'lead_date' => '2026-12-18'], 305);
$ok('三宝垄账号建同名标签页，行算他自己的', !empty($r['success']) && (int) ($r['row']['owner_id'] ?? 0) === 305, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $call('handle_listLeadSheet', [], 303);
$ok('雅加达这边看不到三宝垄那一行', !in_array('三宝垄自己的', array_map(fn ($x) => $x['name'], $r['items'] ?? []), true));

echo "6. 删除\n";
$r = $call('handle_deleteLeadRow', ['lead_id' => $idB], 304);
$ok('删掉一行', !empty($r['success']) && !$pdo->query("SELECT 1 FROM leads WHERE id = {$idB}")->fetchColumn());
$log = (string) $pdo->query("SELECT detail FROM op_logs WHERE entity = 'lead' AND entity_id = {$idB} AND action = 'delete'")->fetchColumn();
$ok('删掉的内容留在操作日志里', strpos($log, '新客户乙') !== false);

echo "7. 周报\n";
require_once __DIR__ . '/../includes/branch.php';
$r = $call('handle_weeklyReport', ['week_end' => '2026-12-18'], 301);
$wl = null;
foreach (($r['leads'] ?? ($r['data']['leads'] ?? [])) as $x) if ((int) $x['id'] === $idA) $wl = $x;
$ok('表格里新加的进线算进本周进线', $wl !== null, json_encode(array_keys($r), JSON_UNESCAPED_UNICODE));
$ok('周报里显示最新一条状态，不再有「待办」', $wl && ($wl['last_note'] ?? '') === '12.18 已加微信' && ($wl['todo'] ?? '') === '', json_encode($wl, JSON_UNESCAPED_UNICODE));
$tags = [];
foreach (($r['lead_by']['tag'] ?? ($r['data']['lead_by']['tag'] ?? [])) as $x) $tags[$x['key']] = $x['count'];
$ok('周报按需求标签数进线（表格里的不再算进「普通咨询」）', $wl && array_key_exists('tag', $wl) && $wl['tag'] !== '' && array_sum($tags) > 0 && !isset($wl['lead_type']), json_encode([$wl['tag'] ?? null, $tags], JSON_UNESCAPED_UNICODE));
$ok('「进线待跟进」里没有表格里的进线', (int) ($r['lead_todo_total'] ?? ($r['data']['lead_todo_total'] ?? -1)) === 0);

@unlink($db);
@unlink($db . '-wal');
@unlink($db . '-shm');
echo $fail ? "\n✗ {$fail} 项没通过\n" : "\n✓ 全部通过\n";
exit($fail ? 1 : 0);
