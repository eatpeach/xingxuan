import { useCallback, useEffect, useMemo, useState } from 'react'
import { PageContainer } from '@ant-design/pro-components'
import { Alert, Button, Card, Col, DatePicker, Empty, Grid, Input, Row, Segmented, Space, Spin, Table, Tabs, Tag, Tooltip } from 'antd'
import { DownloadOutlined, ImportOutlined } from '@ant-design/icons'
import { useNavigate } from 'react-router-dom'
import dayjs, { Dayjs } from 'dayjs'
import { api } from '../api'
import { getThemeColor } from '../theme'
import { branchName, getBranchScope } from '../utils/branch'
import BiggestCell from './supplierDeals/BiggestCell'
import DealDrawer from './supplierDeals/DealDrawer'
import ImportModal from './supplierDeals/ImportModal'
import PayeeList from './supplierDeals/PayeeList'
import PriceHistory from './supplierDeals/PriceHistory'
import { Overview, SupplierRow, css, md, pct, rp, tiao } from './supplierDeals/shared'

/**
 * 供应商成交（20261224）：每家供应商成交了多少钱、什么品类、最大的一单是什么货。
 * 金额按银行实际付出去的算，退回来的扣掉。口径写在 backend/api/handlers/supplier_deal.php 文件头。
 */

type Preset = 'year' | 'lastYear' | 'month' | 'lastMonth' | 'week' | 'custom'
const span = (p: Preset): [Dayjs, Dayjs] => {
  const t = dayjs()
  if (p === 'lastYear') return [t.subtract(1, 'year').startOf('year'), t.subtract(1, 'year').endOf('year')]
  if (p === 'month') return [t.startOf('month'), t]
  if (p === 'lastMonth') return [t.subtract(1, 'month').startOf('month'), t.subtract(1, 'month').endOf('month')]
  if (p === 'week') return [t.subtract((t.day() + 6) % 7, 'day'), t]
  return [t.startOf('year'), t]
}
const NO_CAT = '没分品类'
/** 品类按钮先放这么多个，剩下的点「更多」 */
const CATS_SHOWN = 10

