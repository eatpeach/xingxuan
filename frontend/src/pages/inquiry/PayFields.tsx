import { useState } from 'react'
import { Descriptions, Input, Modal, Radio, Tag, Tooltip, message } from 'antd'
import { api } from '../../api'
import { PAY_VIA_OPTIONS, isPrepaid, payNoteRequired, payTag, payViaShort } from '../../utils/payVia'
import type { CorpState, PayVia } from '../../utils/payVia'
import { channelLabel, fmtMoney } from './dealText'

/**
 * 钱是怎么付的（20261224）：对公 / 对私 / 人民币。
 * 先付了私账或人民币的照样算成交，但要一直提醒催客户对公转账、开税票。规则见 backend/api/handlers/deal_confirm.php 文件头。
 */

export interface PayValue { via: PayVia; corp: CorpState; note: string }

/** 改付款情况要用到的订单信息，商机列表、商机详情、提醒清单三处都凑得出来 */
export interface PayDeal {
  order_id: number
  order_no: string
  amount: number
  currency: string
  payment_channel?: string
  tax_rate?: number
  pay_via?: PayVia
  corp_state?: CorpState
  corp_note?: string
  corp_at?: string | null
}

/** 填得不对返回要提示的话，没问题返回空 */
export function payError(v: PayValue, deal: PayDeal): string {
  if (!v.via) return '先选一下钱是怎么付的'
  if (isPrepaid(v.via) && payNoteRequired(deal.payment_channel, deal.tax_rate, v.corp) && v.note.trim().length < 2) return '这单开单时是对公、加了 PPN 的，写一下为什么不用补对公'
  return ''
}

export const payParams = (v: PayValue) => ({ pay_via: v.via, corp: isPrepaid(v.via) ? v.corp : '', note: v.note.trim() })

/** 表单部分。editing = 已经确认过的单回来改，多一个「已经转过来了」 */
export function PayFields({ value, onChange, deal, editing, error }: {
  value: PayValue
  onChange: (v: PayValue) => void
  deal: PayDeal
  editing?: boolean
  error?: string
}) {
  const pre = isPrepaid(value.via)
  const needNote = pre && payNoteRequired(deal.payment_channel, deal.tax_rate, value.corp)
  const small = { fontSize: 13, color: '#8c8c8c', lineHeight: 1.7, marginTop: 6 } as const
  return (
    <div>
      <div style={{ marginBottom: 6 }}><b>钱是怎么付的？</b></div>
      <Radio.Group optionType="button" buttonStyle="solid" value={value.via || undefined} options={PAY_VIA_OPTIONS}
        onChange={(e) => onChange({ ...value, via: e.target.value, corp: value.corp || 'wait' })} />
      {value.via === 'company' && <div style={small}>钱已经到公司账户。</div>}
      {pre && (
        <>
          <div style={{ margin: '14px 0 6px' }}><b>{editing ? '对公转账到哪一步了？' : '客户后面还要对公转过来吗？'}</b></div>
          <Radio.Group optionType="button" buttonStyle="solid" value={value.corp} onChange={(e) => onChange({ ...value, corp: e.target.value })}
            options={editing
              ? [{ value: 'wait', label: '还没转，提醒我催' }, { value: 'done', label: '已经转过来了' }, { value: 'none', label: '不用补对公' }]
              : [{ value: 'wait', label: '要，提醒我催' }, { value: 'none', label: '不用补对公' }]} />
          <div style={small}>
            {value.corp === 'wait' && '照样算当周的业绩和毛利。系统会一直提醒催客户对公转账，转过来以后再提醒开税票，业绩不会算两次。'}
            {value.corp === 'done' && '催款的提醒停掉，改成提醒开税票，开完就不再提醒。'}
            {value.corp === 'none' && '照样算当周的业绩和毛利，不再提醒，税票记成「无需开票」。'}
          </div>
          {value.corp !== 'none' && deal.tax_rate === 0 && (
            <div style={{ ...small, color: '#d46b08' }}>这单没加 PPN。要走对公、开税票的话，记得让客户按加 11% 的金额转。</div>
          )}
          <Input style={{ marginTop: 10 }} maxLength={200} value={value.note} status={error && needNote ? 'error' : undefined}
            placeholder={needNote ? '写一下为什么不用补对公（必填）' : '备注（可不填），例：付了 ¥ 23,000 到微信，说下周三转对公'}
            onChange={(e) => onChange({ ...value, note: e.target.value })} />
        </>
      )}
      {error && <div style={{ color: '#ff4d4f', fontSize: 13, marginTop: 8 }}>{error}</div>}
    </div>
  )
}

