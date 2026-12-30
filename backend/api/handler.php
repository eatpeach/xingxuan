<?php
/**
 * 星选建材 REST API 入口
 * 风格：action-based 单入口，前端用 ?action=xxx 调用
 *
 * 公开 action（无需登录）：login / publicGetInquiry / publicSubmitQuote
 * 其余 action 必须带 Authorization: Bearer <token>
 */

@date_default_timezone_set('Asia/Shanghai');

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS, PUT, DELETE');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Branch');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/wecom.php';
require_once __DIR__ . '/../includes/freight.php';
require_once __DIR__ . '/../includes/money_audit.php';
require_once __DIR__ . '/../includes/branch.php';
require_once __DIR__ . '/../includes/costing.php';

$db = Database::getInstance();
$db->initialize();
$pdo = $db->getConnection();

$action = $_GET['action'] ?? '';

// 慢请求记录（20261125）：超过 1.5 秒的接口记一行，用来查「今天系统变慢」到底慢在哪个接口、哪个时间点。
// 只在慢的时候才写文件，平时零开销；.log 在 nginx 里禁止外网访问。
$__t0 = microtime(true);
register_shutdown_function(function () use ($__t0, $action) {
    $sec = microtime(true) - $__t0;
    if ($sec < 1.5) return;
    @file_put_contents(__DIR__ . '/../storage/slow_requests.log',
        sprintf("[%s] %.2fs %s\n", date('Y-m-d H:i:s'), $sec, $action), FILE_APPEND | LOCK_EX);
});
$method = $_SERVER['REQUEST_METHOD'];

// 解析输入
$input = [];
if ($method === 'POST' || $method === 'PUT' || $method === 'DELETE') {
    if (!empty($_FILES)) {
        $input = $_POST;
    } else {
        $raw = file_get_contents('php://input');
        if ($raw) $input = json_decode($raw, true) ?: [];
    }
}
$input = array_merge($_GET, $input);
unset($input['action']);

// 公开 action 白名单
$publicActions = ['login', 'publicGetInquiry', 'publicSubmitQuote', 'publicCreateInquiry', 'publicAiParseSupplierQuote',
    'vendorLogin', 'shelfMeta', 'shelfListProducts', 'shelfGetProduct', 'shelfLatestVideos', 'shelfBanners',
    // 直播大屏免登录版：匿名可调，但 handler 内部要核对 system_settings.live.share_key，没钥匙一律 403
    'liveBoardShared',
    // 客户进度页 / 司机发货页（20261218）：匿名可调，但每个都要先核对 32 位随机 token，对不上一律 404。
    // 客户页只给客户版数据（不含成本 / 毛利 / 供应商 / 内部备注），见 handlers/track.php 文件头的红线
    'publicTrack', 'publicTrackSign', 'publicDriverGet', 'publicDriverUpdate', 'publicDriverLocation', 'publicDriverPhoto'];

// 供应商门户 action（供应商账户 token，与后台 users 隔离）
$vendorActions = ['vendorMe', 'vendorChangePassword', 'vendorListProducts', 'vendorSaveProduct',
    'vendorToggleProduct', 'vendorDeleteProduct', 'vendorUploadProductImage',
    'vendorAiParseProducts', 'vendorImportProductsExcel',
    // 门户里的「我的询价」（20260824）
    'vendorInquiryStats', 'vendorListInquiries', 'vendorGetInquiry'];

$user = null;
$vendor = null;
if (in_array($action, $vendorActions, true)) {
    $vendor = requireVendorAuth($pdo);
} elseif (!in_array($action, $publicActions, true)) {
    $user = requireAuth($pdo);
}
// 分公司隔离（20261203）：请求里点名的客户 / 商机 / 订单…不是自己分公司的，这里直接 403。见 includes/branch.php
branchGuard($pdo, $user, $action, $input);

