import { useCallback, useEffect, useState } from 'react'
import { Button, Drawer, Dropdown, Empty, Form, Grid, Input, Modal, Spin, Table, Tabs, Tag, Tooltip, message } from 'antd'
import { DownloadOutlined, EditOutlined } from '@ant-design/icons'
import { api } from '../../api'
import { getThemeColor } from '../../theme'
import { DealTags } from './BiggestCell'
import PayeeForm from './PayeeForm'
import { Deal, Pay, Payee, md, num, rp, tiao } from './shared'

/** 几笔付款的备注合在一起；「退回来的」这几个字金额上已经看得出来，有别的说明就不再重复 */
const notes = (d: Deal) => {
  const all = [...new Set(d.pays.map((x) => x.note).filter(Boolean))]
  return (all.length > 1 ? all.filter((x) => x !== '退回来的') : all).join('；')
}

/** 点进一家供应商：每月多少、每一单、买过的货和价格变化 */
export default function DealDrawer({ dealKey, range, covered, kinds, agentLabel, onClose, onChanged, onOpenInquiry }: {
  dealKey: string
  range: { from: string; to: string }
  /** 选的日期里实际有流水的那一段，只用来显示 */
  covered: { from: string; to: string }
  kinds: Record<string, string>
  agentLabel: string
  onClose: () => void
  onChanged: () => void
  onOpenInquiry: (id: number) => void
}) {
  const [d, setD] = useState<any>(null)
  const [editPayee, setEditPayee] = useState<Payee | null>(null)
  const [editPay, setEditPay] = useState<{ pay: Pay; deal: Deal } | null>(null)
  const phone = !Grid.useBreakpoint().md

  const load = useCallback(() => {
    api.get('supplierDealDetail', { key: dealKey, ...range }).then(setD).catch(() => onClose())
  }, [dealKey, range.from, range.to])
  useEffect(load, [load])

  const deals: Deal[] = d?.deals || []
  const goods: any[] = d?.goods || []
  const months: Array<{ month: string; amount: number }> = d?.monthly || []
  const max = Math.max(1, ...months.map((m) => m.amount))
  const payees: Payee[] = d?.payees || []
  const p = payees[0]
  const facts: Array<[string, string]> = p ? ([
    ['主要买什么', p.main_goods], ['返点', p.rebate], ['谈下来的条件', p.terms], ['备注', p.remark],
  ] as Array<[string, string]>).filter((x) => x[1]) : []

  return (
    <Drawer open width={phone ? '100%' : 860} onClose={onClose} title={d?.name || '供应商'}
      extra={d && (
        <>
          <Dropdown menu={{
            items: [
              { key: 'in', label: '自己看的（带客户、单号）' },
              { key: 'supplier', label: '给这家供应商看的（只有他自己的货和金额）' },
            ],
            onClick: ({ key }) => { api.download('exportSupplierDeals', { key: dealKey, ...range, ...(key === 'supplier' ? { view: 'supplier' } : {}) }, '成交明细.xlsx').catch(() => {}) },
          }}>
            <Button icon={<DownloadOutlined />}>导出</Button>
          </Dropdown>
          {d.can_edit && p && <Button icon={<EditOutlined />} style={{ marginInlineStart: 8 }} onClick={() => setEditPayee(p)}>改资料</Button>}
        </>
      )}>
      {!d ? <Spin /> : (
        <div className="sd" style={{ ['--sd-main' as any]: getThemeColor() }}>
          <div style={{ display: 'flex', justifyContent: 'space-between', gap: 24, flexWrap: 'wrap', alignItems: 'flex-end' }}>
            <div>
              <div className="muted">成交额（{md(covered.from)} 到 {md(covered.to)}）</div>
              <Tooltip title={rp(d.total)}><div style={{ fontSize: 30, fontWeight: 600 }}>{tiao(d.total)}</div></Tooltip>
              {payees.length > 0 && <div className="muted small">银行户名：{payees.map((x) => x.name).join('；')}</div>}
            </div>
            {months.length > 1 && (
              <div className="months" role="img" aria-label="每月成交额">
                {months.map((m) => (
                  <Tooltip key={m.month} title={`${m.month}：${rp(m.amount)}`}>
                    <div className="m">
                      <div className="n">{tiao(m.amount)}</div>
                      <div className="plot"><i style={{ height: `${Math.max(0, (m.amount / max) * 100)}%` }} /></div>
                      <div className="t">{Number(m.month.slice(5))} 月</div>
                    </div>
                  </Tooltip>
                ))}
              </div>
            )}
          </div>
          {facts.length > 0 && <dl className="facts">{facts.map(([k, v]) => [<dt key={k}>{k}</dt>, <dd key={k + 'v'}>{v}</dd>])}</dl>}

          <Tabs style={{ marginTop: 12 }} items={[
            {
              key: 'deals', label: `每一单（${deals.length}）`, children: (
                <Table<Deal> size="small" rowKey={(r) => `${r.quote_no}|${r.source_no}|${r.pays[0]?.id ?? ''}|${r.date}|${r.amount}`} dataSource={deals}
                  pagination={deals.length > 30 ? { pageSize: 30, showSizeChanger: false } : false} scroll={phone ? undefined : { x: 640 }}
                  expandable={{
                    rowExpandable: (r) => r.pays.length > 0,
                    expandedRowRender: (r) => (
                      <div>
                        {r.pays.map((x) => (
                          <div key={`${x.id}|${x.amount}`} style={{ padding: '3px 0' }}>
                            {md(x.date)} {x.amount < 0 ? '退回来' : '付'} <b>{rp(Math.abs(x.amount))}</b>{r.split && <span className="muted">（和别的单一起付的）</span>}
                            {d.can_edit && !r.split && <Button type="link" size="small" onClick={() => setEditPay({ pay: x, deal: r })}>改</Button>}
                          </div>
                        ))}
                      </div>
                    ),
                  }}
                  columns={[
                    { title: '日期', width: phone ? 62 : 74, render: (_, r) => md(r.date) },
                    { title: '货', render: (_, r) => (
                      <div>
                        {r.goods || <span className="muted">没对上单</span>}{' '}<DealTags d={r} />
                        {notes(r) && <div className="muted small">{notes(r)}</div>}
                        {phone && <div className="small">{r.quote_no ? <a onClick={() => r.inquiry_id && onOpenInquiry(r.inquiry_id)}>{r.quote_no}</a> : <span className="muted">{r.source_no}</span>} <span className="muted">{r.customer}</span></div>}
                      </div>
                    ) },
                    { title: '金额', width: phone ? 88 : 120, align: 'right', render: (_, r) => <Tooltip title={rp(r.amount)}><span className={'amt' + (r.amount < 0 ? ' up' : '')}>{tiao(r.amount)}</span></Tooltip> },
                    ...(phone ? [] : [{ title: '单号、客户', width: 190, render: (_: unknown, r: Deal) => (
                      <div className="small">
                        {r.quote_no ? (r.inquiry_id ? <a onClick={() => onOpenInquiry(r.inquiry_id!)}>{r.quote_no}</a> : r.quote_no) : <span className="muted">{r.source_no || '-'}</span>}
                        {r.customer && <div className="muted">{r.customer}</div>}
                      </div>
                    ) }, { title: '付款', width: 70, render: (_: unknown, r: Deal) => (r.pays.length ? `${r.pays.length} 次` : '-') }]),
                  ]}
                />
              ),
            },
            {
              key: 'goods', label: `买过的货（${goods.length}）`, children: goods.length === 0
                ? <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="还没有单价。订单里录了真实成本、又和付款对上的，这里会自动出现" />
                : (
                  <>
                    <div className="muted small" style={{ marginBottom: 8 }}>单价不含税，全部时间的都在这里，不跟上面选的日期走。</div>
                    <Table size="small" rowKey={(r: any) => `${r.product_name}|${r.spec}|${r.unit}`} dataSource={goods} pagination={goods.length > 30 ? { pageSize: 30, showSizeChanger: false } : false} scroll={{ x: 640 }}
                      columns={[
                        { title: '货', render: (_: any, r: any) => <div>{r.product_name}<div className="muted small">{r.spec}</div></div> },
                        { title: '买过', width: 120, render: (_: any, r: any) => <div>{r.times} 次<div className="muted small">共 {num(r.qty)} {r.unit}</div></div> },
                        { title: '最近一次单价', width: 150, align: 'right' as const, render: (_: any, r: any) => <div><b>{num(r.last_price)}</b><div className="muted small">{md(r.last_date)}</div></div> },
                        { title: '和第一次比', width: 130, align: 'right' as const, render: (_: any, r: any) => {
                          if (r.times < 2) return <span className="muted">-</span>
                          const c = r.last_price / r.first_price - 1
                          return <Tooltip title={`第一次 ${md(r.first_date)}：${num(r.first_price)}`}>{Math.abs(c) < 0.0005 ? <span className="muted">没变</span> : <span className={c > 0 ? 'up' : 'down'}>{c > 0 ? '涨' : '降'} {Math.abs(c * 100).toFixed(1)}%</span>}</Tooltip>
                        } },
                        { title: '最低', width: 100, align: 'right' as const, render: (_: any, r: any) => num(r.min_price) },
                      ]}
                    />
                  </>
                ),
            },
          ]} />
          {payees.length > 1 && d.can_edit && (
            <div className="small" style={{ marginTop: 8 }}>
              <span className="muted">这家有 {payees.length} 个收款户名：</span>
              {payees.map((x) => <Tag key={x.id} style={{ cursor: 'pointer' }} onClick={() => setEditPayee(x)}>{x.name} <EditOutlined /></Tag>)}
            </div>
          )}
        </div>
      )}
      {editPayee && <PayeeForm payee={editPayee} kinds={kinds} agentLabel={agentLabel} onClose={() => setEditPayee(null)}
        onSaved={() => { setEditPayee(null); onChanged(); onClose() }} />}
      {editPay && <PayForm {...editPay} onClose={() => setEditPay(null)} onSaved={() => { setEditPay(null); load(); onChanged() }} />}
    </Drawer>
  )
}

