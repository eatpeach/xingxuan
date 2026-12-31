# 星选建材 · Claude Code 项目说明

> 这份文档是给 Claude Code 看的，方便接手这个项目的 AI 助手快速上手。

---

## 🔴 先读这条：本仓库是**公开**仓库

`github.com/eatpeach/xingxuan` **公开可见，且已由老板拍板长期保持公开**
（2026-08-09 定案，不再讨论转私有）。所以下面这条不是临时提醒，是**长期纪律**：

**绝不往仓库里写**——账号、密码、API key、服务器 IP / SSH 端口、内网地址、
客户与供应商真实资料、内部排期、其它项目的信息。

- 凭据只走即时消息，**用完即弃**，不落任何文件（含 commit message、代码注释、`tasks/` 任务单）
- 新增配置项前先问一句：**它进了公开仓库有没有问题**
- 需要交接的初始账号写「见部署交接」，不写具体值

已知在公开仓库里、**已决策不处理**的：`deploy.sh` 的服务器路径、
完整 DB schema 与业务逻辑（它们本来就是代码，删不掉）。

⚠️ **但注意：删掉文档里的账号 ≠ 账号不在仓库里了。**
`seed()` 会在没有 `admin` 用户时用**硬编码口令**建一个管理员账号，
`system_settings` 的种子默认值里也有真实银行账号和账户名——这些是**代码**，
不在本文档的处置范围内，已单独上报待决。加任何 seed 默认值前请想到这一点。

---

## 🔴 金额红线（2026-11-13 INV20261110001 少开 Rp 5,760,900 事故后定的）

- **定金 / 分期（20261125）**：订单金额 `total_amount`、`invoice_amount` 都是不含 PPN 的货款；客户要付的是含 PPN 的总额。比例一律按含 PPN 总额算，换算只走 `frontend/src/utils/deposit.ts`（开票窗口、发票打印、收款页共用，有单测），不要在页面里自己乘除。后端应收用 `_orderGross()` / `gross_total` / `payable_total`。首款没有最低 50% 限制。

- **总价必须和跟单报给客户的一模一样（20261230，跟单定的）**：「不能四舍五入，不管是多了少了就是不对」。客户是拿 单价 × 数量 + 运费 自己算的，
  所以：总价 = 货品 + 运费，一盾不差；**不许再搞任何「凑整多收 / 少收」**。想让单价好看，只能在总价不变的前提下凑（算法 4 就是这么做的），或者用「单独列一行」。

- **含税价（20261230）**：报价单 / 商机上 `price_incl_tax = 1` = 跟单填的、单据上印的单价 / 成本 / 运费都是**含税数**（39,000 已含 11%），合计 = 各行相加，不再另外加税。
  规则在 `backend/includes/price_basis.php`（文件头必读）↔ `frontend/src/utils/priceBasis.ts`，两边是同一套。
  - 🔴 **库里、接口里来回的永远是不含税的数**（÷ 1.11 **不取整**），`total` / `orders.total_amount` 留 2 位小数，`_orderGrossOf()` 乘回去正好是含税总额。
    所以统计、毛利、对账一处都不用管它；但**别在别处把含税单的单价 round 到 2 位再存**，存一次就又差几盾。
  - 页面显示用 `priceShown()` / `amountShown()`；单据每行用 `docLine()`、合计用 `docTotals()`（后端 `_quoteCustomerLine()` / `_quoteCustomerTotals()`），不要自己乘 1.11。
  - 🔴 **凡是往接口里交价格的（生成报价、改明细、改运费、追加物料、指定供应商、代录入、填成本），都要带 `price_incl_tax` 说明填的是哪种**，由 `priceInclFromInput()` 换算。
    含税单没带这个参数一律拒绝（提示刷新页面）：猜错一次就差 11%。新加这类接口照着做。
  - `price_incl_tax` 和老的 `tax_included` 是两回事：后者是存量「价内含税」单（`total` 本身就是含税的），新单子恒为 0，别混用。

- **运费分摊有版本号（20261216）**：「加进单价」的分摊规则改过几次，单子用的是哪一版存在 `customer_quotes.freight_algo`。
  算法 1（老单子）取整尾差加在金额最大那行的小计上，那一行 单价 × 数量 ≠ 小计；算法 2（12-16）微调个别行单价凑平；算法 3（12-21 ~ 12-30）含运费单价凑整百、
  不少收，总价会比货品 + 运费多一点（`rounding`）——**客户自己一算就对不上，已停用**。
  **算法 4（12-30 起现行）**：总价 = 货品 + 运费，一盾不差；在这个前提下单价尽量凑成整百 / 整 50 / 整 10（按占比偏离不超过 1%，不低于原单价），
  数学上凑不出来的零头留在金额最大那行的小计上（`freight_tail`，编辑页标「含零头」）。
  **核对已有单子必须按它自己的版本**（对账、出门前检查都已这样做），拿新算法去核老单子会误报、开不了票。算法 4 起对账不再重跑分摊，只核对「总价 = 货品 + 运费、
  各行相加 = 总价、每行 单价 × 数量 = 小计」。重算（改明细 / 改运费 / 追加物料）时由 `quoteApplyFreight` 升到现行版。
  以后再改分摊规则：加新版本号，别改已有版本的行为；前后端（`includes/freight.php` ↔ `utils/freight.ts`）必须逐个数相同，
  `backend/tests/freight_cases.json` 是两边共用的对拍用例。前端取整用 `phpRound`（照搬 PHP 8.3 及以前的 `round()`），不要换回 `Math.round`；
  算法 4 内部两边都只用 `floor(x + 0.5)`。
- **运费单独列一行（20261230）**：`freight_mode = 'separate'`，货品单价不动，报价单 / 发票 / 合同 / 进度页 / Excel 在货品下面多印一行「运费」，总价 = 货品 + 运费。
  给单据加新出口时别漏了这一行（`docTotals().freight` / `_quoteCustomerTotals()['freight']`），漏了各行加起来就不等于合计。

报价单 / 订单 / 发票的金额错一分都会直接亏钱，改任何碰金额的代码必须遵守：

1. **三道自动检查，一道都不能绕开或删掉**
   - 后端开票前：`moneyAuditRequireClean()`（`backend/includes/money_audit.php`）报价总额和明细、订单对不上就拒绝开票
   - 前端出门前：`utils/docCheck.ts` 在报价单 / 发票打印页逐项核对，对不上禁止导出和打印
   - 每天 9:00 `scripts/money_audit.php --send` 全量对账，有异常发企业微信 + 工作台红色提醒
2. **测试必须过才能上线**：`deploy.sh` 第 0 步在临时目录跑 `backend/tests/*.php`，失败直接中止；前端 `npm run build` 先跑 `npm test`。
   改了报价 / 运费 / 开票 / 追加物料的逻辑，**同步补测试用例**（`backend/tests/invoice_flow_test.php`、`frontend/tests/*.test.ts`）。
3. **作废发票时必须清空 `invoice_amount`**（事故根源：作废后重开沿用了旧开票金额）。部分开票必须带 `confirm_partial` 并落 `invoice_partial=1`。
4. **部署只用 `bash deploy.sh`**（它自己 fetch → 测试 → pull），不要先 `git pull` 再跑，否则测试拦不住。

## 项目概述

**星选建材**是一个印尼建材中介平台，一套后台带三个对外门面。

**主链路（中介撮合）**：

1. 客户提交询价（产品 / 规格 / 数量），或销售代录入、AI 解析自由格式文本
2. 销售把询价单**派给多个供应商**（一询多供，每条派单带 token 链接）
3. 供应商通过链接填报报价（**无需账号**，凭 token）
4. 销售在「对比页」选最优行 + 选加价策略 → 生成对外的客户报价单
5. 报价单 → 订单 → 合同 / 收款 / 返佣，发票和报价单可导出 PDF

**除主链路外还有三块，都是核心功能**（早期文档完全没提，别当成边角料）：

