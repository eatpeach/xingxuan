import { useEffect, useMemo, useState } from 'react'
import { Alert, Button, Input, InputNumber, Modal, Space, Table, Tag, Timeline, Typography, message } from 'antd'
import { DeleteOutlined, EditOutlined, PlusOutlined } from '@ant-design/icons'
import { api } from '../api'
import { DragHandle, OrderNoInput, dndStyles, reorder, useRowDnd } from '../utils/rowDnd'
import { freightCharged } from '../utils/freight'
import type { FreightMode } from '../utils/freight'
import { amountShown, grossOf, inclOn, moneyOf, priceShown } from '../utils/priceBasis'
import { FreightPicker } from './inquiry/DealTerms'
import { DividedByTaxHint, PayLine, PriceBasisSwitch, convertPrice } from './inquiry/PriceBasis'
import type { BasisHow } from './inquiry/PriceBasis'
import { costingLine, costingQuoteType, costingSummary, costingTaxDivisor, fmtCostingPct, summaryText } from '../utils/costing'

/**
 * 修改报价单明细（成交/收款之后也能改）—— 20260824
 *
 * 老板反馈：客户付款后经常还会加减产品/改数量，以前只能删单重开，
 * 会把发票号、订单、收款记录全断链。这里原地改、留痕、同步订单金额。
 *
 * 20261223：只改了成本（客户看得到的产品、数量、单价、运费都没动）→ 只存成本，
 * 售价、总额、发票都不动，也不用填原因（后端 quoteCostOnlyChanges 同一个判断）。
 * 改了别的才是完整修改：重算运费、已开的发票作废、成交 / 收款后的单必须填原因。
 *
 * 20261230：可以直接填含税价。表里的成本价、单价、运费都是「填的那种口径」（incl = 含税），
 * 接口给的 / 库里存的是不含税数，读进来时换算，提交时带 price_incl_tax 由后端换回去。
 */