/** 改一笔付款：对到哪张报价单、买的什么 */
function PayForm({ pay, deal, onClose, onSaved }: { pay: Pay; deal: Deal; onClose: () => void; onSaved: () => void }) {
  const [form] = Form.useForm()
  const [saving, setSaving] = useState(false)
  const save = async () => {
    const v = await form.validateFields()
    setSaving(true)
    try {
      await api.post('saveSupplierPayment', { id: pay.id, ...v })
      message.success('已保存')
      onSaved()
    } catch { /* 出错提示由 api 统一弹 */ } finally { setSaving(false) }
  }
  return (
    <Modal open title={`${md(pay.date)} 付的 ${rp(pay.amount)}`} onCancel={onClose} onOk={save} confirmLoading={saving} okText="保存" zIndex={9999} destroyOnClose>
      <Form form={form} layout="vertical" initialValues={{ quote_no: deal.quote_no, goods: deal.goods, note: pay.note }}>
        <Form.Item name="quote_no" label="对到哪张报价单" extra="几笔付款填同一张报价单，会合成一单。不知道就留空。"><Input placeholder="例：BJ20260101001" allowClear /></Form.Item>
        <Form.Item name="goods" label="买的什么"><Input placeholder="例：彩钢瓦" maxLength={160} /></Form.Item>
        <Form.Item name="note" label="备注"><Input maxLength={200} /></Form.Item>
      </Form>
    </Modal>
  )
}