- **电子货架**（`/`、`/c/:name`、`/item/:id`）：对外的公开商品展示站，无需登录，
  首页轮播图数据库驱动，访客可直接从货架发起询价
- **供应商门户**（`/vendor`）：供应商**有账号**，自助维护自己的商品（含 Excel 批量导入、
  AI 解析、图片链接自动下载）。与后台 `users` 是**两套隔离的鉴权**
- **商品库**（后台「商品库」）：供应商提报的商品在这里审核上架，上架后进电子货架

## 技术栈

- **后端**：PHP 8.0+ + PDO + SQLite（WAL 模式），**无 composer / 无框架**，
  单入口 action-based 路由（参考宝塔同 server 上的 BantuCRM 风格）
- **前端**：Vite + React 18 + TypeScript + Ant Design Pro 组件（`@ant-design/pro-components`）
  + axios + react-router-dom v6（BrowserRouter）
- **PDF**：前端 `html2canvas` + `jspdf`，纯浏览器端生成，服务端不装任何 PDF 组件
- **AI**：OpenAI。识别（客户清单、供应商报价单、商品表）用 `includes/ai_read.php` 里的 `AI_READ_MODEL`，翻译、文案用同一个文件里的 `AI_TEXT_MODEL`，见 H 节第 16 条
- **部署**：宝塔面板 + nginx，前端 dist **进 git 仓库**（服务器不需要 Node，不需要 build）

## 目录

```
xingxuan/
├── backend/                       # PHP 后端
│   ├── config/database.php        # SQLite 连接 + 建表(34 张) + migrate + seed
│   ├── includes/helpers.php       # 通用工具（鉴权 / 编号生成 / applyMarkup 加价 / 日志 / 设置）
│   ├── api/handler.php            # 单入口 ?action=xxx 分发 + 三层鉴权白名单
│   ├── api/handlers/*.php         # 23 个业务 handler，见下
│   ├── data/xingxuan.db           # SQLite，运行时生成
│   └── storage/                   # 上传附件、商品图、banner、logo、公章
├── frontend/
│   ├── src/api.ts                 # axios 封装：api.get/post(action, params)
│   ├── src/App.tsx                # 路由：后台 /admin/* + 货架 + 供应商门户 + 公开页 + 打印页
│   ├── src/roles.ts               # 角色定义 + 可授权模块 MODULES（菜单过滤/权限矩阵共用）
│   ├── src/theme.ts               # 主题色
│   ├── src/pages/
│   │   ├── Dashboard.tsx  Customers.tsx  Suppliers.tsx  Settings.tsx  Login.tsx
│   │   ├── Products.tsx           # 商品库（审核 / 上架 / 改价，02 号单的价格闸门在这条链上）
│   │   ├── CategoryManager.tsx    # 品类树管理（多级，parent_id 自引用）
│   │   ├── Channels.tsx           # 渠道管理
│   │   ├── ShortVideo.tsx         # 短视频矩阵（账号 / 素材 / 任务）
│   │   ├── Calendar.tsx           # 日历 / 日程 / 日记
│   │   ├── BannerManager.tsx      # 首页轮播图管理（设置→管理横幅）
│   │   ├── LiveBoard.tsx          # 订单直播大屏 /admin/live（登录）+ /live?key=（免登录），拍短视频用；liveDemo.ts 是演示数据
│   │   ├── Inquiries.tsx          # 商机管理（含 4 步工作流 InquiryDetail，见「近期迭代交接」A 节）
│   │   ├── InquiryCompare.tsx     # 行 × 供应商对比 + 加价 + 实时算价（可 embedded 内嵌）
│   │   ├── Orders.tsx             # 订单履约（菜单页已下线，OrderDetail/ORDER_STATUS 被商机详情复用）
│   │   ├── Quotes.tsx             # ⚠ 已是死代码，全仓库零 import（详见「关键约定 8」）
│   │   ├── IssueInvoiceButton.tsx # 开票入口（选收款主体 + 账户）
│   │   ├── QuotePrint.tsx         # 报价单打印/导出页 /quotes/:id/print（q-* 版式 + 三语）
│   │   ├── InvoicePrint.tsx       # 发票打印/导出页 /quotes/:id/invoice（i-* 版式 + 三语）
│   │   ├── printI18n.ts           # 打印页三语文案（中/EN/Bahasa），缺翻译回落中文
│   │   ├── PublicQuote.tsx        # 供应商公开填报页 /p/quote/:token（凭 token，无账号）
│   │   ├── PublicInquiry.tsx      # 客户公开询价表单 /p/inquiry
│   │   ├── shelf/                 # 【对外电子货架】ShelfHome / ShelfCategory / ShelfProduct
│   │   │                          #   + ShelfChrome(外壳) / ProductCard / InquiryModal(货架发询价)
│   │   ├── VendorLogin.tsx        # 【供应商门户】登录
│   │   ├── VendorPortal.tsx       # 【供应商门户】商品自助管理
│   │   └── vendor/                #   ProductFormDrawer / ExcelImportModal / AiParseModal / types
│   ├── src/components/            # WorkPlanButton(工作计划) / CustomerCodeSearch
│   ├── src/utils/                 # copyText / groupByCustomer / pdfToImages
│   └── dist/                      # vite build 产物，**进 git**
├── scripts/data-fixes/            # 一次性数据脚本（幂等 + 无参 dry-run + --apply）
├── tasks/                         # 任务台账，INDEX.md 是总账
└── deploy.sh                      # 服务器一键部署脚本（6 步，含 PHP-FPM 重启）
```

**后端 handler 一览**（`backend/api/handlers/`，23 个）：

```
auth  user_admin  customer  supplier  inquiry  supplier_quote  customer_quote  order
product_admin  category  channel  markup_rule  payment_account  setting  dashboard
shelf  vendor  public_quote  banner  short_video  calendar  workplan  ai
```

## 数据模型（34 张表，按模块分组）

> 表数量以 `grep -c "CREATE TABLE IF NOT EXISTS" backend/config/database.php` 为准。
> 加字段前先 grep schema，别假设字段存在。

### 🔴 最重要的一件事：级联删除链

```
customer_quotes ──┬─→ customer_quote_items   (ON DELETE CASCADE)
                  ├─→ quote_follow_logs      (ON DELETE CASCADE)
                  └─→ orders                 (ON DELETE CASCADE)
                        ├─→ contracts        (ON DELETE CASCADE)
                        ├─→ payments         (ON DELETE CASCADE)   ← 收款记录
                        └─→ commissions      (ON DELETE CASCADE)   ← 返佣
```

**删掉一行 `customer_quotes`，会连带删掉订单、合同、收款记录、返佣，共 6 张表的数据，且不可恢复。**

这条链是 [05 号单](tasks/20260808-05-quote-regen-cascade-guard.md)事故的根源：
「重新生成客户报价」内部会先删旧报价，于是订单和钱一起没了。
现在 `buildCustomerQuote` 已加**后端硬拦**（有订单/已开票的报价不许被覆盖），
但**任何新写的删报价代码都必须重新想一遍这条链**。

配套注意：**SQLite 默认不开外键**。数据脚本里必须显式 `PRAGMA foreign_keys = ON`，
否则级联不生效、留一地孤儿数据。反过来——**开着 FK 时级联删得干干净净，
「孤儿数据为 0」不能证明没删过**，要证伪得查 `op_logs` 有记录但主表查不到。

### 询价 → 报价链

| 表 | 说明 |
|---|---|
| `inquiries` | 询价单（商机）。`inquiry_items` / `inquiry_attachments` 挂它，CASCADE |
| `dispatches` | 派单记录（一询多供），每条带 token，供应商凭此免登录填报 |
| `supplier_quotes` + `supplier_quote_items` | 供应商报价。items CASCADE 于 quotes |
| `customer_quotes` + `customer_quote_items` | 对外客户报价，含加价策略快照 + **发票快照列** |
| `quote_follow_logs` | 报价跟进日志 |
| `markup_rules` | 加价策略模板（5 种 type，见「关键约定 6」） |