/** 已经确认到账的单，改付款情况 */
export function PayEditModal({ deal, customer, preset, onClose, onDone }: {
  deal: PayDeal
  customer: string
  /** 打开时先选好哪一项，例如从提醒里点「不用补」进来 */
  preset?: Partial<PayValue>
  onClose: () => void
  onDone: () => void
}) {
  const [v, setV] = useState<PayValue>({ via: deal.pay_via || '', corp: deal.corp_state || 'wait', note: deal.corp_note || '', ...preset })
  const [err, setErr] = useState('')
  const [saving, setSaving] = useState(false)
  const save = async () => {
    const e = payError(v, deal)
    setErr(e)
    if (e) return
    setSaving(true)
    try {
      await api.post('saveDealPay', { order_id: deal.order_id, ...payParams(v) })
      message.success('已保存')
      onDone()
    } catch { /* 拦截器已提示 */ } finally { setSaving(false) }
  }
  return (
    <Modal open title="付款情况" onCancel={onClose} onOk={save} okText="保存" cancelText="取消" confirmLoading={saving} zIndex={9999} destroyOnClose>
      <Descriptions size="small" column={1} bordered style={{ margin: '12px 0 16px' }} labelStyle={{ width: 110 }}>
        <Descriptions.Item label="单号">{deal.order_no}</Descriptions.Item>
        <Descriptions.Item label="客户">{customer || '-'}</Descriptions.Item>
        <Descriptions.Item label="订单金额"><b>{fmtMoney(deal.currency, deal.amount)}</b></Descriptions.Item>
        <Descriptions.Item label="开单时约定">{channelLabel(deal.payment_channel)}</Descriptions.Item>
      </Descriptions>
      <PayFields value={v} onChange={(x) => { setV(x); setErr('') }} deal={deal} editing error={err} />
    </Modal>
  )
}

/**
 * 「确认到账」下面的小标：对公 / 人民币·等对公 / 对公已到，点一下能改。
 * 上线前确认的老单没记付款方式：手动确认过的给个「标付款方式」的入口，系统迁移过来的历史单在列表里不打扰。
 */
export function DealPayTag({ deal, customer, canEdit, askOld, onDone }: {
  deal: PayDeal
  customer: string
  canEdit: boolean
  askOld: boolean
  onDone: () => void
}) {
  const [open, setOpen] = useState(false)
  if (deal.payment_channel === 'factory' || deal.pay_via === 'factory') return null
  const t = payTag(deal.pay_via, deal.corp_state)
  if (!t && !(canEdit && askOld)) return null
  const lines = [
    deal.corp_state === 'done' && `先付的${payViaShort(deal.pay_via)}，对公 ${String(deal.corp_at || '').slice(5, 10)} 到账`,
    deal.corp_state === 'wait' && `先付了${payViaShort(deal.pay_via)}，等客户对公转过来`,
    deal.corp_state === 'none' && '不用补对公',
    deal.corp_note,
    canEdit && (t ? '点一下可以改' : '这单确认的时候还没有这一项，点一下补上'),
  ].filter(Boolean)
  return (
    <span onClick={(e) => e.stopPropagation()}>
      <Tooltip title={lines.map((x, i) => <div key={i}>{x}</div>)}>
        <Tag color={t?.color} onClick={canEdit ? () => setOpen(true) : undefined}
          style={{ marginInlineEnd: 0, cursor: canEdit ? 'pointer' : 'default', ...(t ? {} : { background: '#fff', borderStyle: 'dashed', color: '#8c8c8c' }) }}>
          {t ? t.text : '标付款方式'}
        </Tag>
      </Tooltip>
      {open && <PayEditModal deal={deal} customer={customer} onClose={() => setOpen(false)} onDone={() => { setOpen(false); onDone() }} />}
    </span>
  )
}
