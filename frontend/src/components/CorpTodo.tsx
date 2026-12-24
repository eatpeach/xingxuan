import { useCallback, useEffect, useState } from 'react'
import { Alert, Badge, Button, Modal, Popconfirm, Space, Tag, Tooltip, message } from 'antd'
import { BellOutlined } from '@ant-design/icons'
import { useNavigate } from 'react-router-dom'
import { api } from '../api'
import { fmtMoney } from '../pages/inquiry/dealText'
import { PayEditModal } from '../pages/inquiry/PayFields'
import { corpTodoText, payViaShort, sumText } from '../utils/payVia'
import type { CorpTodoItem } from '../utils/payVia'

/**
 * 催对公、开税票的提醒（20261224）：工作台顶上、商机管理工具栏共用。
 * 客户先付了私账 / 人民币的单：① 催客户对公转账 ② 对公到了开税票。两步都做完才消失。
 * 数据和「谁看得到」见 backend/api/handlers/deal_confirm.php 的 dealCorpTodo()。
 */

/** 清单。refreshKey 变了就重新拉 */
export function useCorpTodo(refreshKey: unknown = 0) {
  const [items, setItems] = useState<CorpTodoItem[]>([])
  const load = useCallback(() => {
    api.get('listCorpTodo').then((r: any) => setItems(r.items || [])).catch(() => {})
  }, [])
  useEffect(load, [load, refreshKey])
  return { items, load }
}

/** 等一周还没转的标红 */
const LATE_DAYS = 7
const SHOWN = 6

export function corpTodoTitle(items: CorpTodoItem[]): string {
  const corp = items.filter((x) => x.step === 'corp')
  const tax = items.filter((x) => x.step === 'tax')
  return [
    corp.length && `${corp.length} 单要催客户对公转账（${sumText(corp)}）`,
    tax.length && `${tax.length} 单对公到了，要开税票`,
  ].filter(Boolean).join('，')
}

export function CorpTodoList({ items, onChanged, onOpen }: {
  items: CorpTodoItem[]
  onChanged: () => void
  onOpen: (inquiryId: number) => void
}) {
  const nav = useNavigate()
  const [all, setAll] = useState(false)
  const [skip, setSkip] = useState<CorpTodoItem | null>(null)
  const arrived = async (x: CorpTodoItem) => {
    try {
      await api.post('saveDealPay', { order_id: x.order_id, corp: 'done' })
      message.success('记好了：对公已到。接下来提醒开税票')
      onChanged()
    } catch { /* 拦截器已提示 */ }
  }
  const shown = all ? items : items.slice(0, SHOWN)
  return (
    <div>
      {shown.map((x) => (
        <div key={x.order_id} style={{ display: 'flex', flexWrap: 'wrap', gap: '4px 16px', alignItems: 'center', justifyContent: 'space-between', padding: '8px 0', borderTop: '1px solid rgba(0,0,0,.06)' }}>
          <div style={{ flex: '1 1 420px', minWidth: 0, lineHeight: 1.6 }}>
            <Tag color={x.step === 'corp' ? 'orange' : 'blue'}>{x.step === 'corp' ? '催对公' : '开税票'}</Tag>
            <a onClick={() => x.inquiry_id && onOpen(x.inquiry_id)}><b>{x.customer_name || '-'}</b>{x.customer_code && ` ${x.customer_code}`}</a>
            {' '}<b style={{ whiteSpace: 'nowrap' }}>{fmtMoney(x.currency, x.amount)}</b>
            {x.tax_rate > 0
              ? <span style={{ color: '#8c8c8c', whiteSpace: 'nowrap' }}>（含税）</span>
              : <Tooltip title="开单时没加 PPN。走对公、开税票的话，要按加 11% 的金额收"><span style={{ color: '#d46b08', whiteSpace: 'nowrap' }}>（没加 PPN）</span></Tooltip>}
            <div style={{ fontSize: 13, color: '#8c8c8c' }}>
              <span style={x.step === 'corp' && x.days >= LATE_DAYS ? { color: '#cf1322' } : undefined}>{corpTodoText(x)}</span>
              {x.inquiry_title && ` · ${x.inquiry_title}`}{x.owner_name && ` · ${x.owner_name}`}
              {x.corp_note && <span style={{ color: '#595959' }}> · {x.corp_note}</span>}
            </div>
          </div>
          <Space size={12}>
            {x.step === 'tax'
              ? x.can_operate
                ? <a onClick={() => nav('/admin/finance', { state: { tab: 'tax_out' } })}>去开税票</a>
                : <span style={{ color: '#bfbfbf', fontSize: 13 }}>等财务开</span>
              : x.can_operate
                ? (
                  <>
                    <Popconfirm title="对公的钱到公司账户了？" description={`先付的${payViaShort(x.pay_via)}已经算过业绩，不会再算一次`} okText="到了" cancelText="还没" onConfirm={() => arrived(x)}>
                      <Button size="small" type="primary">对公到了</Button>
                    </Popconfirm>
                    <a style={{ color: '#8c8c8c' }} onClick={() => setSkip(x)}>不用补</a>
                  </>
                )
                : <span style={{ color: '#bfbfbf', fontSize: 13 }}>等{x.owner_name || '负责人'}处理</span>}
          </Space>
        </div>
      ))}
      {items.length > SHOWN && <a onClick={() => setAll((v) => !v)}>{all ? '收起' : `还有 ${items.length - SHOWN} 单，全部展开`}</a>}
      {skip && (
        <PayEditModal deal={{ ...skip, amount: skip.net }} customer={skip.customer_name} preset={{ corp: 'none' }}
          onClose={() => setSkip(null)} onDone={() => { setSkip(null); onChanged() }} />
      )}
    </div>
  )
}

/** 工作台顶上那一条。没有要盯的就不显示 */
export function CorpTodoAlert() {
  const nav = useNavigate()
  const { items, load } = useCorpTodo()
  if (!items.length) return null
  return (
    <Alert type="warning" showIcon style={{ marginBottom: 16 }} message={corpTodoTitle(items)}
      description={<CorpTodoList items={items} onChanged={load} onOpen={(id) => nav('/admin/inquiries', { state: { openInquiryId: id } })} />} />
  )
}

/** 商机管理工具栏上的入口：有要盯的才显示，点开是同一份清单 */
export function CorpTodoButton({ refreshKey, onOpen, onChanged }: { refreshKey: unknown; onOpen: (inquiryId: number) => void; onChanged: () => void }) {
  const { items, load } = useCorpTodo(refreshKey)
  const [open, setOpen] = useState(false)
  if (!items.length && !open) return null
  return (
    <>
      <Badge count={items.length} size="small">
        <Button icon={<BellOutlined />} onClick={() => setOpen(true)}>催对公 / 开税票</Button>
      </Badge>
      <Modal open={open} title="催对公转账、开税票" footer={null} width={860} onCancel={() => setOpen(false)} destroyOnClose>
        <div style={{ color: '#595959', marginBottom: 8 }}>{items.length ? corpTodoTitle(items) : '都处理完了'}</div>
        <CorpTodoList items={items} onChanged={() => { load(); onChanged() }} onOpen={(id) => { setOpen(false); onOpen(id) }} />
      </Modal>
    </>
  )
}
