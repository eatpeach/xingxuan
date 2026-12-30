<?php
/**
 * 星选建材 数据库配置
 * SQLite (WAL) + PDO，启动时自动建表 + 初始化默认数据
 */

@date_default_timezone_set('Asia/Shanghai');

class Database
{
    private static $instance = null;
    private $pdo;

    private function __construct()
    {
        $dbDir = __DIR__ . '/../data';
        if (!is_dir($dbDir)) {
            mkdir($dbDir, 0755, true);
        }
        // XX_DB_PATH 只给自动化测试用（backend/tests），在临时库上跑，绝不碰正式数据
        $dbPath = getenv('XX_DB_PATH') ?: ($dbDir . '/xingxuan.db');
        $this->pdo = new PDO('sqlite:' . $dbPath);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA journal_mode=WAL');
        $this->pdo->exec('PRAGMA busy_timeout=15000');
        $this->pdo->exec('PRAGMA foreign_keys=ON');
    }

    public static function getInstance(): Database
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getConnection(): PDO
    {
        return $this->pdo;
    }

    /**
     * 建表 + 迁移。每个请求都会调到这里，所以【稳态下必须一句写操作都不做】（20261117）。
     *
     * 事故：原来每个请求都把整套 CREATE IF NOT EXISTS / 迁移 / 种子从头跑一遍，其中好几句要拿写锁。
     * 页面一打开并发十几个请求，互相抢锁，SQLite 直接报 database is locked（读事务升级成写事务
     * 不会等 busy_timeout），接口 500，前端拿不到数据整页崩成 "Cannot read properties of undefined"。
     *
     * 现在：用本文件的 修改时间 + 大小 算一个指纹存进 PRAGMA user_version。
     * 指纹没变 = 结构已经是最新的，直接返回；变了（部署了新代码）才跑一次迁移，
     * 并且用 BEGIN IMMEDIATE 排队：同时进来的请求里只有第一个真正执行，其余等它做完再看一眼指纹就返回。
     */
    public function initialize(): void
    {
        $pdo = $this->pdo;
        $want = crc32(@filemtime(__FILE__) . '|' . @filesize(__FILE__)) & 0x7fffffff;
        $ver = function () use ($pdo): int {
            $st = $pdo->query('PRAGMA user_version');
            $v = (int) $st->fetchColumn();
            $st->closeCursor(); // 不关游标会一直占着读事务
            return $v;
        };
        if ($ver() === $want) return;

        $pdo->exec('BEGIN IMMEDIATE'); // 直接拿写锁，拿不到会按 busy_timeout 等，不会立刻报 locked
        try {
            if ($ver() !== $want) {
                $this->runMigrations();
                $pdo->exec('PRAGMA user_version = ' . $want);
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            try { $pdo->exec('ROLLBACK'); } catch (\Throwable $e2) { /* 已经不在事务里 */ }
            throw $e;
        }
    }

    private function runMigrations(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT UNIQUE NOT NULL,
            password_hash TEXT NOT NULL,
            name TEXT DEFAULT '',
            role TEXT DEFAULT 'sales',
            phone TEXT DEFAULT '',
            is_active INTEGER DEFAULT 1,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT DEFAULT '',
            name TEXT NOT NULL,
            short_name TEXT DEFAULT '',
            company TEXT DEFAULT '',
            phone TEXT DEFAULT '',
            email TEXT DEFAULT '',
            wechat TEXT DEFAULT '',
            address TEXT DEFAULT '',
            source TEXT DEFAULT '',
            sales_id INTEGER,
            remark TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_customers_phone ON customers(phone)");
        // idx_customers_code 索引在 migrate() 里建 —— 老库 customers 还没 code 列，这里建会炸

        $pdo->exec("CREATE TABLE IF NOT EXISTS suppliers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            contact TEXT DEFAULT '',
            phone TEXT DEFAULT '',
            email TEXT DEFAULT '',
            category TEXT DEFAULT '',
            rating INTEGER DEFAULT 0,
            is_active INTEGER DEFAULT 1,
            remark TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS inquiries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            no TEXT UNIQUE NOT NULL,
            customer_id INTEGER NOT NULL,
            title TEXT DEFAULT '',
            status TEXT DEFAULT 'draft',
            deadline TEXT,
            remark TEXT DEFAULT '',
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS inquiry_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            inquiry_id INTEGER NOT NULL,
            line_no INTEGER DEFAULT 1,
            product_name TEXT NOT NULL,
            spec TEXT DEFAULT '',
            unit TEXT DEFAULT '件',
            qty REAL DEFAULT 1,
            target_price REAL,
            remark TEXT DEFAULT '',
            FOREIGN KEY (inquiry_id) REFERENCES inquiries(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_inquiry_items_iid ON inquiry_items(inquiry_id)");

        $pdo->exec("CREATE TABLE IF NOT EXISTS inquiry_attachments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            inquiry_id INTEGER NOT NULL,
            filename TEXT NOT NULL,
            file_path TEXT NOT NULL,
            size INTEGER DEFAULT 0,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (inquiry_id) REFERENCES inquiries(id) ON DELETE CASCADE
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS dispatches (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            inquiry_id INTEGER NOT NULL,
            supplier_id INTEGER NOT NULL,
            token TEXT UNIQUE NOT NULL,
            token_expire_at TEXT,
            status TEXT DEFAULT 'pending',
            sent_at TEXT,
            responded_at TEXT,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            UNIQUE(inquiry_id, supplier_id),
            FOREIGN KEY (inquiry_id) REFERENCES inquiries(id) ON DELETE CASCADE
        )");

        // 派单范围：这次派给该供应商的是哪几行（20260824）
        // 没有记录 = 整单（兼容历史派单）。让「电缆给A家、管材给B家」成为可能，
        // 供应商打开链接只看到自己那部分，不用在 50 行里找自己能报的。
        $pdo->exec("CREATE TABLE IF NOT EXISTS dispatch_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            dispatch_id INTEGER NOT NULL,
            inquiry_item_id INTEGER NOT NULL,
            UNIQUE(dispatch_id, inquiry_item_id),
            FOREIGN KEY (dispatch_id) REFERENCES dispatches(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_dispatch_items_d ON dispatch_items(dispatch_id)");

        $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_quotes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            no TEXT UNIQUE NOT NULL,
            dispatch_id INTEGER NOT NULL,
            supplier_id INTEGER NOT NULL,
            inquiry_id INTEGER NOT NULL,
            total REAL DEFAULT 0,
            valid_until TEXT,
            status TEXT DEFAULT 'draft',
            attachment_path TEXT DEFAULT '',
            remark TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (dispatch_id) REFERENCES dispatches(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sq_inquiry ON supplier_quotes(inquiry_id)");

        $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_quote_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            quote_id INTEGER NOT NULL,
            inquiry_item_id INTEGER NOT NULL,
            brand TEXT DEFAULT '',
            model TEXT DEFAULT '',
            spec TEXT DEFAULT '',
            supplier_price REAL DEFAULT 0,
            qty REAL DEFAULT 1,
            unit TEXT DEFAULT '件',
            lead_time TEXT DEFAULT '',
            remark TEXT DEFAULT '',
            FOREIGN KEY (quote_id) REFERENCES supplier_quotes(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sqi_quote ON supplier_quote_items(quote_id)");

        $pdo->exec("CREATE TABLE IF NOT EXISTS customer_quotes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            no TEXT UNIQUE NOT NULL,
            inquiry_id INTEGER NOT NULL,
            customer_id INTEGER NOT NULL,
            status TEXT DEFAULT 'draft',
            markup_strategy TEXT,
            total REAL DEFAULT 0,
            valid_until TEXT,
            exported_pdf_path TEXT DEFAULT '',
            sent_at TEXT,
            remark TEXT DEFAULT '',
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS customer_quote_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            quote_id INTEGER NOT NULL,
            inquiry_item_id INTEGER NOT NULL,
            source_supplier_quote_item_id INTEGER,
            show_brand INTEGER DEFAULT 0,
            brand_display TEXT DEFAULT '',
            model_display TEXT DEFAULT '',
            product_name TEXT DEFAULT '',
            spec TEXT DEFAULT '',
            unit TEXT DEFAULT '件',
            qty REAL DEFAULT 1,
            cost_price REAL DEFAULT 0,
            sell_price REAL DEFAULT 0,
            markup_amount REAL DEFAULT 0,
            lead_time TEXT DEFAULT '',
            remark TEXT DEFAULT '',
            FOREIGN KEY (quote_id) REFERENCES customer_quotes(id) ON DELETE CASCADE
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS markup_rules (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            type TEXT NOT NULL,
            value REAL,
            payload TEXT,
            is_default INTEGER DEFAULT 0,
            remark TEXT DEFAULT '',
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS system_settings (
            key TEXT PRIMARY KEY,
            value TEXT DEFAULT '',
            description TEXT DEFAULT '',
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS op_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER,
            actor_label TEXT DEFAULT '',
            entity TEXT NOT NULL,
            entity_id INTEGER,
            action TEXT NOT NULL,
            detail TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");

        // 业务员 / 渠道合伙人（简单通讯录）
        $pdo->exec("CREATE TABLE IF NOT EXISTS salespersons (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            type TEXT DEFAULT 'sales',
            phone TEXT DEFAULT '',
            wechat TEXT DEFAULT '',
            commission_default_pct REAL DEFAULT 5,
            remark TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");

        // 订单（成交后生成）
        $pdo->exec("CREATE TABLE IF NOT EXISTS orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            no TEXT NOT NULL UNIQUE,
            quote_id INTEGER NOT NULL,
            customer_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending_contract',
            total_amount REAL DEFAULT 0,
            currency TEXT DEFAULT 'IDR',
            salesperson_id INTEGER,
            channel_partner_id INTEGER,
            commission_rule_json TEXT DEFAULT '',
            remark TEXT DEFAULT '',
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (quote_id) REFERENCES customer_quotes(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_quote ON orders(quote_id)");

        // 合同
        $pdo->exec("CREATE TABLE IF NOT EXISTS contracts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            version INTEGER DEFAULT 1,
            clauses_json TEXT DEFAULT '',
            content_cn TEXT DEFAULT '',
            content_id TEXT DEFAULT '',
            status TEXT NOT NULL DEFAULT 'pending',
            signed_pdf_path TEXT DEFAULT '',
            signed_at TEXT,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_contracts_order ON contracts(order_id)");

        // 付款
        $pdo->exec("CREATE TABLE IF NOT EXISTS payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            type TEXT DEFAULT 'deposit',
            amount REAL NOT NULL,
            method TEXT DEFAULT '',
            paid_at TEXT,
            voucher_path TEXT DEFAULT '',
            remark TEXT DEFAULT '',
            payment_ratio TEXT DEFAULT '',
            account_id INTEGER,
            status TEXT DEFAULT 'pending',
            confirmed_at TEXT,
            confirmed_by INTEGER,
            confirm_remark TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_payments_order ON payments(order_id)");

        // 商机状态流转日志：每次状态变化记一条，用于看各阶段停留了多久
        $pdo->exec("CREATE TABLE IF NOT EXISTS inquiry_status_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            inquiry_id INTEGER NOT NULL,
            from_status TEXT DEFAULT '',
            to_status TEXT NOT NULL,
            user_id INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (inquiry_id) REFERENCES inquiries(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_isl_inquiry ON inquiry_status_logs(inquiry_id)");

        // 退款：多收、订单取消、客户要求退回。已退款(done)的金额会从「已收」里扣掉
        $pdo->exec("CREATE TABLE IF NOT EXISTS refunds (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            payment_id INTEGER,
            amount REAL NOT NULL,
            reason TEXT DEFAULT '',
            status TEXT DEFAULT 'pending',
            voucher_path TEXT DEFAULT '',
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            handled_by INTEGER,
            handled_at TEXT,
            handle_remark TEXT DEFAULT '',
            FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_refunds_order ON refunds(order_id)");

        // 返佣
        $pdo->exec("CREATE TABLE IF NOT EXISTS commissions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            beneficiary_id INTEGER,
            beneficiary_name TEXT DEFAULT '',
            rule_snapshot TEXT DEFAULT '',
            amount REAL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'pending',
            settled_at TEXT,
            voucher_path TEXT DEFAULT '',
            remark TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_commissions_order ON commissions(order_id)");

        // ============ 短视频矩阵 ============
        $pdo->exec("CREATE TABLE IF NOT EXISTS sv_assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT DEFAULT '',
            video_path TEXT DEFAULT '',
            cover_path TEXT DEFAULT '',
            description TEXT DEFAULT '',
            tags TEXT DEFAULT '',
            duration INTEGER DEFAULT 0,
            size_bytes INTEGER DEFAULT 0,
            platform_copies TEXT DEFAULT '',
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS sv_accounts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            platform TEXT NOT NULL,
            account_name TEXT NOT NULL,
            handle TEXT DEFAULT '',
            owner_phone TEXT DEFAULT '',
            status TEXT DEFAULT 'active',
            followers INTEGER DEFAULT 0,
            remark TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sv_accounts_platform ON sv_accounts(platform)");

        $pdo->exec("CREATE TABLE IF NOT EXISTS sv_tasks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            account_id INTEGER NOT NULL,
            scheduled_at TEXT NOT NULL,
            status TEXT DEFAULT 'scheduled',
            title TEXT DEFAULT '',
            description TEXT DEFAULT '',
            tags TEXT DEFAULT '',
            executed_at TEXT,
            external_task_id TEXT DEFAULT '',
            error TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (asset_id) REFERENCES sv_assets(id) ON DELETE CASCADE,
            FOREIGN KEY (account_id) REFERENCES sv_accounts(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sv_tasks_sched ON sv_tasks(scheduled_at, status)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sv_tasks_asset ON sv_tasks(asset_id)");

        $pdo->exec("CREATE TABLE IF NOT EXISTS calendar_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL,
            description TEXT DEFAULT '',
            start_at TEXT NOT NULL,
            end_at TEXT,
            all_day INTEGER NOT NULL DEFAULT 0,
            category TEXT DEFAULT 'other',
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_cal_user_start ON calendar_events(user_id, start_at)");

        $pdo->exec("CREATE TABLE IF NOT EXISTS diary_entries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            date TEXT NOT NULL,
            content TEXT DEFAULT '',
            updated_at TEXT DEFAULT (datetime('now','localtime')),
            UNIQUE(user_id, date)
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_diary_user_date ON diary_entries(user_id, date)");

        $pdo->exec("CREATE TABLE IF NOT EXISTS work_plans (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            plan_date TEXT NOT NULL,
            title TEXT NOT NULL,
            quadrant INTEGER NOT NULL DEFAULT 2,
            status TEXT NOT NULL DEFAULT 'pending',
            remark TEXT DEFAULT '',
            customer_id INTEGER DEFAULT 0,
            inquiry_id INTEGER DEFAULT 0,
            done_at TEXT,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_wp_user_date ON work_plans(user_id, plan_date)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS channels (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            contact TEXT DEFAULT '',
            phone TEXT DEFAULT '',
            wechat TEXT DEFAULT '',
            commission_pct REAL DEFAULT 0,
            remark TEXT DEFAULT '',
            is_active INTEGER DEFAULT 1,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        // 存量库迁移：suppliers 补 编号（群名用），存量按 id 顺序回填 1001 起跳 4
        $spCols = array_column($pdo->query("PRAGMA table_info(suppliers)")->fetchAll(), 'name');
        if (!in_array('code', $spCols, true)) {
            $pdo->exec("ALTER TABLE suppliers ADD COLUMN code TEXT DEFAULT ''");
        }
        // 一次性：三位（<1000）旧编号清空重发为四位 1001 起，用标记位保证只重排一次
        $spV3 = $pdo->query("SELECT value FROM system_settings WHERE key = 'supplier_code_v3'")->fetchColumn();
        if (!$spV3) {
            $pdo->exec("UPDATE suppliers SET code = '' WHERE code != '' AND CAST(code AS INTEGER) < 1000");
            $pdo->exec("INSERT OR REPLACE INTO system_settings (key, value, description)
                VALUES ('supplier_code_v3', '1', '供应商编号四位 1001 起方案标记')");
        }
        $spNeed = $pdo->query("SELECT id FROM suppliers WHERE code = '' OR code IS NULL ORDER BY id ASC")->fetchAll();
        if ($spNeed) {
            $spMax = (int) ($pdo->query("SELECT MAX(CAST(code AS INTEGER)) FROM suppliers WHERE code != ''")->fetchColumn() ?: 1000);
            $spSt = $pdo->prepare("UPDATE suppliers SET code = ? WHERE id = ?");
            foreach ($spNeed as $spRow) {
                do {
                    $spMax++;
                } while (strpos((string) $spMax, '4') !== false);
                $spSt->execute([(string) $spMax, $spRow['id']]);
            }
        }

        // 存量库迁移：channels 补 分润比例
        $chCols = array_column($pdo->query("PRAGMA table_info(channels)")->fetchAll(), 'name');
        if (!in_array('commission_pct', $chCols, true)) {
            $pdo->exec("ALTER TABLE channels ADD COLUMN commission_pct REAL DEFAULT 0");
        }

        // 存量库迁移：customers 补 分类
        $cuCols = array_column($pdo->query("PRAGMA table_info(customers)")->fetchAll(), 'name');
        if (!in_array('category', $cuCols, true)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN category TEXT DEFAULT ''");
        }
        if (!in_array('channel_id', $cuCols, true)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN channel_id INTEGER DEFAULT 0");
        }

        // 客户归属（20260825）：销售只能看自己的客户。
        // 之前只有「模块级」权限（能不能进客户管理），进去就是全部客户 ——
        // 招了销售之后这等于把整个客户库摊开给每个人看。
        // 0 = 未指派（只有管理员看得到），>0 = 归属某个 users.id
        if (!in_array('owner_id', $cuCols, true)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN owner_id INTEGER DEFAULT 0");
            // 存量客户默认归到 sales_id（老字段），没有就留 0 由管理员分配
            $pdo->exec("UPDATE customers SET owner_id = COALESCE(sales_id, 0) WHERE owner_id = 0");
        }
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_customers_owner ON customers(owner_id)");

        // 用户首次登录强制改密（批量开号发的是我们生成的初始密码）
        $usCols = array_column($pdo->query("PRAGMA table_info(users)")->fetchAll(), 'name');
        // 20261126：可修改已锁定报价单（老板指定的业务员也能改，不只管理员）。回滚：忽略此列即可
        if (!in_array('can_edit_locked_quote', $usCols, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN can_edit_locked_quote INTEGER DEFAULT 0");
        }
        // 20261203：分公司。供应商 / 商品库共享，客户及其商机、订单等按 customers.branch_id 隔开。见 includes/branch.php
        // 现有数据全部归总部（id=1）。回滚：忽略这几列和 branches 表，并去掉 handler.php 里的 branchGuard()
        $pdo->exec("CREATE TABLE IF NOT EXISTS branches (
            id INTEGER PRIMARY KEY,
            code TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            no_prefix TEXT NOT NULL DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("INSERT OR IGNORE INTO branches (id, code, name, no_prefix) VALUES (1, 'JKT', '雅加达总部', '')");
        $pdo->exec("INSERT OR IGNORE INTO branches (id, code, name, no_prefix) VALUES (2, 'SMG', '三宝垄分公司', 'SM')");
        if (!in_array('branch_id', $usCols, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN branch_id INTEGER NOT NULL DEFAULT 1");
        }
        if (!in_array('is_branch_manager', $usCols, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN is_branch_manager INTEGER NOT NULL DEFAULT 0");
        }
        $custColsB = array_column($pdo->query("PRAGMA table_info(customers)")->fetchAll(), 'name');
        if (!in_array('branch_id', $custColsB, true)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN branch_id INTEGER NOT NULL DEFAULT 1");
        }
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_customers_branch ON customers(branch_id)");
        // 20261127：税票登记。管理员 + 开了 can_tax_invoice 的账号能点「已开票 / 已收票」。
        // 上线那一刻之前已确认到账的老单统一算已处理（cutoff），财务想改还能逐个改。
        // 回滚：忽略此列和 tax_invoices / tax_invoice_logs 两张表即可，不影响别的功能
        if (!in_array('can_tax_invoice', $usCols, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN can_tax_invoice INTEGER DEFAULT 0");
            $pdo->exec("UPDATE users SET can_tax_invoice = 1 WHERE username = 'DONO'");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS tax_invoices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            side TEXT NOT NULL,
            supplier_name TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL,
            amount REAL DEFAULT 0,
            marked_by INTEGER,
            marked_by_name TEXT DEFAULT '',
            marked_at TEXT DEFAULT (datetime('now','localtime')),
            UNIQUE(order_id, side, supplier_name),
            FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS tax_invoice_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            order_no TEXT DEFAULT '',
            side TEXT NOT NULL,
            supplier_name TEXT DEFAULT '',
            action TEXT NOT NULL,
            amount REAL DEFAULT 0,
            user_id INTEGER,
            user_name TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("INSERT OR IGNORE INTO system_settings (key, value, description)
            VALUES ('tax_invoice.cutoff', datetime('now','localtime'), '税票登记上线时间：此前已确认到账的单统一算已处理')");
        if (!in_array('must_change_pwd', $usCols, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN must_change_pwd INTEGER DEFAULT 0");
        }
        if (!in_array('initial_pwd', $usCols, true)) {
            // 与供应商门户同样的处理：只留【系统下发】的那个密码明文，
            // 本人改过之后立刻清空（见 changePassword）
            $pdo->exec("ALTER TABLE users ADD COLUMN initial_pwd TEXT DEFAULT ''");
        }

        // 存量库迁移：inquiries 补 私海/公海/已流失 池字段
        $iqCols = array_column($pdo->query("PRAGMA table_info(inquiries)")->fetchAll(), 'name');
        if (!in_array('pool', $iqCols, true)) {
            $pdo->exec("ALTER TABLE inquiries ADD COLUMN pool TEXT DEFAULT 'private'");
        }
        if (!in_array('owner_id', $iqCols, true)) {
            $pdo->exec("ALTER TABLE inquiries ADD COLUMN owner_id INTEGER DEFAULT 0");
            // 存量数据：负责人默认为创建人
            $pdo->exec("UPDATE inquiries SET owner_id = COALESCE(created_by, 0) WHERE owner_id = 0");
        }
        if (!in_array('lost_reason', $iqCols, true)) {
            $pdo->exec("ALTER TABLE inquiries ADD COLUMN lost_reason TEXT DEFAULT ''");
        }

        // 存量库迁移：inquiries 补 交付流程字段
        $iqCols2 = array_column($pdo->query("PRAGMA table_info(inquiries)")->fetchAll(), 'name');
        foreach (['delivery_receiver' => 'TEXT DEFAULT \'\'', 'delivery_schedule' => 'TEXT DEFAULT \'\'',
                  'delivery_expected_at' => 'TEXT', 'delivery_remark' => 'TEXT DEFAULT \'\''] as $col => $def) {
            if (!in_array($col, $iqCols2, true)) {
                $pdo->exec("ALTER TABLE inquiries ADD COLUMN {$col} {$def}");
            }
        }

        // 存量库迁移：work_plans 补 inquiry_id（关联商机）
        $wpCols = array_column($pdo->query("PRAGMA table_info(work_plans)")->fetchAll(), 'name');
        if (!in_array('inquiry_id', $wpCols, true)) {
            $pdo->exec("ALTER TABLE work_plans ADD COLUMN inquiry_id INTEGER DEFAULT 0");
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL,
            ip TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_la_user_time ON login_attempts(username, created_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_la_ip_time ON login_attempts(ip, created_at)");

        // 报价单修订快照（成交/付款后改单必须留痕，20260824）
        $pdo->exec("CREATE TABLE IF NOT EXISTS quote_revisions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            quote_id INTEGER NOT NULL,
            rev_no INTEGER NOT NULL DEFAULT 1,
            reason TEXT DEFAULT '',
            total_before REAL DEFAULT 0,
            total_after REAL DEFAULT 0,
            items_before TEXT DEFAULT '',
            items_after TEXT DEFAULT '',
            was_paid INTEGER DEFAULT 0,
            order_id INTEGER,
            user_id INTEGER,
            user_name TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (quote_id) REFERENCES customer_quotes(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_qrev_quote ON quote_revisions(quote_id)");

        $pdo->exec("CREATE TABLE IF NOT EXISTS quote_follow_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            quote_id INTEGER NOT NULL,
            user_id INTEGER,
            user_name TEXT DEFAULT '',
            content TEXT NOT NULL,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (quote_id) REFERENCES customer_quotes(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_qfl_qid ON quote_follow_logs(quote_id)");

        $this->migrate();
        $this->seed();
    }

    /** 兼容旧库：给老表加上后续添加的列 + 补齐缺失的客户编号 */
    private function migrate(): void
    {
        $pdo = $this->pdo;

        // 1. customers 加 code / short_name 列（如果不存在）
        $cols = $pdo->query("PRAGMA table_info(customers)")->fetchAll();
        $colNames = array_column($cols, 'name');
        if (!in_array('code', $colNames, true)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN code TEXT DEFAULT ''");
        }
        if (!in_array('short_name', $colNames, true)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN short_name TEXT DEFAULT ''");
        }
        if (!in_array('material_needs', $colNames, true)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN material_needs TEXT DEFAULT ''");
        }
        // 列就位后再建依赖该列的索引（无条件 IF NOT EXISTS，新老库都安全）
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_customers_code ON customers(code) WHERE code != ''");

        // 客户报价单加 tax_included / tax_rate / currency 列（沿用自所选供应商报价）
        $qcols = array_column($pdo->query("PRAGMA table_info(customer_quotes)")->fetchAll(), 'name');
        // 20261209：发票下方可改的三条条款（结算方式 / 交货期 / 交货地），见 handlers/doc_terms.php。回滚：忽略此列
        if (!in_array('doc_terms', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN doc_terms TEXT DEFAULT ''");
        }
        if (!in_array('tax_included', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN tax_included INTEGER NOT NULL DEFAULT 1");
        }
        if (!in_array('tax_rate', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN tax_rate REAL NOT NULL DEFAULT 0.11");
        }
        if (!in_array('currency', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN currency TEXT NOT NULL DEFAULT 'IDR'");
        }
        // 发票字段
        if (!in_array('invoice_no', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_no TEXT DEFAULT ''");
        }
        if (!in_array('invoice_issued_at', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_issued_at TEXT");
        }
        if (!in_array('invoice_due_at', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_due_at TEXT");
        }
        if (!in_array('paid_at', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN paid_at TEXT");
        }
        // 成交状态
        if (!in_array('deal_status', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN deal_status TEXT DEFAULT 'pending'");
        }
        if (!in_array('won_at', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN won_at TEXT");
        }
        if (!in_array('lost_at', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN lost_at TEXT");
        }
        if (!in_array('lost_reason', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN lost_reason TEXT DEFAULT ''");
        }
        // 发票收款账户快照（覆盖系统默认）
        if (!in_array('invoice_bank_name', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_bank_name TEXT DEFAULT ''");
        }
        if (!in_array('invoice_bank_account_no', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_bank_account_no TEXT DEFAULT ''");
        }
        if (!in_array('invoice_bank_account_name', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_bank_account_name TEXT DEFAULT ''");
        }
        if (!in_array('invoice_bank_swift', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_bank_swift TEXT DEFAULT ''");
        }
        if (!in_array('production_cycle', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN production_cycle TEXT DEFAULT ''");
        }

        // 存量库迁移：询价明细补「需求图片」（20260825）
        // 客户发来的 Excel 里常常每行配一张产品图（尤其五金/管件，光看名字规格分不清）。
        // 以前解析只取文字，图片直接丢了；现在存下来，派单时一并给供应商看，减少配错货。
        $iiCols = array_column($pdo->query("PRAGMA table_info(inquiry_items)")->fetchAll(), 'name');
        if (!in_array('image_path', $iiCols, true)) {
            $pdo->exec("ALTER TABLE inquiry_items ADD COLUMN image_path TEXT DEFAULT ''");
        }

        /* 收款方式 + 发票作废（20261001）
         *
         * 收款方式（三种渠道）决定这笔钱走哪条线，开票时必须说清楚：
         *   factory = 客户直接打款给工厂/供应商（我们不过账，发票上不该印我们的收款账户）
         *   private = 对私付款
         *   company = 对公付款
         * 「客户直接打款给工厂」这条最关键：印了我们的账户号，客户可能真打过来，
         * 那就变成我们代收，和当初说好的不一样。
         *
         * invoice_void_at：已开票的单改了货品明细后，旧发票必须作废重开 ——
         * 金额和明细都变了还用原发票号，对不上账，税务上也站不住。
         */
        /* PPh 23 预扣（20261101）
         * 和 PPN 方向相反：PPN 是加在价格上、客户多付；PPh 是客户【从货款里扣下】替我们缴税，
         * 客户实际打过来的钱 = 发票合计 − PPh。按 DPP（不含 PPN 的金额）计。
         * 存比率也存金额：金额是开票当时算定的，以后改税率设置也不该让旧发票的扣款跟着变。
         */
        if (!in_array('invoice_pph_rate', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_pph_rate REAL DEFAULT 0");
        }
        if (!in_array('invoice_pph_amount', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_pph_amount REAL DEFAULT 0");
        }
        if (!in_array('payment_channel', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN payment_channel TEXT DEFAULT ''");
        }
        if (!in_array('invoice_void_at', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_void_at TEXT");
        }
        if (!in_array('invoice_void_reason', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_void_reason TEXT DEFAULT ''");
        }
        // 作废过几次：发票号要能看出是第几版，不然客户手上两张单号一样的发票
        if (!in_array('invoice_rev', $qcols, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_rev INTEGER DEFAULT 0");
        }

        // 存量库迁移：对客报价明细补「单行交期」（20260824）
        // customer_quotes.production_cycle 是整单周期，但一张单里瓷砖现货、门窗要 30 天是常态，
        // 只有整单周期就只能按最长的报，白白吓跑客户。为空时打印页回落到整单周期。
        $cqiCols = array_column($pdo->query("PRAGMA table_info(customer_quote_items)")->fetchAll(), 'name');
        if (!in_array('lead_time', $cqiCols, true)) {
            $pdo->exec("ALTER TABLE customer_quote_items ADD COLUMN lead_time TEXT DEFAULT ''");
        }
        // 开票时选定的收款主体/账户快照（主体信息以后会变，发票要留存开具当时的样子）
        foreach ([
            'invoice_entity_id' => 'INTEGER',
            'invoice_entity_name' => "TEXT DEFAULT ''",
            'invoice_entity_tax_no' => "TEXT DEFAULT ''",
            'invoice_entity_address' => "TEXT DEFAULT ''",
            'invoice_entity_phone' => "TEXT DEFAULT ''",
            'invoice_entity_logo_path' => "TEXT DEFAULT ''",
            'invoice_account_id' => 'INTEGER',
            'invoice_bank_branch' => "TEXT DEFAULT ''",
        ] as $col => $ddl) {
            if (!in_array($col, $qcols, true)) {
                $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN {$col} {$ddl}");
            }
        }

        // payments 加 付款比例 / 收款账户 列（收款环节改造：首款≥50% + 账户跟随系统设置）
        $pcols = array_column($pdo->query("PRAGMA table_info(payments)")->fetchAll(), 'name');
        if (!in_array('payment_ratio', $pcols, true)) {
            $pdo->exec("ALTER TABLE payments ADD COLUMN payment_ratio TEXT DEFAULT ''");
        }
        if (!in_array('account_id', $pcols, true)) {
            $pdo->exec("ALTER TABLE payments ADD COLUMN account_id INTEGER");
        }
        // 财务确认到账：销售录的收款先是 pending，财务核对银行流水后才 confirmed。
        // 存量记录一律按 confirmed 处理（见下方 UPDATE），不能让历史收款一夜之间变成待确认。
        if (!in_array('status', $pcols, true)) {
            $pdo->exec("ALTER TABLE payments ADD COLUMN status TEXT DEFAULT 'pending'");
            $pdo->exec("UPDATE payments SET status = 'confirmed' WHERE status IS NULL OR status = 'pending'");
        }
        if (!in_array('confirmed_at', $pcols, true)) {
            $pdo->exec("ALTER TABLE payments ADD COLUMN confirmed_at TEXT");
        }
        if (!in_array('confirmed_by', $pcols, true)) {
            $pdo->exec("ALTER TABLE payments ADD COLUMN confirmed_by INTEGER");
        }
        if (!in_array('confirm_remark', $pcols, true)) {
            $pdo->exec("ALTER TABLE payments ADD COLUMN confirm_remark TEXT DEFAULT ''");
        }

        // 客户税号（印尼 NPWP）——发票买方抬头要用，原先只有 company 一个字段
        $custCols = array_column($pdo->query("PRAGMA table_info(customers)")->fetchAll(), 'name');
        if (!in_array('tax_no', $custCols, true)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN tax_no TEXT DEFAULT ''");
        }
        // 20261201：送货单 SURAT JALAN。税卡地址给送货单的「送货地址」下拉用。
        // 回滚：忽略 tax_address 列和 delivery_notes 表即可
        if (!in_array('tax_address', $custCols, true)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN tax_address TEXT DEFAULT ''");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS delivery_notes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            customer_id INTEGER,
            no TEXT NOT NULL UNIQUE,
            customer_name TEXT DEFAULT '',
            address TEXT DEFAULT '',
            receiver_name TEXT DEFAULT '',
            receiver_phone TEXT DEFAULT '',
            note TEXT DEFAULT '',
            date TEXT NOT NULL,
            items TEXT NOT NULL DEFAULT '[]',
            status TEXT NOT NULL DEFAULT 'active',
            created_by INTEGER,
            created_by_name TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_by INTEGER,
            updated_at TEXT
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_delivery_notes_order ON delivery_notes(order_id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_delivery_notes_customer ON delivery_notes(customer_id)");

        // 发票：开票金额（可按收款比例部分开票）+ 买方抬头快照
        // 卖方主体早就快照了（invoice_entity_*），买方一直现读 customers，客户改名历史发票会跟着漂
        foreach ([
            'invoice_amount' => 'REAL',
            'invoice_customer_name' => "TEXT DEFAULT ''",
            'invoice_customer_tax_no' => "TEXT DEFAULT ''",
            'invoice_customer_address' => "TEXT DEFAULT ''",
            'invoice_customer_phone' => "TEXT DEFAULT ''",
        ] as $col => $ddl) {
            if (!in_array($col, $qcols, true)) {
                $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN {$col} {$ddl}");
            }
        }

        // ===== 收款主体 / 收款账户（开发票时选定，快照进发票）=====
        $pdo->exec("CREATE TABLE IF NOT EXISTS payment_entities (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            tax_no TEXT DEFAULT '',
            address TEXT DEFAULT '',
            phone TEXT DEFAULT '',
            logo_path TEXT DEFAULT '',
            seal_path TEXT DEFAULT '',
            status TEXT NOT NULL DEFAULT 'active',
            sort_weight INTEGER DEFAULT 0,
            remark TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS payment_accounts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            entity_id INTEGER NOT NULL,
            type TEXT NOT NULL DEFAULT 'idr_public',
            bank_name TEXT DEFAULT '',
            account_name TEXT DEFAULT '',
            account_number TEXT DEFAULT '',
            branch TEXT DEFAULT '',
            swift TEXT DEFAULT '',
            currency TEXT NOT NULL DEFAULT 'IDR',
            qr_path TEXT DEFAULT '',
            is_default INTEGER DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'active',
            remark TEXT DEFAULT '',
            sort_weight INTEGER DEFAULT 0,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (entity_id) REFERENCES payment_entities(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_payment_accounts_entity ON payment_accounts(entity_id)");

        // orders 加 completed_at / completion_voucher_path
        $ocols = array_column($pdo->query("PRAGMA table_info(orders)")->fetchAll(), 'name');
        if ($ocols) {
            if (!in_array('completed_at', $ocols, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN completed_at TEXT");
            }
            if (!in_array('completion_voucher_path', $ocols, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN completion_voucher_path TEXT DEFAULT ''");
            }
            if (!in_array('completion_remark', $ocols, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN completion_remark TEXT DEFAULT ''");
            }
            // 厂商返点跟踪相关字段
            // 无合同成交（20260825）
            // 老板的真实流程：很多客户报完价直接打款，根本不签合同 ——
            // 只要收到付款凭证就算成交、流程走完。系统原来硬性要求「先签合同」，
            // 这类单永远卡在「待签合同」，界面上全是走不完的待办。
            // '' = 标准流程（合同→收款→发票→返佣→完成），'simple' = 无合同，凭付款凭证成交
            if (!in_array('flow_mode', $ocols, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN flow_mode TEXT DEFAULT ''");
            }
            if (!in_array('contract_no', $ocols, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN contract_no TEXT DEFAULT ''");
            }
            if (!in_array('cost_amount', $ocols, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN cost_amount REAL DEFAULT 0");
            }
            if (!in_array('total_ex_tax', $ocols, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN total_ex_tax REAL DEFAULT 0");
            }
            if (!in_array('is_delivered', $ocols, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN is_delivered INTEGER DEFAULT 0");
            }
            if (!in_array('delivered_at', $ocols, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN delivered_at TEXT");
            }
            if (!in_array('is_invoiced', $ocols, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN is_invoiced INTEGER DEFAULT 0");
            }
            if (!in_array('supplier_name', $ocols, true)) {
                $pdo->exec("ALTER TABLE orders ADD COLUMN supplier_name TEXT DEFAULT ''");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_supplier ON orders(supplier_name)");
            }
            // 确认到账才算成交（20261112）：开单 ≠ 成交，跟单手动确认客户已付款后才计入成交 / 营收。
            // deal_confirmed_at 为空 = 待付款（未成交）。deal_last_* 只为列表上显示「最近一次谁、什么时候操作的」。
            // 只加列不回填：历史单的处理交给 scripts/data-fixes/migrate_deal_confirm.php（先 dry-run 再执行）
            foreach ([
                'deal_confirmed_at' => 'TEXT',
                'deal_confirmed_by' => 'INTEGER',
                'deal_last_action' => "TEXT DEFAULT ''",
                'deal_last_action_at' => 'TEXT',
                'deal_last_action_by' => 'INTEGER',
            ] as $col => $ddl) {
                if (!in_array($col, $ocols, true)) {
                    $pdo->exec("ALTER TABLE orders ADD COLUMN {$col} {$ddl}");
                }
            }
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_deal_confirmed ON orders(deal_confirmed_at)");
            // 钱是怎么付的 + 对公转账到哪一步（20261224）。只加列不回填：上线前确认的老单 deal_pay_via 为空 = 没记。
            // 含义见 handlers/deal_confirm.php「钱是怎么付的」一节
            foreach ([
                'deal_pay_via' => "TEXT DEFAULT ''",
                'corp_state' => "TEXT DEFAULT ''",
                'corp_note' => "TEXT DEFAULT ''",
                'corp_at' => 'TEXT',
                'corp_by' => 'INTEGER',
            ] as $col => $ddl) {
                if (!in_array($col, $ocols, true)) $pdo->exec("ALTER TABLE orders ADD COLUMN {$col} {$ddl}");
            }
            // 客户直付工厂的单：我方利润 = 工厂返给我们的差价（20261112）。
            // factory_rebate_amount 为空 = 按「报价货品总额 − 工厂成本」自动算；填了就以填的为准。
            // 工厂把差价打给我们后确认到账，才计入返佣收入
            foreach ([
                'factory_rebate_amount' => 'REAL',
                'factory_rebate_confirmed_at' => 'TEXT',
                'factory_rebate_confirmed_by' => 'INTEGER',
                'factory_rebate_remark' => "TEXT DEFAULT ''",
            ] as $col => $ddl) {
                if (!in_array($col, $ocols, true)) {
                    $pdo->exec("ALTER TABLE orders ADD COLUMN {$col} {$ddl}");
                }
            }
        }
        // 运费方式 + 付款方式（20261112）
        // 运费：collect 到付 / in_price 加进单价（按金额权重分摊）/ absorb 我方承担。算法见 includes/freight.php
        // 付款方式：company 对公 / private_idr 对私-印尼盾 / private_cny 对私-人民币 / factory 客户直付工厂
        // 商机上存默认值，生成报价单时带过去；报价单上存实际生效的值
        $iqcols = array_column($pdo->query("PRAGMA table_info(inquiries)")->fetchAll(), 'name');
        foreach ([
            'freight_mode' => "TEXT DEFAULT 'collect'",
            'freight_amount' => 'REAL DEFAULT 0',
            'payment_channel' => "TEXT DEFAULT ''",
            'payment_account_id' => 'INTEGER',
            // 1 = 按含税价报的单（20261230）：填的、印的都是含税数，入库仍是不含税。见 includes/price_basis.php
            'price_incl_tax' => 'INTEGER NOT NULL DEFAULT 0',
        ] as $col => $ddl) {
            if (!in_array($col, $iqcols, true)) $pdo->exec("ALTER TABLE inquiries ADD COLUMN {$col} {$ddl}");
        }
        $qcols2 = array_column($pdo->query("PRAGMA table_info(customer_quotes)")->fetchAll(), 'name');
        foreach ([
            'freight_mode' => "TEXT DEFAULT 'collect'",
            'freight_amount' => 'REAL DEFAULT 0',
            'payment_account_id' => 'INTEGER',
            // 运费分摊算法版本（20261216）：存量单子都是 1（尾差进小计），重算时由 quoteApplyFreight 升到现行版。见 includes/freight.php
            'freight_algo' => 'INTEGER DEFAULT 1',
            // 1 = 按含税价报的单（20261230），见 includes/price_basis.php。老单子都是 0，一个数都不变
            'price_incl_tax' => 'INTEGER NOT NULL DEFAULT 0',
        ] as $col => $ddl) {
            if (!in_array($col, $qcols2, true)) $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN {$col} {$ddl}");
        }
        // 明细：sell_price 保留原始单价不动；分摊运费、含运费单价、小计（含尾差）另存
        $qicols = array_column($pdo->query("PRAGMA table_info(customer_quote_items)")->fetchAll(), 'name');
        $newItemCols = !in_array('price_with_freight', $qicols, true);
        foreach ([
            'freight_alloc' => 'REAL DEFAULT 0',
            'price_with_freight' => 'REAL',
            'line_total' => 'REAL',
            'freight_tail' => 'REAL DEFAULT 0',
        ] as $col => $ddl) {
            if (!in_array($col, $qicols, true)) $pdo->exec("ALTER TABLE customer_quote_items ADD COLUMN {$col} {$ddl}");
        }
        if ($newItemCols) {
            // 存量明细没有运费：含运费单价 = 原单价，小计 = 数量 × 单价，总价不变
            $pdo->exec("UPDATE customer_quote_items SET price_with_freight = sell_price, line_total = qty * sell_price
                WHERE price_with_freight IS NULL");
        }
        // 老的「对私」拆成印尼盾私户 / 人民币私户：按单子币种归。回滚：两者改回 'private' 即可
        $pdo->exec("UPDATE customer_quotes SET payment_channel = CASE WHEN UPPER(currency) = 'CNY' THEN 'private_cny' ELSE 'private_idr' END
            WHERE payment_channel = 'private'");

        // 系统设置里那组旧的单个银行账户（bank_*）并进收款账户列表（20261112）。
        // 列表里已经有同账号的就不重复建；没有收款主体时跳过（账户必须挂在主体下）。
        // 旧设置项不删，开票兜底还会读它；回滚：删掉 remark='从系统设置迁移' 的那条账户
        $legacyNo = trim((string) ($pdo->query("SELECT value FROM system_settings WHERE key = 'bank_account_no'")->fetchColumn() ?: ''));
        if ($legacyNo !== '') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM payment_accounts WHERE REPLACE(account_number, ' ', '') = ?");
            $st->execute([str_replace(' ', '', $legacyNo)]);
            $entityId = (int) $pdo->query("SELECT id FROM payment_entities ORDER BY (status = 'active') DESC, id ASC LIMIT 1")->fetchColumn();
            if ((int) $st->fetchColumn() === 0 && $entityId > 0) {
                $get = fn ($k) => (string) ($pdo->query("SELECT value FROM system_settings WHERE key = '{$k}'")->fetchColumn() ?: '');
                $pdo->prepare("INSERT INTO payment_accounts (entity_id, type, bank_name, account_name, account_number, swift, currency, status, remark)
                    VALUES (?, 'idr_public', ?, ?, ?, ?, 'IDR', 'active', '从系统设置迁移')")
                    ->execute([$entityId, $get('bank_name'), $get('bank_account_name'), $legacyNo, $get('bank_swift')]);
            }
        }

        // 报价单锁定 + 追加物料（20261112）：发送客户 / 已开单后锁定，只能「追加」新行，
        // 追加的行先是 pending，报价单进「待审批」，管理员通过后才生效、驳回则撤掉这批
        $qicols3 = array_column($pdo->query("PRAGMA table_info(customer_quote_items)")->fetchAll(), 'name');
        if (!in_array('append_batch', $qicols3, true)) $pdo->exec("ALTER TABLE customer_quote_items ADD COLUMN append_batch INTEGER DEFAULT 0");
        if (!in_array('append_status', $qicols3, true)) $pdo->exec("ALTER TABLE customer_quote_items ADD COLUMN append_status TEXT DEFAULT ''");
        $qcols3 = array_column($pdo->query("PRAGMA table_info(customer_quotes)")->fetchAll(), 'name');
        if (!in_array('review_from_status', $qcols3, true)) $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN review_from_status TEXT DEFAULT ''");
        $pdo->exec("CREATE TABLE IF NOT EXISTS quote_append_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            quote_id INTEGER NOT NULL,
            batch INTEGER NOT NULL DEFAULT 0,
            action TEXT NOT NULL,
            items TEXT DEFAULT '',
            item_count INTEGER DEFAULT 0,
            total_before REAL DEFAULT 0,
            total_after REAL DEFAULT 0,
            user_id INTEGER,
            user_name TEXT DEFAULT '',
            remark TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_qappend_quote ON quote_append_logs(quote_id)");
        // 部分开票必须明确确认过（20261113 事故后加）：invoice_partial=1 才允许开票金额 < 报价总额。
        // 存量：上线时金额小于总额的有效发票都是当时有意开的定金票（已逐张核对），标记为已确认
        // 发票语言（20261113）：开票时选 中文 / English / Bahasa，打开发票默认用它
        if (!in_array('invoice_lang', $qcols3, true)) $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_lang TEXT DEFAULT ''");
        if (!in_array('invoice_partial', $qcols3, true)) {
            $pdo->exec("ALTER TABLE customer_quotes ADD COLUMN invoice_partial INTEGER DEFAULT 0");
            $pdo->exec("UPDATE customer_quotes SET invoice_partial = 1
                WHERE invoice_no != '' AND invoice_amount IS NOT NULL AND invoice_amount < total - 0.5");
        }
        // 修改日志只许新增
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_qappend_no_update BEFORE UPDATE ON quote_append_logs
            BEGIN SELECT RAISE(ABORT, '报价单修改日志不能修改'); END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_qappend_no_delete BEFORE DELETE ON quote_append_logs
            BEGIN SELECT RAISE(ABORT, '报价单修改日志不能删除'); END");

        // 品名翻译（20261113）：发票 / 报价单选印尼语、英文时，品名和规格用行业叫法，不是直译。
        // 术语表 term_glossary：中文 → 印尼语 / 英文（内置一批 + 人工确认过的自动加入）；
        // 报价明细上存每行译名，status：glossary=术语表直接命中 / ai=AI 翻译待确认 / confirmed=人工确认过
        $pdo->exec("CREATE TABLE IF NOT EXISTS term_glossary (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            zh TEXT NOT NULL UNIQUE,
            id_text TEXT DEFAULT '',
            en_text TEXT DEFAULT '',
            note TEXT DEFAULT '',
            source TEXT DEFAULT 'manual',
            updated_by INTEGER,
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $qicols4 = array_column($pdo->query("PRAGMA table_info(customer_quote_items)")->fetchAll(), 'name');
        foreach (['name_id' => "TEXT DEFAULT ''", 'spec_id' => "TEXT DEFAULT ''", 'trans_id_status' => "TEXT DEFAULT ''",
                  'name_en' => "TEXT DEFAULT ''", 'spec_en' => "TEXT DEFAULT ''", 'trans_en_status' => "TEXT DEFAULT ''",
                  // 品牌 / 型号也要翻（中国品牌用官方国际名称，型号里的中文要翻），20261113 补
                  'brand_id' => "TEXT DEFAULT ''", 'model_id' => "TEXT DEFAULT ''",
                  'brand_en' => "TEXT DEFAULT ''", 'model_en' => "TEXT DEFAULT ''"] as $col => $ddl) {
            if (!in_array($col, $qicols4, true)) $pdo->exec("ALTER TABLE customer_quote_items ADD COLUMN {$col} {$ddl}");
        }
        // 内置术语按版本补：新版本只补「表里还没有的词」，不覆盖人工改过的
        $seedVer = (int) ($pdo->query("SELECT value FROM system_settings WHERE key = 'glossary.seed_version'")->fetchColumn() ?: 0);
        if ($seedVer < 4) {
            require_once __DIR__ . '/glossary_seed.php';
            $ins = $pdo->prepare("INSERT OR IGNORE INTO term_glossary (zh, id_text, en_text, note, source) VALUES (?, ?, ?, ?, 'system')");
            foreach (glossarySeed() as $g) $ins->execute([$g[0], $g[1], $g[2], $g[3] ?? '']);
            $pdo->exec("INSERT OR REPLACE INTO system_settings (key, value, description) VALUES ('glossary.seed_version', '4', '内置建材术语表版本')");
        }

        // 服务费板块（20261118）：服务费不是建材收入，单独存，天然不进工作台的任何统计
        // （成交 / 营收 / 未收 / 排名 / 直播大屏 / 应收都只查 orders、customer_quotes，碰不到这两张表）。
        // 明细表的列名故意和 customer_quote_items 对齐，发票打印页、物品翻译可以直接复用
        $pdo->exec("CREATE TABLE IF NOT EXISTS service_invoices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            no TEXT NOT NULL UNIQUE,
            customer_id INTEGER,
            title TEXT DEFAULT '',
            currency TEXT NOT NULL DEFAULT 'IDR',
            tax_rate REAL NOT NULL DEFAULT 0,
            total REAL NOT NULL DEFAULT 0,
            pph_rate REAL DEFAULT 0,
            pph_amount REAL DEFAULT 0,
            payment_channel TEXT DEFAULT '',
            lang TEXT DEFAULT 'cn',
            status TEXT NOT NULL DEFAULT 'issued',
            issued_at TEXT,
            due_at TEXT,
            paid_at TEXT,
            paid_by INTEGER,
            void_at TEXT,
            void_reason TEXT DEFAULT '',
            remark TEXT DEFAULT '',
            customer_name TEXT DEFAULT '',
            customer_tax_no TEXT DEFAULT '',
            customer_address TEXT DEFAULT '',
            customer_phone TEXT DEFAULT '',
            entity_id INTEGER, entity_name TEXT DEFAULT '', entity_tax_no TEXT DEFAULT '',
            entity_address TEXT DEFAULT '', entity_phone TEXT DEFAULT '', entity_logo_path TEXT DEFAULT '',
            account_id INTEGER, bank_name TEXT DEFAULT '', bank_account_no TEXT DEFAULT '',
            bank_account_name TEXT DEFAULT '', bank_swift TEXT DEFAULT '', bank_branch TEXT DEFAULT '',
            legacy_source TEXT DEFAULT '',
            legacy_json TEXT DEFAULT '',
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_service_invoices_customer ON service_invoices(customer_id)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS service_invoice_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            invoice_id INTEGER NOT NULL,
            product_name TEXT NOT NULL,
            spec TEXT DEFAULT '',
            unit TEXT DEFAULT '项',
            qty REAL DEFAULT 1,
            sell_price REAL DEFAULT 0,
            show_brand INTEGER DEFAULT 0, brand_display TEXT DEFAULT '', model_display TEXT DEFAULT '',
            name_id TEXT DEFAULT '', spec_id TEXT DEFAULT '', brand_id TEXT DEFAULT '', model_id TEXT DEFAULT '', trans_id_status TEXT DEFAULT '',
            name_en TEXT DEFAULT '', spec_en TEXT DEFAULT '', brand_en TEXT DEFAULT '', model_en TEXT DEFAULT '', trans_en_status TEXT DEFAULT '',
            FOREIGN KEY (invoice_id) REFERENCES service_invoices(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_service_items_invoice ON service_invoice_items(invoice_id)");

        // 成交操作日志：每次「确认到账 / 撤销成交 / 系统迁移」一条。
        // 只许新增 —— 用触发器在库层面拒绝 UPDATE / DELETE，不靠代码自觉
        $pdo->exec("CREATE TABLE IF NOT EXISTS deal_confirm_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            inquiry_id INTEGER,
            order_id INTEGER NOT NULL,
            action TEXT NOT NULL,
            user_id INTEGER,
            user_name TEXT DEFAULT '',
            reason TEXT DEFAULT '',
            amount REAL DEFAULT 0,
            currency TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_deal_logs_inquiry ON deal_confirm_logs(inquiry_id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_deal_logs_order ON deal_confirm_logs(order_id)");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_deal_logs_no_update BEFORE UPDATE ON deal_confirm_logs
            BEGIN SELECT RAISE(ABORT, '成交操作记录不能修改'); END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_deal_logs_no_delete BEFORE DELETE ON deal_confirm_logs
            BEGIN SELECT RAISE(ABORT, '成交操作记录不能删除'); END");
        // 返点 / 佣金扩展字段
        $cmcols = array_column($pdo->query("PRAGMA table_info(commissions)")->fetchAll(), 'name');
        if ($cmcols) {
            if (!in_array('gross_amount', $cmcols, true)) {
                $pdo->exec("ALTER TABLE commissions ADD COLUMN gross_amount REAL DEFAULT 0");
            }
            if (!in_array('pph_deduction', $cmcols, true)) {
                $pdo->exec("ALTER TABLE commissions ADD COLUMN pph_deduction REAL DEFAULT 0");
            }
            if (!in_array('net_amount', $cmcols, true)) {
                $pdo->exec("ALTER TABLE commissions ADD COLUMN net_amount REAL DEFAULT 0");
            }
            if (!in_array('commission_pct', $cmcols, true)) {
                $pdo->exec("ALTER TABLE commissions ADD COLUMN commission_pct REAL DEFAULT 0");
            }
        }
        // contracts 加 clauses_json
        $ccols = array_column($pdo->query("PRAGMA table_info(contracts)")->fetchAll(), 'name');
        if ($ccols && !in_array('clauses_json', $ccols, true)) {
            $pdo->exec("ALTER TABLE contracts ADD COLUMN clauses_json TEXT DEFAULT ''");
        }

        // 供应商报价单加同样三列（继承自询价单设置；保留以便审计）
        $sqcols = array_column($pdo->query("PRAGMA table_info(supplier_quotes)")->fetchAll(), 'name');
        if (!in_array('tax_included', $sqcols, true)) {
            $pdo->exec("ALTER TABLE supplier_quotes ADD COLUMN tax_included INTEGER NOT NULL DEFAULT 1");
        }
        if (!in_array('tax_rate', $sqcols, true)) {
            $pdo->exec("ALTER TABLE supplier_quotes ADD COLUMN tax_rate REAL NOT NULL DEFAULT 0.11");
        }
        if (!in_array('currency', $sqcols, true)) {
            $pdo->exec("ALTER TABLE supplier_quotes ADD COLUMN currency TEXT NOT NULL DEFAULT 'IDR'");
        }

        // 询价单：销售派单前设置货币/含税/税率，所有下游沿用
        $icols = array_column($pdo->query("PRAGMA table_info(inquiries)")->fetchAll(), 'name');
        if (!in_array('tax_included', $icols, true)) {
            $pdo->exec("ALTER TABLE inquiries ADD COLUMN tax_included INTEGER NOT NULL DEFAULT 1");
        }
        if (!in_array('tax_rate', $icols, true)) {
            $pdo->exec("ALTER TABLE inquiries ADD COLUMN tax_rate REAL NOT NULL DEFAULT 0.11");
        }
        if (!in_array('currency', $icols, true)) {
            $pdo->exec("ALTER TABLE inquiries ADD COLUMN currency TEXT NOT NULL DEFAULT 'IDR'");
        }

        // 电子货架：products / product_price_logs 表 + suppliers 门户账户列
        $pdo->exec("CREATE TABLE IF NOT EXISTS products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            supplier_id INTEGER NOT NULL,
            category TEXT DEFAULT '',
            name TEXT NOT NULL,
            spec TEXT DEFAULT '',
            brand TEXT DEFAULT '',
            model TEXT DEFAULT '',
            unit TEXT DEFAULT '件',
            moq REAL DEFAULT 0,
            base_price REAL NOT NULL DEFAULT 0,
            currency TEXT NOT NULL DEFAULT 'IDR',
            stock_status TEXT NOT NULL DEFAULT 'in_stock',
            lead_time TEXT DEFAULT '',
            freight_note TEXT DEFAULT '',
            images TEXT DEFAULT '[]',
            description TEXT DEFAULT '',
            -- 产品通用信息（参考京东工采工业品字段 + 建材行业：SNI 认证、包装规格）
            material TEXT DEFAULT '',
            origin TEXT DEFAULT '',
            package_spec TEXT DEFAULT '',
            weight TEXT DEFAULT '',
            certification TEXT DEFAULT '',
            warranty TEXT DEFAULT '',
            status TEXT NOT NULL DEFAULT 'pending',
            reject_reason TEXT DEFAULT '',
            markup_pct_override REAL,
            sort_weight INTEGER DEFAULT 0,
            price_updated_at TEXT,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_products_supplier ON products(supplier_id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_products_status ON products(status, category)");

        $pdo->exec("CREATE TABLE IF NOT EXISTS product_price_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            product_id INTEGER NOT NULL,
            supplier_id INTEGER NOT NULL,
            old_price REAL DEFAULT 0,
            new_price REAL DEFAULT 0,
            change_pct REAL DEFAULT 0,
            changed_by TEXT DEFAULT '',
            flagged INTEGER DEFAULT 0,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pplogs_product ON product_price_logs(product_id)");

        $scols = array_column($pdo->query("PRAGMA table_info(suppliers)")->fetchAll(), 'name');
        if (!in_array('username', $scols, true)) {
            $pdo->exec("ALTER TABLE suppliers ADD COLUMN username TEXT DEFAULT ''");
        }
        if (!in_array('password_hash', $scols, true)) {
            $pdo->exec("ALTER TABLE suppliers ADD COLUMN password_hash TEXT DEFAULT ''");
        }
        if (!in_array('portal_enabled', $scols, true)) {
            $pdo->exec("ALTER TABLE suppliers ADD COLUMN portal_enabled INTEGER DEFAULT 0");
        }
        if (!in_array('is_verified', $scols, true)) {
            $pdo->exec("ALTER TABLE suppliers ADD COLUMN is_verified INTEGER DEFAULT 0");
        }
        if (!in_array('last_login_at', $scols, true)) {
            $pdo->exec("ALTER TABLE suppliers ADD COLUMN last_login_at TEXT");
        }
        // 批量生成门户账号后，首次登录必须改密（20260824）。
        // 初始密码是我们生成、经微信/WA 发出去的，路上可能被别人看到，
        // 供应商改过一次之前不能算「只有他知道」
        if (!in_array('must_change_pwd', $scols, true)) {
            $pdo->exec("ALTER TABLE suppliers ADD COLUMN must_change_pwd INTEGER DEFAULT 0");
        }

        // 系统下发的初始密码明文（20260824）
        // 老板要能随时告诉忘密码的供应商，而 bcrypt 不可逆，只能另存一份。
        // 【只存我们生成/管理员设定的那个密码】——供应商自己改过之后立刻清空，
        // 因为那时候存的就是他本人选的密码，而人普遍到处复用同一个密码，
        // 我们这边泄一次等于泄了人家的银行和邮箱。那个风险不该由本系统承担。
        // 供应商改过密码后老板要帮他，走「重置密码」重新下发，不是去读他的密码。
        if (!in_array('initial_pwd', $scols, true)) {
            $pdo->exec("ALTER TABLE suppliers ADD COLUMN initial_pwd TEXT DEFAULT ''");
        }
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_suppliers_username ON suppliers(username) WHERE username != ''");

        // 品类两级化（MRO 式大类/子类）
        $pdo->exec("CREATE TABLE IF NOT EXISTS categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            parent_id INTEGER,
            name TEXT NOT NULL,
            sort_weight INTEGER DEFAULT 0,
            is_active INTEGER DEFAULT 1,
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_categories_name ON categories(name)");
        // 一次性种子：表为空时，把 shelf.categories 配置 + 存量商品/供应商品类导入为大类
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM categories")->fetchColumn();
        if ($cnt === 0) {
            $names = [];
            $st = $pdo->prepare("SELECT value FROM system_settings WHERE key = ?");
            $st->execute(['shelf.categories']);
            foreach (preg_split('/\r?\n/', (string) $st->fetchColumn()) as $line) {
                $line = trim($line);
                if ($line !== '') $names[] = $line;
            }
            foreach ($pdo->query("SELECT DISTINCT category FROM products WHERE category != ''")->fetchAll(PDO::FETCH_COLUMN) as $c) {
                $names[] = trim((string) $c);
            }
            foreach ($pdo->query("SELECT DISTINCT category FROM suppliers WHERE category != ''")->fetchAll(PDO::FETCH_COLUMN) as $c) {
                foreach (preg_split('/[,，、\/]/u', (string) $c) as $part) {
                    $part = trim($part);
                    if ($part !== '') $names[] = $part;
                }
            }
            $names = array_values(array_unique($names));
            $ins = $pdo->prepare("INSERT OR IGNORE INTO categories (parent_id, name, sort_weight) VALUES (NULL, ?, ?)");
            $w = count($names);
            foreach ($names as $n) {
                $ins->execute([$n, $w--]);
            }
        }

        // 已内置的二维码图：设置项为空且文件存在时，自动指向它们（不覆盖用户已配置的）
        $qrDefaults = [
            'shelf.qr_douyin' => 'brand/douyin.png',
            'shelf.qr_channels' => 'brand/channels.png',
            'shelf.qr_wecom' => 'brand/wecom.png',
        ];
        $stQrUp = $pdo->prepare("INSERT INTO system_settings (key, value, description)
            VALUES (?, ?, '')
            ON CONFLICT(key) DO UPDATE SET value = excluded.value WHERE system_settings.value = ''");
        foreach ($qrDefaults as $qk => $qrel) {
            if (file_exists(__DIR__ . '/../storage/' . $qrel)) {
                $stQrUp->execute([$qk, $qrel]);
            }
        }

        /* ===== 进线客户跟进（20261001）=====
         *
         * 和 customers 分开建表，不是重复造轮子：
         * customers 是「已经建立关系、要开商机下单」的客户档案；
         * leads 是「平台进线、还在判断值不值得跟」的线索，绝大多数走不到建档那一步。
         * 混在一张表里，客户管理会被几百条无效咨询淹掉。
         * 线索谈成了再转成 customers（converted_customer_id 留痕）。
         */
        $pdo->exec("CREATE TABLE IF NOT EXISTS leads (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            lead_date TEXT DEFAULT (date('now','localtime')),
            name TEXT NOT NULL,
            contact TEXT DEFAULT '',
            source TEXT DEFAULT '',
            level TEXT DEFAULT 'normal',
            demand TEXT DEFAULT '',
            demand_list TEXT DEFAULT '',
            owner_id INTEGER DEFAULT 0,
            status TEXT DEFAULT 'new',
            next_follow_at TEXT DEFAULT '',
            remark TEXT DEFAULT '',
            converted_customer_id INTEGER DEFAULT 0,
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_leads_owner ON leads(owner_id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_leads_status ON leads(status)");

        // 九步流程的完成留痕。一步一行而不是 step1_at..step9_at 九个列：
        // 以后流程要加一步、要记谁点的，不用改表结构
        $pdo->exec("CREATE TABLE IF NOT EXISTS lead_steps (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            lead_id INTEGER NOT NULL,
            step_no INTEGER NOT NULL,
            done_at TEXT DEFAULT (datetime('now','localtime')),
            done_by INTEGER,
            UNIQUE(lead_id, step_no),
            FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE
        )");

        // 跟进记录：只新增不覆盖，客户说过什么、价格谈到哪一步，全靠这张表
        $pdo->exec("CREATE TABLE IF NOT EXISTS lead_follows (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            lead_id INTEGER NOT NULL,
            content TEXT NOT NULL,
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_lead_follows_lead ON lead_follows(lead_id)");

        /* 需求状态 / 线索类型 / 转介绍（20261001 追加）
         *
         * 关键在 demand_status：有一类客户自己不采购，但手上有资源能转介绍。
         * 这种人被系统天天标成「待报价、已超时」，提醒就失去意义了 ——
         * 真正该催的单会被这些噪音淹掉，久而久之所有红色提醒都没人看。
         * 所以「暂无需求」直接不进报价流程、不产生待办。
         */
        $ldCols = array_column($pdo->query("PRAGMA table_info(leads)")->fetchAll(), 'name');
        // has = 有明确需求（走完整九步）、pending = 需求待确认（走流程，自然停在「了解需求」）、none = 暂无需求（不产生待办）
        if (!in_array('demand_status', $ldCols, true)) {
            $pdo->exec("ALTER TABLE leads ADD COLUMN demand_status TEXT DEFAULT 'has'");
            // 存量线索一律按「有明确需求」处理，行为和加字段前完全一致
            $pdo->exec("UPDATE leads SET demand_status = 'has' WHERE demand_status IS NULL OR demand_status = ''");
        }
        if (!in_array('no_demand_reason', $ldCols, true)) {
            $pdo->exec("ALTER TABLE leads ADD COLUMN no_demand_reason TEXT DEFAULT ''");
        }
        if (!in_array('lead_type', $ldCols, true)) {
            $pdo->exec("ALTER TABLE leads ADD COLUMN lead_type TEXT DEFAULT ''");
        }
        // 介绍人：指向另一条 leads 记录。袁心一 → 转介绍 → XX公司，
        // 以后能查某个资源客户一共带来了几单
        if (!in_array('referrer_lead_id', $ldCols, true)) {
            $pdo->exec("ALTER TABLE leads ADD COLUMN referrer_lead_id INTEGER DEFAULT 0");
        }
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_leads_referrer ON leads(referrer_lead_id)");

        /* 进线表格（20261218）：进线跟进页改成和团队一直在用的那张共享表格同一个格式。
         * sheet = 在哪个标签页（小李客户 / 小王客户…）；src_channel = 进线来源；handler = 对接人；
         * status_notes = 状态1、状态2…（JSON 数组，一格一条）；row_mark = 整行标灰 / 标红。
         * 进线平台沿用 source，需求标签沿用 lead_type，需求描述沿用 demand。
         * 九步流程的表和数据都不删，只是页面不再用（见 handlers/lead.php 文件头）。 */
        foreach (['sheet', 'src_channel', 'handler', 'status_notes', 'row_mark'] as $col) {
            if (!in_array($col, $ldCols, true)) $pdo->exec("ALTER TABLE leads ADD COLUMN {$col} TEXT DEFAULT ''");
        }
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_leads_sheet ON leads(sheet)");

        // 首页横幅幻灯片
        $pdo->exec("CREATE TABLE IF NOT EXISTS banners (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            image_path TEXT DEFAULT '',
            link_url TEXT DEFAULT '',
            sort_weight INTEGER DEFAULT 0,
            is_active INTEGER DEFAULT 1,
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");

        // 演示数据标记（后台一键生成/清除）
        if (!in_array('is_demo', $scols, true)) {
            $pdo->exec("ALTER TABLE suppliers ADD COLUMN is_demo INTEGER DEFAULT 0");
        }

        // 合作状态（20260825）：库里要能装「还没合作、只是存着备用」的供应商。
        // 和 is_active（启用/停用）是两回事 —— 未合作的供应商是启用的，
        // 只是还没下过单，需要能单独筛出来。
        // 'active' = 已合作，'prospect' = 未合作（潜在）
        if (!in_array('coop_status', $scols, true)) {
            $pdo->exec("ALTER TABLE suppliers ADD COLUMN coop_status TEXT DEFAULT 'active'");
            // 存量的一律算已合作 —— 老板说现在库里的都是已合作的
            $pdo->exec("UPDATE suppliers SET coop_status = 'active' WHERE coop_status IS NULL OR coop_status = ''");
        }
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_suppliers_coop ON suppliers(coop_status)");

        // 微信号（20260825）：未合作的供应商多半只加了微信、还没留固话，
        // 微信号就是唯一能联系上的方式，得能存能查能一键复制
        if (!in_array('wechat', $scols, true)) {
            $pdo->exec("ALTER TABLE suppliers ADD COLUMN wechat TEXT DEFAULT ''");
        }
        $pcols = array_column($pdo->query("PRAGMA table_info(products)")->fetchAll(), 'name');
        if (!in_array('is_demo', $pcols, true)) {
            $pdo->exec("ALTER TABLE products ADD COLUMN is_demo INTEGER DEFAULT 0");
        }
        // 从商机同步过来的商品要能认出来（20261015）：
        // import_source='inquiry_sync' 标来源，import_key 是去重键，
        // 重跑同步时按它更新而不是再插一份；要撤回也只删这批，不碰供应商自己录的商品
        if (!in_array('import_source', $pcols, true)) {
            $pdo->exec("ALTER TABLE products ADD COLUMN import_source TEXT DEFAULT ''");
        }
        if (!in_array('import_key', $pcols, true)) {
            $pdo->exec("ALTER TABLE products ADD COLUMN import_key TEXT DEFAULT ''");
        }
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_products_import_key ON products(import_key)");
        // 商品库定价（20261103）：base_price 是我们的出售价；成本价、对客报价参考区间是内部数据，
        // 只给后台看，供应商门户和对外货架都不输出。成本价允许为空（= 还没填），所以不给默认值
        foreach ([
            'cost_price' => 'REAL',
            'quote_min' => 'REAL',
            'quote_max' => 'REAL',
            'quote_pt_min' => 'REAL',  // 生成区间时用的点位（%），只为了回显是按几个点算的
            'quote_pt_max' => 'REAL',
        ] as $col => $type) {
            if (!in_array($col, $pcols, true)) {
                $pdo->exec("ALTER TABLE products ADD COLUMN {$col} {$type}");
            }
        }
        // 产品通用信息收集表（20260914）：参考京东工采工业品字段 + 建材行业（SNI 认证、包装规格）
        foreach (['material', 'origin', 'package_spec', 'weight', 'certification', 'warranty'] as $col) {
            if (!in_array($col, $pcols, true)) {
                $pdo->exec("ALTER TABLE products ADD COLUMN {$col} TEXT DEFAULT ''");
            }
        }

        // 货架二维码：仓库自带的默认图，配置为空时自动填充（后台上传可覆盖）
        $qrDefaults = [
            'shelf.qr_douyin' => 'brand/douyin.png',
            'shelf.qr_channels' => 'brand/channels.png',
            'shelf.qr_wecom' => 'brand/wecom.png',
        ];
        foreach ($qrDefaults as $qk => $qv) {
            if (is_file(__DIR__ . '/../storage/' . $qv)) {
                $st = $pdo->prepare("SELECT value FROM system_settings WHERE key = ?");
                $st->execute([$qk]);
                $cur = $st->fetchColumn();
                if ($cur === false || $cur === '' || $cur === null) {
                    $pdo->prepare("INSERT INTO system_settings (key, value, description, updated_at)
                        VALUES (?, ?, '', datetime('now','localtime'))
                        ON CONFLICT(key) DO UPDATE SET value=excluded.value, updated_at=excluded.updated_at")
                        ->execute([$qk, $qv]);
                }
            }
        }

        // 2. 给所有还没编号的客户补一个（10001 起）
        $rows = $pdo->query("SELECT id FROM customers WHERE code IS NULL OR code = '' ORDER BY id ASC")->fetchAll();
        if ($rows) {
            $max = (int) ($pdo->query("SELECT MAX(CAST(code AS INTEGER)) FROM customers WHERE code != ''")->fetchColumn() ?: 10000);
            $st = $pdo->prepare("UPDATE customers SET code = ? WHERE id = ?");
            foreach ($rows as $r) {
                $max++;
                $st->execute([(string) $max, (int) $r['id']]);
            }
        }

        // 20261218：客户进度页 + 发货跟踪，见 handlers/track.php。回滚：忽略这三张表即可，不碰任何已有数据
        $pdo->exec("CREATE TABLE IF NOT EXISTS track_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            inquiry_id INTEGER NOT NULL UNIQUE,
            token TEXT NOT NULL UNIQUE,
            enabled INTEGER DEFAULT 1,
            view_count INTEGER DEFAULT 0,
            last_viewed_at TEXT,
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS shipments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            inquiry_id INTEGER NOT NULL,
            order_id INTEGER,
            token TEXT NOT NULL UNIQUE,
            title TEXT DEFAULT '',
            items_text TEXT DEFAULT '',
            dest_text TEXT DEFAULT '',
            status TEXT DEFAULT 'preparing',
            driver_name TEXT DEFAULT '',
            driver_phone TEXT DEFAULT '',
            plate_no TEXT DEFAULT '',
            vehicle TEXT DEFAULT '',
            show_driver_phone INTEGER DEFAULT 0,
            lalamove_url TEXT DEFAULT '',
            eta_text TEXT DEFAULT '',
            origin_lat REAL,
            origin_lng REAL,
            last_lat REAL,
            last_lng REAL,
            last_loc_at TEXT,
            signed_name TEXT DEFAULT '',
            signed_at TEXT,
            sign_note TEXT DEFAULT '',
            sign_issue INTEGER DEFAULT 0,
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_shipments_inquiry ON shipments(inquiry_id)");
        // 20261225：live_map = 1 表示跟单点了「让客户直接看到司机位置」（客户页嵌拉拉木的实时地图）。默认 0，以前的单不变
        $shCols = array_column($pdo->query("PRAGMA table_info(shipments)")->fetchAll(), 'name');
        if (!in_array('live_map', $shCols, true)) $pdo->exec("ALTER TABLE shipments ADD COLUMN live_map INTEGER DEFAULT 0");
        $pdo->exec("CREATE TABLE IF NOT EXISTS shipment_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            shipment_id INTEGER NOT NULL,
            kind TEXT NOT NULL,
            status TEXT DEFAULT '',
            note TEXT DEFAULT '',
            photo_path TEXT DEFAULT '',
            visible INTEGER DEFAULT 1,
            actor TEXT DEFAULT 'staff',
            user_id INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (shipment_id) REFERENCES shipments(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_shipment_events_sid ON shipment_events(shipment_id)");

        // 20261224：供应商成交，见 handlers/supplier_deal.php。回滚：忽略这四张表即可，不碰任何已有数据
        // 收款公司（银行流水里的户名）对照：是不是供应商、对应系统里哪家、主要买什么
        $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_payees (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            norm TEXT NOT NULL UNIQUE,
            kind TEXT NOT NULL DEFAULT 'supplier',
            supplier_id INTEGER,
            title TEXT DEFAULT '',
            category TEXT DEFAULT '',
            main_goods TEXT DEFAULT '',
            via_agent INTEGER DEFAULT 0,
            settle TEXT DEFAULT '',
            rebate TEXT DEFAULT '',
            terms TEXT DEFAULT '',
            remark TEXT DEFAULT '',
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        // 付给供应商的每一笔（负数 = 供应商退回来的）
        $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            payee_id INTEGER NOT NULL,
            paid_at TEXT NOT NULL,
            amount REAL NOT NULL,
            row_key TEXT NOT NULL UNIQUE,
            quote_id INTEGER,
            quote_no TEXT DEFAULT '',
            deal_no TEXT DEFAULT '',
            goods TEXT DEFAULT '',
            parts TEXT DEFAULT '',
            link_mode TEXT DEFAULT '',
            note TEXT DEFAULT '',
            branch_id INTEGER DEFAULT 1,
            batch_no TEXT DEFAULT '',
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_supplier_payments_payee ON supplier_payments(payee_id, paid_at)");
        // 买过的货（查历史价用）：按付款推出来的老单、供应商自己商城里的订单。单价不含税
        $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_purchase_lines (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            payee_id INTEGER NOT NULL,
            payment_id INTEGER,
            quote_id INTEGER,
            bought_at TEXT NOT NULL,
            product_name TEXT NOT NULL,
            spec TEXT DEFAULT '',
            unit TEXT DEFAULT '',
            qty REAL DEFAULT 0,
            unit_price REAL DEFAULT 0,
            source TEXT DEFAULT '',
            source_no TEXT DEFAULT '',
            line_key TEXT NOT NULL UNIQUE,
            batch_no TEXT DEFAULT '',
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_supplier_purchase_lines_payee ON supplier_purchase_lines(payee_id, bought_at)");
        // 每次导入的记录：流水是哪天到哪天的（用来提醒中间缺了哪几天）、写进来几笔
        $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_deal_batches (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_no TEXT NOT NULL UNIQUE,
            date_from TEXT DEFAULT '',
            date_to TEXT DEFAULT '',
            inserted INTEGER DEFAULT 0,
            duplicated INTEGER DEFAULT 0,
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime'))
        )");
    }

    private function seed(): void
    {
        $pdo = $this->pdo;

        // 默认管理员：仅在 users 表【完全为空】时创建。
        // 触发条件从 WHERE username='admin' 收紧为「表为空」——旧条件把「有没有叫 admin 的人」
        // 误当成「系统初始化了没有」：删号 / 改用户名 / 换库重建，都会被误判成未初始化而重建账号。
        // 密码不再硬编码（原为公开仓库里的 admin123 = 公开后门，20260810-10）：随机生成，
        // 写到仓库外的 data/initial-admin-password.txt（已在 .gitignore），并在 error_log 记一行。
        // seed() 每个请求都跑，但本块只在空库时进入；生产库有账号，整块跳过，零影响。
        $userCnt = (int) $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        // 自动化测试的临时库（XX_DB_PATH）不建默认管理员，也就不会往正式 data 目录写密码文件
        if ($userCnt === 0 && !getenv('XX_DB_PATH')) {
            try {
                $pwd = bin2hex(random_bytes(9)); // 18 位十六进制
            } catch (\Throwable $e) {
                // random_bytes 在 PHP 8 几乎不会失败；兜底仍给一个不可预测且够长的口令
                $pwd = substr(hash('sha256', uniqid('', true) . (string) mt_rand()), 0, 24);
            }
            $hash = password_hash($pwd, PASSWORD_BCRYPT);
            $st = $pdo->prepare("INSERT INTO users (username, password_hash, name, role) VALUES (?, ?, ?, ?)");
            $st->execute(['admin', $hash, '管理员', 'admin']);
            $pwFile = __DIR__ . '/../data/initial-admin-password.txt';
            @file_put_contents(
                $pwFile,
                "username: admin\npassword: {$pwd}\n生成时间: " . date('Y-m-d H:i:s') . "\n"
                . "（首次登录后请到「系统设置」改密码。此文件在 .gitignore 内，不会进公开仓库。）\n"
            );
            @error_log("[xingxuan] 初始管理员已创建：用户名 admin，随机密码已写入 {$pwFile}");
        }

        // 默认设置
        $defaults = [
            ['hide_supplier_brand_default', 'true', '客户报价单默认隐藏供应商品牌型号'],
            ['company_name', '星选建材', '对外公司抬头'],
            ['pdf_logo_path', '', '报价单 PDF logo 路径'],
            ['default_markup_pct', '15', '默认整单加价百分比'],
            ['default_quote_valid_days', '7', '默认报价有效天数'],
            ['invoice_no_prefix', 'INV', '发票号前缀'],
            ['invoice_due_days', '7', '默认账期天数'],
            ['bank_name', '', '收款银行'],
            ['bank_account_no', '', '银行账号'],
            ['bank_account_name', '', '账户名'],
            ['bank_swift', '', 'SWIFT 代码'],
            ['company_address', '', '公司地址'],
            ['company_phone', '', '公司电话'],
        ];
        $st = $pdo->prepare("INSERT OR IGNORE INTO system_settings (key, value, description) VALUES (?, ?, ?)");
        foreach ($defaults as $row) {
            $st->execute($row);
        }

        // 默认加价规则
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM markup_rules WHERE is_default=1")->fetchColumn();
        if ($cnt === 0) {
            $pdo->prepare("INSERT INTO markup_rules (name, type, value, is_default, remark) VALUES (?, ?, ?, 1, ?)")
                ->execute(['整单 +15%', 'flat_pct', 15, '默认策略，可在系统设置中修改']);
        }
    }
}