`customer_quotes` 上还挂着**发票**：`invoice_no` / `invoice_issued_at` / `invoice_due_at`
以及 `invoice_entity_*` / `invoice_bank_*` **快照列**——发票是对外正式单据，
抬头和银行账号必须在开票那一刻**冻结**进这些列，不能留空。留空的话打印页会回落读
当前 `system_settings`，历史发票会跟着设置漂（见 06/07/08 号单）。

### 订单履约链

`orders`（挂 `quote_id`）→ `contracts` / `payments`（含 `voucher_path` 付款凭证）/
`commissions`（返佣）。三者都 CASCADE 于 `orders`。`salespersons` 是返佣的销售人员表。

### 商品 / 货架

| 表 | 说明 |
|---|---|
| `products` | 商品库。`status`（`pending`/上架等）、`base_price`、`images`(JSON)，CASCADE 于 `suppliers` |
| `product_price_logs` | 改价留痕，CASCADE 于 `products` |
| `categories` | 品类树，**`parent_id` 自引用多级**（当前用到三级），`name` 上有唯一索引 |
| `banners` | 首页轮播图，数据库驱动 |

⚠ **`base_price = 0` 的商品不许上架**（02 号单的闸门），对外货架 `shelf.php` 也过滤 0 价。

### 收款主体（开票用）

`payment_entities`（抬头：名称/NPWP/地址/电话/logo/公章）→ `payment_accounts`
（银行/账户名/账号/支行/SWIFT/币种/收款码/默认/启停），accounts CASCADE 于 entities。
**同主体同币种唯一默认**，事务内互斥。管理入口：系统设置 →「收款主体 / 账户」Tab（仅 admin）。

### 客户 / 供应商 / 账号

- `customers` — 客户。`code` **10001 起递增**，`short_name` 用于群名展示
- `suppliers` — 供应商。`code` **1001 起四位**。既是通讯录，也可开门户账号
- `users` — 后台内部账号，`role` 见「关键约定 9」
- `login_attempts` — 登录失败限流

> ⚠ **编号会跳过任何含数字 4 的值**（`nextCustomerCode` / `nextSupplierCode`，忌讳）。
> 所以编号**不连续是正常的**，别当成 bug 去「修复」。

### 短视频矩阵 / 办公

`sv_accounts` / `sv_assets` / `sv_tasks`（tasks CASCADE 于两者）、
`calendar_events`、`diary_entries`、`work_plans`、`channels`。

### 系统

`system_settings`（KV）、`op_logs`（操作日志，**盘点历史事故的唯一依据**）。

## 关键约定

### 1. 一切走 action

前端统一 `api.get('actionName', params)` / `api.post('actionName', params)`，
对应 backend `?action=actionName`。

### 2. 三层鉴权，加 action 必须想清楚归哪层

`backend/api/handler.php` 顶部有**两个**白名单数组，落在两者之外的一律要求后台登录：

**① `$publicActions` —— 完全公开，不需要任何身份**（当前 18 个）：

```
login  publicGetInquiry  publicSubmitQuote  publicCreateInquiry  publicAiParseSupplierQuote
vendorLogin  shelfMeta  shelfListProducts  shelfGetProduct  shelfLatestVideos  shelfBanners
liveBoardShared
publicTrack  publicTrackSign  publicDriverGet  publicDriverUpdate  publicDriverLocation  publicDriverPhoto
```

最后一行是客户进度页 / 司机发货页（20261218，见 H 节第 10 条）：每个都先核对 32 位随机 token，对不上一律 404。

`liveBoardShared` 匿名可调但**不是裸奔**：handler 内部核对 `system_settings.live.share_key`，
没钥匙一律 403。钥匙由管理员在直播大屏 ⚙「复制免登录链接」时生成，系统设置里清空即作废。

**② `$vendorActions` —— 凭供应商 token，与后台 `users` 完全隔离**（当前 9 个）：

```
vendorMe  vendorChangePassword  vendorListProducts  vendorSaveProduct  vendorToggleProduct
vendorDeleteProduct  vendorUploadProductImage  vendorAiParseProducts  vendorImportProductsExcel
```

**③ 其余全部** → `requireAuth()`，需要后台登录态。

🔴 **加公开 action 前先问一遍「这个 action 能被匿名调用会怎样」**——
白名单是唯一的门，加错一个就是把内部数据挂到公网上。

### 3. 数据库迁移

新加列要在 `config/database.php` 的 `migrate()` 里写 ALTER 兼容老库，
避免每次部署手工 sqlite3 改表。

### 4. 系统设置自动补齐

`handle_listSettings` 会 `INSERT OR IGNORE` 补齐 `SETTING_KEYS` 里定义但 DB 没有的项，
新加设置项**只需改 `setting.php` 的 `SETTING_KEYS`**，不用手写 SQL。

### 5. 客户群名格式

`[公司抬头 编号] 简称` —— 如 `[星选建材 10001] 张总`。
公司抬头来自 `system_settings.company_name`，编号是 `customers.code`，
简称是 `customers.short_name`（留空则用 `name`）。

### 6. 加价策略

`backend/includes/helpers.php` 的 `applyMarkup()`（**不在 `app/services/`，那个目录不存在**）：

| type | 说明 |
|---|---|
| `flat_pct` | 整单 N% |
| `per_item_pct` | 按行 N%（payload `{item_id: pct}`） |
| `per_item_fixed` | 按行加固定金额（payload `{item_id: amount}`） |
| `category_pct` | 按品类 N% |
| `stepped` | 阶梯（按成本价梯度） |

另有 `none`（不加价，售价 = 成本价），由 `applyMarkup` 的 else 分支天然支持，
**是对比页的默认值**。前端对比页只暴露 `none` + 前 3 种，
`category_pct` / `stepped` 通过 `markup-rules` API 用模板使用。

### 7. 报价单 / 发票 PDF

**不是**「Cmd+P 另存为 PDF」，也不依赖服务端 wkhtmltopdf / dompdf。
`QuotePrint.tsx` / `InvoicePrint.tsx` 页面上有**导出 PDF 按钮**，
实现是 `html2canvas` 截图 → `jsPDF` 按 A4 切页。Logo 路径来自
`system_settings.pdf_logo_path`（相对 `backend/storage/`）。

改版式的正确姿势见「近期迭代交接」D 节。

### 8. ⚠ `Quotes.tsx` 已经是死代码

旧文档写「Quotes.tsx / Orders.tsx 的组件被详情页 import 复用，别删文件」——
**现在只有 `Orders.tsx` 还成立**（`Inquiries.tsx` import 了 `OrderDetail` / `ORDER_STATUS`）。

`Quotes.tsx` **全仓库零 import**，它导出的 `QuoteDetail` 只被自己文件内部引用，
Vite 根本没把它打进 bundle。商机详情页看报价走的是
`window.open('/quotes/:id/print')` 开新窗口，不用 `QuoteDetail`。

**但注意**：后端 `quickCreateInvoice` 这条路由还通着（`handler.php`），
虽然 UI 入口随 `Quotes.tsx` 下线了，任何带 token 的调用方仍能打到它。
**要下线得前后端一起下**，只删前端文件不等于关掉了这条路（见 08 号单）。

### 9. 角色

后台角色是 **`admin` / `sales` / `ops` / `finance` / `legal`** 五种
（定义在 `frontend/src/roles.ts` 的 `ROLE_OPTIONS`）。
**没有 `operator` 这个角色**——旧文档写的 `admin/sales/operator` 是错的。

权限矩阵存 `system_settings.role_permissions`（JSON `{role: [module,...]}`），
可授权模块见 `roles.ts` 的 `MODULES`。
「客户报价」「订单履约」已并入商机步骤、无独立路由，故不在可授权模块里。

## 部署流程（生产）

服务器：阿里云 + 宝塔 + nginx + PHP 8.2 + SQLite。

**推荐用一键脚本**（在服务器项目根目录）：

```bash
bash deploy.sh
```