require_once __DIR__ . '/handlers/auth.php';
require_once __DIR__ . '/handlers/customer.php';
require_once __DIR__ . '/handlers/lead.php';
require_once __DIR__ . '/handlers/supplier.php';
require_once __DIR__ . '/handlers/supplier_account.php';
require_once __DIR__ . '/handlers/inquiry.php';
require_once __DIR__ . '/handlers/supplier_quote.php';
require_once __DIR__ . '/handlers/customer_quote.php';
require_once __DIR__ . '/handlers/setting.php';
require_once __DIR__ . '/handlers/markup_rule.php';
require_once __DIR__ . '/handlers/dashboard.php';
require_once __DIR__ . '/handlers/public_quote.php';
require_once __DIR__ . '/handlers/ai.php';
require_once __DIR__ . '/handlers/calendar.php';
require_once __DIR__ . '/handlers/order.php';
require_once __DIR__ . '/handlers/deal_confirm.php';
require_once __DIR__ . '/handlers/tax_invoice.php';
require_once __DIR__ . '/handlers/delivery_note.php';
require_once __DIR__ . '/handlers/doc_terms.php';
require_once __DIR__ . '/handlers/quote_append.php';
require_once __DIR__ . '/handlers/costing.php';
require_once __DIR__ . '/handlers/translate.php';
require_once __DIR__ . '/handlers/service_fee.php';
require_once __DIR__ . '/handlers/short_video.php';
require_once __DIR__ . '/handlers/workplan.php';
require_once __DIR__ . '/handlers/user_admin.php';
require_once __DIR__ . '/handlers/channel.php';
require_once __DIR__ . '/handlers/category.php';
require_once __DIR__ . '/handlers/banner.php';
require_once __DIR__ . '/handlers/shelf.php';
require_once __DIR__ . '/handlers/vendor.php';
require_once __DIR__ . '/handlers/vendor_inquiry.php';
require_once __DIR__ . '/handlers/product_admin.php';
require_once __DIR__ . '/handlers/payment_account.php';
require_once __DIR__ . '/handlers/weekly_report.php';
require_once __DIR__ . '/handlers/track.php';
require_once __DIR__ . '/handlers/supplier_deal.php';

