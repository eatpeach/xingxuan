import { useMemo, useState } from 'react'
import { Card, Empty, Input, InputNumber, Segmented, Space, Table, Tooltip } from 'antd'
import { api } from '../../api'
import { md, num } from './shared'

interface Line { date: string; product_name: string; spec: string; unit: string; qty: number; unit_price: number; supplier: string; key: string; quote_no: string; source_no: string; inquiry_id: number | null; customer: string }

/** 查历史价：供应商报价来了，输货名看以前找谁买的、什么价；填上这次的报价，直接说贵了还是便宜了 */
export default function PriceHistory({ onOpenInquiry }: { onOpenInquiry: (id: number) => void }) {
  const [lines, setLines] = useState<Line[] | null>(null)
  const [total, setTotal] = useState(0)
  const [unit, setUnit] = useState('')
  const [now, setNow] = useState<number | null>(null)
  const [busy, setBusy] = useState(false)

  const search = (q: string) => {
    if (!q.trim()) return
    setBusy(true)
    api.get('supplierPriceHistory', { q }).then((r: any) => { setLines(r.lines); setTotal(r.total); setUnit('') }).catch(() => {}).finally(() => setBusy(false))
  }
  const units = useMemo(() => {
    const m = new Map<string, number>()
    for (const l of lines || []) m.set(l.unit, (m.get(l.unit) || 0) + 1)
    return [...m.entries()].sort((a, b) => b[1] - a[1])
  }, [lines])
  const cur = unit || units[0]?.[0] || ''
  const list = useMemo(() => (lines || []).filter((l) => units.length < 2 || l.unit === cur), [lines, units, cur])
  const last = list[0]
  const low = list.reduce<Line | null>((a, b) => (!a || b.unit_price < a.unit_price ? b : a), null)
  const diff = (p: number) => {
    if (!now) return null
    const d = now / p - 1
    if (Math.abs(d) < 0.0005) return <span className="muted">一样</span>
    return <span className={d > 0 ? 'up' : 'down'}>{d > 0 ? '贵' : '便宜'} {Math.abs(d * 100).toFixed(1)}%</span>
  }

  return (
    <Card>
      <Space wrap size={12} style={{ marginBottom: 16 }}>
        <Input.Search placeholder="货名，加规格更准，例：安全帽 ABS" enterButton="查" allowClear loading={busy} onSearch={search} style={{ width: 340, maxWidth: '100%' }} />
        <Tooltip title="填不含税的单价"><InputNumber<number> min={0} value={now} onChange={setNow} placeholder="这次报多少（可不填）" style={{ width: 190 }}
          formatter={(v) => `${v ?? ''}`.replace(/\B(?=(\d{3})+(?!\d))/g, ',')} parser={(v) => Number((v || '').replace(/,/g, ''))} /></Tooltip>
        {units.length > 1 && <Segmented value={cur} onChange={(v) => setUnit(String(v))} options={units.map(([u, n]) => ({ value: u, label: `${u || '没写单位'} ${n}` }))} />}
      </Space>
      {!lines ? <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="输入货名，看以前找谁买的、什么价" />
        : !list.length ? <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="没查到。换个叫法试试，或者只输一个词" />
          : (
            <>
              <div style={{ marginBottom: 12, fontSize: 15 }}>
                最近一次 <b>{num(last.unit_price)}</b> / {last.unit}（{md(last.date)}，{last.supplier}）{now ? <>，这次{diff(last.unit_price)}</> : null}；
                最低 <b>{num(low!.unit_price)}</b>（{md(low!.date)}，{low!.supplier}）{now ? <>，这次{diff(low!.unit_price)}</> : null}
              </div>
              <Table<Line> size="small" rowKey={(l) => `${l.date}|${l.product_name}|${l.spec}|${l.quote_no}${l.source_no}|${l.qty}|${l.unit_price}`} loading={busy} dataSource={list} scroll={{ x: 760 }}
                pagination={list.length > 50 ? { pageSize: 50, showSizeChanger: false } : false}
                columns={[
                  { title: '日期', width: 80, render: (_, l) => md(l.date) },
                  { title: '货', render: (_, l) => <div>{l.product_name}<div className="muted small">{l.spec}</div></div> },
                  { title: '数量', width: 100, align: 'right', render: (_, l) => `${num(l.qty)} ${l.unit}` },
                  { title: '单价（不含税）', width: 130, align: 'right', sorter: (a, b) => a.unit_price - b.unit_price, render: (_, l) => <b>{num(l.unit_price)}</b> },
                  ...(now ? [{ title: '这次比它', width: 110, align: 'right' as const, render: (_: unknown, l: Line) => diff(l.unit_price) }] : []),
                  { title: '供应商', width: 170, render: (_, l) => l.supplier },
                  { title: '单号、客户', width: 170, render: (_, l) => <div className="small">{l.inquiry_id ? <a onClick={() => onOpenInquiry(l.inquiry_id!)}>{l.quote_no}</a> : <span className="muted">{l.source_no || '-'}</span>}{l.customer && <div className="muted">{l.customer}</div>}</div> },
                ]}
              />
              {total > lines.length && <div className="muted small" style={{ marginTop: 8 }}>一共 {total} 条，这里只列最近 {lines.length} 条，加规格可以缩小范围。</div>}
            </>
          )}
    </Card>
  )
}
