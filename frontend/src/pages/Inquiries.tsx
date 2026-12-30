import { useEffect, useRef, useState } from 'react'
import {
  ActionType,
  ModalForm,
  PageContainer,
  ProColumns,
  ProFormDateTimePicker,
  ProFormSelect,
  ProFormText,
  ProFormTextArea,
  ProTable,
} from '@ant-design/pro-components'
import { Alert, Button, DatePicker, Drawer, Dropdown, Form, InputNumber, Input, Modal, Popover, Radio, Space, Spin, Steps, Switch, Table, Tag, Tooltip, Typography, Upload, message } from 'antd'
import { PlusOutlined, SendOutlined, FileDoneOutlined, EditOutlined, PictureOutlined, FileExcelOutlined, CopyOutlined, LockOutlined, GlobalOutlined, StopOutlined, DownOutlined, DownloadOutlined } from '@ant-design/icons'
import { useLocation, useNavigate } from 'react-router-dom'
import dayjs from 'dayjs'
import { api } from '../api'
import { copyText } from '../utils/copyText'
import CustomerCodeSearch from '../components/CustomerCodeSearch'
import { OrderDetail, ORDER_STATUS } from './Orders'
import { customerCellMergeWithClass, customerRowClass, groupByCustomer } from '../utils/groupByCustomer'
import InquiryComparePage from './InquiryCompare'
import IssueInvoiceButton from './IssueInvoiceButton'
import SendQuoteButton from './SendQuoteButton'
import SupplierQuoteActions from './SupplierQuoteActions'
import { isQuoteExpired, quoteStatusTag, quoteValidUntilText } from '../utils/quoteLifecycle'
import EditQuoteItemsButton from './EditQuoteItemsButton'
import QuoteLeadTimeButton from './QuoteLeadTimeButton'
import { DragHandle, OrderNoInput, dndStyles, reorder, useRowDnd } from '../utils/rowDnd'
import SupplierBreakdown, { SupplierTags } from './SupplierBreakdown'
import DispatchModal, { DispatchCoverageHint } from './DispatchModal'
import ItemImage, { hasAnyImage } from '../utils/ItemImage'
import { DealConfirmButton, DealConfirmLogs, DealLastAction, canOperateDeal, channelLabel } from './inquiry/DealConfirm'
import { CorpTodoButton } from '../components/CorpTodo'
import { OpenOrderModal, PaymentPicker, normChannel, useActiveAccounts, channelDefaults } from './inquiry/DealTerms'
import type { PaymentValue } from './inquiry/DealTerms'
import { PayLine } from './inquiry/PriceBasis'
import { amountShown, inclOn, priceFactor, priceShown } from '../utils/priceBasis'
import { freightCharged } from '../utils/freight'
import FactoryRebatePanel from './inquiry/FactoryRebate'
import { AppendQuoteItemsButton, QuoteAppendPanel, canEditLockedQuote, isQuoteLocked } from './inquiry/QuoteAppend'
import QuoteFreightButton, { freightTagText } from './inquiry/QuoteFreight'
import { ItemTranslateButton } from './inquiry/ItemTranslate'
import { ProfitCell, QuoteCostingPanel } from './inquiry/QuoteCosting'
import DeliveryTracking, { TrackLinkBox } from './inquiry/DeliveryTracking'

/**
 * 从粘贴事件里取文件（20261126）：微信 / 截图工具复制的图片、从文件夹复制的 PDF / Excel 都算。
 * 取到就拦住默认粘贴并返回文件；只是普通文字则返回 null，照常粘进文本框。
 */
function pastedFile(e: React.ClipboardEvent): File | null {
  const cd = e.clipboardData
  const items = Array.from(cd?.items || [])
  // 从 Excel / Word 复制表格时，剪贴板里既有文字又带一张表格截图 —— 这种按文字处理，别当成图片去识别
  const types = Array.from(cd?.types || [])
  if ((cd?.getData('text/plain') || '').trim() && (types.includes('text/html') || types.includes('text/rtf'))) return null
  const it = items.find((x) => x.kind === 'file')
  const f = it?.getAsFile()
  if (!f) return null
  e.preventDefault()
  // 截图粘贴进来文件名都是 image.png，补个时间免得看不出是哪张
  const ext = (f.type.split('/')[1] || 'png').replace('jpeg', 'jpg')
  return f.name && f.name !== 'image.png' ? f : new File([f], `粘贴的图片-${Date.now()}.${ext}`, { type: f.type })
}

function fmtAmt(cur: string, n: number): string {
  if (cur === 'CNY') return `¥${Math.round(n).toLocaleString()}`
  if (Math.abs(n) >= 1e9) return `Rp ${(n / 1e9).toFixed(1)}B`
  if (Math.abs(n) >= 1e6) return `Rp ${(n / 1e6).toFixed(n % 1e6 ? 1 : 0)}jt`
  return `Rp ${Math.round(n).toLocaleString()}`
}

/** 印尼增值税率，不让手填。税点三种：填不含税价另加、填含税价（已在里面，20261230）、不加税 */
const VAT_PCT = 11

/** 秒 → 「3天2小时」这种好读的时长；不足 1 分钟按刚刚算 */
function humanDuration(sec: number): string {
  const s = Math.max(0, Math.floor(sec))
  if (s < 60) return '刚刚'
  const d = Math.floor(s / 86400)
  const h = Math.floor((s % 86400) / 3600)
  const m = Math.floor((s % 3600) / 60)
  if (d > 0) return h > 0 ? `${d}天${h}小时` : `${d}天`
  if (h > 0) return m > 0 ? `${h}小时${m}分` : `${h}小时`
  return `${m}分钟`
}

/**
 * 状态标签 + 已停留时长；悬浮拉一次完整流转（各阶段耗时）。
 * 列表本身只带 status_since，避免每行都查一遍日志表拖慢列表。
 */
function StatusWithDuration({
  inquiryId,
  color,
  text,
  since,
}: {
  inquiryId: number
  color?: string
  text: string
  since?: string
}) {
  const [flow, setFlow] = useState<any[] | null>(null)
  const [loading, setLoading] = useState(false)

  const load = async () => {
    if (flow !== null || loading) return
    setLoading(true)
    try {
      const r = await api.get('getInquiryStatusFlow', { id: inquiryId })
      setFlow(r.items || [])
    } catch {
      setFlow([])
    } finally {
      setLoading(false)
    }
  }

  const stayed = since ? (Date.now() - new Date(since.replace(' ', 'T')).getTime()) / 1000 : 0

  return (
    <Popover
      trigger="hover"
      onOpenChange={(o) => o && load()}
      title="状态流转"
      content={
        <div style={{ width: 300, maxHeight: 320, overflowY: 'auto' }}>
          {loading && <Spin size="small" />}
          {flow && flow.length === 0 && <span className="muted">暂无流转记录</span>}
          {flow &&
            flow.map((f: any, i: number) => {
              const st = STATUS_TAG[f.status]
              return (
                <div
                  key={i}
                  style={{
                    display: 'flex',
                    justifyContent: 'space-between',
                    gap: 12,
                    padding: '4px 0',
                    borderBottom: i < flow.length - 1 ? '1px dashed #f0f0f0' : undefined,
                  }}
                >
                  <span>
                    <Tag color={st?.color} style={{ marginRight: 4 }}>{st?.text || f.status}</Tag>
                    <span style={{ fontSize: 11, color: '#999' }}>{String(f.at || '').slice(5, 16)}</span>
                  </span>
                  <span style={{ fontSize: 12, color: i === flow.length - 1 ? '#fa8c16' : '#666' }}>
                    {humanDuration(f.seconds)}
                    {i === flow.length - 1 && '（至今）'}
                  </span>
                </div>
              )
            })}
        </div>
      }
    >
      <span style={{ cursor: 'default' }}>
        <Tag color={color}>{text}</Tag>
        {since && (
          <div style={{ fontSize: 11, color: '#999', marginTop: 2 }}>已 {humanDuration(stayed)}</div>
        )}
      </span>
    </Popover>
  )
}

const STATUS_TAG: Record<string, { color: string; text: string }> = {
  draft: { color: 'default', text: '草稿' },
  to_dispatch: { color: 'orange', text: '待派单' },
  dispatching: { color: 'processing', text: '派单中' },
  quoted: { color: 'cyan', text: '已收齐报价' },
  delivered: { color: 'blue', text: '已发送客户' },
  pending_payment: { color: 'warning', text: '待付款（未成交）' },
  won: { color: 'success', text: '已成交' },
  closed: { color: 'default', text: '已关闭' },
}

interface Inquiry {
  id: number
  no: string
  customer_id: number
  customer_name?: string
  customer_short_name?: string
  customer_code?: string
  title: string
  status: string
  created_at: string
  items?: any[]
}

