import { useEffect, useMemo, useState } from 'react'
import { Button, InputNumber, Space, Table, Tag, Tooltip, message } from 'antd'
import { DownloadOutlined, DownOutlined, EditOutlined, EyeInvisibleOutlined, RightOutlined } from '@ant-design/icons'
import { api } from '../../api'
import { costingLine, costingSummary, fmtCostingMoney, fmtCostingPct, summaryText } from '../../utils/costing'
import type { CostingLine, CostingSummary } from '../../utils/costing'
import { priceShown } from '../../utils/priceBasis'

/**
 * 内部核算（不对客户显示）—— 20261217
 *
 * 每张报价单下面单独一块：客户看的 6 列 + 供应商成本单价 / 成本金额 / 毛利额 / 毛利率，最后一行合计。
 * 数都是公式算出来的（后端 includes/costing.php，这里编辑成本时用 utils/costing.ts 实时重算），不能手填结果。
 * 成本可以直接在这里填：只改成本单价，不动售价、总额、发票和订单金额，所以已锁定 / 已开票的单也能补。
 * 这一块的任何内容都不会出现在给客户的报价单、发票、送货单上——那些页面取数时服务端就不给成本。
 */
const RED = '#cf1322'

/** 导出接口报错时返回的是 JSON，但按文件流收的，要自己读出来 */
async function downloadErrorText(e: any): Promise<string> {
  const d = e?.response?.data
  try {
    if (d instanceof Blob) return JSON.parse(await d.text())?.message || '导出失败'
  } catch {
    /* 不是 JSON 就用默认文案 */
  }
  return d?.message || e?.message || '导出失败'
}