export default function EditQuoteItemsButton({
  quote,
  onSaved,
  size,
  type,
}: {
  quote: any
  onSaved: () => void
  size?: 'small' | 'middle' | 'large'
  type?: 'default' | 'link' | 'text' | 'primary'
}) {
  const [open, setOpen] = useState(false)
  const [loading, setLoading] = useState(false)
  const [saving, setSaving] = useState(false)
  const [rows, setRows] = useState<any[]>([])
  const [reason, setReason] = useState('')
  const [revisions, setRevisions] = useState<any[]>([])
  const [detail, setDetail] = useState<any>(null)
  // 运费方式 / 总运费（20261112）：改动明细或运费都实时重新分摊
  const [freightMode, setFreightMode] = useState<FreightMode>('collect')
  const [freightAmount, setFreightAmount] = useState(0)
  // 单价填的是含税价还是不含税价（20261230）
  const [incl, setIncl] = useState(false)
  // 打开时的样子：用来判断这次是不是只改了成本
  const [orig, setOrig] = useState<{ rows: any[]; mode: FreightMode; amount: number; incl: boolean } | null>(null)

  const cur = detail?.currency || quote?.currency || 'IDR'
  const sym = cur === 'CNY' ? '¥' : 'Rp'
  const fmt = (n: number) => `${sym} ${Math.round(n).toLocaleString()}`
  // 税率：不涉税的单、存量「价内含税」的老单都没有「含税价 / 不含税价」可选
  const rate = Number(detail?.tax_included || 0) ? 0 : Number(detail?.tax_rate || 0)
  const f = incl && rate > 0 ? 1 + rate : 1
  const taxTag = rate > 0 ? (incl ? '（含税）' : '（不含税）') : ''

  const isPaid = !!(detail?.paid_at || quote?.paid_at)
  const isWon = (detail?.deal_status || quote?.deal_status) === 'won'
  const invoiceNo: string = detail?.invoice_no || ''

  // 只改了成本？逐行比客户看得到的每一项（和后端 quoteCostOnlyChanges 一样）；costChanged = 改了几行成本
  const { costOnly, costChanged } = useMemo(() => {
    if (!orig) return { costOnly: false, costChanged: 0 }
    const valid = rows.filter((r) => String(r.product_name || '').trim())
    if (incl !== orig.incl) return { costOnly: false, costChanged: 0 }
    const sameFreight =
      freightMode === orig.mode && (freightMode === 'collect' || Math.abs((Number(freightAmount) || 0) - (Number(orig.amount) || 0)) < 1e-6)
    if (!sameFreight || valid.length !== orig.rows.length) return { costOnly: false, costChanged: 0 }
    const t = (v: any) => String(v ?? '').trim()
    const n = (a: any, b: any) => Math.abs((Number(a) || 0) - (Number(b) || 0)) < 1e-9
    let changed = 0
    for (let i = 0; i < valid.length; i++) {
      const a = valid[i]
      const o = orig.rows[i]
      if (Number(a.inquiry_item_id || 0) !== Number(o.inquiry_item_id || 0)) return { costOnly: false, costChanged: 0 }
      for (const k of ['product_name', 'spec', 'brand_display', 'model_display', 'lead_time', 'remark']) {
        if (t(a[k]) !== t(o[k])) return { costOnly: false, costChanged: 0 }
      }
      if ((t(a.unit) || '件') !== (t(o.unit) || '件') || Number(a.show_brand ?? 1) !== Number(o.show_brand ?? 1)) return { costOnly: false, costChanged: 0 }
      if (!n(a.qty, o.qty) || !n(a.sell_price, o.sell_price)) return { costOnly: false, costChanged: 0 }
      if (!n(a.cost_price, o.cost_price)) changed++
    }
    return { costOnly: true, costChanged: changed }
  }, [rows, orig, freightMode, freightAmount, incl])
  // 只改成本不用填原因
  const reasonRequired = (isPaid || isWon) && !costOnly

  const oldTotal = Number(detail?.total ?? quote?.total ?? 0)
  // 和后端同一套算法：总价 = 货品 + 运费，一盾不差；只有「加进单价」把运费摊进客户价格。alloc 里全是「填的那种口径」的数
  const calc = moneyOf(rows.map((r) => ({ qty: Number(r.qty) || 0, price: Number(r.sell_price) || 0 })), freightMode, freightAmount, f, cur)
  const alloc = calc.shown
  const inPrice = freightMode === 'in_price' && freightAmount > 0
  // 只改成本时总额原样不动（不重算运费，老单子也不会换成新的分摊规则）。newTotal 是不含税的
  const newTotal = costOnly ? oldTotal : calc.total
  // 客户一共要付的（含税）：改前 / 改后
  const oldPay = grossOf(oldTotal, rate, 0, cur)
  const newPay = grossOf(newTotal, rate, 0, cur)
  const diff = newPay - oldPay
  // 内部核算（20261217）：毛利只算货品（分摊运费前的单价 − 成本），改数量 / 单价 / 成本时实时重算；成本没填的行不当 0 去算
  const qType = costingQuoteType(detail?.markup_strategy)
  const taxDiv = costingTaxDivisor(detail?.tax_included, detail?.tax_rate)
  // 毛利一律按不含税算：含税单先把单价和成本都换成不含税
  const cLines = rows.map((r) => costingLine(f > 1 ? { ...r, sell_price: Number(r.sell_price || 0) / f, cost_price: Number(r.cost_price || 0) / f } : r, qType, taxDiv))
  const cSum = costingSummary(cLines)
  const cText = summaryText(cSum, cur)
  const fmt2 = (n: number) => (cur === 'CNY' ? `¥ ${n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}` : fmt(n))

  const load = async () => {
    setLoading(true)
    try {
      const [d, rev] = await Promise.all([
        api.get('getCustomerQuote', { id: quote.id }),
        api.get('listQuoteRevisions', { quote_id: quote.id }).catch(() => ({ items: [] })),
      ])
      setDetail(d.data)
      const on = inclOn(d.data)
      const k = on ? 1 + Number(d.data.tax_rate) : 1
      const freight = amountShown(Number(d.data.freight_amount || 0), k, d.data.currency)
      setIncl(on)
      setFreightMode((d.data.freight_mode || 'collect') as FreightMode)
      setFreightAmount(freight)
      const loaded = (d.data.items || []).map((it: any) => ({
          inquiry_item_id: it.inquiry_item_id,
          product_name: it.product_name || '',
          spec: it.spec || '',
          unit: it.unit || '件',
          qty: Number(it.qty) || 1,
          cost_price: priceShown(Number(it.cost_price) || 0, k),
          sell_price: priceShown(Number(it.sell_price) || 0, k),
          source_supplier_quote_item_id: it.source_supplier_quote_item_id || null,
          brand_display: it.brand_display || '',
          model_display: it.model_display || '',
          show_brand: it.show_brand ?? 1,
          lead_time: it.lead_time || '',
          remark: it.remark || '',
        }))
      setRows(loaded)
      setOrig({ rows: loaded, mode: (d.data.freight_mode || 'collect') as FreightMode, amount: freight, incl: on })
      setRevisions(rev.items || [])
      setReason('')
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    if (open) load()
  }, [open])

  // 换口径：convert 价格不变、换一种写法；keep 数字不变、当初就是按另一种口径填的
  const changeBasis = (to: boolean, how: BasisHow) => {
    if (how === 'convert') {
      const c = (n: any) => (Number(n) > 0 ? convertPrice(Number(n), to, rate) : Number(n) || 0)
      setRows((p) => p.map((r) => ({ ...r, cost_price: c(r.cost_price), sell_price: c(r.sell_price) })))
      setFreightAmount((n) => (cur === 'CNY' ? c(n) : Math.round(c(n))))
    }
    setIncl(to)
  }

  const upd = (i: number, patch: any) =>
    setRows((p) => p.map((r, idx) => (idx === i ? { ...r, ...patch } : r)))
  const moveRow = (from: number, to: number) => setRows((p) => reorder(p, from, to))
  const rowDnd = useRowDnd(moveRow)
  const addRow = () =>
    setRows((p) => [...p, { product_name: '', spec: '', unit: '件', qty: 1, sell_price: 0, cost_price: 0, show_brand: 1, lead_time: '' }])
  const delRow = (i: number) => setRows((p) => p.filter((_, idx) => idx !== i))

  const submit = async () => {
    const valid = rows.filter((r) => String(r.product_name || '').trim())
    if (valid.length === 0) return message.warning('至少保留一行有产品名的明细')
    if (valid.some((r) => Number(r.qty) <= 0)) return message.warning('数量必须大于 0')
    if (reasonRequired && !reason.trim()) return message.warning('这张单已成交/已收款，必须填写修改原因')

    setSaving(true)
    try {
      const r = await api.post('updateQuoteItems', {
        quote_id: quote.id,
        items: valid,
        reason: reason.trim(),
        freight_mode: freightMode,
        freight_amount: freightMode === 'collect' ? 0 : freightAmount,
        // 上面的单价、成本、运费是含税还是不含税，后端照这个换算
        price_incl_tax: f > 1 ? 1 : 0,
      })
      if (r.cost_only) {
        message.success(r.changed ? `只改了成本：已保存 ${r.changed} 行，售价、总额、发票都没动` : '没有改动', 6)
        setOpen(false)
        onSaved()
        return
      }
      const [payBefore, payAfter] = [Number(r.gross_before ?? r.total_before), Number(r.gross_after ?? r.total_after)]
      const d = payAfter - payBefore
      // 已开票的单改了明细，后端会把原发票作废 —— 这事必须说死，
      // 不然客户手上还是旧发票，金额对不上照旧打款
      if (r.invoice_voided) {
        Modal.warning({
          title: `原发票 ${r.invoice_voided} 已作废`,
          content: '货品明细变了，原发票的金额和内容都对不上了，系统已自动作废。请重新开具发票并发给客户——客户手上那张旧的不能再用。',
          okText: '知道了',
          width: 480,
        })
      }
      message.success(
        `已保存（第 ${r.rev_no} 次修改）：客户一共付 ${fmt(payBefore)} → ${fmt(payAfter)}` +
          (d !== 0 ? `，${d > 0 ? '增加' : '减少'} ${fmt(Math.abs(d))}` : '') +
          (r.order_synced ? `；订单 ${r.order_synced} 金额已同步` : ''),
        6,
      )
      setOpen(false)
      onSaved()
    } catch (e: any) {
      message.error(e?.response?.data?.message || e?.message || '保存失败')
    } finally {
      setSaving(false)
    }
  }

  return (
    <>
      <Button size={size} type={type as any} icon={<EditOutlined />} onClick={() => setOpen(true)}>
        修改报价单
      </Button>
      <Modal
        open={open}
        onCancel={() => setOpen(false)}
        onOk={submit}
        confirmLoading={saving}
        okText="保存修改"
        cancelText="取消"
        width={inPrice ? 1760 : 1480}
        destroyOnClose
        title={
          <Space>
            <span>修改报价单 {quote?.no}</span>
            {isPaid && <Tag color="green">已收款</Tag>}
            {!isPaid && isWon && <Tag color="blue">已成交</Tag>}
            {revisions.length > 0 && <Tag>已改过 {revisions.length} 次</Tag>}
          </Space>
        }
      >
        {loading ? (
          '加载中...'
        ) : (
          <Space direction="vertical" size={14} style={{ width: '100%' }}>
            {costOnly ? (
              <Alert
                type="success"
                showIcon
                message={costChanged ? `只改了成本（${costChanged} 行）` : '只改成本的话，在下面「成本价」一列里填'}
                description={
                  <span style={{ fontSize: 12 }}>
                    产品、数量、单价、运费都没动，保存后<strong>售价、总额{invoiceNo ? `、发票 ${invoiceNo} ` : '、发票'}都不变</strong>，也不用填修改原因。
                    {'改了别的（数量、单价、产品、运费）就是正式修改单子'}
                    {invoiceNo ? '，已开的发票会作废要重开' : ''}。
                  </span>
                }
              />
            ) : (
              (reasonRequired || invoiceNo) && (
                <Alert
                  type="warning"
                  showIcon
                  message={invoiceNo ? `改了客户看得到的内容，保存后发票 ${invoiceNo} 会作废，要重新开` : isPaid ? '这张报价单已经收过款' : '这张报价单已成交并生成订单'}
                  description={
                    <span style={{ fontSize: 12 }}>
                      改动会同步更新订单金额和应收款，<strong>不会动收款记录和已收金额</strong>。每次修改都会完整留痕（改前改后明细都存档）。
                      只想补成本的话，把其他改动撤回，只改「成本价」一列，发票就不会作废。
                    </span>
                  }
                />
              )
            )}

            {rate > 0 && (
              <div>
                <Typography.Text strong style={{ marginRight: 8 }}>单价填的是</Typography.Text>
                <div style={{ marginTop: 6 }}>
                  <PriceBasisSwitch incl={incl} rate={rate} currency={cur} prices={rows.map((r) => Number(r.sell_price) || 0)} onChange={changeBasis} />
                  <div style={{ fontSize: 12, color: '#8c8c8c', marginTop: 4 }}>
                    {incl
                      ? '下面的成本价、单价、运费都填含税数，报价单和发票上印的就是这些数，合计 = 各行相加，不再另外加税'
                      : `下面的成本价、单价、运费都填不含税数，报价单和发票在合计上另加 ${+(rate * 100).toFixed(2)}%`}
                  </div>
                </div>
                <DividedByTaxHint incl={incl} rate={rate} currency={cur} prices={rows.map((r) => Number(r.sell_price) || 0)} onFix={() => changeBasis(true, 'convert')} style={{ marginTop: 8 }} />
              </div>
            )}

            <div>
              <Typography.Text strong style={{ marginRight: 8 }}>运费方式</Typography.Text>
              <div style={{ marginTop: 6 }}>
                <FreightPicker
                  value={{ mode: freightMode, amount: freightAmount }}
                  onChange={(v) => {
                    setFreightMode(v.mode)
                    setFreightAmount(v.amount)
                  }}
                  currency={cur}
                  taxTag={taxTag}
                />
              </div>
              {freightMode === 'in_price' && freightAmount > 0 && alloc.unallocated && (
                <Alert style={{ marginTop: 8 }} type="warning" showIcon message="货品总额为 0，运费没法按金额分摊" />
              )}
            </div>

            <div className="muted" style={{ fontSize: 12, color: '#8c8c8c' }}>按住 ⠿ 上下拖动可调整顺序，顺序会体现在打印出的报价单上</div>
            <style>{dndStyles}</style>
            <Table
              size="small"
              rowKey={(_, i) => String(i)}
              dataSource={rows}
              pagination={false}
              scroll={{ y: 340 }}
              onRow={(_, index) => rowDnd.rowProps(index as number)}
              columns={[
                { title: '', width: 32, align: 'center' as const, render: () => <DragHandle /> },
                {
                  title: '#',
                  width: 56,
                  align: 'center' as const,
                  render: (_: any, __: any, i: number) => (
                    <OrderNoInput index={i} total={rows.length} onJump={moveRow} />
                  ),
                },
                {
                  title: '产品名 *',
                  width: 200,
                  render: (_: any, r: any, i: number) => (
                    <Input size="small" value={r.product_name} onChange={(e) => upd(i, { product_name: e.target.value })} />
                  ),
                },
                {
                  title: '规格',
                  width: 170,
                  render: (_: any, r: any, i: number) => (
                    <Input size="small" value={r.spec} onChange={(e) => upd(i, { spec: e.target.value })} />
                  ),
                },
                {
                  title: '数量 *',
                  width: 100,
                  render: (_: any, r: any, i: number) => (
                    <InputNumber size="small" min={0} value={r.qty} style={{ width: '100%' }}
                      onChange={(v) => upd(i, { qty: Number(v ?? 0) })} />
                  ),
                },
                {
                  title: '单位',
                  width: 70,
                  render: (_: any, r: any, i: number) => (
                    <Input size="small" value={r.unit} onChange={(e) => upd(i, { unit: e.target.value })} />
                  ),
                },
                {
                  // 成本价（20261126）：客户增减货品后供应商那边的价也常跟着变，以前这里改不了成本，
                  // 只能回对比表重新生成 —— 那会把订单和发票号一起删掉。现在直接在这改。
                  title: `成本价${taxTag}(${sym})`,
                  width: 130,
                  render: (_: any, r: any, i: number) => (
                    <InputNumber size="small" min={0} value={r.cost_price} style={{ width: '100%' }}
                      onChange={(v) => upd(i, { cost_price: Number(v ?? 0) })} />
                  ),
                },
                {
                  title: `单价${taxTag}(${sym}) *`,
                  width: 140,
                  render: (_: any, r: any, i: number) => (
                    <InputNumber size="small" min={0} value={r.sell_price} style={{ width: '100%' }}
                      onChange={(v) => upd(i, { sell_price: Number(v ?? 0) })} />
                  ),
                },
                {
                  // 内部核算：只在这个弹窗里给自己人看，不会出现在给客户的报价单上
                  title: '毛利额 / 毛利率',
                  width: 120,
                  align: 'right' as const,
                  render: (_: any, __: any, i: number) => {
                    const l = cLines[i]
                    if (!l || !l.has_cost) return <span style={{ color: '#d46b08', fontSize: 12 }}>未填成本</span>
                    const neg = (l.profit || 0) < 0
                    return (
                      <div style={{ fontVariantNumeric: 'tabular-nums', color: neg ? '#cf1322' : undefined, fontWeight: neg ? 600 : undefined }}>
                        <div>{fmt2(l.profit || 0)}</div>
                        <div style={{ fontSize: 11 }}>{fmtCostingPct(l.margin_pct, true)}</div>
                      </div>
                    )
                  },
                },
                ...(inPrice
                  ? [
                      {
                        title: '金额占比',
                        width: 80,
                        align: 'right' as const,
                        render: (_: any, __: any, i: number) => `${((alloc.lines[i]?.share || 0) * 100).toFixed(1)}%`,
                      },
                      {
                        title: '分到运费',
                        width: 110,
                        align: 'right' as const,
                        render: (_: any, __: any, i: number) => fmt2(alloc.lines[i]?.alloc || 0),
                      },
                      {
                        title: '含运费单价',
                        width: 120,
                        align: 'right' as const,
                        render: (_: any, __: any, i: number) => (
                          <span style={{ color: '#1d57e0' }}>{fmt2(alloc.lines[i]?.price_with_freight || 0)}</span>
                        ),
                      },
                    ]
                  : []),
                {
                  title: '小计',
                  width: 140,
                  align: 'right' as const,
                  render: (_: any, __: any, i: number) => {
                    const l = alloc.lines[i]
                    return (
                      <div>
                        <strong style={{ fontVariantNumeric: 'tabular-nums' }}>{fmt2(l?.subtotal || 0)}</strong>
                        {l && Math.abs(l.tail) >= (cur === 'CNY' ? 0.005 : 0.5) && (
                          <div style={{ fontSize: 11, color: '#d46b08' }} title="运费摊进单价除不尽，零头放在这一行的小计里（总价没错）。想每行都是 单价 × 数量，运费改选「单独列一行」">
                            凑不平，含零头 {l.tail > 0 ? '+' : '−'}{fmt2(Math.abs(l.tail)).replace(/^(Rp|¥) /, '')}
                          </div>
                        )}
                      </div>
                    )
                  },
                },
                {
                  title: '交期',
                  width: 110,
                  render: (_: any, r: any, i: number) => (
                    <Input size="small" placeholder="同整单" value={r.lead_time}
                      onChange={(e) => upd(i, { lead_time: e.target.value })} />
                  ),
                },
                {
                  title: '备注',
                  render: (_: any, r: any, i: number) => (
                    <Input size="small" value={r.remark} onChange={(e) => upd(i, { remark: e.target.value })} />
                  ),
                },
                {
                  title: '排序',
                  width: 72,
                  align: 'center' as const,
                  render: (_: any, __: any, i: number) => (
                    <Space size={2}>
                      <Button size="small" type="text" disabled={i === 0} onClick={() => moveRow(i, i - 1)}>↑</Button>
                      <Button size="small" type="text" disabled={i === rows.length - 1} onClick={() => moveRow(i, i + 1)}>↓</Button>
                    </Space>
                  ),
                },
                {
                  title: '',
                  width: 40,
                  render: (_: any, __: any, i: number) => (
                    <Button size="small" type="text" danger icon={<DeleteOutlined />} onClick={() => delRow(i)} />
                  ),
                },
              ]}
              footer={() => (
                <Space style={{ width: '100%', justifyContent: 'space-between' }}>
                  <Button size="small" type="dashed" icon={<PlusOutlined />} onClick={addRow}>
                    添加一行
                  </Button>
                  <Space size={16} wrap>
                    {freightCharged(freightMode) && freightAmount > 0 && (
                      <span className="muted" style={{ fontSize: 12 }}>
                        货品 {fmt2(alloc.goods_total)} + 运费 {fmt2(freightMode === 'separate' ? calc.freight_line : alloc.freight)}{taxTag}
                      </span>
                    )}
                    <span
                      className="muted"
                      style={{ fontSize: 12, color: cText.negative ? '#cf1322' : undefined }}
                      title="内部核算，不对客户显示：毛利只算货品（分摊运费前的单价 − 成本），整单毛利率 = 毛利额合计 ÷ 报价合计"
                    >
                      货品毛利 {cSum.complete ? `${fmt2(cSum.profit_total || 0)}（${cText.pct}）` : cText.profit}
                      {cSum.complete && freightMode === 'absorb' && freightAmount > 0
                        ? `，扣掉我方承担的运费后 ${fmt2((cSum.profit_total || 0) - freightAmount / f)}`
                        : ''}
                    </span>
                    {Math.abs(diff) > 0.001 && <span className="muted" style={{ fontSize: 12 }}>原来客户付 {fmt(oldPay)}</span>}
                    <PayLine net={newTotal} rate={rate} incl={incl} currency={cur} />
                    {Math.abs(diff) > 0.001 && (
                      <Tag color={diff > 0 ? 'red' : 'green'} style={{ marginInlineEnd: 0 }}>
                        {diff > 0 ? '+' : '−'} {fmt(Math.abs(diff))}
                      </Tag>
                    )}
                  </Space>
                </Space>
              )}
            />

            <div style={costOnly ? { display: 'none' } : undefined}>
              <Typography.Text type="secondary">
                修改原因{reasonRequired ? ' *' : '（可选）'}
              </Typography.Text>
              <Input.TextArea
                rows={2}
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                placeholder="如：客户付款后临时加了 2 卷电缆 / 现场实测少用 30 米，退差价"
                style={{ marginTop: 4 }}
              />
            </div>

            {revisions.length > 0 && (
              <div>
                <Typography.Text strong style={{ fontSize: 13 }}>修改历史</Typography.Text>
                <Timeline
                  style={{ marginTop: 8 }}
                  items={revisions.map((rv: any) => ({
                    color: rv.was_paid ? 'red' : 'blue',
                    children: (
                      <div style={{ fontSize: 12 }}>
                        <Space size={6} wrap>
                          <Tag style={{ marginInlineEnd: 0 }}>v{rv.rev_no}</Tag>
                          <span style={{ fontVariantNumeric: 'tabular-nums' }}>
                            客户付 {fmt(grossOf(Number(rv.total_before), rate, 0, cur))} → <strong>{fmt(grossOf(Number(rv.total_after), rate, 0, cur))}</strong>
                          </span>
                          {rv.was_paid ? <Tag color="red" style={{ marginInlineEnd: 0 }}>收款后改动</Tag> : null}
                        </Space>
                        <div className="muted" style={{ marginTop: 2 }}>
                          {rv.user_name || '—'} · {String(rv.created_at || '').slice(0, 16)}
                          {rv.reason ? ` · ${rv.reason}` : ''}
                        </div>
                      </div>
                    ),
                  }))}
                />
              </div>
            )}
          </Space>
        )}
      </Modal>
    </>
  )
}
