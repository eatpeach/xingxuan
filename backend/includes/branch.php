<?php

/**
 * 分公司隔离（20261203）
 *
 * 三宝垄分公司开张：供应商、商品库全公司共享；客户以及跟着客户走的一切
 * （商机、报价、订单、收款、发票、送货单、进线、工作计划）按分公司隔开。
 *
 * 归属的唯一依据：customers.branch_id（进线、工作计划这类不挂客户的，看经办人 users.branch_id）。
 *
 * 谁能看什么：
 *   - 管理员、财务：全公司。页面顶部可以切「全部 / 雅加达 / 三宝垄」，切了之后所有列表和工作台只算那一家
 *     （前端把选中的分公司放在 X-Branch 请求头里）。
 *   - 其他人：只能看自己所在分公司，改不了，请求头对他们无效。
 *   - 分公司负责人（users.is_branch_manager = 1）：本分公司内不受「销售只看自己客户」的限制。
 *   - 开了「可登记税票」的账号（users.can_tax_invoice = 1，20261217）：税票是雅加达财务统一开的，
 *     开票要看商机明细和客户的税卡资料，所以这类账号【只读】可以看全公司的商机和客户（见 BRANCH_READ_ALL_ACTIONS）。
 *     只放开「看」：新建、修改、删除、确认到账这些仍然只能动自己分公司的。
 *
 * 两道闸：
 *   1) 列表 / 统计：各接口的 SQL 里拼 branchCustSql() / branchColSql() / branchUserSql()
 *   2) 按 id 取单条、改单条：branchGuard() 在路由前统一查「这条数据属于哪个分公司」，不是自己的直接 403。
 *      新加接口时，如果它按 id 操作客户相关数据，记得把 action 登记到 BRANCH_ID_ENTITY。
 *
 * 回滚：handler.php 里去掉 branchGuard() 调用，branchScopeId() 恒返回 0，即恢复成不分公司。
 */

const BRANCH_HQ = 1;

/** 全公司视角的角色：不被锁在某个分公司里 */
function isGlobalRole(?array $user): bool
{
    return in_array($user['role'] ?? '', ['admin', 'finance'], true);
}

function branchList(PDO $pdo): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach ($pdo->query("SELECT * FROM branches ORDER BY id")->fetchAll() as $b) $cache[(int) $b['id']] = $b;
    }
    return $cache;
}

function _branchCurrentUser(): ?array
{
    return $GLOBALS['XX_USER'] ?? null;
}

/**
 * 当前请求只能看哪个分公司。0 = 不限（全公司）。
 * 没有登录用户（公开接口、定时任务）= 0。
 */
function branchScopeId(?array $user = null): int
{
    $u = $user ?? _branchCurrentUser();
    if (!$u) return 0;
    if (isGlobalRole($u)) {
        // 管理员在页面顶部切的分公司；命令行测试用环境变量 XX_BRANCH 模拟
        $h = (int) ($_SERVER['HTTP_X_BRANCH'] ?? getenv('XX_BRANCH') ?: 0);
        return $h > 0 ? $h : 0;
    }
    // 可登记税票的账号：清单里那几个只读接口看全公司，其余照旧锁在自己分公司
    if (branchReadAll($u)) return 0;
    return (int) ($u['branch_id'] ?? 0) ?: BRANCH_HQ;
}

/**
 * 可登记税票的账号只读看全公司时，放开的接口（20261217）。
 *
 * 🔴 这里只能放【纯读取】的接口：放进来就等于这个接口对这类账号不分公司了。
 *    新建 / 修改 / 删除 / 会落库的接口（哪怕只是写个翻译缓存）一律不许加。
 *    加之前先确认它和它调用的函数里没有 UPDATE / INSERT / DELETE。
 */