`deploy.sh` 的步骤：跑后端测试（不过就不上线）→ **上线前自动备份** → `git pull` → 校验 dist 就位 →
seed 横幅图 → 修 `backend/data` `backend/storage` 写权限 → reload nginx → **重启 PHP-FPM**。

### 🟢 自动上线（2026-12-16 起）：推到 main 就上线，不用登服务器

服务器每分钟看一次 GitHub（`scripts/auto_deploy.sh`，root 的 crontab）。**`main` 上有新提交，一分钟内自动跑 `deploy.sh` 上线**
（照样先跑测试、先备份数据库、记上线历史）。所以：

- **`git push` 到 main = 上线**。没做完、没 build、没自测的东西不要推到 main。
- 推完等 1~2 分钟，对比线上 `index.html` 里的 `assets/index-*.js` 文件名和本地 `frontend/dist/index.html` 是否一致，一致就是上线了。
- 测试没过 / 上线失败：线上保持旧版本不动，这个版本不会反复重试；修好再推一次新提交即可。
- 改坏了：最快的办法是 `git revert <那次提交>` 再推（一分钟后线上自动恢复）。服务器上的 `rollback.sh` 只有有服务器权限的人能用。
- 有服务器权限的人仍可手动 `bash deploy.sh`，两种方式不冲突。
- 自动上线的日志在服务器备份目录的 `auto_deploy.log`（每次上线成功 / 失败各一行）。

**没有本仓库直接提交权限的成员（通过自己的 fork 改）**：服务器上有一份信任名单。名单里的人把仓库 fork 到自己账号，
改完推到**自己 fork 的 `main`**，服务器每分钟来取一次，自动并进正式仓库再上线。前提是你的 `main` 必须是在
**上游最新 `main` 的基础上**往前加提交（先 `git pull --rebase upstream main` 再推）；分叉了服务器不会收，
推完 3 分钟线上还没变，多半就是这个原因——同步上游后重新 build、再推一次。fork 里同样**绝不 `--force` 改写已被收下的历史**。

### 🔴 上线前自动备份 + 回退（2026-12-16，老板要求）

现在不止一个人（不止一个 Claude）能改这个系统，所以**每次 `bash deploy.sh` 都会先备份，备份失败就不上线**：

- **数据库**：整库备份到网站目录之外的备份目录，文件名 `predeploy-<时间>-<上线前的代码版本>.db.gz`，保留 90 天。
  另外还有每 3 小时一次的定时备份（`scripts/db_backup.sh`，crontab 里）。
- **代码**：本来就在 git 里。每次上线「从哪个版本到哪个版本、谁提交的、从哪个 IP 上的线、对应哪份数据库备份」
  记在备份目录的 `deploy_history.log`。

改坏了怎么退（在服务器项目根目录，root）：

```bash
bash scripts/rollback.sh                       # 看最近 10 次上线记录
bash scripts/rollback.sh code <版本号>         # 只退代码（绝大多数情况只需要这个）
bash scripts/rollback.sh db <备份文件> --yes   # 退数据库：会丢掉那之后录的所有单子，先问老板
```

退完代码**必须马上在仓库里 `git revert` 那次提交并推送**，否则下一个人 `deploy.sh` 又把它带回来。

**不要绕过 `deploy.sh`**（不要在服务器上手动 `git pull`、不要直接改服务器上的文件）：绕过去就没有备份、没有记录。
做大的数据改动（批量改历史数据、删数据）前，除了自动备份，仍然要先给老板一份「会改哪些」的清单，老板点头再执行。

🔴 **只 `git pull` 不重启 PHP-FPM 是不够的**：OPcache 会缓存旧的 `handler.php`，
**新加的 action 会报「未知 action」**，看起来像代码没生效。
（旧文档写「PHP 改动 git pull 后即时生效，PHP-FPM 不需要重启」——**那是错的**，
`deploy.sh` 第 6 步的注释就是为这个坑加的。）

**前端 dist 已进 git**，服务器不需要装 Node、不需要 build。

**SQLite migration**：第一次访问任何 API 时 `database.php::initialize()` 自动跑 migrate + seed。

## 本地开发

### 前端

```bash
cd frontend
npm install     # 第一次
npm run dev     # http://localhost:5173
```

### 后端（本机已有 PHP —— 2026-08-10 起）

**本机装了 PHP 8.5.9**（`/opt/homebrew/bin/php`，可能不在 PATH 里，用全路径）。
扩展齐全：`pdo_sqlite` / `sqlite3` / `mbstring` / `fileinfo` / `gd` / `curl`。

> ⚠ 这一节 2026-08-10 之前写的是「本机没有 PHP」。**旧的每一张任务单里都还印着那句话**，
> 看到了以本节为准。

**现在能做的：**

```bash
/opt/homebrew/bin/php -l 文件.php        # 真语法检查，别再手数括号
/opt/homebrew/bin/php scripts/data-fixes/xxx.php   # 数据脚本可本地跑
```

- **改完 PHP 必须 `php -l`**。此前只能靠手工数括号配平，那是权宜之计，现在没理由不做
- **`PDO 占位符数 = execute 参数数` 仍要自己查** —— `php -l` 只验语法，验不出这个，
  它依然是本项目最常翻车的点
- 数据脚本可以在**本地 seed 出来的临时库**上先跑一遍，不必拿生产当第一现场

🔴 **两个版本差异要注意：**

1. **本地 8.5，生产 8.2。** 别用 8.3+ 才有的语法——本地过了生产会挂
2. **本地是 `php -S` / CLI，生产是宝塔 nginx + PHP-FPM。** 路径、权限、`open_basedir`、
   OPcache 这些差异本地测不出来。**本地通过 ≠ 生产通过**

### 🟢 完整本地环境（2026-08-10 起，20260810-21）

**`npm run dev` 现在默认连本地后端，不再连生产站。** 两个终端：

```bash
# 终端 1：本地后端（首次访问任意 API 会自动建表 + seed）
/opt/homebrew/bin/php -S 127.0.0.1:8000 -t backend

# 终端 2：前端
cd frontend && npm run dev
```

- 本地库落在 `backend/data/xingxuan.db`，**已被 gitignore**（20 号单改成白名单式，`data/*` 全忽略）
- 登录用 seed 出来的账号：用户名 **`admin`**，密码**每次新建空库时随机生成**（10 号单改的，
  不再是硬编码的 `admin123`）。密码写在 **`backend/data/initial-admin-password.txt`**（已 gitignore，不进仓库），
  `cat` 一下就能拿到。库已存在时不会重建、也不会重写这个文件——
  **换句话说：第一次 `php -S` 起来、随便打一个接口触发 seed 之后，去读那个文件拿密码。**
  首次登录后可在「系统设置」改密码
- **本地环境下登录页不显示滑块**，取而代之是一条黄色 banner「本地开发环境 · 已跳过人机验证」

**要临时对着生产看数据**（只读排查用）：

```bash
VITE_API_TARGET=https://www.xingxuan.cc npm run dev
```

**这种情况下滑块会照常出现** —— 判据要求「API 指向本地」，指生产就不跳过。

### 🔴 滑块跳过的判据（改它之前先读 `frontend/src/utils/devEnv.ts`）

**同时满足两条才跳过，缺一不可：**

1. `import.meta.env.DEV` —— 构建期常量，`vite build` 出来的产物恒为 `false`，
   **整个跳过分支会被 DCE 从生产包里删掉，不是"存在但不触发"**
2. API 代理目标是环回地址（`localhost` / `127.0.0.1` / `[::1]`）

⚠ **不要改成 `location.hostname === 'localhost'`**：那只说明页面从本机开的，
代理照样可能指着生产站——正是最危险的组合（本地页面 + 生产数据 + 免滑块）。
实测佐证：**生产产物用 `vite preview` 跑在 `localhost` 上，滑块照常显示**。

⚠ 判据**不读取任何用户可控输入**（URL 参数 / localStorage / cookie 一律不用）。

**生产环境仍然有滑块，仍然不要想办法绕过。** 需要验证线上功能时找项目负责人开门。

