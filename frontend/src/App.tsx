import { BrowserRouter, Navigate, Route, Routes, useNavigate } from 'react-router-dom'
import { ProLayout } from '@ant-design/pro-components'
import {
  DashboardOutlined,
  FireOutlined,
  TeamOutlined,
  ShopOutlined,
  ShareAltOutlined,
  AccountBookOutlined,
  ProfileOutlined,
  FileSearchOutlined,
  SettingOutlined,
  LogoutOutlined,
  VideoCameraOutlined,
  AppstoreOutlined,
  BarChartOutlined,
  FundOutlined,
} from '@ant-design/icons'
import { Alert, ConfigProvider, Dropdown, Form, Input, Modal, Select, Tag, message } from 'antd'
import { canSwitchBranch, getBranchScope, getBranches, myBranchName, saveBranchInfo, setBranchScope } from './utils/branch'
import zhCN from 'antd/locale/zh_CN'
import { useEffect, useState } from 'react'
import { LockOutlined, UserOutlined } from '@ant-design/icons'
import { api } from './api'
import LoginPage from './pages/Login'
import CustomersPage from './pages/Customers'
import LeadsPage from './pages/Leads'
import SupplierDealsPage from './pages/SupplierDeals'
import SuppliersPage from './pages/Suppliers'
import InquiriesPage from './pages/Inquiries'
import InquiryComparePage from './pages/InquiryCompare'
import QuotePrintPage from './pages/QuotePrint'
import SettingsPage from './pages/Settings'
import DashboardPage from './pages/Dashboard'
import PublicQuotePage from './pages/PublicQuote'
import PublicInquiryPage from './pages/PublicInquiry'
import CalendarPage from './pages/Calendar'
import InvoicePrintPage from './pages/InvoicePrint'
import ContractPrintPage from './pages/ContractPrint'
import DeliveryNotePrintPage from './pages/DeliveryNotePrint'
import ShortVideoPage from './pages/ShortVideo'
import ChannelsPage from './pages/Channels'
import FinancePage from './pages/Finance'
import ServiceFeesPage from './pages/ServiceFees'
import ProductsPage from './pages/Products'
import VendorLoginPage from './pages/VendorLogin'
import VendorPortalPage from './pages/VendorPortal'
import ShelfHomePage from './pages/shelf/ShelfHome'
import ShelfProductPage from './pages/shelf/ShelfProduct'
import ShelfCategoryPage from './pages/shelf/ShelfCategory'
import LiveBoardPage from './pages/LiveBoard'
import WeeklyReportPage from './pages/WeeklyReport'
import TrackPage from './pages/TrackPage'
import DrivePage from './pages/DrivePage'
import WorkPlanButton from './components/WorkPlanButton'
import logoWhite from './assets/logo-white.png'
import { MODULES } from './roles'
import { applyThemeColor, darkChrome, getThemeColor, onThemeChange } from './theme'

function RequireAuth({ children }: { children: JSX.Element }) {
  const t = localStorage.getItem('token')
  if (!t) return <Navigate to="/admin/login" replace />
  return children
}

function RequireVendor({ children }: { children: JSX.Element }) {
  const t = localStorage.getItem('vendor_token')
  if (!t) return <Navigate to="/vendor/login" replace />
  return children
}