const BRANCH_READ_ALL_ACTIONS = [
    // 商机列表 + 商机详情打开时要读的东西
    'listInquiries', 'getInquiry', 'getInquiryStatusFlow', 'listDispatches', 'getDispatchCoverage', 'shareLinks',
    'compareInquiry', 'exportInquiryExcel',
    // 供应商报价 / 对客报价（报价单、发票打印页读的是 getCustomerQuote）
    'listSupplierQuotes', 'getSupplierQuote', 'listCustomerQuotes', 'getCustomerQuote', 'listQuoteRevisions', 'getQuoteSupplierBreakdown',
    // 订单 / 合同 / 送货单
    'listOrders', 'getOrder', 'getContract', 'listDeliveryNotes', 'getDeliveryNote',
    // 客户资料（税卡名称、NPWP、税卡地址）
    'listCustomers', 'getCustomer',
];

/** 这个账号是不是「只读看全公司」：管理员 / 财务本来就是全公司，不算在这里 */
function canReadAllBranches(?array $user): bool
{
    return $user && !isGlobalRole($user) && (int) ($user['can_tax_invoice'] ?? 0) === 1;
}

/** 这次请求是不是按「只读看全公司」放行：账号有这个资格，而且调的是清单里的只读接口 */
function branchReadAll(?array $user): bool
{
    return canReadAllBranches($user) && in_array((string) ($GLOBALS['XX_ACTION'] ?? ''), BRANCH_READ_ALL_ACTIONS, true);
}

/** 拼「只看本分公司客户」：$customerIdExpr 是查询里代表 customer_id 的表达式，如 'o.customer_id' */
function branchCustSql(string $customerIdExpr, ?array $user = null): string
{
    $b = branchScopeId($user);
    if (!$b) return '';
    // 没挂客户（或客户已删）的老数据算总部的
    if ($b === BRANCH_HQ) return " AND ({$customerIdExpr} IN (SELECT id FROM customers WHERE branch_id = {$b}) OR COALESCE({$customerIdExpr}, 0) NOT IN (SELECT id FROM customers))";
    return " AND {$customerIdExpr} IN (SELECT id FROM customers WHERE branch_id = {$b})";
}

/** 查询里已经 JOIN 了 customers：直接比 branch_id 列，如 'c.branch_id' */
function branchColSql(string $branchCol, ?array $user = null): string
{
    $b = branchScopeId($user);
    return $b ? " AND {$branchCol} = {$b}" : '';
}

/** 不挂客户的数据（进线、工作计划）：按经办人所在分公司 */
function branchUserSql(string $userIdExpr, ?array $user = null): string
{
    $b = branchScopeId($user);
    if (!$b) return '';
    // 没有经办人（或经办人账号已删）的老数据算总部的
    if ($b === BRANCH_HQ) return " AND ({$userIdExpr} IN (SELECT id FROM users WHERE branch_id = {$b}) OR COALESCE({$userIdExpr}, 0) NOT IN (SELECT id FROM users))";
    return " AND {$userIdExpr} IN (SELECT id FROM users WHERE branch_id = {$b})";
}

/**
 * 新建客户归哪个分公司：
 * 普通账号 = 自己的分公司；管理员 = 顶部切到哪家就是哪家，没切就是总部（也可以在表单里指定）。
 */
function branchForNewRecord(?array $user = null): int
{
    $u = $user ?? _branchCurrentUser();
    if (!$u) return BRANCH_HQ;
    $b = branchScopeId($u);
    if ($b) return $b;
    return BRANCH_HQ;
}

/** 这次请求操作的数据属于哪个分公司（branchGuard 解析出来的；解析不出就按 branchForNewRecord） */
function branchOfRequest(): int
{
    return (int) ($GLOBALS['XX_REQ_BRANCH'] ?? 0) ?: branchForNewRecord();
}

/** 单号前缀：总部不加，三宝垄加 SM。例：XQ20261203001 / SMXQ20261203001 */
function branchNoPrefix(PDO $pdo, ?int $branchId = null): string
{
    $b = $branchId ?: branchOfRequest();
    return (string) (branchList($pdo)[$b]['no_prefix'] ?? '');
}

/* ---------- 第二道闸：按 id 操作时查归属 ---------- */

/** 入参名固定代表某类数据的：出现就查 */
const BRANCH_KEY_ENTITY = [
    'customer_id' => 'customer',
    'inquiry_id' => 'inquiry',
    'quote_id' => 'quote',
    'order_id' => 'order',
    'lead_id' => 'lead',
    'shipment_id' => 'shipment',   // 发货跟踪（20261218）
];