### 改完代码后

```bash
cd frontend && npm run build      # 动了前端就必须重新 build
cd ..
git add -A
git commit -m "..."
git push
# 服务器 bash deploy.sh
```

⚠ **多人共用同一个工作区时**：提交前先 `git status` 看清哪些文件不是自己的，
只 `git add` 自己的文件。**`dist` 由后落地的那个人统一 build 一次**，
否则会把别人的半成品打进包。

🔴 **多人各自在自己电脑上改时（2026-12-16 起有第二位成员用自己的 Claude 改这个系统）**：

- **动手前、提交前都先 `git pull --rebase`**。别人可能刚推过。
- **`frontend/dist` 一定会冲突**（每次 build 文件名都变）。冲突时不要手工合并 dist：
  先把源码（`frontend/src`、`backend`）合好，然后**重新 `npm run build`**，用新 build 的 dist 整个覆盖，再提交。
- 推送被拒（non-fast-forward）时**绝不 `git push --force`**：那会把别人的提交抹掉。pull、合并、重新 build、再推。
- 提交信息写清楚改了什么、为什么（老板和另一位成员要靠它知道系统变了什么）。
- 上线只走 `bash deploy.sh`（见上面的「上线前自动备份 + 回退」）。

## 协作偏好（重要）

如果你是新接手的 Claude Code 助手，遵循这些偏好：

- **中文沟通**，简洁，不啰嗦
- **改完默认直接 commit + push**，不用每次问
- **大改先提方案再动手**
- **别引入不存在的概念**（如"线索"、"商机阶段"等）
- **别列一堆问题让用户确认**，自己拍合理默认，用户不满意会自己改
- **AntD Drawer 内的 Modal** 必须 `zIndex=9999`（这是 AntD 的层级 bug）
- **加 SQL 字段前先 grep schema**，避免假设字段存在
- **`array_unique` / `array_filter` 后必须 `array_values()`**，否则 PDO execute 会报 column index out of range
- **数据脚本一律放 `scripts/data-fixes/`**，幂等 + 无参 dry-run + `--apply` 才真执行
- **任务走 `tasks/` 台账**：开工改 🚧、卡住改 ⏸ 写清卡在哪、完成改 ✅。
  台账是别人能看到你状态的唯一地方

## 当前生产部署

- 域名：`https://www.xingxuan.cc`
- GitHub：`https://github.com/eatpeach/xingxuan.git`（**公开仓库**）
- 初始账号：**见部署交接，不落文档**


---

## 近期迭代交接（2026-07 ~ 2026-08）

以下是最近两周的大改，接手前先扫一遍，避免按旧认知改坏。

### A. 商机详情 = 4 步工作流（核心变化）

商机详情（Inquiries.tsx 内 InquiryDetail）现在是 Steps 驱动的 4 步：

1. **供应商报价**：明细 / 派单 / 供应商报价列表（链接提交 + 代录入统一展示，
   行可展开看明细，行尾「编辑」回填后修改）。已有报价后「代录入报价」收成文字链接
2. **对客报价**：`InquiryCompare` 以 **embedded 模式内嵌**（props: inquiryId/embedded/onGenerated），
   下方是当前报价表。**生成新报价会删除旧报价**（buildCustomerQuote 内实现），
   但已开票或已生成订单的旧报价保留——orders.quote_id 是 ON DELETE CASCADE，
   删了会连带订单/合同/收款/返佣
3. **收款**：开收据 / 开发票（选收款主体+账户）
4. **交付流程**：收货信息 / 排期 / 预计交付 / 备注

「客户报价」「订单履约」**独立菜单页已下线**，但 Quotes.tsx / Orders.tsx 的组件
（QuoteDetail / OrderDetail / IssueInvoiceButton 等）被详情页 import 复用，别删文件。

### B. 对比页（InquiryCompare）现状

- 默认加价策略 = **不加价**（none，售价=成本价）；none 由 applyMarkup 的 else 分支天然支持
- 货币符号跟商机（compareInquiry 返回 currency），不再写死 ¥
- 成本价输入框带千位分隔符；行小计旁 ⓘ 悬浮显示本行利润
- 「客户可见品牌」列已删除，show_brand 恒为 1
- 工具栏控件全部 antd + inline-flex 对齐；ProFormSelect 脱离 Form 时
  initialValue 不生效（会显示"请选择"），**要用受控 antd Select**

### C. 收款主体 / 账户（开发票体系）

- 表：`payment_entities`（抬头：名称/NPWP/地址/电话/logo/公章）
  → `payment_accounts`（银行/账户名/账号/支行/SWIFT/币种/收款码/默认/启停），
  同主体同币种唯一默认，事务内互斥
- 管理入口：系统设置 → 「收款主体 / 账户」Tab（仅 admin）
- 开票：弹窗选主体+账户，issueInvoice 接 account_id，把主体+账户**快照**进
  customer_quotes 的 invoice_entity_* / invoice_bank_* 列——之后改设置不影响已开发票
- 付款凭证上传早已存在（payments.voucher_path + Orders.tsx 的 VoucherUpload），别重复造

### D. 打印页版式（QuotePrint / InvoicePrint）

- 两页共用 doc-* 类名体系：顶部灰底带（左 logo+公司名 gap 10px / 右 28px 大标题）、
  左客户块 + 右日期列（doc-info-row）、明细表（数字列 .num 右对齐 tabular-nums、
  .center 居中）、右侧合计组、三栏页脚
- 三语：printI18n.ts（cn/en/id），Segmented 切换存 localStorage；
  中文大写金额仅 中文+CNY 显示；发票底部双语条款不随切换（存对儿数据）
- **改版式的正确姿势**：把 printStyles/styles 模板串抽成 css + 静态 mock html，
  headless Chrome 截图看效果再回写（scratchpad 里迭代，别盲改）
- **导出 PDF 的换页（20261221）**：报价单 / 发票 / 合同三页共用 `utils/pdfExport.ts` 的 `exportPaperPdf()`，换页点由 `utils/pdfPages.ts`
  算：不切进任何一行字、表格任何一行、`data-pdf-keep` 标的整块（合计、付款信息、条款、页脚、合同每一条、签字栏）、
  同名 `data-pdf-group` 的几块（表格里的小计 / 税 / 合计行）；续页补印表头；最多为此留半页空白。
  **以前是按 A4 高度死切，金额会被拦腰切成两半**。给这几张单加新块时，想一下要不要标 `data-pdf-keep`；
  别再在页面里自己写按高度切片的代码。送货单是自己量高度分页的，不走这个。测试 `frontend/tests/pdfPages.test.ts`。

### E. 对外货架 / Banner

- 轮播图**数据库驱动**（banners 表），后台「设置→管理横幅」维护；
  内置图源在 frontend/src/assets/shelf-*.png，由
  scripts/data-fixes/seed_shelf_banners.php 复制进 backend/storage/banner/ 并落库
  （幂等；记录已存在时仍覆盖图片文件 = 换图手段）
- **deploy.sh 已含 seed 步骤**，所以换图只需：本地替换 assets 图 → build → push → 服务器 bash deploy.sh
- shelfBanners 接口给图片 URL 带 ?v=<filemtime>（storage 有 30 天强缓存，同名换图靠它破缓存）
- 分类图标映射 CAT_ICONS 按 MRO 13 大类名精确匹配，改分类名要同步改
- 供应商 Excel 导入（vendorImportProductsExcel）支持「图片链接」列自动下载入库；
  模板见会话产物，表头按 aliasMap 包含式匹配，images 别名必须排在 name 前
  （name 的别名含「商品」会抢先匹配「商品图片」）

### H. 2026-11 ~ 12 新增的模块（接手必读，都是容易改坏的地方）

**1. 分公司隔离（2026-12-03）—— 最容易改出事故的一块，先读 `backend/includes/branch.php` 顶部注释**