function ChangePasswordModal({
  open,
  onClose,
  forced = false,
}: {
  open: boolean
  onClose: () => void
  /** 首次登录强制改密：关不掉，也不给取消 */
  forced?: boolean
}) {
  const [form] = Form.useForm()
  const [submitting, setSubmitting] = useState(false)
  return (
    <Modal
      open={open}
      title={forced ? '首次登录，请先设置你自己的密码' : '修改密码'}
      onCancel={forced ? undefined : onClose}
      closable={!forced}
      maskClosable={!forced}
      keyboard={!forced}
      cancelButtonProps={forced ? { style: { display: 'none' } } : undefined}
      onOk={async () => {
        try {
          const v = await form.validateFields()
          if (v.new_password !== v.confirm) {
            message.error('两次输入的新密码不一致')
            return
          }
          setSubmitting(true)
          await api.post('changePassword', { old_password: v.old_password, new_password: v.new_password })
          message.success('已修改，请重新登录')
          localStorage.clear()
          window.location.href = '/admin/login'
        } catch (e: any) {
          if (e?.errorFields) return
        } finally {
          setSubmitting(false)
        }
      }}
      confirmLoading={submitting}
      destroyOnClose
    >
      <Form form={form} layout="vertical" preserve={false}>
        {forced && (
          <Alert
            type="warning"
            showIcon
            style={{ marginBottom: 14 }}
            message="这是公司发给你的初始密码"
            description="初始密码是通过消息发出来的，路上可能被别人看到。改成只有你知道的密码后才能开始用。"
          />
        )}
        <Form.Item
          name="old_password"
          label={forced ? '初始密码（公司发给你的那个）' : '当前密码'}
          rules={[{ required: true }]}
        >
          <Input.Password prefix={<LockOutlined />} />
        </Form.Item>
        <Form.Item name="new_password" label="新密码（至少 6 位）" rules={[{ required: true, min: 6 }]}>
          <Input.Password prefix={<LockOutlined />} />
        </Form.Item>
        <Form.Item name="confirm" label="确认新密码" rules={[{ required: true }]}>
          <Input.Password prefix={<LockOutlined />} />
        </Form.Item>
      </Form>
    </Modal>
  )
}