export default function SupplierDealsPage() {
  const nav = useNavigate()
  const phone = !Grid.useBreakpoint().md
  const [preset, setPreset] = useState<Preset>('year')
  const [dates, setDates] = useState<[Dayjs, Dayjs]>(span('year'))
  const [data, setData] = useState<Overview | null>(null)
  const [kinds, setKinds] = useState<Record<string, string>>({})
  const [loading, setLoading] = useState(false)
  const [denied, setDenied] = useState('')
  const [q, setQ] = useState('')
  const [cat, setCat] = useState('')
  const [allCats, setAllCats] = useState(false)
  const [onlyUnknown, setOnlyUnknown] = useState(false)
  const [open, setOpen] = useState<string | null>(null)
  const [importing, setImporting] = useState(false)
  const [tab, setTab] = useState('deals')

  const range = useMemo(() => ({ from: dates[0].format('YYYY-MM-DD'), to: dates[1].format('YYYY-MM-DD') }), [dates])
  const load = useCallback(() => {
    setLoading(true)
    api.get('supplierDeals', range).then((r: any) => setData(r)).catch((e) => setDenied(e?.response?.status === 403 ? e.response.data?.message || '没有权限' : '')).finally(() => setLoading(false))
  }, [range])
  useEffect(load, [load])
  const canEdit = !!data?.can_edit
  useEffect(() => { if (canEdit) api.get('listSupplierPayees').then((r: any) => setKinds(r.kinds || {})).catch(() => {}) }, [canEdit])
  // 页面上写实际有数据的日期：选了「今年」但流水从 8 月才开始，就写 8 月开始
  const covered = { from: data?.data_from && data.data_from > range.from ? data.data_from : range.from, to: data?.data_to && data.data_to < range.to ? data.data_to : range.to }
  const scope = getBranchScope()
  const notes = [
    data?.data_from && preset === 'year' && data.data_from > `${dayjs().year()}-01-01` ? `今年的数字从 ${md(data.data_from)} 开始，之前的流水还没导。` : '',
    scope ? `现在只看「${branchName(scope)}」的，要看全公司，把右上角切到「全部分公司」。` : '',
  ].filter(Boolean)
  const openInquiry = (id: number) => nav('/admin/inquiries', { state: { openInquiryId: id } })

  const all = data?.rows || []
  const cats = useMemo(() => {
    const m = new Map<string, number>()
    for (const r of all) m.set(r.category || NO_CAT, (m.get(r.category || NO_CAT) || 0) + r.amount)
    return [...m.entries()].sort((a, b) => (a[0] === NO_CAT ? 1 : b[0] === NO_CAT ? -1 : b[1] - a[1]))
  }, [all])
  const unknown = all.filter((r) => r.unknown)
  const rows = useMemo(() => {
    const k = q.trim().toLowerCase()
    return all.filter((r) => (!cat || (r.category || NO_CAT) === cat) && (!onlyUnknown || r.unknown)
      && (!k || `${r.name} ${r.bank_names.join(' ')} ${r.category} ${r.main_goods} ${r.biggest?.goods || ''}`.toLowerCase().includes(k)))
  }, [all, cat, q, onlyUnknown])
  const max = Math.max(1, ...all.map((r) => r.amount))
  const rank = useMemo(() => new Map(all.map((r, i) => [r.key, i + 1])), [all])
  const big = useMemo(() => all.reduce<SupplierRow | null>((a, b) => ((b.biggest?.amount || 0) > (a?.biggest?.amount || 0) ? b : a), null), [all])
  const shown = rows.reduce((s, r) => s + r.amount, 0)
  const top5 = data && data.total > 0 ? all.slice(0, 5).reduce((s, r) => s + r.amount, 0) / data.total : 0

  const nameCell = (r: SupplierRow) => (
    <div>
      <b>{r.name}</b>{' '}
      {r.unknown && <Tooltip title="还没认出这家是卖什么的，点进去「改资料」填一下"><Tag color="orange" style={{ marginInlineEnd: 0 }}>认不出</Tag></Tooltip>}
      {r.via_agent && data?.agent_label && <Tooltip title={`系统里这些货记在${data.agent_label}名下，钱是付给这家的`}><Tag style={{ marginInlineEnd: 0 }}>{data.agent_label}找的</Tag></Tooltip>}
      {r.main_goods && <div className="muted small">{r.main_goods}</div>}
    </div>
  )

  const deals = (
    <>
      <Space wrap size={12} style={{ marginBottom: 16 }}>
        <Segmented value={preset} onChange={(v) => { const p = v as Preset; setPreset(p); if (p !== 'custom') setDates(span(p)) }}
          options={[
            { value: 'year', label: '今年' },
            ...(data?.data_from && dayjs(data.data_from).year() < dayjs().year() ? [{ value: 'lastYear', label: '去年' }] : []),
            { value: 'month', label: '本月' }, { value: 'lastMonth', label: '上月' }, { value: 'week', label: '本周' }, { value: 'custom', label: '自选' },
          ]} />
        {preset === 'custom' && <DatePicker.RangePicker value={dates} allowClear={false} onChange={(v) => v?.[0] && v?.[1] && setDates([v[0], v[1]])} />}
        <Input.Search allowClear placeholder="搜供应商、货" onSearch={setQ} onChange={(e) => !e.target.value && setQ('')} style={{ width: 220 }} />
      </Space>

      <Row gutter={[16, 16]}>
        <Col xs={12} md={6}>
          <Card className="kpi" size="small" style={{ height: '100%' }}>
            <div className="k">成交总额</div>
            <Tooltip title={rp(data?.total || 0)}><div className="v">{tiao(data?.total || 0)}</div></Tooltip>
            <div className="s">{data?.factory_total ? `含客户直接付给工厂的 ${tiao(data.factory_total)}` : '付出去的，退回来的已扣'}</div>
          </Card>
        </Col>
        <Col xs={12} md={6}>
          <Card className="kpi" size="small" style={{ height: '100%' }}>
            <div className="k">供应商</div>
            <div className="v">{all.length} 家</div>
            <div className="s">{all.length > 5 ? `前 5 家占 ${pct(top5)}` : ' '}</div>
          </Card>
        </Col>
        <Col xs={12} md={6}>
          <Card className={'kpi' + (big ? ' tap' : '')} size="small" style={{ height: '100%' }} onClick={() => big && setOpen(big.key)}>
            <div className="k">最大的一单</div>
            <div className="v">{big?.biggest ? tiao(big.biggest.amount) : '-'}</div>
            <div className="s">{big?.biggest ? `${big.name} · ${big.biggest.goods || big.main_goods || '没对上单'}` : ' '}</div>
          </Card>
        </Col>
        <Col xs={12} md={6}>
          <Card className={'kpi tap' + (onlyUnknown ? ' on' : '')} size="small" style={{ height: '100%' }} onClick={() => { setOnlyUnknown((v) => !v); setCat('') }}>
            <div className="k">还没认出来的</div>
            <div className="v">{unknown.length} 家</div>
            <div className="s">{unknown.length ? `${tiao(unknown.reduce((s, r) => s + r.amount, 0))}，点这里${onlyUnknown ? '看全部' : '只看这些'}` : '都认出来了'}</div>
          </Card>
        </Col>
      </Row>

      <div className="cats">
        <button type="button" className={'cat' + (!cat ? ' on' : '')} onClick={() => setCat('')}>全部品类</button>
        {cats.filter(([c], i) => allCats || i < CATS_SHOWN || c === cat).map(([c, a]) => <button type="button" key={c} className={'cat' + (cat === c ? ' on' : '')} onClick={() => { setCat(cat === c ? '' : c); setOnlyUnknown(false) }}>{c}<span>{tiao(a)}</span></button>)}
        {cats.length > CATS_SHOWN && <button type="button" className="cat more" onClick={() => setAllCats((v) => !v)}>{allCats ? '收起' : `更多 ${cats.length - CATS_SHOWN} 个`}</button>}
      </div>

      {(cat || q || onlyUnknown) && <div className="muted" style={{ marginBottom: 8 }}>{rows.length} 家，合计 {tiao(shown)}</div>}
      {phone ? (
        rows.length === 0 ? <Card><Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="这段时间没有" /></Card> : rows.map((r) => (
          <div key={r.key} className="mcard" onClick={() => setOpen(r.key)}>
            <div className="top"><div>{nameCell(r)}</div><div className="amt" style={{ fontSize: 17 }}>{tiao(r.amount)}</div></div>
            <div className="bar"><i style={{ width: `${(Math.max(0, r.amount) / max) * 100}%` }} /></div>
            <div className="muted small" style={{ margin: '6px 0 4px' }}>第 {rank.get(r.key)} · 占 {pct(r.share)}{r.category && ` · ${r.category}`} · 最大的一单：</div>
            <BiggestCell d={r.biggest} mainGoods={r.main_goods} onOpen={openInquiry} withAmount />
          </div>
        ))
      ) : (
        <Card size="small" styles={{ body: { padding: 0 } }}>
          <Table<SupplierRow> size="middle" rowKey="key" dataSource={rows} pagination={rows.length > 50 ? { pageSize: 50, showSizeChanger: false } : false} scroll={{ x: 1040 }}
            locale={{ emptyText: '这段时间没有' }}
            onRow={(r) => ({ onClick: () => setOpen(r.key), className: 'row-link' })}
            columns={[
              { title: '', width: 48, align: 'center', render: (_, r) => <span className="muted">{rank.get(r.key)}</span> },
              { title: '供应商', width: 236, render: (_, r) => nameCell(r) },
              { title: '品类', width: 92, render: (_, r) => r.category || <span className="muted">-</span> },
              { title: '成交额', width: 148, sorter: (a, b) => a.amount - b.amount, render: (_, r) => (
                <Tooltip title={<>{rp(r.amount)}{r.refund > 0 && <div>已扣退回来的 {tiao(r.refund)}</div>}{r.factory_amount > 0 && <div>其中客户直接付工厂 {tiao(r.factory_amount)}</div>}</>}>
                  <div>
                    <span className="amt">{tiao(r.amount)}</span> <span className="muted small">{pct(r.share)}</span>
                    <div className="bar"><i style={{ width: `${(Math.max(0, r.amount) / max) * 100}%` }} /></div>
                  </div>
                </Tooltip>
              ) },
              { title: '最大的一单', render: (_, r) => <BiggestCell d={r.biggest} mainGoods={r.main_goods} onOpen={openInquiry} /> },
              { title: '最大一单金额', width: 122, align: 'right', sorter: (a, b) => (a.biggest?.amount || 0) - (b.biggest?.amount || 0), render: (_, r) => (r.biggest ? <Tooltip title={rp(r.biggest.amount)}><span className="amt">{tiao(r.biggest.amount)}</span></Tooltip> : '-') },
              { title: '付款', width: 70, sorter: (a, b) => a.pay_count - b.pay_count, render: (_, r) => `${r.pay_count} 笔` },
              { title: '最近一次', width: 90, sorter: (a, b) => a.last_date.localeCompare(b.last_date), render: (_, r) => md(r.last_date) },
            ]}
          />
        </Card>
      )}
    </>
  )

  return (
    <PageContainer title="供应商成交"
      subTitle={data?.data_to ? `按银行实际付的钱算，流水导到 ${data.data_to}` : '按银行实际付的钱算'}
      extra={!denied && (
        <Space wrap>
          {tab === 'deals' && <Button icon={<DownloadOutlined />} disabled={!all.length} onClick={() => api.download('exportSupplierDeals', range, '供应商成交.xlsx').catch(() => {})}>导出 Excel</Button>}
          {data?.can_edit && <Button type="primary" icon={<ImportOutlined />} onClick={() => setImporting(true)}>导入流水</Button>}
        </Space>
      )}>
      <style>{css}</style>
      <div className="sd" style={{ ['--sd-main' as any]: getThemeColor() }}>
        {denied ? <Alert type="warning" showIcon message={denied} /> : (
          <Spin spinning={loading}>
            {data && !data.data_from && !all.length
              ? <Card><Empty description="还没有数据，先导入银行流水">{data.can_edit && <Button type="primary" onClick={() => setImporting(true)}>导入流水</Button>}</Empty></Card>
              : (
                <>
                  {tab === 'deals' && notes.length > 0 && <Alert type="info" showIcon style={{ marginBottom: 12 }} message={notes.map((n) => <div key={n}>{n}</div>)} />}
                  <Tabs activeKey={tab} onChange={setTab} items={[
                    { key: 'deals', label: '每家供应商', children: deals },
                    { key: 'price', label: '查历史价', children: <PriceHistory onOpenInquiry={openInquiry} /> },
                    ...(data?.can_edit ? [{ key: 'payees', label: '收款公司', children: <PayeeList agentLabel={data.agent_label} onChanged={load} onOpen={setOpen} /> }] : []),
                  ]} />
                </>
              )}
          </Spin>
        )}
        {open && <DealDrawer dealKey={open} range={range} covered={covered} kinds={kinds} agentLabel={data?.agent_label || ''} onClose={() => setOpen(null)} onChanged={load} onOpenInquiry={openInquiry} />}
        {importing && <ImportModal onClose={() => setImporting(false)} onDone={load} />}
      </div>
    </PageContainer>
  )
}