- 雅加达总部（branch 1）和三宝垄分公司（branch 2）。**供应商、商品库全公司共享；客户及跟着客户走的一切
  （商机、报价、订单、收款、发票、送货单、进线、工作计划）按 `customers.branch_id` 隔开**，互相看不到。
- 管理员 / 财务看全公司，页面右上角可切「全部 / 雅加达 / 三宝垄」（前端放在 `X-Branch` 请求头里）。
  其他账号锁死在 `users.branch_id`。`users.is_branch_manager = 1` 是分公司负责人：本分公司内不受「销售只算自己客户」限制。
- 两道闸，**新加接口时两道都要想**：
  1. 列表 / 统计类：SQL 里必须拼 `branchCustSql()` / `branchColSql()` / `branchUserSql()`，否则会把另一个分公司的数据列出来；
  2. 按 id 取 / 改单条：把 action 登记到 `BRANCH_ID_ENTITY`（入参叫 `customer_id` / `inquiry_id` / `quote_id` / `order_id` 的会自动查）。
- 单号前缀：三宝垄是 `SMXQ` / `SMBJ` / `SMSO`、送货单 `SM-`；发票号、客户编号全公司统一。生成单号一律走现有的 `nextNo()` 系列。
- 税票登记是雅加达统一做的，`listTaxInvoices` / `markTaxInvoice` 故意不过分公司这道闸。
- **开了「可登记税票」的账号只读看全公司（2026-12-17）**：开税票要看商机明细和客户的税卡资料，所以 `users.can_tax_invoice = 1`
  的账号调 `BRANCH_READ_ALL_ACTIONS` 里的接口（商机 / 报价 / 订单 / 送货单 / 客户的列表和详情）时不分公司；其余接口照旧锁在自己分公司，
  **改不了别的分公司的任何东西**。这张清单只许放纯读取的接口，会落库的一律不许加。`backend/tests/branch_read_all_test.php` 守着这条。
- 改完用 `backend/tests/_call.php` 在库的副本上验证：拿一个三宝垄账号去调雅加达的数据，必须 403。

**2. 确认到账才算成交（11-12）**：`orders.deal_confirmed_at` 非空才是成交，统计口径统一用 `dealWonSql()`，不要手写。确认时还要选钱是怎么付的，见第 14 条。

**3. 报价单锁定（11-12 / 11-26）**：发出、开单后锁定；管理员和 `users.can_edit_locked_quote = 1` 的账号能改（要写原因、留修改记录）。
从对比表「重新生成报价单」会连订单、发票一起删，只许管理员。

**4. 税票登记（11-27）**：`handlers/tax_invoice.php`。客户侧 / 供应商侧两个清单，只点按钮不填号；
上线时间之前的老单统一算已处理；对私付款默认无需开票；登记后金额变了提示重开。

**5. 送货单 SURAT JALAN（12-01）**：`handlers/delivery_note.php` + `DeliveryNotePrint.tsx`。手动点才生成，
一张订单可多张；单子上**绝不带价格 / 成本 / 供应商**；分页是自己量高度装的（每页带表头、签字栏不拆）。

**6. 发票下方可改条款（12-09）**：`handlers/doc_terms.php`。结算方式 / 交货期 / 交货地 按单存在 `customer_quotes.doc_terms`，
常用写法固定译法，自由文本走 AI 翻译。
交货地的默认 12-19 起是「送货到客户指定地址」（以前是「工厂自提」）。**默认值按开票时间分**：改之前开出去、没单独改过的发票仍印「工厂自提」
（`docTermDefaults()` ↔ `utils/docTerms.ts`，两边时间点必须一样）。以后再换默认，照这个办法加时间点，别直接改常量——已开的发票会跟着变。
中文句尾去句号用 `_docTermStripDot()`，不要用 `rtrim($s, '。.')`（按字节删，会把「址」这类字削成乱码）。测试 `backend/tests/doc_terms_test.php`。

**7. 备份 / 删除保护（11-25）**：删客户、删供应商有保护（名下有单不许删）；数据库定时备份见上面部署一节。

**8. 运费分摊 / 含税价（12-16 ~ 12-30）**：规则全在最上面「金额红线」和 `backend/includes/freight.php`、`price_basis.php` 的文件头。
老单子不会自己变，要在「修改报价单」或「设置运费」里保存一次才按新规则重算；实在凑不平的（比如只有一行 3 个、运费除不尽）仍会留零头，编辑页标「含零头」。
页面上换口径的按钮是 `pages/inquiry/PriceBasis.tsx` 的 `PriceBasisSwitch`：表里已经有价时会问「换算」还是「数字不变」（当初填的就是含税价、只是没选），
报价页的切换走 `setInquiryPriceBasis`（只动商机和供应商报价，不动已生成的报价单）。以前 ÷ 1.11 填的单子，两个页面都会提示一键换成含税价（`grossSnap` 还原成当初的整数）。
测试：`backend/tests/price_basis_test.php`、`frontend/tests/priceBasis.test.ts`。

**9. 成本与毛利核算，内部版和客户版分开（12-17）**：规则写在 `backend/includes/costing.php` 文件头，前端同一套在 `utils/costing.ts`。
- **只按毛利算，没有「加价率」这一项**：毛利额 = 报价金额 − 成本金额；毛利率 = 毛利额 ÷ 报价金额；整单毛利率 = 毛利额合计 ÷ 报价合计（不是各行平均）。
  报价单价用分摊运费**之前**的 `sell_price`（运费不算利润），按不含税算。
- **没填成本就是没填，不当 0 算**：`cost_price` 空 / 0 = 未填；历史导入、快速开票、散客报价建单时自动写的「成本价 = 售价」也算未填
  （`COSTING_PLACEHOLDER_TYPES`）。有一行没填，整单的成本合计和毛利就不出数。**不要为了让老单有数去批量改历史数据。**
- **给客户的出口只能走客户版**：报价单 / 发票打印页带 `view=customer` 调 `getCustomerQuote`，合同打印页的 `getContract` 同理，
  服务端 `quoteCustomerView()` / `orderCustomerView()` 直接去掉成本、毛利、供货来源、返佣——不是靠前端不显示。
  新加内部字段、新加给客户的页面或导出时，记得走这两个函数；`backend/tests/costing_test.php` 会扫字段名和数字。
- **补成本用 `saveQuoteCosts`**（商机「对客报价」里每张报价单下面的「内部核算（不对客户显示）」）：只改成本单价，不动售价、总额、发票、订单金额，
  锁定 / 已开票的单也能填。
  **「修改报价单」里只改了成本也一样（20261223）**：后端 `quoteCostOnlyChanges()` 逐行比客户看得到的每一项（行数、顺序、品名、规格、单位、数量、单价、
  品牌型号、货期、备注、运费方式和金额），全没变就只存成本（`quoteSaveCosts()`，和 `saveQuoteCosts` 同一个写法）：不重算运费、不作废发票、不用填原因、
  不记修订；有任何一项变了才走完整修改。前端 `EditQuoteItemsButton` 同一个判断，用来提示和决定要不要填原因。测试 `backend/tests/cost_only_edit_test.php`。
- 订单没有自己的明细表，订单的明细就是报价单的明细，所以订单列表 / 详情的毛利是按报价明细实时算的（`listOrders` / `getOrder` 的 `costing`）。
- 导出：报价单打印页有 PDF / 图片 / Excel（客户版，6 列）；内部版 Excel 在「内部核算」里单独一个按钮，文件名和第一行都写着不要发给客户。