function AdminLayout({ themeColor }: { themeColor: string }) {
  const chrome = darkChrome(themeColor)
  const nav = useNavigate()
  const name = localStorage.getItem('name') || 'admin'
  const [pwdOpen, setPwdOpen] = useState(false)
  // 批量开号发的是系统生成的初始密码，本人没改过之前先别放行
  const [mustChangePwd, setMustChangePwd] = useState(false)
  const [companyName, setCompanyName] = useState('星选建材')
  const [perms, setPerms] = useState<Record<string, string[]> | null>(null)
  const role = localStorage.getItem('role') || ''
  // me 接口回来后要重画一次顶部的分公司切换
  const [, setBranchTick] = useState(0)

  useEffect(() => {
    api.get('listSettings').then((r) => {
      const sm: Record<string, string> = Object.fromEntries(
        (r.items || []).map((s: any) => [s.key, s.value]),
      )
      if (sm.company_name) setCompanyName(sm.company_name)
      // 远端主题色同步（其他人改过之后，本机刷新生效）
      if (sm.theme_color && sm.theme_color !== getThemeColor()) applyThemeColor(sm.theme_color)
    }).catch(() => {})
    api.get('getRolePermissions')
      .then((r) => setPerms(r.permissions || {}))
      .catch(() => setPerms({}))
    api.get('me')
      .then((r) => {
        if (Number(r.user?.must_change_pwd) === 1) setMustChangePwd(true)
        // 可改已锁定报价单（账号管理里开关）：每次进系统刷新一次，管理员开通后对方刷新页面就生效
        try { localStorage.setItem('can_edit_locked_quote', Number(r.user?.can_edit_locked_quote) === 1 ? '1' : '0') } catch { /* 写不进就算了 */ }
        // 分公司：有哪些、我属于哪个、能不能切换
        saveBranchInfo(r)
        setBranchTick((n) => n + 1)
      })
      .catch(() => {})
  }, [])

  // 权限矩阵过滤菜单：admin 全量；角色未配置过默认全量
  // 菜单路径带 /admin 前缀，MODULES 存的是不带前缀的模块路径
  const pathAllowed = (path: string) => {
    if (role === 'admin') return true
    const mod = MODULES.find((m) => m.path === path.replace(/^\/admin/, ''))
    const list = perms?.[role]
    if (!mod || !Array.isArray(list)) return !mod?.optIn
    return list.includes(mod.key)
  }

  return (
    <>
    <ProLayout
      title={companyName}
      logo={logoWhite}
      layout="mix"
      fixedHeader
      fixSiderbar
      siderWidth={200}
      token={{
        bgLayout: '#f0f2f5',
        header: {
          colorBgHeader: chrome,
          colorHeaderTitle: '#ffffff',
          colorTextMenu: 'rgba(255,255,255,0.72)',
          colorTextMenuActive: '#ffffff',
          colorTextMenuSelected: '#ffffff',
          colorBgMenuItemHover: 'rgba(255,255,255,0.08)',
          colorTextRightActionsItem: 'rgba(255,255,255,0.85)',
          colorBgRightActionsItemHover: 'rgba(255,255,255,0.08)',
        },
        sider: {
          colorMenuBackground: chrome,
          colorTextMenu: 'rgba(255,255,255,0.68)',
          colorTextMenuActive: '#ffffff',
          colorTextMenuItemHover: '#ffffff',
          colorTextMenuSelected: '#ffffff',
          colorBgMenuItemSelected: themeColor,
          colorBgMenuItemHover: 'rgba(255,255,255,0.06)',
          colorTextMenuSecondary: 'rgba(255,255,255,0.45)',
          colorMenuItemDivider: 'rgba(255,255,255,0.08)',
        },
        pageContainer: {
          colorBgPageContainer: '#f0f2f5',
        },
      }}
      route={{
        path: '/admin',
        routes: [
          { path: '/admin/dashboard', name: '工作台', icon: <DashboardOutlined /> },
          { path: '/admin/weekly', name: '周报', icon: <BarChartOutlined /> },
          { path: '/admin/leads', name: '进线跟进', icon: <FireOutlined /> },
          { path: '/admin/customers', name: '客户管理', icon: <TeamOutlined /> },
          { path: '/admin/inquiries', name: '商机管理', icon: <FileSearchOutlined /> },
          { path: '/admin/suppliers', name: '供应商管理', icon: <ShopOutlined /> },
          { path: '/admin/supplier-deals', name: '供应商成交', icon: <FundOutlined /> },
          { path: '/admin/products', name: '商品库', icon: <AppstoreOutlined /> },
          { path: '/admin/channels', name: '渠道管理', icon: <ShareAltOutlined /> },
          { path: '/admin/finance', name: '财务管理', icon: <AccountBookOutlined /> },
          // 服务费：不是建材收入，单独板块。故意不进 MODULES 权限矩阵 —— 所有人都能看、都能开
          { path: '/admin/service-fees', name: '服务费', icon: <ProfileOutlined /> },
          // 客户报价 / 订单履约已并入「商机管理」的步骤流程，菜单与路由均已下线；
          // 详情组件（QuoteDetail / OrderDetail）仍由商机步骤内复用
          { path: '/admin/short-video', name: '短视频矩阵', icon: <VideoCameraOutlined /> },
          { path: '/admin/settings', name: '系统设置', icon: <SettingOutlined /> },
        ].filter((r) => pathAllowed(r.path)),
      }}
      menuItemRender={(item, dom) => (
        <a onClick={() => nav(item.path!)}>{dom}</a>
      )}
      actionsRender={() => [
        // 分公司（20261203）：管理员 / 财务可以切「全部 / 雅加达 / 三宝垄」，切完整页刷新，所有列表和工作台只算那一家；
        // 其他账号只显示自己属于哪个分公司
        canSwitchBranch() && getBranches().length > 1 ? (
          <Select
            key="branch"
            size="small"
            value={getBranchScope()}
            style={{ width: 132, padding: 0 }}   // padding 0：ProLayout 给顶栏每一项加 6px 上下内边距，会把下拉框压扁一半
            popupMatchSelectWidth={false}
            options={[{ value: 0, label: '全部分公司' }, ...getBranches().map((b) => ({ value: b.id, label: b.name }))]}
            onChange={(v) => { setBranchScope(Number(v)); window.location.reload() }}
          />
        ) : myBranchName() && getBranches().length > 1 ? (
          <Tag key="branch" color="blue" style={{ marginInlineEnd: 0 }}>{myBranchName()}</Tag>
        ) : null,
        <WorkPlanButton key="workplan" />,
      ].filter(Boolean)}
      avatarProps={{
        size: 'small',
        title: name,
        render: (_, dom) => (
          <Dropdown
            menu={{
              items: [
                {
                  key: 'pwd',
                  icon: <UserOutlined />,
                  label: '修改密码',
                  onClick: () => setPwdOpen(true),
                },
                {
                  key: 'logout',
                  icon: <LogoutOutlined />,
                  label: '退出登录',
                  onClick: () => {
                    localStorage.clear()
                    nav('/admin/login')
                  },
                },
              ],
            }}
          >
            {dom}
          </Dropdown>
        ),
      }}
    >
      <Routes>
        <Route path="/" element={<Navigate to="/admin/dashboard" replace />} />
        <Route path="dashboard" element={<DashboardPage />} />
        <Route path="weekly" element={<WeeklyReportPage />} />
        <Route path="leads" element={<LeadsPage />} />
        <Route path="customers" element={<CustomersPage />} />
        <Route path="suppliers" element={<SuppliersPage />} />
        <Route path="supplier-deals" element={<SupplierDealsPage />} />
        <Route path="products" element={<ProductsPage />} />
        <Route path="channels" element={<ChannelsPage />} />
        <Route path="finance" element={<FinancePage />} />
        <Route path="service-fees" element={<ServiceFeesPage />} />
        <Route path="inquiries" element={<InquiriesPage />} />
        <Route path="inquiries/:id/compare" element={<InquiryComparePage />} />
        <Route path="short-video" element={<ShortVideoPage />} />
        <Route path="calendar" element={<CalendarPage />} />
        <Route path="settings" element={<SettingsPage />} />
      </Routes>
    </ProLayout>
    <ChangePasswordModal
      open={pwdOpen || mustChangePwd}
      forced={mustChangePwd}
      onClose={() => setPwdOpen(false)}
    />
    </>
  )
}