/** 入参叫 id 的：看是哪个接口，才知道它是什么的 id */
const BRANCH_ID_ENTITY = [
    'customer' => ['getCustomer', 'updateCustomer', 'deleteCustomer', 'updateCustomerOwner'],
    'inquiry' => ['compareInquiry', 'deleteInquiry', 'dispatchInquiry', 'exportInquiryExcel', 'getDispatchCoverage', 'getInquiry',
        'getInquiryStatusFlow', 'listDispatches', 'reorderInquiryItems', 'saveInquiryDelivery', 'setInquiryPool', 'shareLinks',
        'updateInquiry', 'updateInquiryBasic', 'uploadInquiryAttachment'],
    'quote' => ['getCustomerQuote', 'deleteCustomerQuote', 'getQuoteSupplierBreakdown', 'issueInvoice', 'markInvoicePaid',
        'sendCustomerQuote', 'updateQuoteItems', 'updateQuoteTerms'],
    'quote_follow_log' => ['deleteQuoteFollowLog'],
    'supplier_quote' => ['adoptSupplierQuote', 'getSupplierQuote', 'voidSupplierQuote'],
    'order' => ['completeOrder', 'getOrder', 'setOrderFlowMode', 'updateOrder'],
    'payment' => ['confirmPayment', 'deletePayment', 'unconfirmPayment'],
    'contract' => ['deleteContract', 'getContract', 'updateContract'],
    'refund' => ['deleteRefund', 'handleRefund'],
    'commission' => ['deleteCommission', 'updateCommission'],
    'delivery_note' => ['getDeliveryNote', 'saveDeliveryNote', 'voidDeliveryNote'],
    'service_invoice' => ['confirmServicePaid', 'getServiceInvoice', 'revokeServicePaid', 'saveServiceInvoice', 'voidServiceInvoice'],
    'lead' => ['completeLeadStep', 'deleteLead', 'getLead', 'saveLead', 'undoLeadStep'],
    'work_plan' => ['deleteWorkPlan', 'toggleWorkPlanDone', 'saveWorkPlan'],
];

/** 入参是一组 id 的 */
const BRANCH_IDS_ENTITY = [
    'bulkDeleteOrders' => 'order',
    'bulkUpdateOrderSupplier' => 'order',
];

/**
 * 不走这道闸的接口：
 * 税票登记是雅加达财务统一做的，开了「可登记税票」的账号要能看到、能点全公司的单（handler 内部自己按权限收口）
 */
const BRANCH_GUARD_EXEMPT = ['listTaxInvoices', 'markTaxInvoice',
    'saveDealPay'];   // 对公的钱都进总部的公司账户，「对公到了」也是财务看流水点的（20261224）；不是财务的，handler 里只许负责人和管理员