export default function InquiriesPage() {
  const ref = useRef<ActionType>()
  const [detailId, setDetailId] = useState<number | null>(null)
  const location = useLocation()
  const [presetCustomerId, setPresetCustomerId] = useState<number | null>(null)
  const [companyName, setCompanyName] = useState('星选建材')
  const [pool, setPool] = useState<'private' | 'public' | 'lost'>('private')
  // 我的 / 全部：销售走全流程，全部商机可见，但默认先看自己手上的
  const [scope, setScope] = useState<'mine' | 'all'>('mine')
  const [inqCounts, setInqCounts] = useState<{ mine: number; all: number }>({ mine: 0, all: 0 })
  const [editBasic, setEditBasic] = useState<any>(null)
  // 列表每刷新一次，「催对公 / 开税票」的数也跟着刷新
  const [listTick, setListTick] = useState(0)

  const setInquiryPool = async (id: number, target: string, reason = '') => {
    await api.post('setInquiryPool', { id, pool: target, reason })
    message.success('已更新')
    ref.current?.reload()
  }

  const markLost = (row: any) => {
    let reason = ''
    Modal.confirm({
      title: `标记流失：${row.title || row.no}`,
      zIndex: 9999,
      content: (
        <Input.TextArea
          rows={3}
          placeholder="流失原因（选填）"
          onChange={(e) => { reason = e.target.value }}
        />
      ),
      okText: '标记流失',
      okType: 'danger',
      onOk: () => setInquiryPool(row.id, 'lost', reason),
    })
  }

  useEffect(() => {
    api.get('listSettings').then((r) => {
      const sm: Record<string, string> = Object.fromEntries((r.items || []).map((s: any) => [s.key, s.value]))
      if (sm.company_name) setCompanyName(sm.company_name)
    }).catch(() => {})
  }, [])

  useEffect(() => {
    const cid = (location.state as any)?.newInquiryCustomerId
    if (cid) {
      setPresetCustomerId(cid)
      window.history.replaceState({}, document.title)
    }
    // 从对比页生成报价后带回来的商机 id：直接打开详情，落在「对客报价」步骤
    const oid = (location.state as any)?.openInquiryId
    if (oid) {
      setDetailId(Number(oid))
      window.history.replaceState({}, document.title)
    }
  }, [location.state])

  const cols: ProColumns<Inquiry>[] = [
    {
      title: '商机编号',
      search: false,
      width: 64,
      render: (_, r: any) => <strong>{r.id}</strong>,
    },
    {
      title: '群编号',
      dataIndex: 'code',
      key: 'code_search',
      hideInTable: true,
      renderFormItem: () => <CustomerCodeSearch />,
    },
    { title: '单号', dataIndex: 'no', hideInTable: true },
    {
      title: '客户群',
      // 20261128：各列收窄，把地方让给「商机名称」；群名太长就换行，不截断
      width: 180,
      search: false,
      render: (_, r: any) => (
        <div>
          <Tag
            color="blue"
            icon={<CopyOutlined />}
            style={{ cursor: 'pointer', whiteSpace: 'normal', wordBreak: 'break-all', marginInlineEnd: 0, verticalAlign: 'bottom' }}
            title="点击复制群编号"
            onClick={() => {
              const code = String(r.customer_code || r.customer_id || '')
              copyText(code)
                .then(() => message.success(`已复制群编号：${code}`))
                .catch(() => message.error('复制失败，请手动复制'))
            }}
          >
            [{companyName}{r.customer_code || r.customer_id}] {r.customer_short_name || r.customer_name || '-'}
          </Tag>
          {r._gs > 1 && (
            <div style={{ fontSize: 11, color: '#1d57e0', marginTop: 2 }}>共 {r._gs} 单</div>
          )}
        </div>
      ),
      onCell: customerCellMergeWithClass,
    },
    {
      title: '商机名称',
      dataIndex: 'title',
      // 给足宽度，名称 / 金额 / 报价状态都要看得全，长了自动换行
      width: 250,
      render: (_, r: any) => (
        <div>
          <Space size={6} wrap>
            <span style={{ fontWeight: 500, wordBreak: 'break-all' }}>{r.title || r.no}</span>
            {r.latest_quote_total > 0 && (
              <Tag color="blue" bordered style={{ marginInlineEnd: 0 }}>
                {fmtAmt(r.latest_quote_currency || 'IDR', Number(r.latest_quote_total))}
              </Tag>
            )}
            {r.latest_quote_status && (
              <Tag color={quoteStatusTag(r.latest_quote_status).color} style={{ marginInlineEnd: 0 }}>
                {quoteStatusTag(r.latest_quote_status).text}
              </Tag>
            )}
            {/* 过期只提示不拦截 —— 列表里也要看得见，否则销售得点进去才知道 */}
            {isQuoteExpired({
              valid_until: r.latest_quote_valid_until,
              deal_status: r.latest_quote_deal_status,
            }) && (
              <Tag color="red" style={{ marginInlineEnd: 0 }}>
                报价已过期
              </Tag>
            )}
          </Space>
          <div style={{ fontSize: 11, color: '#8c8c8c', marginTop: 2 }}>
            {Number(r.items_count || 0)} 项 · {r.no}
            {r.latest_quote_sent_at && ` · 报价发送于 ${String(r.latest_quote_sent_at).slice(0, 10)}`}
          </div>
        </div>
      ),
    },
    {
      title: '状态',
      dataIndex: 'status',
      width: 132,
      valueType: 'select',
      // 筛选只留两项（20261126 老板要求）：未成交 = 除已成交以外的全部。列表里每行的状态标签照旧显示细分状态
      valueEnum: { not_won: { text: '未成交' }, won: { text: '已成交' } },
      render: (_, r: any) => {
        const t = STATUS_TAG[r.status]
        return (
          <div>
            <StatusWithDuration
              inquiryId={r.id}
              color={t?.color}
              text={t?.text || r.status}
              since={r.status_since}
            />
            <DealLastAction deal={r.deal} />
          </div>
        )
      },
    },
    {
      // 确认到账才算成交（20261112）：开单后是待付款，跟单确认客户已付款后点这里。
      // 确认过的下面带一个小标：对公 / 人民币·等对公 / 对公已到（20261224）
      title: '确认到账',
      width: 124,
      search: false,
      render: (_, r: any) =>
        r.deal ? (
          <DealConfirmButton
            deal={r.deal}
            customer={r.customer_short_name || r.customer_name || ''}
            title={r.title || r.no}
            onDone={() => ref.current?.reload()}
          />
        ) : (
          <span style={{ color: '#bfbfbf', fontSize: 12 }}>未开单</span>
        ),
    },
    {
      // 客户税票开了没有（20261127）：只是给销售看的标记，登记在「财务管理 → 给客户开税票」里点
      title: '客户税票',
      width: 84,
      search: false,
      render: (_, r: any) => {
        const t = r.deal?.tax
        if (t === 'done') return <Tag color="green">已开票</Tag>
        if (t === 'wait') return <Tooltip title="客户先付了私账 / 人民币，等对公转过来再开"><Tag>等对公</Tag></Tooltip>
        if (t === 'todo') return <Tag color="orange">未开票</Tag>
        if (t === 'changed') return <Tooltip title="开票后订单金额变了，财务需要重开税票"><Tag color="red">需重开</Tag></Tooltip>
        if (t === 'skip') return <Tag>无需开票</Tag>
        return <span style={{ color: '#bfbfbf' }}>-</span>
      },
    },
    {
      title: pool === 'lost' ? '流失原因' : '负责人',
      width: pool === 'lost' ? 140 : 72,
      search: false,
      render: (_, r: any) =>
        pool === 'lost'
          ? (r.lost_reason || '-')
          : (r.owner_name || r.owner_username || r.creator_name || r.creator_username || '-'),
    },
    {
      title: '创建时间',
      dataIndex: 'created_at',
      width: 96,
      // 顶部的创建时间筛选框去掉了（20261126 老板要求）；列表里这一列照常显示，点表头仍可排序
      search: false,
      sorter: (a: any, b: any) => String(a.created_at || '').localeCompare(String(b.created_at || '')),
      // 日期一行、时间一行，省宽度
      render: (_, r: any) => r.created_at ? (
        <div style={{ lineHeight: 1.35 }}>
          <div>{String(r.created_at).slice(0, 10)}</div>
          <div style={{ fontSize: 12, color: '#8c8c8c' }}>{String(r.created_at).slice(11, 16)}</div>
        </div>
      ) : '-',
    },
    {
      title: '操作',
      valueType: 'option',
      width: 132,
      fixed: 'right',
      render: (_, row: any) => (
        <Space size={10}>
          <a onClick={() => setDetailId(row.id)}>商机详情</a>
        <Dropdown
          menu={{
            items: [
              { key: 'edit', label: '编辑' },
              pool === 'private' ? { key: 'to-public', label: '移入公海' } : null,
              pool === 'public' ? { key: 'claim', label: '认领' } : null,
              pool !== 'lost'
                ? { key: 'lost', label: <span style={{ color: '#fa8c16' }}>标记流失</span> }
                : { key: 'recover', label: '恢复到私海' },
              { type: 'divider' as const },
              { key: 'del', label: '删除', danger: true },
            ].filter(Boolean) as any,
            onClick: ({ key }) => {
              if (key === 'edit') setEditBasic(row)
              else if (key === 'to-public') setInquiryPool(row.id, 'public')
              else if (key === 'claim' || key === 'recover') setInquiryPool(row.id, 'private')
              else if (key === 'lost') markLost(row)
              else if (key === 'del')
                Modal.confirm({
                  title: `删除商机 ${row.no}？`,
                  content: '将同时删除明细、派单、供应商报价、客户报价。该操作不可撤销。',
                  okText: '删除',
                  okType: 'danger',
                  cancelText: '取消',
                  zIndex: 9999,
                  onOk: async () => {
                    await api.post('deleteInquiry', { id: row.id })
                    message.success('已删除')
                    ref.current?.reload()
                  },
                })
            },
          }}
        >
          <a onClick={(e) => e.preventDefault()}>
            操作 <DownOutlined style={{ fontSize: 10 }} />
          </a>
        </Dropdown>
        </Space>
      ),
    },
  ]

  return (
    <PageContainer title="商机管理">
      <ProTable<Inquiry>
        actionRef={ref}
        rowKey="id"
        columns={cols}
        bordered
        scroll={{ x: 1142 }}
        onRow={(r: any) => customerRowClass(r)}
        params={{ pool }}
        // 搜索区默认展开：筛选项（编号/标题/状态/创建时间区间）常用，收起来还要多点一次
        search={{ defaultCollapsed: false, labelWidth: 'auto' }}
        request={async (params) => {
          const data = await api.get('listInquiries', {
            keyword: params.code_search || params.code || params.title || params.no || '',
            status: params.status,
            pool: params.pool,
            // 创建时间区间（列上 search.transform 出来的两个字段）
            created_from: (params as any).created_from,
            created_to: (params as any).created_to,
            mine: scope === 'mine' ? 1 : '',
            page: params.current,
            page_size: params.pageSize,
          })
          setInqCounts({ mine: Number(data.mine_count || 0), all: Number(data.all_count || 0) })
          setListTick((n) => n + 1)
          return { data: groupByCustomer(data.items || []), total: data.total, success: true }
        }}
        headerTitle={
          <Space size={10} wrap>
            <Radio.Group value={pool} onChange={(e) => setPool(e.target.value)} buttonStyle="solid">
              <Radio.Button value="private"><LockOutlined /> 私海</Radio.Button>
              <Radio.Button value="public"><GlobalOutlined /> 公海</Radio.Button>
              <Radio.Button value="lost"><StopOutlined /> 已流失</Radio.Button>
            </Radio.Group>
            {/* 全部商机都看得到，默认先看自己的 —— 和客户管理一个用法 */}
            <Radio.Group
              value={scope}
              size="small"
              optionType="button"
              onChange={(e) => {
                setScope(e.target.value)
                setTimeout(() => ref.current?.reloadAndRest?.(), 0)
              }}
            >
              <Radio.Button value="mine">我的 ({inqCounts.mine})</Radio.Button>
              <Radio.Button value="all">全部 ({inqCounts.all})</Radio.Button>
            </Radio.Group>
          </Space>
        }
        toolBarRender={() => [
          <CorpTodoButton key="corp" refreshKey={listTick} onOpen={setDetailId} onChanged={() => ref.current?.reload()} />,
          <NewInquiry
            key="add"
            presetCustomerId={presetCustomerId}
            onOpened={() => setPresetCustomerId(null)}
            onOk={() => ref.current?.reload()}
          />,
        ]}
      />
      <EditInquiryBasic
        record={editBasic}
        onClose={() => setEditBasic(null)}
        onOk={() => ref.current?.reload()}
      />
      <InquiryDetail
        id={detailId}
        onClose={() => {
          setDetailId(null)
          ref.current?.reload()
        }}
      />
    </PageContainer>
  )
}