switch ($action) {
    // ========== auth ==========
    case 'login':           handle_login($pdo, $input); break;
    case 'me':              handle_me($pdo, $user); break;
    case 'changePassword':  handle_changePassword($pdo, $input, $user); break;
    case 'updateProfile':   handle_updateProfile($pdo, $input, $user); break;

    // ========== customers ==========
    case 'listCustomers':   handle_listCustomers($pdo, $input, $user); break;
    case 'getCustomer':     handle_getCustomer($pdo, $input, $user); break;
    case 'createCustomer':  handle_createCustomer($pdo, $input, $user); break;
    case 'updateCustomer':  handle_updateCustomer($pdo, $input, $user); break;
    case 'deleteCustomer':  handle_deleteCustomer($pdo, $input, $user); break;
    case 'updateCustomerOwner': handle_updateCustomerOwner($pdo, $input, $user); break;
    case 'createCasualQuote': handle_createCasualQuote($pdo, $input, $user); break;

    // ========== 进线客户跟进 ==========
    case 'listLeads':          handle_listLeads($pdo, $input, $user); break;
    case 'getLead':            handle_getLead($pdo, $input, $user); break;
    case 'saveLead':           handle_saveLead($pdo, $input, $user); break;
    case 'deleteLead':         handle_deleteLead($pdo, $input, $user); break;
    case 'completeLeadStep':   handle_completeLeadStep($pdo, $input, $user); break;
    case 'undoLeadStep':       handle_undoLeadStep($pdo, $input, $user); break;
    case 'addLeadFollow':      handle_addLeadFollow($pdo, $input, $user); break;
    case 'leadStats':          handle_leadStats($pdo, $input, $user); break;
    // 进线表格（20261218）
    case 'listLeadSheet':      handle_listLeadSheet($pdo, $input, $user); break;
    case 'saveLeadCell':       handle_saveLeadCell($pdo, $input, $user); break;
    case 'addLeadRow':         handle_addLeadRow($pdo, $input, $user); break;
    case 'deleteLeadRow':      handle_deleteLeadRow($pdo, $input, $user); break;
    case 'importLeadRows':     handle_importLeadRows($pdo, $input, $user); break;
    case 'wecomTest':          handle_wecomTest($pdo, $input, $user); break;

    // ========== suppliers ==========
    case 'listSuppliers':   handle_listSuppliers($pdo, $input); break;
    case 'getSupplier':     handle_getSupplier($pdo, $input); break;
    case 'createSupplier':  handle_createSupplier($pdo, $input); break;
    case 'updateSupplier':  handle_updateSupplier($pdo, $input); break;
    case 'deleteSupplier':  handle_deleteSupplier($pdo, $input, $user); break;
    case 'setSupplierCoopStatus': handle_setSupplierCoopStatus($pdo, $input, $user); break;
    case 'previewSupplierAccounts':  handle_previewSupplierAccounts($pdo, $input, $user); break;
    case 'generateSupplierAccounts': handle_generateSupplierAccounts($pdo, $input, $user); break;
    case 'getSupplierCredential':    handle_getSupplierCredential($pdo, $input, $user); break;
    case 'resetSupplierPassword':    handle_resetSupplierPassword($pdo, $input, $user); break;
    case 'unlockSupplierLogin':      handle_unlockSupplierLogin($pdo, $input, $user); break;

    // ========== inquiries ==========
    case 'listInquiries':       handle_listInquiries($pdo, $input, $user); break;
    case 'getInquiryStatusFlow': handle_getInquiryStatusFlow($pdo, $input); break;
    case 'setInquiryPool':      handle_setInquiryPool($pdo, $input, $user); break;
    case 'getInquiry':          handle_getInquiry($pdo, $input, $user); break;
    case 'createInquiry':       handle_createInquiry($pdo, $input, $user); break;
    case 'updateInquiry':       handle_updateInquiry($pdo, $input, $user); break;
    case 'updateInquiryBasic':  handle_updateInquiryBasic($pdo, $input, $user); break;
    case 'reorderInquiryItems': handle_reorderInquiryItems($pdo, $input, $user); break;
    case 'saveInquiryDelivery': handle_saveInquiryDelivery($pdo, $input, $user); break;
    case 'deleteInquiry':       handle_deleteInquiry($pdo, $input, $user); break;
    case 'dispatchInquiry':     handle_dispatchInquiry($pdo, $input, $user); break;
    case 'listDispatches':      handle_listDispatches($pdo, $input); break;
    case 'getDispatchCoverage': handle_getDispatchCoverage($pdo, $input); break;
    case 'shareLinks':          handle_shareLinks($pdo, $input); break;
    case 'compareInquiry':      handle_compareInquiry($pdo, $input); break;
    case 'setInquiryPriceBasis': handle_setInquiryPriceBasis($pdo, $input, $user); break;
    case 'uploadInquiryAttachment': handle_uploadInquiryAttachment($pdo, $input); break;
    case 'exportInquiryExcel':  handle_exportInquiryExcel($pdo, $input); break;

    // ========== supplier quotes ==========
    case 'listSupplierQuotes':  handle_listSupplierQuotes($pdo, $input); break;
    case 'getSupplierQuote':    handle_getSupplierQuote($pdo, $input); break;
    case 'adoptSupplierQuote':  handle_adoptSupplierQuote($pdo, $input, $user); break;
    case 'voidSupplierQuote':   handle_voidSupplierQuote($pdo, $input, $user); break;
    case 'internalSubmitQuote': handle_internalSubmitQuote($pdo, $input, $user); break;
    case 'assignSupplierToItems': handle_assignSupplierToItems($pdo, $input, $user); break;

    // ========== customer quotes ==========
    case 'listCustomerQuotes':  handle_listCustomerQuotes($pdo, $input, $user); break;
    case 'getCustomerQuote':    handle_getCustomerQuote($pdo, $input, $user); break;
    case 'previewQuoteOverwrite': handle_previewQuoteOverwrite($pdo, $input); break;
    case 'buildCustomerQuote':  handle_buildCustomerQuote($pdo, $input, $user); break;
    case 'sendCustomerQuote':   handle_sendCustomerQuote($pdo, $input, $user); break;
    case 'updateQuoteTerms':    handle_updateQuoteTerms($pdo, $input, $user); break;
    case 'saveQuoteDocTerms':   handle_saveQuoteDocTerms($pdo, $input, $user); break;
    case 'updateQuoteItems':    handle_updateQuoteItems($pdo, $input, $user); break;
    case 'updateQuoteItemLeadTime': handle_updateQuoteItemLeadTime($pdo, $input, $user); break;
    case 'listQuoteRevisions':  handle_listQuoteRevisions($pdo, $input); break;
    case 'getQuoteSupplierBreakdown': handle_getQuoteSupplierBreakdown($pdo, $input); break;
    // 成本与毛利核算（20261217）：内部核算 / 只改成本 / 客户版与内部版导出
    case 'getQuoteCosting':            handle_getQuoteCosting($pdo, $input); break;
    case 'saveQuoteCosts':             handle_saveQuoteCosts($pdo, $input, $user); break;
    case 'exportQuoteExcel':           handle_exportQuoteExcel($pdo, $input); break;
    case 'exportQuoteInternalExcel':   handle_exportQuoteInternalExcel($pdo, $input, $user); break;
    case 'deleteCustomerQuote': handle_deleteCustomerQuote($pdo, $input); break;
    case 'issueInvoice':         handle_issueInvoice($pdo, $input, $user); break;
    case 'markInvoicePaid':      handle_markInvoicePaid($pdo, $input, $user); break;
    case 'quickCreateInvoice':   handle_quickCreateInvoice($pdo, $input, $user); break;
    case 'convertSupplierQuote': handle_convertSupplierQuote($pdo, $input, $user); break;
    case 'listQuoteFollowLogs': handle_listQuoteFollowLogs($pdo, $input); break;
    case 'addQuoteFollowLog':   handle_addQuoteFollowLog($pdo, $input, $user); break;
    case 'deleteQuoteFollowLog': handle_deleteQuoteFollowLog($pdo, $input, $user); break;

    // ========== settings ==========
    case 'listSettings':    handle_listSettings($pdo); break;
    case 'updateSetting':   handle_updateSetting($pdo, $input, $user); break;
    case 'uploadSettingImage': handle_uploadSettingImage($pdo, $input, $user); break;

    // ========== 收款主体 / 收款账户 ==========
    case 'listPaymentEntities':  handle_listPaymentEntities($pdo, $input); break;
    case 'savePaymentEntity':    handle_savePaymentEntity($pdo, $input, $user); break;
    case 'deletePaymentEntity':  handle_deletePaymentEntity($pdo, $input, $user); break;
    case 'listPaymentAccounts':  handle_listPaymentAccounts($pdo, $input); break;
    case 'savePaymentAccount':   handle_savePaymentAccount($pdo, $input, $user); break;
    case 'deletePaymentAccount': handle_deletePaymentAccount($pdo, $input, $user); break;
    case 'uploadPaymentImage':   handle_uploadPaymentImage($pdo, $input, $user); break;

    // ========== markup rules ==========
    case 'listMarkupRules':   handle_listMarkupRules($pdo); break;
    case 'createMarkupRule':  handle_createMarkupRule($pdo, $input, $user); break;
    case 'updateMarkupRule':  handle_updateMarkupRule($pdo, $input); break;
    case 'deleteMarkupRule':  handle_deleteMarkupRule($pdo, $input); break;

    // ========== dashboard ==========
    case 'dashboardOverview': handle_dashboardOverview($pdo, $user); break;
    case 'dashboardDealList':    handle_dashboardDealList($pdo, $input, $user); break;
    case 'liveBoard':         handle_liveBoard($pdo, $user); break;
    case 'liveBoardShared':   handle_liveBoardShared($pdo, $input); break;
    case 'liveShareKey':      handle_liveShareKey($pdo, $user); break;
    case 'dashboardIdleCustomers': handle_dashboardIdleCustomers($pdo, $input, $user); break;
    case 'dashboardDealRanking': handle_dashboardDealRanking($pdo, $user); break;
    // 周报（20261218）：业绩 / 毛利 / 进线按周五 20:00（雅加达）截止自动统计，只读
    case 'weeklyReport':       handle_weeklyReport($pdo, $input, $user); break;

    // ========== 供应商成交（20261224，默认只有管理员能看，见 supplier_deal.php）==========
    case 'supplierDeals':          handle_supplierDeals($pdo, $input, $user); break;
    case 'supplierDealDetail':     handle_supplierDealDetail($pdo, $input, $user); break;
    case 'supplierPriceHistory':   handle_supplierPriceHistory($pdo, $input, $user); break;
    case 'listSupplierPayees':     handle_listSupplierPayees($pdo, $input, $user); break;
    case 'matchSupplierPayees':    handle_matchSupplierPayees($pdo, $input, $user); break;
    case 'saveSupplierPayee':      handle_saveSupplierPayee($pdo, $input, $user); break;
    case 'importSupplierPayments': handle_importSupplierPayments($pdo, $input, $user); break;
    case 'saveSupplierPayment':    handle_saveSupplierPayment($pdo, $input, $user); break;
    case 'undoSupplierImport':     handle_undoSupplierImport($pdo, $input, $user); break;
    case 'exportSupplierDeals':    handle_exportSupplierDeals($pdo, $input, $user); break;
    // 客户进度页 + 发货跟踪（20261218）
    case 'getTrackInfo':          handle_getTrackInfo($pdo, $input, $user); break;
    case 'createTrackLink':       handle_createTrackLink($pdo, $input, $user); break;
    case 'saveShipment':          handle_saveShipment($pdo, $input, $user); break;
    case 'updateShipmentStatus':  handle_updateShipmentStatus($pdo, $input, $user); break;
    case 'resetShipmentToken':    handle_resetShipmentToken($pdo, $input, $user); break;
    case 'setShipmentLiveMap':    handle_setShipmentLiveMap($pdo, $input, $user); break;
    case 'publicTrack':           handle_publicTrack($pdo, $input); break;
    case 'publicTrackSign':       handle_publicTrackSign($pdo, $input); break;
    case 'publicDriverGet':       handle_publicDriverGet($pdo, $input); break;
    case 'publicDriverUpdate':    handle_publicDriverUpdate($pdo, $input); break;
    case 'publicDriverLocation':  handle_publicDriverLocation($pdo, $input); break;
    case 'publicDriverPhoto':     handle_publicDriverPhoto($pdo, $input); break;

    // ========== AI ==========
    case 'aiParseInquiryText': handle_aiParseInquiryText($pdo, $input, $user); break;
    case 'aiParseSupplierQuoteForInquiry': handle_aiParseSupplierQuoteForInquiry($pdo, $input, $user); break;

    // ========== 日历 / 日记 ==========
    case 'listCalendarEvents':   handle_listCalendarEvents($pdo, $input, $user); break;
    case 'createCalendarEvent':  handle_createCalendarEvent($pdo, $input, $user); break;
    case 'updateCalendarEvent':  handle_updateCalendarEvent($pdo, $input, $user); break;
    case 'deleteCalendarEvent':  handle_deleteCalendarEvent($pdo, $input, $user); break;
    case 'getDiary':             handle_getDiary($pdo, $input, $user); break;
    case 'saveDiary':            handle_saveDiary($pdo, $input, $user); break;
    case 'listDiaryEntries':     handle_listDiaryEntries($pdo, $input, $user); break;

    // ========== 工作计划 ==========
    case 'listWorkPlans':        handle_listWorkPlans($pdo, $input, $user); break;
    case 'workPlanCalendar':     handle_workPlanCalendar($pdo, $input, $user); break;
    case 'listTeamWorkPlans':    handle_listTeamWorkPlans($pdo, $input, $user); break;
    case 'saveWorkPlan':         handle_saveWorkPlan($pdo, $input, $user); break;
    case 'deleteWorkPlan':       handle_deleteWorkPlan($pdo, $input, $user); break;
    case 'toggleWorkPlanDone':   handle_toggleWorkPlanDone($pdo, $input, $user); break;
    case 'searchInquiries':      handle_searchInquiries($pdo, $input); break;

    // ========== 渠道管理 ==========
    case 'listChannels':         handle_listChannels($pdo, $input); break;
    case 'saveChannel':          handle_saveChannel($pdo, $input, $user); break;
    case 'toggleChannelActive':  handle_toggleChannelActive($pdo, $input); break;
    case 'deleteChannel':        handle_deleteChannel($pdo, $input); break;

    // ========== 账户管理 / 权限（仅 admin） ==========
    case 'listUsers':            handle_listUsers($pdo, $user); break;
    case 'batchCreateUsers':   handle_batchCreateUsers($pdo, $input, $user); break;
    case 'getUserCredential':  handle_getUserCredential($pdo, $input, $user); break;
    case 'saveUser':             handle_saveUser($pdo, $input, $user); break;
    case 'resetUserPassword':    handle_resetUserPassword($pdo, $input, $user); break;
    case 'toggleUserActive':     handle_toggleUserActive($pdo, $input, $user); break;
    case 'setUserQuoteEdit':     handle_setUserQuoteEdit($pdo, $input, $user); break;
    case 'setUserTaxInvoice':    handle_setUserTaxInvoice($pdo, $input, $user); break;
    case 'listTaxInvoices':      handle_listTaxInvoices($pdo, $input, $user); break;
    case 'markTaxInvoice':       handle_markTaxInvoice($pdo, $input, $user); break;
    case 'deleteUser':           handle_deleteUser($pdo, $input, $user); break;
    case 'getRolePermissions':   handle_getRolePermissions($pdo); break;
    case 'saveRolePermissions':  handle_saveRolePermissions($pdo, $input, $user); break;

    // ========== 订单履约 ==========
    case 'setDealStatus':        handle_setDealStatus($pdo, $input, $user); break;
    // 确认到账 / 撤销成交（20261112）
    case 'confirmDealPayment':   handle_confirmDealPayment($pdo, $input, $user); break;
    case 'revokeDealPayment':    handle_revokeDealPayment($pdo, $input, $user); break;
    case 'saveDealPay':          handle_saveDealPay($pdo, $input, $user); break;
    case 'listCorpTodo':         handle_listCorpTodo($pdo, $user); break;
    case 'listDealConfirmLogs':  handle_listDealConfirmLogs($pdo, $input); break;
    // 客户直付工厂：应收工厂返佣
    case 'setFactoryRebate':     handle_setFactoryRebate($pdo, $input, $user); break;
    case 'confirmFactoryRebate': handle_confirmFactoryRebate($pdo, $input, $user); break;
    case 'revokeFactoryRebate':  handle_revokeFactoryRebate($pdo, $input, $user); break;
    // 报价单锁定 + 追加物料（需审批）
    case 'appendQuoteItems':     handle_appendQuoteItems($pdo, $input, $user); break;
    case 'updateQuoteFreight':   handle_updateQuoteFreight($pdo, $input, $user); break;
    case 'moneyAuditReport':     handle_moneyAuditReport($pdo, $user); break;
    // 品名翻译 + 建材术语表
    case 'translateQuoteItems':        handle_translateQuoteItems($pdo, $input, $user); break;
    case 'saveQuoteItemTranslations':  handle_saveQuoteItemTranslations($pdo, $input, $user); break;
    case 'listGlossary':               handle_listGlossary($pdo, $input); break;
    case 'saveGlossaryTerm':           handle_saveGlossaryTerm($pdo, $input, $user); break;
    case 'deleteGlossaryTerm':         handle_deleteGlossaryTerm($pdo, $input, $user); break;
    // 服务费板块（不是建材收入，单独存，不进工作台任何统计）
    case 'listServiceInvoices':  handle_listServiceInvoices($pdo, $input, $user); break;
    case 'getServiceInvoice':    handle_getServiceInvoice($pdo, $input); break;
    case 'saveServiceInvoice':   handle_saveServiceInvoice($pdo, $input, $user); break;
    case 'confirmServicePaid':   handle_confirmServicePaid($pdo, $input, $user); break;
    case 'revokeServicePaid':    handle_revokeServicePaid($pdo, $input, $user); break;
    case 'voidServiceInvoice':   handle_voidServiceInvoice($pdo, $input, $user); break;
    case 'reviewQuoteAppend':    handle_reviewQuoteAppend($pdo, $input, $user); break;
    case 'listQuoteAppendLogs':  handle_listQuoteAppendLogs($pdo, $input); break;
    case 'listOrders':           handle_listOrders($pdo, $input, $user); break;
    case 'listOrderSuppliers':   handle_listOrderSuppliers($pdo); break;
    case 'bulkUpdateOrderSupplier': handle_bulkUpdateOrderSupplier($pdo, $input, $user); break;
    case 'bulkDeleteOrders':     handle_bulkDeleteOrders($pdo, $input, $user); break;
    case 'getOrder':             handle_getOrder($pdo, $input, $user); break;
    case 'getDeliveryNoteDefaults': handle_getDeliveryNoteDefaults($pdo, $input, $user); break;
    case 'nextDeliveryNoteNo':   handle_nextDeliveryNoteNo($pdo, $input, $user); break;
    case 'saveDeliveryNote':     handle_saveDeliveryNote($pdo, $input, $user); break;
    case 'listDeliveryNotes':    handle_listDeliveryNotes($pdo, $input, $user); break;
    case 'getDeliveryNote':      handle_getDeliveryNote($pdo, $input, $user); break;
    case 'voidDeliveryNote':     handle_voidDeliveryNote($pdo, $input, $user); break;
    case 'updateOrder':          handle_updateOrder($pdo, $input, $user); break;
    case 'createContract':       handle_createContract($pdo, $input, $user); break;
    case 'getContract':          handle_getContract($pdo, $input, $user); break;
    case 'updateContract':       handle_updateContract($pdo, $input, $user); break;
    case 'translateContractClauses': handle_translateContractClauses($pdo, $input, $user); break;
    case 'deleteContract':       handle_deleteContract($pdo, $input, $user); break;
    case 'addPayment':           handle_addPayment($pdo, $input, $user); break;
    case 'deletePayment':        handle_deletePayment($pdo, $input, $user); break;
    case 'confirmPayment':       handle_confirmPayment($pdo, $input, $user); break;
    case 'unconfirmPayment':     handle_unconfirmPayment($pdo, $input, $user); break;
    case 'listPendingPayments':  handle_listPendingPayments($pdo, $input, $user); break;
    case 'listReceivables':      handle_listReceivables($pdo, $input, $user); break;
    case 'listRefunds':          handle_listRefunds($pdo, $input, $user); break;
    case 'createRefund':         handle_createRefund($pdo, $input, $user); break;
    case 'handleRefund':         handle_handleRefund($pdo, $input, $user); break;
    case 'deleteRefund':         handle_deleteRefund($pdo, $input, $user); break;
    case 'addCommission':        handle_addCommission($pdo, $input, $user); break;
    case 'updateCommission':     handle_updateCommission($pdo, $input, $user); break;
    case 'deleteCommission':     handle_deleteCommission($pdo, $input, $user); break;
    case 'listSalespersons':     handle_listSalespersons($pdo); break;
    case 'createSalesperson':    handle_createSalesperson($pdo, $input, $user); break;
    case 'updateSalesperson':    handle_updateSalesperson($pdo, $input); break;
    case 'deleteSalesperson':    handle_deleteSalesperson($pdo, $input); break;
    case 'uploadVoucher':        handle_uploadVoucher($pdo, $input, $user); break;
    case 'setOrderFlowMode':    handle_setOrderFlowMode($pdo, $input, $user); break;
    case 'completeOrder':        handle_completeOrder($pdo, $input, $user); break;
    case 'importHistoricalOrder': handle_importHistoricalOrder($pdo, $input, $user); break;
    case 'importHistoricalOrdersBatch': handle_importHistoricalOrdersBatch($pdo, $input, $user); break;
    case 'downloadOrderImportTemplate': handle_downloadOrderImportTemplate($pdo); break;
    case 'aiParseHistoricalOrderImage': handle_aiParseHistoricalOrderImage($pdo, $input, $user); break;
    case 'importHistoricalOrdersFromJson': handle_importHistoricalOrdersFromJson($pdo, $input, $user); break;

    // ========== 短视频矩阵 ==========
    case 'listSvAssets':         handle_listSvAssets($pdo, $input); break;
    case 'getSvAsset':           handle_getSvAsset($pdo, $input); break;
    case 'createSvAsset':        handle_createSvAsset($pdo, $input, $user); break;
    case 'updateSvAsset':        handle_updateSvAsset($pdo, $input, $user); break;
    case 'deleteSvAsset':        handle_deleteSvAsset($pdo, $input, $user); break;
    case 'uploadSvFile':         handle_uploadSvFile($pdo, $input, $user); break;
    case 'aiGeneratePlatformCopy': handle_aiGeneratePlatformCopy($pdo, $input, $user); break;
    case 'listSvAccounts':       handle_listSvAccounts($pdo, $input); break;
    case 'createSvAccount':      handle_createSvAccount($pdo, $input, $user); break;
    case 'updateSvAccount':      handle_updateSvAccount($pdo, $input); break;
    case 'deleteSvAccount':      handle_deleteSvAccount($pdo, $input); break;
    case 'listSvTasks':          handle_listSvTasks($pdo, $input); break;
    case 'createSvTasks':        handle_createSvTasks($pdo, $input, $user); break;
    case 'updateSvTask':         handle_updateSvTask($pdo, $input, $user); break;
    case 'deleteSvTask':         handle_deleteSvTask($pdo, $input); break;
    case 'svDashboard':          handle_svDashboard($pdo); break;
    case 'aiParseInquiryFile': handle_aiParseInquiryFile($pdo, $input, $user); break;

    // ========== 电子货架（公开） ==========
    case 'shelfMeta':          handle_shelfMeta($pdo); break;
    case 'shelfListProducts':  handle_shelfListProducts($pdo, $input); break;
    case 'shelfGetProduct':    handle_shelfGetProduct($pdo, $input); break;
    case 'shelfLatestVideos':  handle_shelfLatestVideos($pdo, $input); break;
    case 'shelfBanners':       handle_shelfBanners($pdo); break;
    case 'adminListBanners':   handle_adminListBanners($pdo, $user); break;
    case 'uploadBannerImage':  handle_uploadBannerImage($pdo, $input, $user); break;
    case 'saveBanner':         handle_saveBanner($pdo, $input, $user); break;
    case 'moveBanner':         handle_moveBanner($pdo, $input, $user); break;
    case 'deleteBanner':       handle_deleteBanner($pdo, $input, $user); break;

    // ========== 供应商门户 ==========
    case 'vendorLogin':              handle_vendorLogin($pdo, $input); break;
    case 'vendorMe':                 handle_vendorMe($pdo, $vendor); break;
    case 'vendorInquiryStats':       handle_vendorInquiryStats($pdo, $vendor); break;
    case 'vendorListInquiries':      handle_vendorListInquiries($pdo, $input, $vendor); break;
    case 'vendorGetInquiry':         handle_vendorGetInquiry($pdo, $input, $vendor); break;
    case 'vendorChangePassword':     handle_vendorChangePassword($pdo, $input, $vendor); break;
    case 'vendorListProducts':       handle_vendorListProducts($pdo, $input, $vendor); break;
    case 'vendorSaveProduct':        handle_vendorSaveProduct($pdo, $input, $vendor); break;
    case 'vendorToggleProduct':      handle_vendorToggleProduct($pdo, $input, $vendor); break;
    case 'vendorDeleteProduct':      handle_vendorDeleteProduct($pdo, $input, $vendor); break;
    case 'vendorUploadProductImage': handle_vendorUploadProductImage($pdo, $input, $vendor); break;
    case 'vendorAiParseProducts':    handle_vendorAiParseProducts($pdo, $input, $vendor); break;
    case 'vendorImportProductsExcel': handle_vendorImportProductsExcel($pdo, $input, $vendor); break;

    // ========== 商品库管理（后台） ==========
    case 'adminListProducts':   handle_adminListProducts($pdo, $input); break;
    case 'adminSaveProduct':    handle_adminSaveProduct($pdo, $input, $user); break;
    case 'adminPatchProductPricing': handle_adminPatchProductPricing($pdo, $input, $user); break;
    case 'adminApplyPricePoints':    handle_adminApplyPricePoints($pdo, $input, $user); break;
    case 'adminParseProductSheet':   handle_adminParseProductSheet($pdo, $input); break;
    case 'adminImportProducts':      handle_adminImportProducts($pdo, $input, $user); break;
    case 'adminReviewProduct':  handle_adminReviewProduct($pdo, $input, $user); break;
    case 'adminDeleteProduct':  handle_adminDeleteProduct($pdo, $input, $user); break;
    case 'adminListPriceLogs':  handle_adminListPriceLogs($pdo, $input); break;
    case 'adminUploadProductImage': handle_adminUploadProductImage($pdo, $input, $user); break;
    case 'seedDemoProducts':    handle_seedDemoProducts($pdo, $user); break;
    case 'clearDemoProducts':   handle_clearDemoProducts($pdo, $user); break;
    case 'setSupplierPortal':   handle_setSupplierPortal($pdo, $input, $user); break;

    // ========== 品类管理（两级） ==========
    case 'listCategories':      handle_listCategories($pdo); break;
    case 'saveCategory':        handle_saveCategory($pdo, $input, $user); break;
    case 'moveCategory':        handle_moveCategory($pdo, $input, $user); break;
    case 'deleteCategory':      handle_deleteCategory($pdo, $input, $user); break;

    // ========== public (token / 公开) ==========
    case 'publicGetInquiry':   handle_publicGetInquiry($pdo, $input); break;
    case 'publicSubmitQuote':  handle_publicSubmitQuote($pdo, $input); break;
    case 'publicCreateInquiry': handle_publicCreateInquiry($pdo, $input); break;
    case 'publicAiParseSupplierQuote': handle_publicAiParseSupplierQuote($pdo, $input); break;

    default:
        jsonError('未知 action: ' . $action, 404);
}