/** 某条数据属于哪个分公司；数据不存在返回 0（让接口自己去报「不存在」） */
function branchOfEntity(PDO $pdo, string $entity, int $id): int
{
    if ($id <= 0) return 0;
    static $sql = [
        'customer' => "SELECT branch_id FROM customers WHERE id = ?",
        'inquiry' => "SELECT c.branch_id FROM inquiries i JOIN customers c ON c.id = i.customer_id WHERE i.id = ?",
        'quote' => "SELECT c.branch_id FROM customer_quotes q JOIN customers c ON c.id = q.customer_id WHERE q.id = ?",
        'quote_follow_log' => "SELECT c.branch_id FROM quote_follow_logs l JOIN customer_quotes q ON q.id = l.quote_id JOIN customers c ON c.id = q.customer_id WHERE l.id = ?",
        'supplier_quote' => "SELECT c.branch_id FROM supplier_quotes s JOIN inquiries i ON i.id = s.inquiry_id JOIN customers c ON c.id = i.customer_id WHERE s.id = ?",
        'order' => "SELECT c.branch_id FROM orders o JOIN customers c ON c.id = o.customer_id WHERE o.id = ?",
        'payment' => "SELECT c.branch_id FROM payments p JOIN orders o ON o.id = p.order_id JOIN customers c ON c.id = o.customer_id WHERE p.id = ?",
        'contract' => "SELECT c.branch_id FROM contracts t JOIN orders o ON o.id = t.order_id JOIN customers c ON c.id = o.customer_id WHERE t.id = ?",
        'refund' => "SELECT c.branch_id FROM refunds r JOIN orders o ON o.id = r.order_id JOIN customers c ON c.id = o.customer_id WHERE r.id = ?",
        'commission' => "SELECT c.branch_id FROM commissions m JOIN orders o ON o.id = m.order_id JOIN customers c ON c.id = o.customer_id WHERE m.id = ?",
        'delivery_note' => "SELECT c.branch_id FROM delivery_notes d JOIN customers c ON c.id = d.customer_id WHERE d.id = ?",
        'service_invoice' => "SELECT c.branch_id FROM service_invoices s JOIN customers c ON c.id = s.customer_id WHERE s.id = ?",
        'lead' => "SELECT u.branch_id FROM leads l JOIN users u ON u.id = l.owner_id WHERE l.id = ?",
        'work_plan' => "SELECT u.branch_id FROM work_plans w JOIN users u ON u.id = w.user_id WHERE w.id = ?",
        'shipment' => "SELECT c.branch_id FROM shipments s JOIN inquiries i ON i.id = s.inquiry_id JOIN customers c ON c.id = i.customer_id WHERE s.id = ?",
    ];
    if (!isset($sql[$entity])) return 0;
    $st = $pdo->prepare($sql[$entity]);
    $st->execute([$id]);
    return (int) $st->fetchColumn();
}

/**
 * 路由前统一检查：请求里点名的客户 / 商机 / 报价 / 订单…是不是当前用户能碰的分公司。
 * 顺便记下这次请求操作的是哪个分公司的数据（XX_REQ_BRANCH），生成单号时用它决定前缀。
 */
function branchGuard(PDO $pdo, ?array $user, string $action, array $input): void
{
    $GLOBALS['XX_USER'] = $user;
    // 这次请求调的是哪个接口：branchScopeId() 要靠它判断「可登记税票的账号只读看全公司」
    $GLOBALS['XX_ACTION'] = $action;
    if (!$user) return;
    $refs = [];
    foreach (BRANCH_KEY_ENTITY as $key => $entity) {
        // 翻译接口给服务费发票用时，quote_id 里放的其实是服务费发票的 id
        if ($key === 'quote_id' && ($input['kind'] ?? '') === 'service') $entity = 'service_invoice';
        if (isset($input[$key]) && is_scalar($input[$key]) && (int) $input[$key] > 0) $refs[] = [$entity, (int) $input[$key]];
    }
    if (isset($input['id']) && is_scalar($input['id']) && (int) $input['id'] > 0) {
        foreach (BRANCH_ID_ENTITY as $entity => $actions) {
            if (in_array($action, $actions, true)) { $refs[] = [$entity, (int) $input['id']]; break; }
        }
    }
    if (isset(BRANCH_IDS_ENTITY[$action]) && is_array($input['ids'] ?? null)) {
        foreach (array_slice($input['ids'], 0, 2000) as $one) $refs[] = [BRANCH_IDS_ENTITY[$action], (int) $one];
    }
    $scope = in_array($action, BRANCH_GUARD_EXEMPT, true) ? 0 : branchScopeId($user);
    $seen = [];
    foreach ($refs as [$entity, $id]) {
        $b = branchOfEntity($pdo, $entity, $id);
        if (!$b) continue;
        $seen[$b] = true;
        if ($scope && $b !== $scope) {
            jsonError(isGlobalRole($user)
                ? '这条数据属于另一个分公司。请先在页面顶部切换到对应的分公司（或「全部」）再操作'
                : '这条数据不属于你所在的分公司，无权查看或操作', 403);
        }
    }
    if (count($seen) === 1) $GLOBALS['XX_REQ_BRANCH'] = (int) array_key_first($seen);
}