function NewInquiry({
  onOk,
  presetCustomerId,
  onOpened,
}: {
  onOk: () => void
  presetCustomerId?: number | null
  onOpened?: () => void
}) {
  const [form] = Form.useForm()
  const [open, setOpen] = useState(false)
  const [submitting, setSubmitting] = useState(false)
  const [aiParsing, setAiParsing] = useState(false)
  const [parsedItems, setParsedItems] = useState<any[]>([])
  const [aiText, setAiText] = useState('')
  const [currency, setCurrency] = useState<'IDR' | 'CNY'>('IDR')
  // 税只有「加」和「没有」两种：税率 > 0 就在报价基础上加，= 0 就是不涉税。
  // tax_included 恒为 0（价外加税），列还在是为了兼容存量数据，UI 不再暴露。
  const [taxRate, setTaxRate] = useState<number>(11)
  // 报给客户的是含税价：之后成本、单价、运费都直接填含税数，单据上就印这些数（20261230）
  const [priceIncl, setPriceIncl] = useState(false)
  // 付款方式（默认对公 + 对公账户 + 加 PPN）/ 运费方式（默认到付）——20261112
  const accounts = useActiveAccounts()
  const [pay, setPay] = useState<PaymentValue>({ channel: 'company', accountId: null })
  useEffect(() => {
    if (pay.channel && pay.channel !== 'factory' && !pay.accountId && accounts.length) {
      const d = channelDefaults(pay.channel, accounts)
      if (d.accountId) setPay((p) => ({ ...p, accountId: d.accountId }))
    }
  }, [accounts])

  useEffect(() => {
    if (presetCustomerId) {
      setOpen(true)
      setTimeout(() => form.setFieldsValue({ customer_id: presetCustomerId }), 0)
      onOpened?.()
    }
  }, [presetCustomerId])

  const applyAiResult = (res: any) => {
    if (!res.items || res.items.length === 0) {
      message.warning('AI 没识别到产品行，请检查内容或直接手填')
    } else {
      // AI 会自己报「我数到几行」。跟实际给出的行数对不上就明说，
      // 别让人以为识别完整、直接拿去派单
      const seen = Number(res.rows_seen || 0)
      const got = res.items.length
      if (res.mode === 'table') {
        // 表格是逐行直读的，行数就是表里的行数，不存在漏行，不用再吓唬人去核对
        message.success(`表格逐行直读 ${got} 行（未经 AI 概括，不会漏行）`)
        if (res.image_count > 0) {
          message.success(`表里的 ${res.image_count} 张需求图已一并保留，派单时会同步给供应商`, 5)
        }
      } else if (seen > got) {
        message.warning({
          content: `AI 数到 ${seen} 行，但只提取出 ${got} 行，可能有遗漏 —— 请对着原件核一遍再用`,
          duration: 6,
        })
      } else {
        message.success(`AI 识别到 ${got} 行产品${res.retried ? '（补漏后）' : ''}`)
      }
      if (res.fallback_model) {
        message.warning(`配置的模型不可用，本次用 ${res.fallback_model} 识别，准确率会低一些`, 5)
      }
      // 纠正过的字要明说，不能闷声改数据 —— 万一是客户真写了那个字，得让人看得见
      // 数量被纠正过的行要单独、醒目地提 —— 数量错了是会照着下单的
      const qw: string[] = res.qty_warnings || []
      if (qw.length > 0) {
        message.warning({
          content: `有 ${qw.length} 行的数量已按「数量列」纠正：${qw.slice(0, 2).join('；')}${qw.length > 2 ? ' 等' : ''}`,
          duration: 12,
        })
      }
      const corr: string[] = res.corrections || []
      if (corr.length > 0) {
        message.info({
          content: `已按品名纠错表修正 ${corr.length} 处：${corr.slice(0, 3).join('、')}${corr.length > 3 ? ' 等' : ''}`,
          duration: 8,
        })
      }
    }
    setParsedItems(res.items || [])
    const oldRemark = form.getFieldValue('remark') || ''
    const newRemark = res.remark
      ? oldRemark
        ? `${oldRemark}\n${res.remark}`
        : res.remark
      : oldRemark
    form.setFieldsValue({ remark: newRemark })
  }

  const aiParse = async () => {
    if (!aiText.trim()) {
      message.warning('请先粘贴客户的询价文本')
      return
    }
    setAiParsing(true)
    try {
      const res = await api.post('aiParseInquiryText', { text: aiText })
      applyAiResult(res)
    } catch (e: any) {
      message.error(e?.response?.data?.message || e.message || 'AI 解析失败')
    } finally {
      setAiParsing(false)
    }
  }

  const aiParseFile = async (file: File) => {
    setAiParsing(true)
    try {
      const fd = new FormData()
      // PDF 逐页转图分别上传（file / file_2 …）。以前拼成一张长图，
      // 会被视觉接口缩到每页 289px 宽，字都糊了，这是漏行的主因
      const { appendFilesToForm } = await import('../utils/pdfToImages')
      const pages = await appendFilesToForm(fd, file)
      if (pages > 1) message.info(`PDF 已转成 ${pages} 张图，逐页识别`, 1.5)
      if (aiText.trim()) fd.append('hint', aiText.trim())
      const res = await api.upload('aiParseInquiryFile', fd)
      applyAiResult(res)
    } catch (e: any) {
      message.error(e?.response?.data?.message || e.message || 'AI 图片解析失败')
    } finally {
      setAiParsing(false)
    }
  }

  const updateItem = (idx: number, patch: any) =>
    setParsedItems((p) => p.map((x, i) => (i === idx ? { ...x, ...patch } : x)))

  const removeItem = (idx: number) =>
    setParsedItems((p) => p.filter((_, i) => i !== idx))

  const addBlankItem = () =>
    setParsedItems((p) => [...p, { product_name: '', spec: '', qty: 1, unit: '件' }])

  const submit = async () => {
    try {
      const v = await form.validateFields(['customer_id', 'title'])
      const items = parsedItems
        .map((it, i) => ({ ...it, line_no: i + 1 }))
        .filter((it) => it.product_name && Number(it.qty) > 0)
      if (items.length === 0) {
        message.warning('至少要有一行有效产品')
        return
      }
      setSubmitting(true)
      await api.post('createInquiry', {
        ...v,
        remark: form.getFieldValue('remark') || '',
        items,
        currency,
        tax_included: 0,
        tax_rate: taxRate / 100,
        price_incl_tax: taxRate > 0 && priceIncl ? 1 : 0,
        payment_channel: pay.channel,
        payment_account_id: pay.channel === 'factory' ? null : pay.accountId,
      })
      message.success('已创建')
      setOpen(false)
      setParsedItems([])
      setAiText('')
      setCurrency('IDR')
      setTaxRate(11)
      setPriceIncl(false)
      setPay({ channel: 'company', accountId: channelDefaults('company', accounts).accountId })
      form.resetFields()
      onOk()
    } catch (e: any) {
      if (e?.errorFields) return
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <>
      <Button type="primary" icon={<PlusOutlined />} onClick={() => setOpen(true)}>
        新建商机
      </Button>
      <Modal
        title="新建商机"
        open={open}
        onCancel={() => setOpen(false)}
        onOk={submit}
        confirmLoading={submitting}
        width={920}
        okText="创建"
        cancelText="取消"
        destroyOnClose
      >
        <Form form={form} layout="vertical" preserve={false}>
          <ProFormSelect
            name="customer_id"
            label="客户"
            rules={[{ required: true }]}
            showSearch
            request={async () => {
              const [data, settings] = await Promise.all([
                api.get('listCustomers', { page_size: 5000 }),
                api.get('listSettings'),
              ])
              const sm: Record<string, string> = Object.fromEntries(
                (settings.items || []).map((s: any) => [s.key, s.value]),
              )
              const companyName = sm.company_name || '星选建材'
              return data.items.map((c: any) => {
                const groupName = `[${companyName}${c.code || c.id}] ${c.short_name || c.name}`
                const suffix = c.company ? `（${c.company}）` : ''
                return { label: `${groupName}${suffix}`, value: c.id }
              })
            }}
          />
          <ProFormText name="title" label="标题" />

          <Form.Item label="货币 / 税点" style={{ marginBottom: 8 }}>
            <Space wrap size={16}>
              <span>
                <Typography.Text type="secondary" style={{ marginRight: 8 }}>货币</Typography.Text>
                <Radio.Group value={currency} onChange={(e) => setCurrency(e.target.value)}>
                  <Radio.Button value="IDR">印尼盾 Rp</Radio.Button>
                  <Radio.Button value="CNY">人民币 ¥</Radio.Button>
                </Radio.Group>
              </span>
              {/* 不让手填税率。报给客户的是含税价就选「填含税价」，不用自己除以 1.11 */}
              <span>
                <Typography.Text type="secondary" style={{ marginRight: 8 }}>税点</Typography.Text>
                <Radio.Group
                  value={taxRate > 0 ? (priceIncl ? 'incl' : 'add') : 'none'}
                  onChange={(e) => {
                    setTaxRate(e.target.value === 'none' ? 0 : VAT_PCT)
                    setPriceIncl(e.target.value === 'incl')
                  }}
                >
                  <Radio.Button value="add">不含税价，另加 {VAT_PCT}%</Radio.Button>
                  <Radio.Button value="incl">含税价，{VAT_PCT}% 已在里面</Radio.Button>
                  <Radio.Button value="none">不加税</Radio.Button>
                </Radio.Group>
              </span>
            </Space>
            <div style={{ marginTop: 4, fontSize: 12, color: '#8c8c8c' }}>
              {taxRate <= 0
                ? '不涉税，单据不显示 VAT。'
                : priceIncl
                  ? '之后成本、单价、运费都直接填报给客户的含税数，报价单和发票上就印这些数，合计 = 各行相加，不再另外加税。'
                  : `之后成本、单价、运费都填不含税数，报价单和发票在合计上另加 ${VAT_PCT}%。`}
              供应商链接上让他们填的始终是不含税单价。
            </div>
          </Form.Item>

          <Form.Item label="付款方式" style={{ marginBottom: 8 }} extra="选好后自动带出收款账户、PPN 和币种，都可以再手动改">
            <PaymentPicker
              value={pay}
              onChange={setPay}
              accounts={accounts}
              onDefaults={(d) => {
                if (d.hasTax !== undefined) setTaxRate(d.hasTax ? VAT_PCT : 0)
                if (d.currency) setCurrency(d.currency as any)
              }}
            />
          </Form.Item>


          <Form.Item label={<span>客户原文 / 询价文本（粘贴文字 或 直接粘贴图片，<a onClick={aiParse}>AI 智能解析 →</a>）</span>}>
            <Input.TextArea
              rows={5}
              value={aiText}
              onChange={(e) => setAiText(e.target.value)}
              onPaste={(e) => {
                // 直接把图片 / 文件粘贴进来：立即识别，不用再点上传
                const f = pastedFile(e)
                if (!f) return
                if (aiParsing) return void message.info('上一张还在识别，等它完成再粘贴')
                if (f.size > 20 * 1024 * 1024) return void message.error('文件不能超过 20MB')
                message.info('已收到粘贴的图片，正在识别…', 2)
                aiParseFile(f)
              }}
              placeholder={`在这里粘贴客户发的文字，或者直接粘贴图片（微信里复制图片 / 截图后 Ctrl+V）——图片粘贴后自动识别。\n\n文字比如：\n插座： 124 个\n明装接线盒： 91 个\n15W 嵌入式筒灯： 12 个\n灯光颜色全部用白光 6500K`}
            />
            <div style={{ marginTop: 8 }}>
              <Space wrap>
                <Button size="small" type="primary" loading={aiParsing} onClick={aiParse}>
                  AI 解析文字
                </Button>
                <Upload
                  accept="image/*,.pdf,.xlsx,.csv,.txt,application/pdf,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                  showUploadList={false}
                  beforeUpload={(file) => {
                    if (file.size > 20 * 1024 * 1024) {
                      message.error('文件不能超过 20MB')
                      return Upload.LIST_IGNORE
                    }
                    aiParseFile(file)
                    return false
                  }}
                >
                  <Button size="small" icon={<PictureOutlined />} loading={aiParsing}>
                    AI 识别文件（图片 / PDF / Excel）
                  </Button>
                </Upload>
                <Typography.Text type="secondary" style={{ fontSize: 12 }}>
                  需要先在「系统设置」配置 OpenAI API Key
                </Typography.Text>
              </Space>
            </div>
          </Form.Item>

          <Form.Item label={`询价明细（${parsedItems.length} 行）`}>
            <Table
              size="small"
              rowKey={(_, idx) => String(idx)}
              dataSource={parsedItems}
              pagination={false}
              locale={{ emptyText: '点击上方"AI 解析为明细"，或下方"添加一行"手动填写' }}
              columns={[
                { title: '#', width: 40, render: (_, _r, idx) => idx + 1 },
                // 表里嵌了图才显示这列，没图不占地方
                ...(hasAnyImage(parsedItems)
                  ? [{
                      title: '图片',
                      width: 60,
                      align: 'center' as const,
                      render: (_: any, r: any) => <ItemImage path={r.image_path} />,
                    }]
                  : []),
                {
                  title: '产品名',
                  width: 200,
                  render: (_, r: any, idx) => (
                    <Input
                      size="small"
                      value={r.product_name}
                      onChange={(e) => updateItem(idx, { product_name: e.target.value })}
                    />
                  ),
                },
                {
                  title: '规格',
                  width: 140,
                  render: (_, r: any, idx) => (
                    <Input
                      size="small"
                      value={r.spec}
                      onChange={(e) => updateItem(idx, { spec: e.target.value })}
                    />
                  ),
                },
                {
                  title: '数量',
                  width: 90,
                  render: (_, r: any, idx) => (
                    <InputNumber
                      size="small"
                      min={0}
                      value={r.qty}
                      onChange={(v) => updateItem(idx, { qty: Number(v ?? 0) })}
                      style={{ width: '100%' }}
                    />
                  ),
                },
                {
                  title: '单位',
                  width: 80,
                  render: (_, r: any, idx) => (
                    <Input
                      size="small"
                      value={r.unit}
                      onChange={(e) => updateItem(idx, { unit: e.target.value })}
                    />
                  ),
                },
                {
                  title: '',
                  width: 50,
                  render: (_, _r, idx) => (
                    <Button size="small" type="link" danger onClick={() => removeItem(idx)}>
                      删除
                    </Button>
                  ),
                },
              ]}
              footer={() => (
                <Button size="small" type="dashed" onClick={addBlankItem}>
                  + 添加一行
                </Button>
              )}
            />
          </Form.Item>

          <Form.Item name="remark" label="备注">
            <Input.TextArea rows={3} placeholder="客户的额外说明 / AI 提取的整体备注会自动追加到这里" />
          </Form.Item>
        </Form>
      </Modal>
    </>
  )
}

function EditInquiryBasic({ record, onClose, onOk }: { record: any; onClose: () => void; onOk: () => void }) {
  return (
    <ModalForm
      key={record?.id || 0}
      title={record ? `编辑商机 ${record.no}` : '编辑商机'}
      open={!!record}
      modalProps={{ destroyOnClose: true, onCancel: onClose, zIndex: 9999 }}
      width={520}
      initialValues={
        record
          ? {
              title: record.title,
              deadline: record.deadline ? dayjs(record.deadline) : undefined,
              remark: record.remark,
            }
          : undefined
      }
      onFinish={async (v) => {
        await api.post('updateInquiryBasic', {
          id: record.id,
          title: v.title || '',
          deadline: v.deadline ? dayjs(v.deadline).format('YYYY-MM-DD HH:mm:ss') : null,
          remark: v.remark || '',
        })
        message.success('已保存')
        onOk()
        onClose()
        return true
      }}
    >
      <ProFormText name="title" label="商机名称" placeholder="如：巴淡岛数据中心 电缆一批" />
      <ProFormDateTimePicker name="deadline" label="截止时间（选填）" fieldProps={{ style: { width: '100%' } }} />
      <ProFormTextArea name="remark" label="备注（选填）" fieldProps={{ rows: 3 }} />
    </ModalForm>
  )
}

function InquiryDetail({ id, onClose }: { id: number | null; onClose: () => void }) {
  const nav = useNavigate()
  const [data, setData] = useState<any>(null)
  const [dispatches, setDispatches] = useState<any[]>([])
  const [supplierQuotes, setSupplierQuotes] = useState<any[]>([])
  const [editSupplierId, setEditSupplierId] = useState<number | null>(null)
  const [itemsEditOpen, setItemsEditOpen] = useState(false)
  const [overviewEditOpen, setOverviewEditOpen] = useState(false)
  const [trackOpen, setTrackOpen] = useState(false)   // 客户进度链接弹窗（20261218）
  const [shareLinks, setShareLinks] = useState<any[]>([])
  const [quotes, setQuotes] = useState<any[]>([])
  const [step, setStep] = useState(0)
  const [delivery, setDelivery] = useState({ receiver: '', schedule: '', expected: '', remark: '' })
  const [savingDelivery, setSavingDelivery] = useState(false)
  const [orders, setOrders] = useState<any[]>([])
  const [dealLogKey, setDealLogKey] = useState(0)
  const [orderDetailId, setOrderDetailId] = useState<number | null>(null)
  /** 收款步骤里当前展开的订单：没手动切过就默认第一单（绝大多数商机只有一单） */
  const activeOrderId = orderDetailId ?? (orders[0]?.id ?? null)

  /**
   * 明细排序（20260824）：本地先动，后台异步落库。
   * 走 reorderInquiryItems（只 UPDATE line_no），所以已派单的商机也能排——
   * 供应商报价是按 inquiry_item_id 关联的，不会被打散。
   */
  const [itemRows, setItemRows] = useState<any[]>([])
  const [reordering, setReordering] = useState(false)

  useEffect(() => {
    setItemRows(data?.items || [])
  }, [data?.items])

  const persistOrder = async (rows: any[]) => {
    if (!id) return
    setReordering(true)
    try {
      await api.post('reorderInquiryItems', {
        inquiry_id: id,
        item_ids: rows.map((r) => r.id),
      })
    } catch (e: any) {
      message.error(e?.response?.data?.message || e?.message || '顺序保存失败')
      setItemRows(data?.items || []) // 失败回滚到服务端顺序
    } finally {
      setReordering(false)
    }
  }

  const moveItem = (from: number, to: number) => {
    setItemRows((prev) => {
      const next = reorder(prev, from, to)
      persistOrder(next)
      return next
    })
  }

  const itemDnd = useRowDnd(moveItem)

  const load = async () => {
    if (!id) return
    const [a, b, c, q, o, sq] = await Promise.all([
      api.get('getInquiry', { id }),
      api.get('listDispatches', { id }),
      api.get('shareLinks', { id }),
      api.get('listCustomerQuotes', { inquiry_id: id, page: 1, page_size: 50 }),
      api.get('listOrders', { inquiry_id: id, page: 1, page_size: 50 }),
      api.get('listSupplierQuotes', { inquiry_id: id, page: 1, page_size: 50 }),
    ])
    setData(a.data)
    setDispatches(b.items)
    setShareLinks(c.items)
    setQuotes(q.items || [])
    setOrders(o.items || [])
    setSupplierQuotes(sq.items || [])
    setDelivery({
      receiver: a.data?.delivery_receiver || '',
      schedule: a.data?.delivery_schedule || '',
      expected: a.data?.delivery_expected_at || '',
      remark: a.data?.delivery_remark || '',
    })
  }

  if (id && !data) load()

  const saveDelivery = async () => {
    setSavingDelivery(true)
    try {
      await api.post('saveInquiryDelivery', {
        id,
        delivery_receiver: delivery.receiver,
        delivery_schedule: delivery.schedule,
        delivery_expected_at: delivery.expected || null,
        delivery_remark: delivery.remark,
      })
      message.success('交付信息已保存')
    } finally {
      setSavingDelivery(false)
    }
  }

  // 报价状态 / 过期口径统一放 utils/quoteLifecycle.ts —— 详情和列表两处共用，
  // 各写一份迟早不一致。原先这里的局部映射表漏了 confirmed，界面直接印英文原文。

  // 未成交的报价单——「收款」步骤的开单入口（原先藏在报价管理抽屉里）
  const pendingQuotes = quotes.filter((q: any) => q.deal_status !== 'won')

  // 开单前先弹窗确认付款方式 / 收款账户 / PPN（20261112）
  const [openOrderQuote, setOpenOrderQuote] = useState<any>(null)
  const markWon = (q: any) => setOpenOrderQuote(q)
  const afterOpenOrder = (r: any) => {
    setOpenOrderQuote(null)
    message.success(`已开单，订单号 ${r.order_no}。现在是「待付款（未成交）」，客户付款后点「确认到账」才算成交`, 6)
    load()
  }

  const dispatch = async (supplier_ids: number[]) => {
    await api.post('dispatchInquiry', { id, supplier_ids, expire_days: 7 })
    message.success('已派单')
    load()
  }

  const STATUS_LABEL: Record<string, { color: string; text: string }> = {
    draft: { color: 'default', text: '草稿' },
    to_dispatch: { color: 'orange', text: '待派单' },
    dispatching: { color: 'processing', text: '派单中' },
    quoted: { color: 'cyan', text: '已收齐报价' },
    delivered: { color: 'blue', text: '已发送客户' },
    pending_payment: { color: 'warning', text: '待付款（未成交）' },
    won: { color: 'success', text: '已成交' },
    closed: { color: 'default', text: '已关闭' },
  }
  /**
   * 派单（dispatches）的状态标签。
   *
   * 🔴 既有缺陷，13 号单顺手修的，不是 13 号单引入的：
   * 这张表原先只有下面标「死键」的那五个，而 `dispatches.status` 实际写入的
   * 只有 `sent` 和 `responded` —— **两个真值一个都没有**，于是每一行派单
   * 都在界面上直接印英文原文（`Inquiries.tsx` 里是 `|| { text: d.status }` 回落打原文）。
   *
   * 死键保留不删（和 12 号单 `to_review` 的处理一致，清理死值是另一回事），
   * 但逐个标注清楚，免得下一个人又照着它们写代码：
   */
  const DISPATCH_STATUS: Record<string, { color: string; text: string }> = {
    // —— 真值：dispatches.status 实际只会是这两个 ——
    sent: { color: 'processing', text: '已派单' },       // inquiry.php:457 派单时写
    responded: { color: 'success', text: '已回报' },     // supplier_quote.php:103 / public_quote.php:205
    // —— 死键：从未被写入，留着不删，别照着它们写代码 ——
    pending: { color: 'orange', text: '等待报价' },      // 只是 schema DEFAULT，两处 INSERT 都显式写值
    submitted: { color: 'processing', text: '已提交' },  // 供应商报价的词汇，混进来的
    adopted: { color: 'success', text: '已采纳' },       // 同上
    rejected: { color: 'default', text: '未采纳' },      // 同上
    expired: { color: 'red', text: '已过期' },           // token 过期只拒绝访问，不回写 status
  }
  const sym = data?.currency === 'CNY' ? '¥' : 'Rp'

  return (
    <Drawer
      title={
        data ? (
          <Space size="small">
            {/* 序号就是列表「商机编号」那一列，沟通时大家报的是这个数 */}
            <Tag color="blue" style={{ marginInlineEnd: 0, fontWeight: 700, fontSize: 14 }}>#{data.id}</Tag>
            <span>商机详情</span>
            <Typography.Text copyable={{ text: data.no }} style={{ fontWeight: 500 }}>{data.no}</Typography.Text>
            <Tag color={STATUS_LABEL[data.status]?.color}>{STATUS_LABEL[data.status]?.text || data.status}</Tag>
          </Space>
        ) : (
          '商机详情'
        )
      }
      width="min(1390px, 96vw)"
      open={!!id}
      onClose={() => {
        setData(null)
        setStep(0)
        onClose()
      }}
      destroyOnClose
      styles={{ body: { background: '#f5f7fa', padding: 20 } }}
    >
      {data && (
        <div className="inq-detail">
          <style>{detailStyles}</style>

          {/* 概览卡 */}
          <section className="inq-card">
            <div className="inq-card-title" style={{ display: 'flex', alignItems: 'center' }}>
              <span>概览</span>
              {/* 客户进度链接（20261218）：发给客户看报价 / 付款 / 发货 / 司机位置，免登录 */}
              <Button size="small" style={{ marginLeft: 'auto', marginRight: 8 }} type="primary" ghost onClick={() => setTrackOpen(true)}>
                客户进度链接
              </Button>
              <Button
                size="small"
                icon={<EditOutlined />}
                onClick={() => setOverviewEditOpen(true)}
              >
                编辑
              </Button>
            </div>
            <div className="inq-meta-grid">
              <div><span className="k">标题</span><span className="v">{data.title || '-'}</span></div>
              <div><span className="k">客户</span><span className="v">{data.customer_name || '-'}</span></div>
              <div><span className="k">货币</span>
                <span className="v">
                  <Tag color="blue" bordered={false}>{data.currency} ({sym})</Tag>
                </span>
              </div>
              <div><span className="k">税点</span>
                <span className="v">
                  <Tag color={Number(data.tax_rate) > 0 ? 'cyan' : 'default'} bordered={false}>
                    {/* 税率 0 = 不涉税，别再显示「不含税 · VAT 0%」这种自相矛盾的标签 */}
                    {Number(data.tax_rate) > 0
                      ? inclOn(quotes[0] || data) ? `含税价（${(Number(data.tax_rate) * 100).toFixed(0)}% 已在里面）` : `加 VAT ${(Number(data.tax_rate) * 100).toFixed(0)}%`
                      : '不涉税'}
                  </Tag>
                </span>
              </div>
              <div><span className="k">付款方式</span>
                <span className="v">
                  <Tag color={data.payment_channel === 'factory' ? 'orange' : 'geekblue'} bordered={false}>
                    {channelLabel(normChannel(data.payment_channel, data.currency) || undefined)}
                  </Tag>
                </span>
              </div>
              {/* 运费在「供应商报价 / 对客报价」里定，这里只显示当前报价单的 */}
              {quotes.length > 0 && (
                <div><span className="k">运费</span>
                  <span className="v"><Tag bordered={false}>{freightTagText(quotes[0]).replace('运费：', '')}</Tag></span>
                </div>
              )}
              {data.deadline && (
                <div><span className="k">截止</span><span className="v">{data.deadline.slice(0, 16)}</span></div>
              )}
              {data.remark && (
                <div className="full"><span className="k">备注</span><span className="v" style={{ whiteSpace: 'pre-wrap' }}>{data.remark}</span></div>
              )}
            </div>
          </section>

          {/* 步骤导航 */}
          <section className="inq-card" style={{ paddingBottom: 12 }}>
            <Steps
              size="small"
              current={step}
              onChange={setStep}
              items={[
                { title: '供应商报价' },
                { title: '对客报价' },
                { title: '收款' },
                { title: '交付流程' },
              ]}
            />
          </section>

          {step === 0 && (
          <>
          {/* 明细 —— 支持拖拽排序（只改 line_no，派单后也安全） */}
          <section className="inq-card">
            <div className="inq-card-title" style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
              <span>明细 <span className="muted">（{data.items?.length || 0} 行）</span></span>
              <span className="muted" style={{ fontSize: 12 }}>· 按住 ⠿ 拖动，或直接改序号数字回车</span>
              {reordering && <Tag color="processing" style={{ marginInlineEnd: 0 }}>保存顺序中…</Tag>}
              {['draft', 'to_dispatch'].includes(data.status) ? (
                <Button size="small" style={{ marginLeft: 'auto' }} icon={<EditOutlined />} onClick={() => setItemsEditOpen(true)}>
                  编辑明细
                </Button>
              ) : (
                <span className="muted" style={{ marginLeft: 'auto', fontSize: 12 }}>
                  已派单，内容锁定（顺序仍可调）
                </span>
              )}
            </div>
            <Table
              size="small"
              rowKey="id"
              dataSource={itemRows}
              pagination={false}
              onRow={(_, index) => itemDnd.rowProps(index as number)}
              columns={[
                { title: '', width: 34, align: 'center' as const, render: () => <DragHandle /> },
                {
                  title: '#',
                  width: 56,
                  align: 'center' as const,
                  render: (_: any, __: any, i: number) => (
                    <OrderNoInput index={i} total={itemRows.length} onJump={moveItem} />
                  ),
                },
                ...(hasAnyImage(itemRows)
                  ? [{
                      title: '图片',
                      width: 62,
                      align: 'center' as const,
                      render: (_: any, r: any) => <ItemImage path={r.image_path} size={44} />,
                    }]
                  : []),
                { title: '产品名', dataIndex: 'product_name', render: (v: string) => <strong>{v}</strong> },
                { title: '规格', dataIndex: 'spec', render: (v: string) => v || <span className="muted">-</span> },
                { title: '数量', width: 100, render: (_, r: any) => <span style={{ fontVariantNumeric: 'tabular-nums' }}>{r.qty} {r.unit}</span> },
                { title: '备注', dataIndex: 'remark', render: (v: string) => v || <span className="muted">-</span> },
                {
                  title: '排序',
                  width: 76,
                  align: 'center' as const,
                  render: (_: any, __: any, i: number) => (
                    <Space size={2}>
                      <Button size="small" type="text" disabled={i === 0}
                        onClick={() => moveItem(i, i - 1)}>↑</Button>
                      <Button size="small" type="text" disabled={i === itemRows.length - 1}
                        onClick={() => moveItem(i, i + 1)}>↓</Button>
                    </Space>
                  ),
                },
              ]}
            />
          </section>

          {/* 派单 */}
          <section className="inq-card">
            <div className="inq-card-title" style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
              <span>派单</span>
              <span className="muted" style={{ fontSize: 12 }}>
                一张清单可拆开派给多家：电缆给 A、管材给 B
              </span>
              <span style={{ marginLeft: 'auto' }}>
                <DispatchCoverageHint inquiryId={Number(data.id)} refreshKey={dispatches.length} />
              </span>
            </div>
            <Space wrap size={12}>
              <DispatchModal inquiry={data} onDispatched={load} />
              <Button
                icon={<FileExcelOutlined />}
                onClick={async () => {
                  try {
                    await api.download('exportInquiryExcel', { id: data.id }, `询价_${data.no}.xlsx`)
                  } catch (e: any) {
                    message.error(e?.message || '下载失败')
                  }
                }}
              >
                下载 Excel 模板
              </Button>
            </Space>

            {dispatches.length > 0 && (
              <div className="dispatch-list">
                {dispatches.map((d) => {
                  const link = shareLinks.find((l) => l.dispatch_id === d.id)
                  const st = DISPATCH_STATUS[d.status] || { color: 'default', text: d.status }
                  return (
                    <div key={d.id} className="dispatch-row">
                      <div className="dispatch-left">
                        <Tag color={st.color}>{st.text}</Tag>
                        <strong>{d.supplier_name}</strong>
                        {d.scoped_count > 0 ? (
                          <Tooltip title="只派了部分明细给这家，他打开链接只看得到这几行">
                            <Tag color="blue" style={{ marginInlineEnd: 0, cursor: 'help' }}>
                              {d.scoped_count} / {d.total_items} 行
                            </Tag>
                          </Tooltip>
                        ) : (
                          <Tag style={{ marginInlineEnd: 0 }}>整单 {d.total_items} 行</Tag>
                        )}
                      </div>
                      <div className="dispatch-right">
                        <Typography.Text
                          ellipsis
                          copyable={{ text: link?.url, tooltips: ['复制链接', '已复制'] }}
                          style={{ fontSize: 12, color: '#8c8c8c', maxWidth: 360 }}
                        >
                          {link?.url}
                        </Typography.Text>
                      </div>
                    </div>
                  )
                })}
              </div>
            )}
          </section>

          {/* 供应商报价（含代录入） */}
          <section className="inq-card">
            <div className="inq-card-title">
              供应商报价 <span className="muted">（{supplierQuotes.length} 单）</span>
            </div>
            <Typography.Paragraph type="secondary" style={{ fontSize: 12, marginBottom: 12 }}>
              {supplierQuotes.length === 0
                ? '供应商通过链接提交、或销售代录入的报价都会列在这里。供应商不方便用链接时点下方按钮手动录入。'
                : '已有报价可点行尾「编辑」修改；还有别家供应商要录入，点下方链接。'}
            </Typography.Paragraph>
            {/* 已录入报价后收起醒目按钮，只留轻量入口，避免和每行「编辑」抢注意力 */}
            <div style={{ marginBottom: 12 }}>
              <InternalQuoteEntry
                inquiry={data}
                onSaved={load}
                editSupplierId={editSupplierId}
                onEditConsumed={() => setEditSupplierId(null)}
                compact={supplierQuotes.length > 0}
                // 基本都是一个商机只找一家报价（20261116）：只有一家报过价 / 只派给了一家，打开就默认选它
                preferredSupplierId={(() => {
                  const fromQuotes = [...new Set(supplierQuotes.filter((q: any) => q.status !== 'void').map((q: any) => Number(q.supplier_id)))]
                  if (fromQuotes.length === 1) return fromQuotes[0]
                  if (fromQuotes.length > 1) return null
                  const fromDispatch = [...new Set(dispatches.map((d: any) => Number(d.supplier_id)))]
                  return fromDispatch.length === 1 ? fromDispatch[0] : null
                })()}
                onGoQuote={() => setStep(1)}
              />
            </div>
            <Table
              size="small"
              rowKey="id"
              dataSource={supplierQuotes}
              pagination={false}
              locale={{ emptyText: '还没有供应商报价' }}
              expandable={{
                expandedRowRender: (sq: any) => <SupplierQuoteItems quoteId={sq.id} currency={sq.currency} factor={priceFactor(data)} />,
              }}
              columns={[
                { title: '单号', dataIndex: 'no', width: 150 },
                { title: '供应商', dataIndex: 'supplier_name', width: 180 },
                {
                  title: inclOn(data) ? '金额（含税）' : '金额',
                  align: 'right' as const,
                  width: 150,
                  render: (_, sq: any) => (
                    <strong style={{ whiteSpace: 'nowrap' }}>
                      {(sq.currency === 'CNY' ? '¥ ' : 'Rp ') + Math.round(amountShown(Number(sq.total), priceFactor(data), sq.currency)).toLocaleString()}
                    </strong>
                  ),
                },
                {
                  title: '状态',
                  width: 90,
                  render: (_, sq: any) => {
                    const m: Record<string, { color: string; text: string }> = {
                      submitted: { color: 'processing', text: '已提交' },
                      adopted: { color: 'success', text: '已采纳' },
                      // rejected 是 13 号单引入的：采纳一条时可把其余标为「未采纳」。
                      // 它和 void 的区别是「没中标但报价仍有效」，仍留在对比页。
                      rejected: { color: 'default', text: '未采纳' },
                      void: { color: 'default', text: '已作废' },
                    }
                    const t = m[sq.status]
                    return <Tag color={t?.color}>{t?.text || sq.status}</Tag>
                  },
                },
                { title: '提交时间', dataIndex: 'created_at', width: 165 },
                {
                  title: '操作',
                  width: 150,
                  render: (_, sq: any) => (
                    <Space size={8}>
                      <SupplierQuoteActions quote={sq} siblings={supplierQuotes} onDone={load} />
                      <a onClick={() => setEditSupplierId(Number(sq.supplier_id))}>编辑</a>
                    </Space>
                  ),
                },
              ]}
            />
          </section>
          </>
          )}

          {step === 1 && (
            <>
            {/* 上半：对比选价并生成 */}
            <section className="inq-card">
              <div className="inq-card-title">对比供应商报价 · 生成对客报价</div>
              <Typography.Paragraph type="secondary" style={{ fontSize: 12, marginBottom: 12 }}>
                勾选每行采用的供应商报价并设定加价，生成后将覆盖下方现有对客报价。
              </Typography.Paragraph>
              <InquiryComparePage inquiryId={Number(data.id)} embedded onGenerated={load} />
            </section>

            {/* 下半：当前对客报价——只留下载入口，状态流转在「收款」步骤 */}
            <section className="inq-card">
              <div className="inq-card-title">
                当前对客报价 <span className="muted">（{quotes.length} 单）</span>
              </div>
              {quotes.length === 0 ? (
                <div className="muted" style={{ fontSize: 12 }}>
                  还没有对客报价，先在上一步收齐供应商报价，再用上方对比表生成
                </div>
              ) : (
                <div style={{ display: 'grid', gap: 10 }}>
                  {quotes.map((q: any) => {
                    // 提交后锁定（20261112）：销售只能追加物料（需审批）或新建商机；管理员仍可直接改
                    const locked = isQuoteLocked(q, orders.some((o: any) => o.quote_id === q.id))
                    return (
                    <div key={q.id}>
                    <div
                      style={{
                        display: 'flex',
                        alignItems: 'center',
                        flexWrap: 'wrap',
                        gap: '8px 14px',
                        padding: '12px 14px',
                        border: '1px solid #f0f0f0',
                        borderRadius: 8,
                        background: '#fafbfc',
                      }}
                    >
                      <strong>{q.no}</strong>
                      {/* 直接显示客户一共要付的（含税），好和当初报的数对 */}
                      <PayLine net={Number(q.total)} rate={Number(q.tax_included) ? 0 : Number(q.tax_rate || 0)} incl={inclOn(q)} currency={q.currency} size={15} compact />
                      <Tag color={quoteStatusTag(q.status).color} style={{ marginInlineEnd: 0 }}>
                        {quoteStatusTag(q.status).text}
                      </Tag>
                      {/* 过期只是提示，不拦截任何操作（CTO 裁决：业务上经常按老报价成交） */}
                      {isQuoteExpired(q) && (
                        <Tag color="red" style={{ marginInlineEnd: 0 }}>
                          已过期 {quoteValidUntilText(q)}
                        </Tag>
                      )}
                      {q.sent_at && (
                        <span className="muted" style={{ fontSize: 12 }}>
                          发送于 {String(q.sent_at).slice(0, 16)}
                        </span>
                      )}
                      {!q.sent_at && !isQuoteExpired(q) && q.valid_until && (
                        <span className="muted" style={{ fontSize: 12 }}>
                          有效期至 {quoteValidUntilText(q)}
                        </span>
                      )}
                      {q.invoice_no && (
                        <span className="muted" style={{ fontSize: 12 }}>发票 {q.invoice_no}</span>
                      )}
                      <Tag color={freightCharged(q.freight_mode) ? 'blue' : q.freight_mode === 'absorb' ? 'purple' : 'default'} style={{ marginInlineEnd: 0 }}>
                        {freightTagText(q)}
                      </Tag>
                      {/* 多供应商：长清单常常几家分供，这里直接标出来 */}
                      <QuoteSupplierTags quoteId={q.id} />
                      <Space size={8} style={{ marginLeft: 'auto' }}>
                        <QuoteLeadTimeButton quote={q} onSaved={load} />
                        <QuoteFreightButton quote={q} locked={locked} onDone={load} />
                        <ItemTranslateButton quoteId={q.id} onDone={load} />
                        {locked && <Tag icon={<LockOutlined />} color="default" style={{ marginInlineEnd: 0 }}>已锁定</Tag>}
                        {(!locked || canEditLockedQuote()) && q.status !== 'to_review' && (
                          <EditQuoteItemsButton quote={q} onSaved={load} />
                        )}
                        {locked && <AppendQuoteItemsButton quote={q} onDone={load} />}
                        {locked && (
                          <Button
                            title="客户后续加产品、临时补项：新建一个商机重新报价"
                            onClick={() => {
                              onClose()
                              nav('/admin/inquiries', { state: { newInquiryCustomerId: data.customer_id } })
                            }}
                          >
                            新建商机
                          </Button>
                        )}
                        <SendQuoteButton quote={q} onSent={load} />
                        <Button
                          type="primary"
                          icon={<DownloadOutlined />}
                          onClick={() => window.open(`/quotes/${q.id}/print`, '_blank')}
                        >
                          下载报价单
                        </Button>
                      </Space>
                    </div>
                    <QuoteAppendPanel quote={q} onDone={load} />
                    {/* 内部核算（不对客户显示）：成本 / 毛利，单独一块，和上面给客户的报价单分开 */}
                    <QuoteCostingPanel quote={q} onDone={load} />
                    </div>
                    )
                  })}
                </div>
              )}
            </section>
            </>
          )}

          {step === 2 && (
            <section className="inq-card">
              <div className="inq-card-title">收款 <span className="muted">（{orders.length} 单）</span></div>
              {pendingQuotes.length > 0 && (
                <div style={{ marginBottom: 12 }}>
                  <Space wrap size={8}>
                    {pendingQuotes.map((q: any) => (
                      <Button key={q.id} type="primary" icon={<FileDoneOutlined />} onClick={() => markWon(q)}>
                        {quotes.length > 1 ? `${q.no} 开单（生成订单）` : '开单（生成订单）'}
                      </Button>
                    ))}
                  </Space>
                  <div className="muted" style={{ marginTop: 8, fontSize: 12 }}>
                    客户确认报价后点这里开单。开单后是「待付款（未成交）」，客户付款后点订单行的「确认到账」才计入成交和营收。
                  </div>
                </div>
              )}
              <Table
                size="small"
                rowKey="id"
                dataSource={orders}
                pagination={false}
                locale={{
                  emptyText: '还没有订单。客户确认报价后，点上方「开单（生成订单）」',
                }}
                columns={[
                  {
                    title: '订单号',
                    dataIndex: 'no',
                    width: 150,
                    // 多单时点单号切换下方操作区（不再弹抽屉，内容就在本页平铺）
                    render: (v: any, o: any) => (
                      <a
                        style={{ fontWeight: o.id === activeOrderId ? 700 : undefined }}
                        onClick={() => setOrderDetailId(o.id)}
                      >
                        {v}
                      </a>
                    ),
                  },
                  { title: '报价单', dataIndex: 'quote_no', width: 140, render: (v: any) => v || '-' },
                  {
                    title: '金额',
                    align: 'right' as const,
                    width: 150,
                    render: (_, o: any) => {
                      const rp = (n: any) => (o.currency === 'CNY' ? '¥ ' : 'Rp ') + Math.round(Number(n || 0)).toLocaleString()
                      const taxed = Number(o.tax_rate) > 0 && !Number(o.tax_included) && Number(o.gross_total) > 0
                      // 按含税价报的单先写含税数（跟单报的就是它），其余照旧先写不含税数
                      const [main, sub] = taxed ? (inclOn(o) ? [o.gross_total, `不含税 ${rp(o.total_amount)}`] : [o.total_amount, `含税 ${rp(o.gross_total)}`]) : [o.total_amount, '']
                      return (
                        <div style={{ whiteSpace: 'nowrap' }}>
                          <strong>{rp(main)}</strong>
                          {sub && <div className="muted" style={{ fontSize: 11 }}>{sub}</div>}
                        </div>
                      )
                    },
                  },
                  // 整单毛利（内部）：按报价明细实时算，成本没填全就不计算
                  {
                    title: '毛利额',
                    align: 'right' as const,
                    width: 130,
                    render: (_, o: any) => <ProfitCell costing={o.costing} currency={o.currency} kind="profit" />,
                  },
                  {
                    title: '毛利率',
                    align: 'right' as const,
                    width: 90,
                    render: (_, o: any) => <ProfitCell costing={o.costing} currency={o.currency} kind="pct" />,
                  },
                  {
                    title: '已收',
                    align: 'right' as const,
                    width: 140,
                    render: (_, o: any) => {
                      const paid = Number(o.paid_sum || 0)
                      const total = Number(o.total_amount || 0)
                      const done = paid >= total && total > 0
                      return (
                        <span style={{ whiteSpace: 'nowrap', color: done ? '#52c41a' : '#fa8c16' }}>
                          {(o.currency === 'CNY' ? '¥ ' : 'Rp ') + Math.round(paid).toLocaleString()}
                        </span>
                      )
                    },
                  },
                  {
                    title: '合同',
                    width: 90,
                    render: (_, o: any) =>
                      Number(o.contracts_signed || 0) > 0 ? (
                        <Tag color="success">已签</Tag>
                      ) : Number(o.contracts_count || 0) > 0 ? (
                        <Tag color="orange">待签</Tag>
                      ) : (
                        <span className="muted">无</span>
                      ),
                  },
                  {
                    title: '发票',
                    width: 130,
                    render: (_, o: any) =>
                      o.invoice_no ? (
                        <a onClick={() => window.open(`/quotes/${o.quote_id}/invoice`, '_blank')}>
                          {o.invoice_no}
                        </a>
                      ) : (
                        <span className="muted">未开</span>
                      ),
                  },
                  {
                    title: '状态',
                    width: 100,
                    render: (_, o: any) => (
                      <Tag color={ORDER_STATUS[o.status]?.color}>{ORDER_STATUS[o.status]?.text || o.status}</Tag>
                    ),
                  },
                  {
                    title: '成交',
                    width: 140,
                    render: (_, o: any) => (
                      <Space direction="vertical" size={2}>
                        {o.deal_confirmed_at ? <Tag color="success">已成交</Tag> : <Tag color="warning">待付款（未成交）</Tag>}
                        <DealConfirmButton
                          deal={{
                            order_id: o.id,
                            order_no: o.no,
                            // 按含税价报的单，到账的就是含税数
                            amount: inclOn(o) ? Number(o.gross_total || 0) : Number(o.total_amount || 0),
                            currency: o.currency || 'IDR',
                            confirmed: !!o.deal_confirmed_at,
                            payment_channel: quotes.find((q: any) => q.id === o.quote_id)?.payment_channel || '',
                            tax_rate: Number(o.tax_rate || 0),
                            pay_via: o.deal_pay_via || '',
                            corp_state: o.corp_state || '',
                            corp_note: o.corp_note || '',
                            corp_at: o.corp_at,
                            paid_confirmed: Number(o.paid_sum || 0),
                            can_operate: canOperateDeal(data || {}),
                          }}
                          customer={data?.customer_short_name || data?.customer_name || ''}
                          title={data?.title || data?.no || ''}
                          askOld
                          onDone={() => {
                            load()
                            setDealLogKey((k) => k + 1)
                          }}
                        />
                      </Space>
                    ),
                  },
                  {
                    title: '操作',
                    width: 130,
                    render: (_, o: any) => (
                      <Space size={10}>
                        {/* 开票入口原先藏在「履约管理」抽屉的发票 Tab 里，两层太深，提到列表这一层。
                            已开票也保留入口＝重开：后端 issueInvoice 对已开票单不换号，只更新主体/银行快照 */}
                        <IssueInvoiceButton
                          quoteId={o.quote_id}
                          onIssued={load}
                          openAfterIssue
                          asLink
                        >
                          {o.invoice_no ? '重开发票' : '开发票'}
                        </IssueInvoiceButton>
                      </Space>
                    ),
                  },
                ]}
              />
              {/* 客户直付工厂：应收工厂返佣（我方利润 = 差价） */}
              {orders
                .filter((o: any) => o.factory_rebate)
                .map((o: any) => (
                  <FactoryRebatePanel key={`fr-${o.id}`} order={o} canOperate={canOperateDeal(data || {})} onDone={load} />
                ))}
              {/* 订单操作区直接平铺在这一页：录款 / 传付款凭证 / 发票 / 退款 / 返佣 / 完成
                  都在下面这块，不再弹订单抽屉（弹窗套弹窗层级太深，东西找不到） */}
              {activeOrderId && (
                <div style={{ marginTop: 16, borderTop: '1px solid #f0f0f0', paddingTop: 12 }}>
                  <OrderDetail
                    id={activeOrderId}
                    embedded
                    defaultTab="payment"
                    onClose={() => { setOrderDetailId(null); load() }}
                  />
                </div>
              )}
            </section>
          )}
          {step === 2 && id && <DealConfirmLogs inquiryId={id} refreshKey={dealLogKey} />}

          {step === 3 && id && (
            <>
              <section className="inq-card">
                <div className="inq-card-title">客户进度链接</div>
                <TrackLinkBox inquiryId={id} customerName={data.customer_short_name || data.customer_name} />
              </section>
              <section className="inq-card">
                <div className="inq-card-title">发货跟踪</div>
                <DeliveryTracking inquiryId={id} />
              </section>
            </>
          )}
          {step === 3 && (
            <section className="inq-card">
              <div className="inq-card-title">交付流程</div>
              <div style={{ display: 'grid', gap: 14 }}>
                <div>
                  <div style={{ marginBottom: 6, color: '#666' }}>客户收货信息（收货人 / 电话 / 地址）</div>
                  <Input.TextArea
                    rows={2}
                    value={delivery.receiver}
                    onChange={(e) => setDelivery((d) => ({ ...d, receiver: e.target.value }))}
                    placeholder="如：刘总 0812xxxx 雅加达北区 xx 仓库"
                  />
                </div>
                <div>
                  <div style={{ marginBottom: 6, color: '#666' }}>工厂生产排期</div>
                  <Input.TextArea
                    rows={2}
                    value={delivery.schedule}
                    onChange={(e) => setDelivery((d) => ({ ...d, schedule: e.target.value }))}
                    placeholder="如：8/1 排产，8/10 出厂，8/12 装柜"
                  />
                </div>
                <div>
                  <div style={{ marginBottom: 6, color: '#666' }}>预计交付时间</div>
                  <DatePicker
                    style={{ width: 220 }}
                    value={delivery.expected ? dayjs(delivery.expected) : null}
                    onChange={(d) => setDelivery((x) => ({ ...x, expected: d ? d.format('YYYY-MM-DD') : '' }))}
                  />
                </div>
                <div>
                  <div style={{ marginBottom: 6, color: '#666' }}>交付备注</div>
                  <Input.TextArea
                    rows={2}
                    value={delivery.remark}
                    onChange={(e) => setDelivery((d) => ({ ...d, remark: e.target.value }))}
                    placeholder="物流单号 / 验收要求 / 尾款条件等"
                  />
                </div>
                <div>
                  <Button type="primary" loading={savingDelivery} onClick={saveDelivery}>
                    保存交付信息
                  </Button>
                </div>
              </div>
            </section>
          )}

          {/* 订单详情：复用独立页的抽屉组件，关闭后刷新本页数据 */}
          <InquiryItemsEdit
            open={itemsEditOpen}
            inquiry={data}
            onClose={() => setItemsEditOpen(false)}
            onSaved={() => {
              setItemsEditOpen(false)
              load()
            }}
          />
          <OpenOrderModal
            open={!!openOrderQuote}
            quote={openOrderQuote}
            inquiry={data}
            onClose={() => setOpenOrderQuote(null)}
            onDone={afterOpenOrder}
          />
          <Modal open={trackOpen} title="客户进度链接" footer={null} width={640} zIndex={9999} onCancel={() => setTrackOpen(false)} destroyOnClose>
            {id && <TrackLinkBox inquiryId={id} customerName={data.customer_short_name || data.customer_name} />}
            <div style={{ marginTop: 12, color: '#999', fontSize: 12 }}>发货、司机链接在「交付流程」那一步里。</div>
          </Modal>
          <InquiryOverviewEdit
            open={overviewEditOpen}
            inquiry={data}
            onClose={() => setOverviewEditOpen(false)}
            onSaved={() => {
              setOverviewEditOpen(false)
              load()
            }}
          />
        </div>
      )}
    </Drawer>
  )
}

/** 编辑概览：标题/截止/备注任何状态可改；货币/税点仅未派单可改（供应商报价继承币种税率，派单后改会对不上口径） */
function InquiryOverviewEdit({
  open,
  inquiry,
  onClose,
  onSaved,
}: {
  open: boolean
  inquiry: any
  onClose: () => void
  onSaved: () => void
}) {
  const [form] = Form.useForm()
  const [saving, setSaving] = useState(false)
  // 税点/币种一律可改：填错往往开票时才发现，锁死的话只能作废订单重来（05 号单硬拦）。
  // 已派单的只给警告，不再禁用——后端 updateInquiryBasic 会把新税点同步到报价单和发票。
  const taxLocked = !['draft', 'to_dispatch'].includes(inquiry?.status)
  const accounts = useActiveAccounts()
  const [pay, setPay] = useState<PaymentValue>({ channel: '', accountId: null })

  useEffect(() => {
    if (!open || !inquiry) return
    form.setFieldsValue({
      title: inquiry.title || '',
      deadline: inquiry.deadline ? dayjs(inquiry.deadline) : undefined,
      remark: inquiry.remark || '',
      currency: inquiry.currency || 'IDR',
      has_tax: Number(inquiry.tax_rate ?? 0.11) > 0,
    })
    setPay({
      channel: normChannel(inquiry.payment_channel, inquiry.currency),
      accountId: Number(inquiry.payment_account_id || 0) || null,
    })
  }, [open, inquiry, form])

  const submit = async () => {
    const v = await form.validateFields()
    setSaving(true)
    try {
      const basic = {
        id: inquiry.id,
        title: v.title || '',
        deadline: v.deadline ? dayjs(v.deadline).format('YYYY-MM-DD HH:mm:ss') : null,
        remark: v.remark || '',
      }
      const tax = {
        currency: v.currency,
        // 恒为价外加税；含税就是报价外加 VAT_PCT%，不含税就是 0。
        // 老单子若是价内含税，编辑保存一次就统一过来了
        tax_included: 0,
        tax_rate: v.has_tax ? VAT_PCT / 100 : 0,
        payment_channel: pay.channel,
        payment_account_id: pay.channel === 'factory' ? null : pay.accountId,
      }
      // 未派单走 updateInquiry（还能改客户）；已派单走 updateInquiryBasic，
      // 它同样接税点，并把新税点同步到已生成的报价单 / 发票
      const r: any = taxLocked
        ? await api.post('updateInquiryBasic', { ...basic, ...tax })
        : await api.post('updateInquiry', { ...basic, customer_id: inquiry.customer_id, ...tax })
      const synced = Number(r?.synced_quotes || 0)
      message.success(synced > 0 ? `已保存，${synced} 张报价单 / 发票已同步更新` : '已保存')
      onSaved()
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal
      title="编辑商机概览"
      open={open}
      onCancel={onClose}
      onOk={submit}
      okText="保存"
      cancelText="取消"
      confirmLoading={saving}
      width={520}
      zIndex={9999}
      destroyOnClose
    >
      <Form form={form} layout="vertical">
        <Form.Item name="title" label="商机名称">
          <Input placeholder="如：巴淡岛数据中心 电缆一批" />
        </Form.Item>
        <Form.Item name="deadline" label="截止时间（选填）">
          <DatePicker showTime style={{ width: '100%' }} />
        </Form.Item>
        <Form.Item name="remark" label="备注（选填）">
          <Input.TextArea rows={3} />
        </Form.Item>
        {taxLocked && (
          <Alert
            type="warning"
            showIcon
            style={{ marginBottom: 16 }}
            message="已派单，改税点会影响已生成的报价单和发票"
            description="供应商报价是按商机当时的币种和税率提交的，改完口径可能对不上。保存后，该商机下的报价单与发票会按新税点重新计算金额（明细和订单不动）。"
          />
        )}
        <Space size={16} align="start">
          <Form.Item name="currency" label="货币">
            <Radio.Group>
              <Radio.Button value="IDR">IDR</Radio.Button>
              <Radio.Button value="CNY">CNY</Radio.Button>
            </Radio.Group>
          </Form.Item>
          <Form.Item name="has_tax" label="税点" valuePropName="checked">
            <Switch checkedChildren={`有 PPN ${VAT_PCT}%`} unCheckedChildren="不加 PPN" />
          </Form.Item>
        </Space>
        {/* 开关只管有没有税；价格填的是含税价还是不含税价，在「对客报价」和「修改报价单」里换（20261230） */}
        <div className="muted" style={{ fontSize: 12, marginTop: 8, lineHeight: 1.8 }}>
          {Number(inquiry?.price_incl_tax || 0) === 1 ? (
            <><strong>有 PPN</strong> = 这个商机的价格是按<strong>含税价</strong>填的，{VAT_PCT}% 已经在里面，合计 = 各行相加，不再另外加。</>
          ) : (
            <><strong>有 PPN</strong> = 报价单和发票都在报价基础上<strong>另加 {VAT_PCT}%</strong>，合计 = 报价 × {(1 + VAT_PCT / 100).toFixed(2)}。想直接填含税价，到「对客报价」里换。</>
          )}
          <br />
          <strong>不加 PPN</strong> = 不涉税，单据不出现任何 VAT 行，客户只付不含税的数。
        </div>
        <Form.Item label="付款方式" style={{ marginTop: 16 }} extra="选好后自动带出收款账户、PPN 和币种，都可以再手动改">
          <PaymentPicker
            value={pay}
            onChange={setPay}
            accounts={accounts}
            onDefaults={(d) => {
              if (d.hasTax !== undefined) form.setFieldsValue({ has_tax: d.hasTax })
              if (d.currency) form.setFieldsValue({ currency: d.currency })
            }}
          />
        </Form.Item>
      </Form>
    </Modal>
  )
}

/** 编辑商机产品明细（仅未派单可用；保存走 updateInquiry 全量替换） */
function InquiryItemsEdit({
  open,
  inquiry,
  onClose,
  onSaved,
}: {
  open: boolean
  inquiry: any
  onClose: () => void
  onSaved: () => void
}) {
  const [rows, setRows] = useState<any[]>([])
  const [saving, setSaving] = useState(false)

  useEffect(() => {
    if (!open) return
    setRows(
      // 保存是整行重建，这里没带上的字段会被抹掉 —— 图片和目标价必须原样带过去
      (inquiry?.items || []).map((it: any) => ({
        product_name: it.product_name || '',
        spec: it.spec || '',
        unit: it.unit || '件',
        qty: Number(it.qty) || 1,
        remark: it.remark || '',
        image_path: it.image_path || '',
        target_price: it.target_price ?? null,
      })),
    )
  }, [open, inquiry])

  const setCell = (idx: number, key: string, v: any) =>
    setRows((p) => p.map((r, i) => (i === idx ? { ...r, [key]: v } : r)))

  // 弹窗内拖拽排序：纯前端调顺序，点保存时按数组顺序重排 line_no
  const moveRow = (from: number, to: number) => setRows((p) => reorder(p, from, to))
  const rowDnd = useRowDnd(moveRow)

  const submit = async () => {
    const valid = rows.filter((r) => String(r.product_name).trim() !== '')
    if (!valid.length) return message.warning('至少保留一行有产品名的明细')
    const bad = valid.find((r) => !(Number(r.qty) > 0))
    if (bad) return message.warning(`「${bad.product_name}」数量需大于 0`)
    setSaving(true)
    try {
      await api.post('updateInquiry', {
        id: inquiry.id,
        customer_id: inquiry.customer_id,
        title: inquiry.title || '',
        deadline: inquiry.deadline || null,
        remark: inquiry.remark || '',
        items: valid.map((r, i) => ({ ...r, line_no: i + 1 })),
      })
      message.success('明细已保存')
      onSaved()
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal
      title="编辑产品明细"
      open={open}
      onCancel={onClose}
      onOk={submit}
      okText="保存"
      cancelText="取消"
      confirmLoading={saving}
      width={860}
      zIndex={9999}
      destroyOnClose
    >
      <div className="muted" style={{ fontSize: 12, marginBottom: 8 }}>
        按住 ⠿ 上下拖动可调整顺序；也可以直接改左边的序号数字回车（挪很远时更快）。保存后序号按新顺序重排
      </div>
      <style>{dndStyles}</style>
      <Table
        size="small"
        rowKey={(_, i) => String(i)}
        dataSource={rows}
        pagination={false}
        locale={{ emptyText: '没有明细，点下方添加' }}
        onRow={(_, index) => rowDnd.rowProps(index as number)}
        columns={[
          { title: '', width: 34, align: 'center' as const, render: () => <DragHandle /> },
          {
            title: '#',
            width: 56,
            align: 'center' as const,
            render: (_: any, __: any, i: number) => (
              <OrderNoInput index={i} total={rows.length} onJump={moveRow} />
            ),
          },
          ...(hasAnyImage(rows)
            ? [{
                title: '图片',
                width: 58,
                align: 'center' as const,
                render: (_: any, r: any) => <ItemImage path={r.image_path} />,
              }]
            : []),
          {
            title: '产品名 *',
            render: (_, r: any, idx) => (
              <Input size="small" value={r.product_name} onChange={(e) => setCell(idx, 'product_name', e.target.value)} />
            ),
          },
          {
            title: '规格',
            width: 160,
            render: (_, r: any, idx) => (
              <Input size="small" value={r.spec} onChange={(e) => setCell(idx, 'spec', e.target.value)} />
            ),
          },
          {
            title: '数量 *',
            width: 100,
            render: (_, r: any, idx) => (
              <InputNumber
                size="small"
                min={0}
                style={{ width: '100%' }}
                value={r.qty}
                onChange={(v) => setCell(idx, 'qty', v == null ? null : Number(v))}
              />
            ),
          },
          {
            title: '单位',
            width: 90,
            render: (_, r: any, idx) => (
              <Input size="small" value={r.unit} onChange={(e) => setCell(idx, 'unit', e.target.value)} />
            ),
          },
          {
            title: '备注',
            width: 160,
            render: (_, r: any, idx) => (
              <Input size="small" value={r.remark} onChange={(e) => setCell(idx, 'remark', e.target.value)} />
            ),
          },
          {
            title: '排序',
            width: 72,
            align: 'center' as const,
            render: (_: any, __: any, idx: number) => (
              <Space size={2}>
                <Button size="small" type="text" disabled={idx === 0} onClick={() => moveRow(idx, idx - 1)}>↑</Button>
                <Button size="small" type="text" disabled={idx === rows.length - 1} onClick={() => moveRow(idx, idx + 1)}>↓</Button>
              </Space>
            ),
          },
          {
            title: '',
            width: 50,
            render: (_, __, idx) => (
              <a style={{ color: '#ff4d4f' }} onClick={() => setRows((p) => p.filter((_, i) => i !== idx))}>
                删
              </a>
            ),
          },
        ]}
      />
      <Button
        type="dashed"
        block
        style={{ marginTop: 10 }}
        icon={<PlusOutlined />}
        onClick={() => setRows((p) => [...p, { product_name: '', spec: '', unit: '件', qty: 1, remark: '' }])}
      >
        添加一行
      </Button>
    </Modal>
  )
}

/** 报价行上的供应商标签：按需拉取拆分（一个商机通常就 1-2 张报价，开销可忽略） */
function QuoteSupplierTags({ quoteId }: { quoteId: number }) {
  const [sups, setSups] = useState<any[]>([])
  useEffect(() => {
    let alive = true
    api
      .get('getQuoteSupplierBreakdown', { quote_id: quoteId })
      .then((r) => { if (alive) setSups(r.suppliers || []) })
      .catch(() => {})
    return () => { alive = false }
  }, [quoteId])
  if (sups.length === 0) return null
  const named = sups.filter((g: any) => g.supplier_id !== null)
  return (
    <span style={{ display: 'inline-flex', alignItems: 'center', gap: 4 }}>
      {named.length > 1 && (
        <Tag color="gold" style={{ marginInlineEnd: 0 }}>{named.length} 家供货</Tag>
      )}
      <SupplierTags suppliers={sups} max={2} />
    </span>
  )
}

const detailStyles = `
${dndStyles}
.inq-detail .inq-card {
  background: #fff;
  border-radius: 8px;
  padding: 16px 20px;
  margin-bottom: 14px;
  box-shadow: 0 1px 2px rgba(0, 0, 0, 0.03);
}
.inq-detail .inq-card-title {
  font-size: 14px;
  font-weight: 600;
  color: #1f1f1f;
  padding-bottom: 10px;
  margin-bottom: 12px;
  border-bottom: 1px solid #f0f0f0;
  position: relative;
  padding-left: 10px;
}
.inq-detail .inq-card-title::before {
  content: '';
  position: absolute;
  left: 0; top: 1px;
  width: 3px; height: 14px;
  background: #1d57e0;
  border-radius: 2px;
}
.inq-detail .muted { color: #bfbfbf; font-weight: 400; font-size: 12px; }
.inq-meta-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px 24px;
  font-size: 13px;
}
.inq-meta-grid .full { grid-column: 1 / -1; }
.inq-meta-grid .k { color: #8c8c8c; margin-right: 12px; min-width: 48px; display: inline-block; }
.inq-meta-grid .v { color: #1f1f1f; }
.dispatch-list { margin-top: 12px; border: 1px solid #f0f0f0; border-radius: 6px; }
.dispatch-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 8px 12px;
  border-bottom: 1px solid #f0f0f0;
  gap: 12px;
}
.dispatch-row:last-child { border-bottom: none; }
.dispatch-left { display: flex; align-items: center; gap: 8px; min-width: 0; }
.dispatch-right { flex: 1; min-width: 0; text-align: right; }
`

/** 供应商报价展开明细：展开时才拉取，避免详情页一次性打多个请求 */
function SupplierQuoteItems({ quoteId, currency, factor = 1 }: { quoteId: number; currency?: string; /** 按含税价报的商机 = 1.11，单价显示含税数 */ factor?: number }) {
  const [rows, setRows] = useState<any[] | null>(null)
  useEffect(() => {
    let alive = true
    api
      .get('getSupplierQuote', { id: quoteId })
      .then((r) => {
        if (alive) setRows(r.data?.items || [])
      })
      .catch(() => {
        if (alive) setRows([])
      })
    return () => {
      alive = false
    }
  }, [quoteId])
  const sym = currency === 'CNY' ? '¥ ' : 'Rp '
  return (
    <Table
      size="small"
      rowKey="id"
      loading={rows === null}
      dataSource={rows || []}
      pagination={false}
      columns={[
        { title: '品牌', dataIndex: 'brand', width: 120, render: (v: string) => v || '-' },
        { title: '型号', dataIndex: 'model', width: 120, render: (v: string) => v || '-' },
        { title: '规格', dataIndex: 'spec', render: (v: string) => v || '-' },
        {
          title: '数量',
          width: 90,
          render: (_, r: any) => `${Number(r.qty).toLocaleString()} ${r.unit || ''}`,
        },
        {
          title: factor > 1 ? '单价（含税）' : '单价',
          align: 'right' as const,
          width: 130,
          render: (_, r: any) => sym + Math.round(priceShown(Number(r.supplier_price), factor)).toLocaleString(),
        },
        { title: '货期', dataIndex: 'lead_time', width: 90, render: (v: string) => v || '-' },
        { title: '备注', dataIndex: 'remark', render: (v: string) => v || '-' },
      ]}
    />
  )
}

function InternalQuoteEntry({
  inquiry,
  onSaved,
  editSupplierId,
  onEditConsumed,
  compact = false,
  preferredSupplierId = null,
  onGoQuote,
}: {
  inquiry: any
  onSaved: () => void
  /** 这个商机唯一的那家供应商（只派 / 只报了一家时），打开弹窗默认选它并带出已录价格 */
  preferredSupplierId?: number | null
  /** 「保存并去对客报价」：保存后跳到对客报价步骤 */
  onGoQuote?: () => void
  /** 从供应商报价列表点「编辑」时传入，打开弹窗并带出该供应商已录内容 */
  editSupplierId?: number | null
  onEditConsumed?: () => void
  /** 已有报价时收起成文字链接，不再占用醒目按钮位 */
  compact?: boolean
}) {
  const [open, setOpen] = useState(false)
  const [supplierId, setSupplierId] = useState<number | undefined>()
  const [supplierOptions, setSupplierOptions] = useState<any[]>([])
  const [items, setItems] = useState<any[]>([])
  const [remark, setRemark] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [existingQuote, setExistingQuote] = useState<any>(null)
  const [aiBusy, setAiBusy] = useState(false)
  /** AI 识别后自动核对出来的疑点：一直挂在页面上，直到重新识别 */
  const [aiWarnings, setAiWarnings] = useState<string[]>([])
  const [aiChecked, setAiChecked] = useState<{ subtotal: number; calc: number } | null>(null)
  const [aiText, setAiText] = useState('')
  const [leadAll, setLeadAll] = useState('')

  const applyAiResult = (res: any) => {
    const aiItems = res.items || []
    const warns: string[] = res.warnings || []
    setAiWarnings(warns)
    setAiChecked(Number(res.subtotal) > 0 ? { subtotal: Number(res.subtotal), calc: Number(res.calc_total) || 0 } : null)
    if (aiItems.length === 0) {
      message.warning('AI 没识别到能匹配的行')
      return
    }
    const map: Record<number, any> = {}
    for (const it of aiItems) map[it.inquiry_item_id] = it
    setItems((prev) =>
      prev.map((it) => {
        const m = map[it.inquiry_item_id]
        if (!m) return it
        return {
          ...it,
          brand: m.brand || it.brand,
          model: m.model || it.model,
          supplier_price: m.supplier_price > 0 ? Number(m.supplier_price) : it.supplier_price,
          lead_time: m.lead_time || it.lead_time,
          remark: m.remark || it.remark,
        }
      }),
    )
    if (res.remark) setRemark((r) => (r ? `${r}\n${res.remark}` : res.remark))

    if (res.mode === 'table') {
      // 表格路径：行数是读出来的，不是 AI 数的。这里要讲清三件事——
      // 读到几行、对上几行、没对上的是哪几行
      const read = Number(res.rows_read || aiItems.length)
      const matched = aiItems.length
      const unmatched: any[] = res.unmatched || []
      message.success(`表格逐行直读 ${read} 行，自动对上 ${matched} 行`)
      if (res.match_mode === 'positional') {
        message.info('报价行数和询价行数一致但名称写法不同，已按行序一一对应，请重点核对', 6)
      }
      if (unmatched.length > 0) {
        message.warning({
          content: `有 ${unmatched.length} 行没能对上询价明细，需要手工填：`
            + unmatched.slice(0, 5).map((u) => u.product_name).join('、')
            + (unmatched.length > 5 ? ` 等 ${unmatched.length} 行` : ''),
          duration: 10,
        })
      }
    } else {
      if (warns.length > 0) {
        message.warning(`AI 识别 ${aiItems.length}/${res.total_inquiry_items || items.length} 行，自动核对发现 ${warns.length} 处疑点，见上方黄色提示`, 6)
      } else {
        message.success(`AI 识别 ${aiItems.length}/${res.total_inquiry_items || items.length} 行，请核对单价后保存`)
      }
    }
    if (!supplierId) {
      message.info('还没选供应商。现在选不会清掉这些单价，放心选', 5)
    }
  }

  const aiParseText = async () => {
    if (!aiText.trim()) {
      message.warning('请粘贴报价文本')
      return
    }
    setAiBusy(true)
    try {
      setAiWarnings([])
      setAiChecked(null)
      const fd = new FormData()
      fd.append('text', aiText.trim())
      fd.append('inquiry_id', String(inquiry.id))
      const res = await api.upload('aiParseSupplierQuoteForInquiry', fd)
      applyAiResult(res)
    } catch (e: any) {
      message.error(e?.response?.data?.message || e?.message || 'AI 识别失败')
    } finally {
      setAiBusy(false)
    }
  }

  const aiParseFile = async (file: File) => {
    if (file.size > 30 * 1024 * 1024) {
      message.error('文件不能超过 30MB')
      return false
    }
    setAiBusy(true)
    try {
      const fd = new FormData()
      try {
        // PDF 逐页转图分别上传，绕过服务器 poppler 依赖；
        // 不拼长图——拼完每页会被缩到看不清（漏行的主因）
        const { appendFilesToForm } = await import('../utils/pdfToImages')
        const pages = await appendFilesToForm(fd, file)
        if (pages > 1) message.info(`PDF 已转成 ${pages} 张图，逐页识别`, 1.5)
      } catch (e: any) {
        message.error('PDF 转图失败：' + (e?.message || ''))
        setAiBusy(false)
        return false
      }
      setAiWarnings([])
      setAiChecked(null)
      fd.append('inquiry_id', String(inquiry.id))
      const res = await api.upload('aiParseSupplierQuoteForInquiry', fd)
      applyAiResult(res)
    } catch (e: any) {
      message.error(e?.response?.data?.message || e.message || 'AI 识别失败')
    } finally {
      setAiBusy(false)
    }
    return false
  }

  const blankRows = () =>
    (inquiry.items || []).map((it: any) => ({
      inquiry_item_id: it.id,
      product_name: it.product_name,
      spec: it.spec,
      unit: it.unit,
      qty: Number(it.qty),
      brand: '',
      model: '',
      supplier_price: null,
      lead_time: '',
      remark: '',
    }))

  /** 当前表里是不是已经有录入/识别出来的内容 —— 有就不能默默冲掉 */
  const hasEnteredData = () =>
    remark.trim() !== '' ||
    items.some(
      (it) =>
        (Number(it.supplier_price) || 0) > 0 ||
        (it.brand || '').trim() !== '' ||
        (it.model || '').trim() !== '' ||
        (it.lead_time || '').trim() !== '' ||
        (it.remark || '').trim() !== '',
    )

  /**
   * 选定供应商后：若该供应商已录过报价，回填上次的值，避免重复手敲
   *
   * 【20260825 修】原来第一行就是 setItems(blankRows())，无条件清空。
   * 实际用法常常是「先粘表格识别出单价，才想起来还没选供应商」，
   * 这时一选供应商，刚识别出来的 143 行单价全没了，还得重来一遍。
   * 现在：表里已经有内容就绝不静默清空——该家没有历史报价就原样保留，
   * 有历史报价则让用户自己决定覆盖还是保留。
   */
  const loadExisting = async (sid: number) => {
    const dirty = hasEnteredData()
    if (!dirty) {
      setItems(blankRows())
      setRemark('')
    }
    setExistingQuote(null)
    if (!sid) return
    try {
      const r = await api.get('listSupplierQuotes', {
        inquiry_id: inquiry.id,
        supplier_id: sid,
        page_size: 1,
      })
      const q = (r.items || [])[0]
      if (!q) {
        // 这家没录过报价：当前识别出来的内容原样留着，正好接着保存
        if (dirty) message.success('已选供应商，当前识别出来的单价保留')
        return
      }
      const detail = await api.get('getSupplierQuote', { id: q.id })
      const d = detail.data || {}
      const byItem: Record<string, any> = {}
      for (const x of d.items || []) byItem[String(x.inquiry_item_id)] = x

      const fillFromExisting = () => {
        setItems(
          blankRows().map((it: any) => {
            const m = byItem[String(it.inquiry_item_id)]
            if (!m) return it
            return {
              ...it,
              brand: m.brand || '',
              model: m.model || '',
              // 按含税价报的商机：这里填的、显示的都是含税数（库里存的是不含税）
              supplier_price: Number(m.supplier_price) > 0 ? priceShown(Number(m.supplier_price), priceFactor(inquiry)) : null,
              lead_time: m.lead_time || '',
              remark: m.remark || '',
            }
          }),
        )
        setRemark(d.remark || '')
      }

      setExistingQuote({ id: q.id, no: q.no, status: q.status, created_at: q.created_at })

      if (!dirty) {
        fillFromExisting()
        return
      }
      // 两边都有数据：让人自己选，不替他做主
      Modal.confirm({
        title: `${q.no} 这家之前已经录过报价`,
        content: '当前表里是你刚识别/填写的内容。要用上次录的覆盖掉吗？',
        okText: '用上次录的覆盖',
        cancelText: '保留当前识别结果',
        onOk: fillFromExisting,
      })
    } catch {
      /* 拉不到就当新录入，不打断操作 */
    }
  }

  const init = async () => {
    setOpen(true)
    setSupplierId(undefined)
    setExistingQuote(null)
    setItems(blankRows())
    setRemark('')
    setLeadAll('')
    const r = await api.get('listSuppliers', { page_size: 5000 })
    setSupplierOptions(
      r.items.map((s: any) => ({ label: `${s.name}（${s.category || '通用'}）`, value: s.id })),
    )
    // 只有一家供应商时不用每次再选：直接选中，并带出它已经录过的价格
    if (preferredSupplierId && !editSupplierId) {
      setSupplierId(preferredSupplierId)
      await loadExisting(preferredSupplierId)
    }
  }

  // 外部点「编辑」：开弹窗 → 载供应商列表 → 预选并带出已录内容
  useEffect(() => {
    if (!editSupplierId) return
    ;(async () => {
      await init()
      setSupplierId(editSupplierId)
      await loadExisting(editSupplierId)
      onEditConsumed?.()
    })()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [editSupplierId])


  const submit = async (goQuote = false) => {
    if (!supplierId) return message.warning('请选择供应商')
    // 只录这家能供的行：没填单价的行不算它的（一张清单可以分给几家，不必每行都填）
    const priced = items.filter((it) => Number(it.supplier_price) > 0)
    if (priced.length === 0) return message.warning('至少给一行填上单价')
    setSubmitting(true)
    try {
      await api.post('internalSubmitQuote', {
        inquiry_id: inquiry.id,
        supplier_id: supplierId,
        remark,
        price_incl_tax: inclOn(inquiry) ? 1 : 0,
        items: priced,
      })
      message.success(
        priced.length < items.length
          ? `已录入 ${priced.length} 行（另外 ${items.length - priced.length} 行没填价，不算这家的，可以再录别家）`
          : '已录入',
        5,
      )
      setOpen(false)
      setSupplierId(undefined)
      onSaved()
      if (goQuote) onGoQuote?.()
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <>
      {compact ? (
        <a onClick={init} style={{ fontSize: 13 }}>
          <EditOutlined /> {preferredSupplierId ? '修改 / 补录供应商报价' : '再录一家供应商报价'}
        </a>
      ) : (
        <Button icon={<EditOutlined />} onClick={init}>
          代录入报价
        </Button>
      )}
      <Modal
        title="代录入供应商报价"
        open={open}
        onCancel={() => setOpen(false)}
        width={920}
        destroyOnClose
        footer={[
          <Button key="c" onClick={() => setOpen(false)}>取消</Button>,
          <Button key="s" loading={submitting} onClick={() => submit(false)}>保存</Button>,
          <Button key="go" type="primary" loading={submitting} onClick={() => submit(true)}>
            保存并去对客报价
          </Button>,
        ]}
      >
        <Space direction="vertical" size={16} style={{ width: '100%' }}>
          <div>
            <Typography.Text>供应商 *</Typography.Text>
            <div>
              <ProFormSelect
                noStyle
                fieldProps={{
                  style: { width: 360 },
                  value: supplierId,
                  onChange: (v: any) => {
                    setSupplierId(v)
                    loadExisting(Number(v))
                  },
                }}
                options={supplierOptions}
                showSearch
                placeholder="选择供应商"
              />
            </div>
            {existingQuote && (
              <Alert
                style={{ marginTop: 10 }}
                type={existingQuote.status === 'adopted' ? 'warning' : 'info'}
                showIcon
                message={`该供应商已录入过报价（${existingQuote.no}），已带出上次填写的内容`}
                description={
                  existingQuote.status === 'adopted'
                    ? '这份报价已被采纳，保存会另建一份新报价单，原件保留不动。'
                    : `保存将覆盖这份报价，单号 ${existingQuote.no} 保持不变。`
                }
              />
            )}
          </div>

          <div style={{ background: '#f0f5ff', padding: 12, borderRadius: 6, borderLeft: '3px solid #1d57e0' }}>
            <Typography.Text strong style={{ color: '#1d57e0' }}>AI 识别供应商报价单</Typography.Text>
            <span style={{ marginLeft: 8, color: '#8c8c8c', fontSize: 12 }}>
              自动按产品名+规格匹配询价行，填进下方单价
            </span>
            <div style={{ marginTop: 8 }}>
              <Upload
                accept="image/*,.pdf,.xlsx,.csv,.txt"
                showUploadList={false}
                beforeUpload={(f) => { aiParseFile(f); return false }}
              >
                <Button
                  type="primary"
                  ghost
                  icon={<PictureOutlined />}
                  loading={aiBusy}
                >
                  {aiBusy ? '识别中...' : '📎 上传文件（图/PDF/Excel）'}
                </Button>
              </Upload>
            </div>
            <div style={{ marginTop: 10 }}>
              <Typography.Text type="secondary" style={{ fontSize: 12 }}>
                或者直接粘贴供应商发的文字或图片（微信、邮件复制的都行，图片粘贴后自动识别）：
              </Typography.Text>
              <Input.TextArea
                rows={4}
                value={aiText}
                onChange={(e) => setAiText(e.target.value)}
                onPaste={(e) => {
                  const f = pastedFile(e)
                  if (!f) return
                  if (aiBusy) return void message.info('上一张还在识别，等它完成再粘贴')
                  message.info('已收到粘贴的图片，正在识别…', 2)
                  aiParseFile(f)
                }}
                placeholder={`粘贴文字，或者直接粘贴图片（复制图片 / 截图后 Ctrl+V，自动识别）。文字如：\n铜电缆 NYA 1x35   200米   Rp 85,000\n角铝 3.5           30支   Rp 220,000\n交货 7 天，付款方式：定金 30% 尾款货前付清`}
                style={{ marginTop: 4 }}
              />
              <div style={{ marginTop: 6, textAlign: 'right' }}>
                <Button size="small" type="primary" loading={aiBusy} onClick={aiParseText}>
                  📝 识别粘贴的文字
                </Button>
              </div>
            </div>
          </div>

          {aiWarnings.length > 0 && (
            <Alert
              type="warning"
              showIcon
              message={`自动核对发现 ${aiWarnings.length} 处疑点，保存前请对着报价单核一遍`}
              description={
                <ul style={{ margin: 0, paddingLeft: 18 }}>
                  {aiWarnings.map((w, i) => (
                    <li key={i}>{w}</li>
                  ))}
                </ul>
              }
            />
          )}
          {aiWarnings.length === 0 && aiChecked && (
            <Alert
              type="success"
              showIcon
              message={`已自动核对：识别出的单价 × 数量合计 ${aiChecked.calc.toLocaleString('en-US')}，和报价单上的总价 ${aiChecked.subtotal.toLocaleString('en-US')} 一致`}
            />
          )}

          <Space size={8} wrap style={{ marginBottom: -6 }}>
            <Typography.Text type="secondary" style={{ fontSize: 13 }}>统一货期</Typography.Text>
            <Input
              size="small"
              style={{ width: 160 }}
              placeholder="如：现货 / 7 天"
              value={leadAll}
              onChange={(e) => setLeadAll(e.target.value)}
              onPressEnter={() => leadAll.trim() && setItems((p) => p.map((x) => ({ ...x, lead_time: leadAll.trim() })))}
            />
            <Button
              size="small"
              disabled={!leadAll.trim()}
              onClick={() => setItems((p) => p.map((x) => ({ ...x, lead_time: leadAll.trim() })))}
            >
              应用到所有行
            </Button>
            <Typography.Text type="secondary" style={{ fontSize: 12 }}>
              单价只填这家能供的行，没填的不算它的
            </Typography.Text>
          </Space>
          <Table
            rowKey="inquiry_item_id"
            dataSource={items}
            pagination={false}
            size="small"
            columns={[
              { title: '产品', dataIndex: 'product_name', width: 160 },
              { title: '规格', dataIndex: 'spec', width: 120 },
              {
                title: '需求',
                width: 90,
                render: (_, r: any) => `${r.qty} ${r.unit}`,
              },
              {
                title: '品牌',
                width: 130,
                render: (_, r: any, idx) => (
                  <Input
                    size="small"
                    value={r.brand}
                    onChange={(e) =>
                      setItems((p) => p.map((x, i) => (i === idx ? { ...x, brand: e.target.value } : x)))
                    }
                  />
                ),
              },
              {
                title: '型号',
                width: 130,
                render: (_, r: any, idx) => (
                  <Input
                    size="small"
                    value={r.model}
                    onChange={(e) =>
                      setItems((p) => p.map((x, i) => (i === idx ? { ...x, model: e.target.value } : x)))
                    }
                  />
                ),
              },
              {
                title: Number(inquiry?.tax_rate) > 0 ? `单价${inclOn(inquiry) ? '（含税）' : '（不含税）'} *` : '单价 *',
                width: 140,
                render: (_, r: any, idx) => (
                  <InputNumber
                    size="small"
                    min={0}
                    style={{ width: '100%' }}
                    controls={false}
                    formatter={(v) => (v == null || v === '' ? '' : `${v}`.replace(/\B(?=(\d{3})+(?!\d))/g, ','))}
                    parser={(v) => (v ? Number(String(v).replace(/,/g, '')) : ('' as any))}
                    value={r.supplier_price ?? undefined}
                    onChange={(v) =>
                      setItems((p) =>
                        p.map((x, i) => (i === idx ? { ...x, supplier_price: v == null ? null : Number(v) } : x)),
                      )
                    }
                  />
                ),
              },
              {
                title: '货期',
                width: 100,
                render: (_, r: any, idx) => (
                  <Input
                    size="small"
                    value={r.lead_time}
                    onChange={(e) =>
                      setItems((p) => p.map((x, i) => (i === idx ? { ...x, lead_time: e.target.value } : x)))
                    }
                  />
                ),
              },
            ]}
          />

          <div>
            <Typography.Text>备注</Typography.Text>
            <Input.TextArea rows={2} value={remark} onChange={(e) => setRemark(e.target.value)} />
          </div>
        </Space>
      </Modal>
    </>
  )
}