**10. 客户进度页 + 发货跟踪（12-18）**：`handlers/track.php`（文件头写着红线）、`pages/TrackPage.tsx`、`pages/DrivePage.tsx`、`pages/inquiry/DeliveryTracking.tsx`。
- 客户链接 `/p/track/<token>`：一个商机一条（`track_links`），免登录。报价（哪些已出价、哪些还在问）→ 付款（只读 `deal_confirmed_at`）→ 备货 → 配送 → 签收，中文 / 印尼语。
- 司机链接 `/p/drive/<token>`：一车货一条（`shipments`），发给供应商或司机，填车牌、点进度、共享位置、拍照，默认印尼语。进度只能往前点，没车牌不能出发。
- 后台入口：商机「概览」右上角「客户进度链接」；商机第 4 步「交付流程」里的「客户进度链接」「发货跟踪」。
- 🔴 客户链接给的数据在服务端就裁好了：只走 `quoteCustomerView()` + `_quoteCustomerLine()`，**不带**成本 / 毛利 / 供应商 / 内部备注 / 收款账户 / 税号；
  报价单「已发送 / 已确认」才给价格。司机离第一次定位 3 公里以后客户才看得到位置，到了就不再给。发车前拍的照片、`visible = 0` 的说明只给自己人看。
  给客户页加字段之前先想这一条，`backend/tests/track_test.php` 会扫一遍。
- **客户页直接看司机在哪（20261225）**：两种来源，都是地图直接嵌在页面里，不用再点别的链接（`components/DriverMap.tsx`、`utils/driverMap.ts`）。
  - 叫的拉拉木（Lalamove）：跟单把 App 里分享出来的链接贴进「发货跟踪」，点「让客户直接看到司机位置」（`shipments.live_map`，`setShipmentLiveMap`，同时把进度推到「运输中」），
    客户页就嵌拉拉木自己的分享页。**默认不开**：地图上有取货点的图标，会让客户知道货从哪里发的，所以每车都要人点。只在「运输中」给，只认 `share.lalamove.com`。
    页面只露中间地图那一块，上面的状态卡（取货前会写取货点名字）、下面的发货人卡都裁掉了；宽度不能到 600，到了它会换版式把发货人露出来。它改版的话要重新量 `LALAMOVE_CROP`。
  - 司机开了我们的司机页：嵌谷歌地图，3 公里规则照旧。
  - 🔴 **不要写爬虫去读拉拉木的位置**：它的接口要带网页自己算的签名和浏览器指纹（直接请求回 Gateway signature error），是防爬虫的措施，不去破解。要只拿司机坐标、不露取货点，走它的官方接口（开发者账号 + 用接口下单）。
- 这个功能不改报价、订单、收款的任何数据（测试守着）。签收少货 / 破损只显示在这单的「发货跟踪」里，没有另外推送。

**11. 周报（12-18）**：`handlers/weekly_report.php` + `pages/WeeklyReport.tsx`，菜单「周报」（模块 key `weekly`，配过权限矩阵的角色要在系统设置里勾上才看得到）。
- 统计周：周五 20:00 雅加达截止 = 库里北京时间周五 21:00（`WEEKLY_CUTOFF_TIME`）。业绩 = 这一周 `deal_confirmed_at` 落进来的订单（`dealWonSql`），金额 `orders.total_amount`。
- 毛利只算有真实成本的单：没填成本、每行成本都等于售价（毛利正好 0，多半是把客户价当供应商价录了）的单单独列「要补成本」，不当 0 算；「我方承担」的运费从毛利里扣。
- 谁的客户：从谁的进线转化来（`leads.converted_customer_id`）算谁的，否则算客户负责人。进线按进线日期算周，当天录的精确到录入时间。
- 只读接口；销售账号只看自己名下的客户和自己的进线。测试 `backend/tests/weekly_report_test.php`。

**12. 进线跟进改成表格（12-18）**：`handlers/lead.php` 末尾「进线表格」一节 + `pages/Leads.tsx` + `utils/leadSheet.ts`。
- 原来的九步流程、红色待办、超时提醒**不再用了**（团队实际一直在共享表格里记）。老的表（`lead_steps` / `lead_follows`）和老接口都留着没删，
  老进线第一次打开页面时自动并进表格（`_leadAdoptLegacy`，幂等，不动老字段）。不要再往九步流程上加功能。
- 一个负责人一个标签页（`leads.sheet`，如「小王客户」），固定列后面是 状态1、状态2…（`leads.status_notes`，JSON 数组，一次跟进一格）。
  **一次只存一格**（`saveLeadCell`），所以两个人同时改同一行的不同格子不会互相盖掉；页面每 20 秒自动刷新。
- 同一个分公司里所有人都能看、能改所有标签页（它就是一张共享表）；分公司之间照旧隔开。批量导入（`importLeadRows`）只许管理员。
- 标签页叫「某某客户」，这一页新加的行在周报里算到叫「某某」的同事名下（`_leadSheetOwner`）。周报对表格里的进线看「最新状态」和需求标签，不看九步进度。
- 🔴 进线数据是真实客户资料：只通过页面上的「导入」进库，**不要把导入文件、截图、任何一条真实进线提交进仓库**（测试里用的都是编的）。
- 测试：`backend/tests/lead_sheet_test.php`、`frontend/tests/leadSheet.test.ts`。

**13. 供应商成交（12-24）**：`handlers/supplier_deal.php`（文件头写着口径）+ `pages/SupplierDeals.tsx`、`pages/supplierDeals/*`、`utils/bankStatement.ts`，菜单「供应商成交」。
- 用途：年底跟供应商谈条件（每家成交多少、什么品类、最大的一单是什么货），以及供应商报价时查以前买过什么价。
- **成交额 = 银行实际付出去的钱 − 退回来的**，不是系统成本加出来的（早期的单没录真实成本，很多货记在「什么都能找」的那家供应商名下）；「客户直付工厂」的单按订单含税金额另算进来。单价一律不含税。
- 一单 = 对到同一张报价单的几笔付款；没对上的一笔算一单，当天有一笔正好顶到银行单笔上限 2.5 亿的，当天几笔合一单；一笔付了几张单的（月结）放在 `parts` 里拆开算。按金额和日期推的单 `link_mode = guess`，页面标「待核对」。
- 自动对单 `_sdAutoLink`：付款 = 成本 ×1.11（或正好等于成本）误差 5 盾以内，而且只有一张单对得上才填；一行货只对一笔付款；付款早于建商机的不算；
  很整的数（30 万、125 万）谁都可能凑巧，只认写明是这家供应商的行。几行凑起来的金额很容易凑巧相等，**不要放宽成「任意几行相加」**。
- 🔴 流水里有工资、税、余额：文件只在浏览器里解析，只把供应商的行发上来，不算供应商的户名只存「不算」这个标记，不存金额。改导入时守住这一条。
- 🔴 权限和别的模块相反：默认只有管理员，其他角色要在「权限管理」里明确勾上才能看（`roles.ts` 的 `optIn` ↔ 后端 `_sdGuard`）；导入和修改只许管理员。
- 只写自己的四张表（`supplier_payees` / `supplier_payments` / `supplier_purchase_lines` / `supplier_deal_batches`），不改订单、报价、收款、成本。户名对照和金额只在数据库里，**不要写进代码、测试、提交说明**（测试里全是编的）。
- 测试：`backend/tests/supplier_deal_test.php`、`frontend/tests/bankStatement.test.ts`。

**14. 确认到账分 对公 / 对私 / 人民币（12-24）**：`handlers/deal_confirm.php`（文件头写着规则）+ `pages/inquiry/PayFields.tsx`、`components/CorpTodo.tsx`、`utils/payVia.ts`。
- 起因：有的客户先付私账或人民币，过一阵再对公转过来。这种照样是成交，业绩和毛利按「确认到账」那天算进当周；**对公的钱后来到了不改 `deal_confirmed_at`，不会再算一次**。
- `orders.deal_pay_via` = 钱实际怎么进来的；`customer_quotes.payment_channel` = 开单时约定的（决定印哪个账户、加不加 PPN）。**两回事，别混用。** 上线前确认的老单 `deal_pay_via` 为空，不要批量回填。
- `orders.corp_state`：`wait` 等客户对公转账 → `done` 转过来了 / `none` 不用补。提醒清单 `dealCorpTodo()` 分两步：催对公 → 对公到了催开税票，税票登记完才消失。
  工作台顶上、商机管理的「催对公 / 开税票」按钮、周报「下周要做的事」用的是同一份。只在系统里提醒，不发企业微信。