export function QuoteCostingPanel({ quote, onDone }: { quote: any; onDone?: () => void }) {
  const [open, setOpen] = useState(false)
  const [data, setData] = useState<any>(null)
  const [loading, setLoading] = useState(false)
  const [editing, setEditing] = useState(false)
  const [draft, setDraft] = useState<Record<number, number | null>>({})
  const [saving, setSaving] = useState(false)
  const [exporting, setExporting] = useState(false)

  const load = async () => {
    setLoading(true)
    try {
      const r = await api.get('getQuoteCosting', { quote_id: quote.id })
      setData(r.data)
    } catch {
      setData(null)
    } finally {
      setLoading(false)
    }
  }
  // 报价单被改过（改明细 / 改运费 / 追加物料）就重新取
  useEffect(() => {
    load()
    setEditing(false)
  }, [quote.id, quote.updated_at, quote.total, quote.freight_mode, quote.freight_amount])

  const cur = data?.currency || quote.currency || 'IDR'
  const sym = cur === 'CNY' ? '¥' : 'Rp'
  // 按含税价报的单（20261230）：两列单价显示 / 填写含税数（跟报价时填的一样），金额和毛利仍然按不含税算
  const k = Number(data?.price_incl_tax || 0) ? 1 + Number(data.tax_rate || 0) : 1
  const unitTag = k > 1 ? '（含税）' : ''
  const amtTag = k > 1 ? '（不含税）' : ''
  const money = (v: number | null | undefined, empty?: string) => {
    const t = fmtCostingMoney(v, cur, empty)
    return v === null || v === undefined || !Number.isFinite(v) ? t : `${sym} ${t}`
  }

  // 编辑成本时实时重算：同一套规则（utils/costing.ts）；不编辑时用后端算好的
  const lines: (CostingLine & { item_id: number; product_name: string; spec: string; unit: string })[] = useMemo(() => {
    const src: any[] = data?.lines || []
    if (!editing) return src
    return src.map((l) => ({
      ...l,
      ...costingLine(
        {
          qty: l.qty,
          sell_price: l.sell_price,
          cost_price: l.item_id in draft ? (draft[l.item_id] === null ? null : Number(draft[l.item_id]) / k) : l.cost_price,
          source_supplier_quote_item_id: l.has_source ? 1 : 0,
        },
        data?.quote_type || '',
        data?.tax_divisor || 1,
      ),
    }))
  }, [data, editing, draft, k])
  const summary: CostingSummary | null = useMemo(
    () => (editing ? costingSummary(lines) : data?.summary || null),
    [data, editing, lines],
  )
  const st = summaryText(summary, cur)

  const startEdit = () => {
    const d: Record<number, number | null> = {}
    for (const l of data?.lines || []) d[l.item_id] = l.has_cost ? priceShown(l.cost_price, k) : null
    setDraft(d)
    setEditing(true)
    setOpen(true)
  }

  const save = async () => {
    setSaving(true)
    try {
      const r = await api.post('saveQuoteCosts', {
        quote_id: quote.id,
        price_incl_tax: k > 1 ? 1 : 0,
        costs: Object.entries(draft).map(([item_id, cost_price]) => ({ item_id: Number(item_id), cost_price: cost_price ?? '' })),
      })
      setData(r.data)
      setEditing(false)
      message.success(r.changed ? `已保存 ${r.changed} 行成本（售价、总额、发票都没动）` : '成本没有变化')
      onDone?.()
    } catch (e: any) {
      message.error(e?.response?.data?.message || e?.message || '保存失败')
    } finally {
      setSaving(false)
    }
  }

  const exportInternal = async () => {
    setExporting(true)
    try {
      await api.download('exportQuoteInternalExcel', { quote_id: quote.id }, `内部版_含成本_不要发给客户_${quote.no}.xlsx`)
    } catch (e: any) {
      message.error(await downloadErrorText(e))
    } finally {
      setExporting(false)
    }
  }

  const inPrice = data?.freight_mode === 'in_price' && Number(data?.freight_amount) > 0
  const absorb = data?.freight_mode === 'absorb' && Number(data?.freight_amount) > 0
  const red = (neg: boolean) => (neg ? { color: RED, fontWeight: 600 } : undefined)
  const numCell = { fontVariantNumeric: 'tabular-nums' as const, whiteSpace: 'nowrap' as const }

  return (
    <div
      style={{
        marginTop: 6,
        border: '1px dashed #d4b106',
        borderRadius: 8,
        background: '#fffdf0',
        padding: '8px 12px',
      }}
    >
      <div style={{ display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
        <a onClick={() => setOpen((v) => !v)} style={{ color: '#614700', fontWeight: 600, whiteSpace: 'nowrap' }}>
          {open ? <DownOutlined /> : <RightOutlined />} <EyeInvisibleOutlined /> 内部核算（不对客户显示）
        </a>
        {loading && !data ? (
          <span className="muted" style={{ fontSize: 12 }}>加载中…</span>
        ) : summary ? (
          <Space size={14} wrap style={{ fontSize: 13 }}>
            <span>报价合计{amtTag} <strong style={numCell}>{money(summary.quote_total)}</strong></span>
            <span>成本合计 <strong style={numCell}>{summary.complete ? money(summary.cost_total) : st.profit}</strong></span>
            <span>毛利额 <strong style={{ ...numCell, ...red(st.negative) }}>{summary.complete ? `${sym} ${st.profit}` : st.profit}</strong></span>
            <span>整单毛利率 <strong style={{ ...numCell, ...red(st.negative) }}>{st.pct}</strong></span>
            {st.negative && <Tag color="red" style={{ marginInlineEnd: 0 }}>低于成本</Tag>}
          </Space>
        ) : (
          <span className="muted" style={{ fontSize: 12 }}>暂时取不到</span>
        )}
        <Space size={8} style={{ marginLeft: 'auto' }}>
          {editing ? (
            <>
              <Button size="small" onClick={() => setEditing(false)}>取消</Button>
              <Button size="small" type="primary" loading={saving} onClick={save}>保存成本</Button>
            </>
          ) : (
            <Button size="small" icon={<EditOutlined />} disabled={!data} onClick={startEdit}>填写 / 修改成本</Button>
          )}
          <Tooltip title="内部版（含成本），不要发给客户">
            <Button size="small" danger icon={<DownloadOutlined />} loading={exporting} disabled={!data || editing} onClick={exportInternal}>
              导出内部版（含成本），不要发给客户
            </Button>
          </Tooltip>
        </Space>
      </div>

      {open && data && (
        <div style={{ marginTop: 10 }}>
          <Table
            size="small"
            rowKey="item_id"
            dataSource={lines}
            pagination={false}
            scroll={{ x: 1080 }}
            columns={[
              { title: '产品名称', dataIndex: 'product_name', render: (v: string) => <strong>{v}</strong> },
              { title: '规格', dataIndex: 'spec', render: (v: string) => v || <span className="muted">-</span> },
              { title: '数量', dataIndex: 'qty', width: 80, align: 'right' as const, render: (v: number) => <span style={numCell}>{Number(v).toLocaleString()}</span> },
              { title: '单位', dataIndex: 'unit', width: 56, align: 'center' as const },
              {
                title: inPrice ? `报价单价${k > 1 ? '（含税，不含运费）' : '（不含运费）'}` : `报价单价${unitTag}`,
                width: 130,
                align: 'right' as const,
                render: (_: any, l: any) => <span style={numCell}>{money(priceShown(l.unit_price, k))}</span>,
              },
              { title: `报价金额${amtTag}`, width: 140, align: 'right' as const, render: (_: any, l: any) => <span style={numCell}>{money(l.quote_amount)}</span> },
              {
                title: `供应商成本单价${unitTag}`,
                width: 150,
                align: 'right' as const,
                onHeaderCell: () => ({ style: { background: '#fff7cc' } }),
                render: (_: any, l: any) =>
                  editing ? (
                    <InputNumber
                      size="small"
                      min={0}
                      style={{ width: '100%' }}
                      placeholder="未填成本"
                      value={draft[l.item_id]}
                      formatter={(v) => (v == null || `${v}` === '' ? '' : `${v}`.replace(/\B(?=(\d{3})+(?!\d))/g, ','))}
                      parser={(v) => Number(`${v ?? ''}`.replace(/,/g, '')) as any}
                      onChange={(v) => setDraft((d) => ({ ...d, [l.item_id]: v === null || v === undefined || `${v}` === '' ? null : Number(v) }))}
                    />
                  ) : l.has_cost ? (
                    <span style={numCell}>{money(priceShown(l.cost_price, k))}</span>
                  ) : (
                    <span style={{ color: '#d46b08' }}>未填成本</span>
                  ),
              },
              {
                title: `成本金额${amtTag}`,
                width: 140,
                align: 'right' as const,
                onHeaderCell: () => ({ style: { background: '#fff7cc' } }),
                render: (_: any, l: any) => (l.has_cost ? <span style={numCell}>{money(l.cost_amount)}</span> : <span style={{ color: '#d46b08' }}>未填成本</span>),
              },
              {
                title: `毛利额${amtTag}`,
                width: 140,
                align: 'right' as const,
                onHeaderCell: () => ({ style: { background: '#fff7cc' } }),
                render: (_: any, l: any) =>
                  l.has_cost ? <span style={{ ...numCell, ...red(l.profit < 0) }}>{money(l.profit)}</span> : <span style={{ color: '#d46b08' }}>未填成本</span>,
              },
              {
                title: '毛利率',
                width: 96,
                align: 'right' as const,
                onHeaderCell: () => ({ style: { background: '#fff7cc' } }),
                render: (_: any, l: any) => {
                  const t = fmtCostingPct(l.margin_pct, l.has_cost)
                  return l.has_cost ? <span style={{ ...numCell, ...red(l.profit < 0) }}>{t}</span> : <span style={{ color: '#d46b08' }}>{t}</span>
                },
              },
            ]}
            summary={() =>
              summary ? (
                <Table.Summary.Row style={{ background: '#fafafa', fontWeight: 600 }}>
                  <Table.Summary.Cell index={0} colSpan={5} align="right">合计</Table.Summary.Cell>
                  <Table.Summary.Cell index={5} align="right"><span style={numCell}>{money(summary.quote_total)}</span></Table.Summary.Cell>
                  <Table.Summary.Cell index={6} />
                  <Table.Summary.Cell index={7} align="right">
                    {summary.complete ? <span style={numCell}>{money(summary.cost_total)}</span> : <span style={{ color: '#d46b08' }}>{st.profit}</span>}
                  </Table.Summary.Cell>
                  <Table.Summary.Cell index={8} align="right">
                    {summary.complete ? <span style={{ ...numCell, ...red(st.negative) }}>{money(summary.profit_total)}</span> : <span style={{ color: '#d46b08' }}>{st.profit}</span>}
                  </Table.Summary.Cell>
                  <Table.Summary.Cell index={9} align="right">
                    <span style={{ ...numCell, ...(summary.complete ? red(st.negative) : { color: '#d46b08' }) }}>{st.pct}</span>
                  </Table.Summary.Cell>
                </Table.Summary.Row>
              ) : null
            }
          />
          <div className="muted" style={{ fontSize: 12, marginTop: 6, lineHeight: 1.8 }}>
            毛利额 = 报价金额 − 成本金额；毛利率 = 毛利额 ÷ 报价金额；整单毛利率 = 毛利额合计 ÷ 报价合计。
            {k > 1 ? '这张单按含税价报的：成本单价填含税数，金额和毛利已经换算成不含税。' : '金额都按不含税算，成本单价请按不含税填。'}
            {summary && !summary.complete && summary.lines > 0 && <> 还有 {summary.missing_cost_lines} 行没填成本，填全之后才出整单的成本合计和毛利。</>}
            {inPrice && <> 这单运费 {money(Number(data.freight_amount))}{amtTag} 已分摊进客户看到的单价；这里的报价单价、报价金额是分摊前的货物价格，运费不算利润。</>}
            {data.freight_mode === 'separate' && Number(data.freight_amount) > 0 && <> 这单运费 {money(Number(data.freight_amount))}{amtTag} 在单据上单独列了一行，运费不算利润，没有计入上面。</>}
            {absorb && <> 这单运费 {money(Number(data.freight_amount))}{amtTag} 由我方承担，没有计入上面的毛利。</>}
            {Number(data.tax_divisor) > 1 && <> 这张单的客户单价是含税价，这里已经换算成不含税。</>}
          </div>
        </div>
      )}
    </div>
  )
}

/** 订单 / 列表上用的两格：毛利额、毛利率（后端 costingSummary 的结果） */
export function ProfitCell({ costing, currency, kind }: { costing: CostingSummary | null | undefined; currency?: string; kind: 'profit' | 'pct' }) {
  const st = summaryText(costing, currency || 'IDR')
  const sym = currency === 'CNY' ? '¥' : 'Rp'
  if (!costing || !costing.lines) return <span className="muted">-</span>
  if (!costing.complete) {
    return (
      <Tooltip title="成本没填全，毛利不计算。到「对客报价」那一步的「内部核算」里填成本">
        <span style={{ color: '#d46b08', whiteSpace: 'nowrap' }}>{kind === 'profit' ? st.profit : st.pct}</span>
      </Tooltip>
    )
  }
  return (
    <span style={{ whiteSpace: 'nowrap', fontVariantNumeric: 'tabular-nums', color: st.negative ? RED : undefined, fontWeight: st.negative ? 600 : undefined }}>
      {kind === 'profit' ? `${sym} ${st.profit}` : st.pct}
    </span>
  )
}

/** 订单详情里的整单核算：报价合计 / 成本合计 / 毛利额 / 毛利率 */
export function OrderCostingSummary({ costing }: { costing: any }) {
  const s: CostingSummary | null = costing?.summary || null
  if (!s) return null
  const cur = costing.currency || 'IDR'
  const sym = cur === 'CNY' ? '¥' : 'Rp'
  const st = summaryText(s, cur)
  const item = (label: string, value: string, neg = false, warn = false) => (
    <span>
      <span style={{ color: '#888' }}>{label}</span>{' '}
      <strong style={{ fontVariantNumeric: 'tabular-nums', color: neg ? RED : warn ? '#d46b08' : undefined }}>{value}</strong>
    </span>
  )
  return (
    <div style={{ marginBottom: 12, padding: '8px 12px', border: '1px dashed #d4b106', borderRadius: 8, background: '#fffdf0', fontSize: 13 }}>
      <Space size={18} wrap>
        <span style={{ color: '#614700', fontWeight: 600 }}><EyeInvisibleOutlined /> 内部核算（不对客户显示）</span>
        {item(Number(costing.price_incl_tax || 0) ? '报价合计（不含税）' : '报价合计', `${sym} ${fmtCostingMoney(s.quote_total, cur)}`)}
        {item('成本合计', s.complete ? `${sym} ${fmtCostingMoney(s.cost_total, cur)}` : st.profit, false, !s.complete)}
        {item('毛利额', s.complete ? `${sym} ${st.profit}` : st.profit, st.negative, !s.complete)}
        {item('毛利率', st.pct, st.negative, !s.complete)}
        {costing.freight_mode === 'in_price' && Number(costing.freight_amount) > 0 && (
          <span className="muted" style={{ fontSize: 12 }}>按分摊运费前的货物价格算，运费不算利润</span>
        )}
      </Space>
    </div>
  )
}