export default function App() {
  const [themeColor, setThemeColor] = useState(getThemeColor())
  useEffect(() => onThemeChange(setThemeColor), [])

  return (
    <ConfigProvider
      locale={zhCN}
      theme={{
        token: {
          colorPrimary: themeColor,
          colorLink: themeColor,
          colorInfo: themeColor,
          borderRadius: 4,
        },
      }}
    >
    <BrowserRouter>
      <Routes>
        {/* 电子货架（公开，PC/H5 自适应） */}
        <Route path="/" element={<ShelfHomePage />} />
        <Route path="/c/:name" element={<ShelfCategoryPage />} />
        <Route path="/item/:id" element={<ShelfProductPage />} />

        {/* 公开路由（无需登录） */}
        <Route path="/p/quote/:token" element={<PublicQuotePage />} />
        <Route path="/p/inquiry" element={<PublicInquiryPage />} />
        {/* 客户进度页 / 司机发货页（20261218）：免登录，凭 token */}
        <Route path="/p/track/:token" element={<TrackPage />} />
        <Route path="/p/drive/:token" element={<DrivePage />} />
        <Route path="/quotes/:id/print" element={<QuotePrintPage />} />
        <Route path="/quotes/:id/invoice" element={<InvoicePrintPage />} />
        <Route path="/service-fees/:id/print" element={<InvoicePrintPage service />} />
        <Route path="/contracts/:id/print" element={<ContractPrintPage />} />
        <Route path="/delivery-notes/:id/print" element={<DeliveryNotePrintPage />} />

        {/* 供应商门户 */}
        <Route path="/vendor/login" element={<VendorLoginPage />} />
        <Route
          path="/vendor/*"
          element={
            <RequireVendor>
              <VendorPortalPage />
            </RequireVendor>
          }
        />

        {/* 管理后台 */}
        <Route path="/login" element={<Navigate to="/admin/login" replace />} />
        <Route path="/admin/login" element={<LoginPage />} />
        {/* 订单直播大屏免登录版：链接里带 key（登录后在大屏 ⚙ 复制），数据走 liveBoardShared */}
        <Route path="/live" element={<LiveBoardPage />} />
        {/* 订单直播大屏：登录态但不套后台壳（手机竖屏拍短视频用），比 /admin/* 更具体所以优先命中 */}
        <Route
          path="/admin/live"
          element={
            <RequireAuth>
              <LiveBoardPage />
            </RequireAuth>
          }
        />
        <Route
          path="/admin/*"
          element={
            <RequireAuth>
              <AdminLayout themeColor={themeColor} />
            </RequireAuth>
          }
        />
        <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
    </BrowserRouter>
    </ConfigProvider>
  )
}