- 确认时：说好对公的单不预选，必须自己点（预选成对公会漏掉要催的）；说好走私账的单默认「不用补对公」；说好对公、加了 PPN 的单选「不用补」要写原因。
- 税票登记跟着走（`_taxDefault`）：`wait` → 客户侧「等对公」；`done` → 未开；`none` → 无需开票；人工登记过的照旧优先。
- 改付款情况走 `saveDealPay`，只动这几个字段、每次进 `deal_confirm_logs`；负责人、管理员、能登记税票的账号能改（所以在 `BRANCH_GUARD_EXEMPT` 里，权限在 handler 内判断）。
- 这几个字段不给客户看：已加进 `COSTING_INTERNAL_ORDER_FIELDS`。测试 `backend/tests/deal_pay_via_test.php`、`frontend/tests/payVia.test.ts`。

**15. 数字员工连接窗（12-29）**：`frontend/public/staff-bridge.html`，一个独立的静态小页面，不进前端打包，不改任何现有功能。
- 跟单员在自己的「我的随身本」页面（claude.ai 上的私人页面）点「连上系统」时打开它，用本人已登录的账号替那个页面查单、建草稿。token 不出这个小窗。
- 🔴 只认写死的那一个来源（`PAGE`），别的网站发来的消息一律不理；只放行 `READ` / `WRITE` 名单里的 action。能写的只有：建商机、给**这个小窗刚建的**商机派供应商和生成报价草稿、新建送货单、加一行进线。
- 🔴 名单里不许加：发送给客户、确认到账、作废、删除、改旧单、改权限、改设置。权限照旧由后端按账号管，这里不多给。
- 改了上面这些 action 的参数或返回，记得这里也在用。拿掉：删 `frontend/public/staff-bridge.html` 和 `frontend/dist/staff-bridge.html` 即可。

**16. AI 识别（12-30 重做）**：规则都在 `backend/includes/ai_read.php`（文件头必读），接口在 `handlers/ai.php`；页面 `pages/inquiry/AiQuoteReader.tsx`、`utils/aiImage.ts`。
- 起因：同事填成本价，单位「个」认成「米」、单价认错。线上实测（编的 24 行报价单）：拍照的图单价只对 2 行。三个原因：设置里一直存着 2024 年的 `gpt-4o-mini`；
  那一代模型收图先把短边压到 768 像素；印尼写法 `12.500` 在表格直读里被当成 12.5。
- 用哪几个模型（12-31 定的，要求是「性价比最高，但一定要少出错」）：
  | 常量 | 现在是 | 干什么 |
  |---|---|---|
  | `AI_READ_MODEL` | `gpt-6.2-sol` | 主读。抄字最稳，比最贵的 astra 错得还少 |
  | `AI_CHECK_MODEL` | `gpt-6.1-terra` | 同一张图独立再读一遍（同时发），两遍不一样的行标黄 |
  | `AI_JUDGE_MODEL` | `gpt-6.3-astra` | 平时不用。两遍的单价 / 数量对不上（图糊）才请它看第三遍，三遍里两遍一样的算数，照样标黄；复核那遍没回来时也由它补 |
  | `AI_TEXT_MODEL` | `gpt-6.1-terra` | 翻译、合同条款、发票条款、短视频文案 |

  普通照片一张约 1.5～2 美分，糊到要看第三遍的约 5～7 美分，45 行物品翻一次约 1.2 美分。比较的数字写在 `ai_read.php` 的常量注释里。
  - **换模型只改这几行常量，先在线上比一遍**：管理员的请求带 `X-Ai-Try: read=…; check=…|off; judge=…|off; text=…`，只管这一次请求、不动设置，
    响应头 `X-Ai-Usage` 回各模型用了多少 token。拿编的单子比「认错几行、没标出来几行、多少钱」，别只看名气和价钱。
  - 参数差别由 `_aiBuildPayload()` 处理；账号没开通、太忙时按 `AI_FALLBACK_MODELS` 往下换，并告诉前端（名单里不放旧模型：宁可报错重试，也不要闷声用一个会认错价的）。
- 两遍不一样、单价 × 数量 ≠ 金额、单位口径不同、数量和询价不同、单价小得离谱的行，都放进 `doubts`，页面标黄，保存前再问一句；只读到一遍的页会说「没有第二遍可以对」。
  🔴 AI 不可能次次对，**拿不准的行必须标出来**，别为了界面清爽、也别为了省钱把核对去掉。
- 🔴 数字、单位让 AI 照抄原文，换算只走 `_aiNum()` / `_aiQty()`（印尼盾 `12.500` = 12500，人民币 `12.500` = 12.5）。别处不要自己 `(float)` 报价单上的数。
  整张按「千」写的（微信里「弯头 12.5」）由 `_aiScaleThousands()` 乘 1000；报价单上单独写的运费、不同的币种会在提示里说，**不替人改**。
- 本公司常用品名只给复核那遍看，不给主读：给了主读，字糊的时候会往常用品名上靠（「防滑手套」读成「防割手套」，两样货）。
- 「指定供应商」窗口识别完只勾这张报价单上有的行；已经定了别家供货的行只填价、不自动勾。
- 上传前页面先整理图片：长截图切段（切口找空白处）、相机原图缩小。小图放大、锐化都试过，没有用，别再加。多张图每张单独问、同时问，后面几张会带上第一张当表头。
- 🔴 **等 AI 之前必须关掉查询的游标**（`$st->fetch()` 之后 `$st->closeCursor()`）：不关会一直占着读事务，等 AI 的十几秒里只要别人存过东西，
  这边再写就直接报 database is locked，整次识别白做。测试第 10 节会扫一遍所有用到 AI 的函数。
- **翻译、文案（20261231）**：物品名（报价单 / 发票 / 服务费单选印尼语、英文时）、合同条款、发票条款、短视频文案，用 `AI_TEXT_MODEL`，
  系统设置「文字模型」留空就用它。以前设置里一直存着 `gpt-4o-mini`：45 行物品翻印尼语只翻了 9 行就停。已经翻好、确认过的译名不会因为换模型重翻。
  - 哪个词老翻错，加到 `translate.php` 的 `_transSystemPrompt()` 里「Yang sering salah / Often mistranslated」那一行，或者加进术语表，比换贵的模型管用。
  - 三个模型设置平时都留空，换模型只改 `includes/ai_read.php` 里的常量；**功能代码里不许写死模型名**（测试第 9 节会扫）。
  - 几十上百行分批翻的，用 `_aiCallMany()` 同时发；别改回一批一批排队等，会超时。
- 识别只返回结果，不落库；三个入口：新建商机（客户清单）、「代录入报价」、「指定供应商」（成本价）。每次用了什么模型、几秒、标黄几行，记在 `op_logs`。
- 测试 `backend/tests/ai_read_test.php`、`frontend/tests/aiImage.test.ts`（都不联网）。换模型以后要拿几张编的报价单在线上实际识别一遍再说好不好。

### F. 数据操作规范

- 一律 PHP 脚本放 scripts/data-fixes/，幂等 + 无参 dry-run + --apply 真执行
- 脚本里显式 `PRAGMA foreign_keys = ON`（SQLite 默认关，不开则级联删除不生效留孤儿）
- 级联链：customer_quotes → orders → contracts/payments/commissions，删报价前先想清楚

### G. 高频踩坑（新增）

- **浏览器缓存**：index.html 是 no-cache 没问题，但用户长开的旧标签页不会自己刷新；
  "改了没生效"先对比线上 bundle hash（curl index.html 里的 assets/index-*.js）
  和线上包内是否含新字符串，再下结论
- **ProFormSelect / ProForm 组件**脱离 Form 上下文：initialValue、value 顶层 prop
  都不生效，受控要放 fieldProps
- **InputNumber 千位分隔符**统一写法：formatter 正则 + parser 去逗号返回 Number
- 用户消息可能有错别字/语音输入（如"前卫风格福"=千位分隔符），按业务上下文猜，
  猜不准再问
