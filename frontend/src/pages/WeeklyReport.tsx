import { useCallback, useEffect, useMemo, useState } from 'react'
import { PageContainer } from '@ant-design/pro-components'
import { Alert, Button, Card, Col, Empty, Row, Space, Spin, Table, Tag, Tooltip, message } from 'antd'
import { CopyOutlined, LeftOutlined, ReloadOutlined, RightOutlined } from '@ant-design/icons'
import { useNavigate } from 'react-router-dom'
import dayjs from 'dayjs'
import { api } from '../api'
import { copyText } from '../utils/copyText'
import { corpTodoText, isPrepaid, payTag, sumText } from '../utils/payVia'
import type { CorpTodoItem } from '../utils/payVia'

/**
 * 周报（20261218）
 *
 * 打开就是最新的：业绩（确认到账）、毛利、进线都是后端按周五 20:00（雅加达）截止实时算的，不用手动统计。
 * 口径写在 backend/api/handlers/weekly_report.php 文件头。这一页只读，不改任何数据。
 */

const SOURCE_LABEL: Record<string, string> = {
  shipinhao: '视频号', douyin: '抖音', xiaohongshu: '小红书', tiktok: 'TikTok', instagram: 'Instagram', other: '其他',
}
const LEVEL_LABEL: Record<string, string> = { precise: '精准客户', potential: '潜在客户', normal: '普通咨询' }
const STATE_TAG: Record<string, { color: string; text: string; tip: string }> = {
  missing_cost: { color: 'orange', text: '未填成本', tip: '有明细行没填供应商成本，这单的毛利没算进合计。去商机「对客报价」→「内部核算」补上。' },
  cost_eq_sell: { color: 'gold', text: '成本=售价', tip: '每行成本都等于售价，毛利正好是 0——多半是把客户价当成供应商价录进系统了。去「内部核算」填真实底价。' },
  no_items: { color: 'default', text: '无明细', tip: '这张单没有报价明细，算不了毛利。' },
}

/** 印尼盾按「条」显示（1 条 = Rp 1,000,000）；人民币照常 */
function tiao(n: number | null | undefined, cur = 'IDR'): string {
  if (n === null || n === undefined || Number.isNaN(n)) return '-'
  if (cur === 'CNY') return `¥ ${Math.round(n).toLocaleString()}`
  const t = n / 1e6
  const s = Math.abs(t) >= 10 ? t.toFixed(1) : t.toFixed(2)
  return `${s.replace(/\.0+$|(\.\d*?)0+$/, '$1')} 条`
}
const rp = (n: number, cur = 'IDR') => `${cur === 'CNY' ? '¥' : 'Rp'} ${Math.round(n).toLocaleString()}`
const pct = (n: number | null | undefined) => (n === null || n === undefined ? '-' : `${n.toFixed(1)}%`)
/** 服务器存的是北京时间，比雅加达快 1 小时 */
const jkt = (s: string) => dayjs(s).subtract(1, 'hour')

export default function WeeklyReportPage() {
  const nav = useNavigate()
  const [weekEnd, setWeekEnd] = useState<string | undefined>(undefined)
  const [data, setData] = useState<any>(null)
  const [loading, setLoading] = useState(false)

  const load = useCallback(() => {
    setLoading(true)
    api.get('weeklyReport', weekEnd ? { week_end: weekEnd } : {})
      .then((r: any) => setData(r.data))
      .catch(() => {})
      .finally(() => setLoading(false))
  }, [weekEnd])
  useEffect(load, [load])

  const week = data?.week
  const shift = (days: number) => week && setWeekEnd(dayjs(week.friday).add(days, 'day').format('YYYY-MM-DD'))
  const isCurrent = !weekEnd
  const openInquiry = (id?: number) => id && nav('/admin/inquiries', { state: { openInquiryId: id } })

  const idr = useMemo(() => (data?.totals || []).find((t: any) => t.currency === 'IDR') || null, [data])
  const others = useMemo(() => (data?.totals || []).filter((t: any) => t.currency !== 'IDR'), [data])
  const trend: any[] = data?.trend || []
  const prev = trend.length >= 2 ? trend[trend.length - 2] : null
  const leads: any[] = data?.leads || []
  const preciseCount = leads.filter((l) => l.level === 'precise').length
  // 20261218：进线改成表格以后不分精准 / 潜在，看需求标签标了「客户」的有几条
  const leadHeadline = leads.some((l) => l.sheet_mode)
    ? `标「客户」的 ${leads.filter((l) => l.sheet_mode && l.tag === '客户').length} 条`
    : `精准客户 ${preciseCount} 条`
  const pendingIdr = (data?.pending_total || []).find((t: any) => t.currency === 'IDR')
  // 客户先付了私账 / 人民币、对公还没转的：照样算业绩，但要单独说明 + 催（20261224）
  const waitCorp: any[] = (data?.deals || []).filter((d: any) => d.corp_state === 'wait')
  const waitCorpText = sumText(waitCorp.map((d) => ({ currency: d.currency, amount: d.total_amount })))
  const corpTodo: CorpTodoItem[] = data?.corp_todo || []

  const rangeText = week
    ? `${jkt(week.start).format('M/D')} 周五 20:00 – ${jkt(week.end).format('M/D')} 周五 20:00`
    : ''

  const reportText = useMemo(() => {
    if (!data || !week) return ''
    const L: string[] = []
    const deals: any[] = data.deals || []
    L.push(`【星选建材 周报】${rangeText}（雅加达时间）`)
    L.push('')
    L.push('一、本周概览')
    L.push(`- 到账：${idr?.orders || 0} 单，${tiao(idr?.amount || 0)}${prev ? `（上周 ${prev.orders} 单，${tiao(prev.amount)}）` : ''}`)
    others.forEach((t: any) => L.push(`- ${t.currency} 到账：${t.orders} 单，${tiao(t.amount, t.currency)}${t.profit_orders ? `，毛利 ${tiao(t.profit, t.currency)}` : ''}`))
    if (waitCorp.length) L.push(`- 其中 ${waitCorp.length} 单（${waitCorpText}）客户先付的私账 / 人民币，已算业绩，对公还没转`)
    if (idr) L.push(`- 毛利：${tiao(idr.profit)}，毛利率 ${pct(idr.margin_pct)}（已核算 ${idr.profit_orders}/${idr.orders} 单${idr.no_profit_orders ? `，${idr.no_profit_orders} 单没填真实成本未计入` : ''}）`)
    L.push(`- 进线：${leads.length} 条，其中${leadHeadline}${prev ? `（上周 ${prev.leads} 条）` : ''}`)
    L.push(`- 新商机 ${data.other.new_inquiries} 个，发出报价 ${data.other.quotes_sent} 张，新客户 ${data.other.new_customers} 个`)
    L.push('')
    L.push('二、业绩（按负责人）')
    ;(data.by_owner || []).forEach((o: any) => L.push(`- ${o.owner}：${o.orders} 单，${tiao(o.amount, o.currency)}${o.profit_orders ? `，毛利 ${tiao(o.profit, o.currency)}` : ''}`))
    if (!(data.by_owner || []).length) L.push('- 本周没有确认到账的订单')
    L.push('')
    L.push('三、本周前三大单')
    deals.slice(0, 3).forEach((d: any, i: number) => L.push(`${i + 1}. ${d.customer_name}${d.customer_code ? `（${d.customer_code}）` : ''}：${tiao(d.total_amount, d.currency)} — ${d.owner}${d.customer_owner && d.customer_owner !== d.owner ? `（${d.customer_owner}对接）` : ''}`))
    if (!deals.length) L.push('（暂无）')
    L.push('')
    L.push('四、进线')
    ;(data.lead_by?.owner || []).forEach((x: any) => L.push(`- ${x.key}：${x.count} 条`))
    const src = (data.lead_by?.source || []).map((x: any) => `${SOURCE_LABEL[x.key] || x.key} ${x.count}`).join('，')
    if (src) L.push(`- 来源：${src}`)
    if (!leads.length) L.push('- 本周进线跟进里没有新记录')
    L.push('')
    L.push('五、下周要做的事')
    ;(data.lead_todo || []).slice(0, 8).forEach((x: any) => L.push(`- 跟进进线 ${x.name}（${x.owner_name}）：${x.todo}${x.overdue ? `，已卡 ${x.stalled_days} 天` : ''}`))
    corpTodo.slice(0, 8).forEach((x) => L.push(`- ${x.step === 'corp' ? '催对公' : '开税票'} ${x.customer_name}${x.customer_code ? `（${x.customer_code}）` : ''}：${x.tax_rate > 0 ? '含税 ' : ''}${tiao(x.amount, x.currency)}，${corpTodoText(x)} — ${x.owner_name}`))
    ;(data.pending || []).slice(0, 8).forEach((p: any) => L.push(`- 催款 ${p.customer_name}${p.customer_code ? `（${p.customer_code}）` : ''}：${tiao(p.total_amount, p.currency)}，开单 ${p.days} 天未到账 — ${p.owner}`))
    if ((data.need_cost || []).length) L.push(`- 补成本：${data.need_cost.length} 张到账单没填真实成本，毛利没算全`)
    return L.join('\n')
  }, [data, week, rangeText, idr, others, prev, leads, leadHeadline, waitCorp.length, waitCorpText, corpTodo])

  const maxAmt = Math.max(1, ...trend.map((t) => t.amount))
  const maxLeads = Math.max(1, ...trend.map((t) => t.leads))

  return (
    <PageContainer
      title="周报"
      subTitle="业绩、毛利、进线按周五 20:00（雅加达）截止自动统计，打开就是最新的"
      extra={
        <Space wrap>
          <Button icon={<LeftOutlined />} onClick={() => shift(-7)} disabled={!week}>上一周</Button>
          <Tag color="blue" style={{ fontSize: 14, padding: '4px 10px', marginInlineEnd: 0 }}>{rangeText || '…'}</Tag>
          <Button onClick={() => shift(7)} disabled={!week || isCurrent} icon={<RightOutlined />}>下一周</Button>
          {!isCurrent && <Button onClick={() => setWeekEnd(undefined)}>回到本周</Button>}
          <Button icon={<ReloadOutlined />} onClick={load} />
          <Button type="primary" icon={<CopyOutlined />} disabled={!data}
            onClick={() => copyText(reportText).then(() => message.success('周报文字已复制，可以直接贴进周会 PPT')).catch(() => message.error('复制失败'))}>
            复制周报文字
          </Button>
        </Space>
      }
    >
      <style>{css}</style>
      <Spin spinning={loading}>
        {!data ? <Card><Empty description="加载中" /></Card> : (
          <div className="wk">
            {isCurrent && (
              <Alert type="info" showIcon style={{ marginBottom: 16 }}
                message={`这一周还没截止（${jkt(week.end).format('M/D')} 周五 20:00 截止），数字会随着确认到账、录进线实时变化。`} />
            )}
            {data.scoped && <Alert type="warning" showIcon style={{ marginBottom: 16 }} message="你是销售账号，这里只统计你名下的客户和你自己的进线。" />}

            {/* 一、关键数字 */}
            <Row gutter={[16, 16]}>
              <Col xs={12} md={6}>
                <Card className="kpi" style={{ height: "100%" }}>
                  <div className="k">本周到账</div>
                  <div className="v">{tiao(idr?.amount || 0)}</div>
                  <div className="s">{idr?.orders || 0} 单{prev ? ` · 上周 ${tiao(prev.amount)}` : ''}</div>
                  {others.map((t: any) => <div className="s" key={t.currency}>{t.currency}：{t.orders} 单 {tiao(t.amount, t.currency)}</div>)}
                  {waitCorp.length > 0 && <div className="s warn">其中 {waitCorp.length} 单 {waitCorpText} 对公还没转</div>}
                </Card>
              </Col>
              <Col xs={12} md={6}>
                <Card className="kpi" style={{ height: "100%" }}>
                  <div className="k">本周毛利</div>
                  <div className="v" style={{ color: (idr?.profit || 0) < 0 ? '#cf1322' : '#389e0d' }}>{idr ? tiao(idr.profit) : '-'}</div>
                  <div className="s">毛利率 {pct(idr?.margin_pct)} · 已核算 {idr?.profit_orders || 0}/{idr?.orders || 0} 单</div>
                  {others.filter((t: any) => t.profit_orders).map((t: any) => <div className="s" key={t.currency}>{t.currency}：{tiao(t.profit, t.currency)}</div>)}
                  {!!idr?.no_profit_orders && <div className="s warn">{idr.no_profit_orders} 单没填真实成本，没算进来</div>}
                </Card>
              </Col>
              <Col xs={12} md={6}>
                <Card className="kpi" style={{ height: "100%" }}>
                  <div className="k">本周进线</div>
                  <div className="v">{leads.length} <small>条</small></div>
                  <div className="s">{leadHeadline}{prev ? ` · 上周 ${prev.leads} 条` : ''}</div>
                </Card>
              </Col>
              <Col xs={12} md={6}>
                <Card className="kpi" style={{ height: "100%" }}>
                  <div className="k">已开单、还没到账</div>
                  <div className="v">{tiao(pendingIdr?.amount || 0)}</div>
                  <div className="s">{pendingIdr?.orders || 0} 单要催款（全部，不只本周）</div>
                </Card>
              </Col>
            </Row>
            <div className="minor">
              新商机 <b>{data.other.new_inquiries}</b> 个 · 发出报价 <b>{data.other.quotes_sent}</b> 张 · 新开单 <b>{data.other.orders_opened}</b> 张 · 新客户 <b>{data.other.new_customers}</b> 个
            </div>

            {/* 二、走势 */}
            <Card title="近 8 周走势" size="small" style={{ marginTop: 16 }}>
              <div className="trend">
                {trend.map((t) => {
                  const cur = t.friday === week.friday
                  return (
                    <Tooltip key={t.friday} title={`${dayjs(t.friday).format('M/D')} 截止：到账 ${t.orders} 单 ${tiao(t.amount)}，毛利 ${tiao(t.profit)}（${t.profit_orders} 单有成本），进线 ${t.leads} 条`}>
                      <div className={'col' + (cur ? ' cur' : '')} onClick={() => setWeekEnd(t.friday)}>
                        <div className="bars">
                          <div className="b amt" style={{ height: `${(t.amount / maxAmt) * 100}%` }} />
                          <div className="b lead" style={{ height: `${(t.leads / maxLeads) * 100}%` }} />
                        </div>
                        <div className="lbl">{dayjs(t.friday).format('M/D')}</div>
                        <div className="num">{tiao(t.amount)}</div>
                      </div>
                    </Tooltip>
                  )
                })}
              </div>
              <div className="legend"><span><i className="amt" />到账金额</span><span><i className="lead" />进线条数</span><span className="muted">点柱子切到那一周</span></div>
            </Card>

            {/* 三、业绩明细 */}
            <Row gutter={[16, 16]} style={{ marginTop: 16 }}>
              <Col xs={24} xl={16}>
                <Card title={`本周到账订单（${(data.deals || []).length} 单）`} size="small">
                  <Table
                    size="small"
                    rowKey="id"
                    dataSource={data.deals || []}
                    pagination={false}
                    scroll={{ x: 760 }}
                    locale={{ emptyText: '本周还没有确认到账的订单' }}
                    onRow={(r: any) => ({ onClick: () => openInquiry(r.inquiry_id), style: { cursor: r.inquiry_id ? 'pointer' : 'default' } })}
                    columns={[
                      { title: '#', width: 40, render: (_: any, __: any, i: number) => (i < 3 ? <b className="rank">{i + 1}</b> : i + 1) },
                      {
                        title: '客户', render: (_: any, r: any) => (
                          <div>
                            <div>
                              <b>{r.customer_name}</b> {r.customer_code && <span className="muted">{r.customer_code}</span>}
                              {isPrepaid(r.pay_via) && <Tag color={payTag(r.pay_via, r.corp_state)?.color} style={{ marginLeft: 6 }}>{payTag(r.pay_via, r.corp_state)?.text}</Tag>}
                            </div>
                            <div className="muted small">{r.no}{r.inquiry_title ? ` · ${r.inquiry_title}` : ''}</div>
                          </div>
                        ),
                      },
                      {
                        title: '负责人', width: 140, render: (_: any, r: any) => (
                          <span>{r.owner}{r.customer_owner && r.customer_owner !== r.owner && <span className="muted small">（{r.customer_owner}对接）</span>}</span>
                        ),
                      },
                      { title: '到账金额', width: 110, align: 'right' as const, render: (_: any, r: any) => <Tooltip title={rp(r.total_amount, r.currency)}>{tiao(r.total_amount, r.currency)}</Tooltip> },
                      {
                        title: '毛利', width: 150, align: 'right' as const, render: (_: any, r: any) => {
                          if (r.profit === null) {
                            const s = STATE_TAG[r.profit_state] || STATE_TAG.missing_cost
                            return <Tooltip title={s.tip}><Tag color={s.color} style={{ marginInlineEnd: 0 }}>{s.text}</Tag></Tooltip>
                          }
                          return (
                            <Tooltip title={r.freight_absorbed ? `已扣我方承担的运费 ${rp(r.freight_absorbed, r.currency)}` : rp(r.profit, r.currency)}>
                              <span style={{ color: r.profit < 0 ? '#cf1322' : undefined }}>{tiao(r.profit, r.currency)} <span className="muted small">{pct(r.margin_pct)}</span></span>
                            </Tooltip>
                          )
                        },
                      },
                      { title: '到账时间', width: 110, render: (_: any, r: any) => <span className="muted small">{jkt(r.deal_confirmed_at).format('M/D HH:mm')}</span> },
                    ]}
                  />
                </Card>
              </Col>
              <Col xs={24} xl={8}>
                <Card title="按负责人" size="small">
                  <Table
                    size="small"
                    rowKey={(r: any) => r.owner + r.currency}
                    dataSource={data.by_owner || []}
                    pagination={false}
                    locale={{ emptyText: '—' }}
                    columns={[
                      { title: '负责人', dataIndex: 'owner' },
                      { title: '单数', dataIndex: 'orders', width: 54, align: 'right' as const },
                      { title: '到账', width: 90, align: 'right' as const, render: (_: any, r: any) => tiao(r.amount, r.currency) },
                      { title: '毛利', width: 90, align: 'right' as const, render: (_: any, r: any) => (r.profit_orders ? tiao(r.profit, r.currency) : <span className="muted">-</span>) },
                    ]}
                  />
                </Card>
                {(data.need_cost || []).length > 0 && (
                  <Card size="small" title={<span className="warn">要补成本（{data.need_cost.length} 单）</span>} style={{ marginTop: 16 }}>
                    <div className="muted small" style={{ marginBottom: 8 }}>这些单没有真实成本，毛利没算进合计。点进去在「对客报价」→「内部核算」里填，只改成本、不动售价和发票。</div>
                    {data.need_cost.map((n: any) => (
                      <div key={n.order_no} className="todo-row" onClick={() => openInquiry(n.inquiry_id)}>
                        <span><b>{n.customer_name}</b> <span className="muted small">{n.order_no}</span></span>
                        <span><Tag color={STATE_TAG[n.state]?.color}>{STATE_TAG[n.state]?.text}</Tag>{tiao(n.amount, n.currency)}</span>
                      </div>
                    ))}
                  </Card>
                )}
              </Col>
            </Row>

            {/* 四、进线 */}
            <Row gutter={[16, 16]} style={{ marginTop: 16 }}>
              <Col xs={24} xl={16}>
                <Card title={`本周进线（${leads.length} 条）`} size="small"
                  extra={<a onClick={() => nav('/admin/leads')}>去进线跟进 →</a>}>
                  <div className="chips">
                    {(data.lead_by?.owner || []).map((x: any) => <Tag key={'o' + x.key} color="blue">{x.key} {x.count}</Tag>)}
                    {(data.lead_by?.source || []).map((x: any) => <Tag key={'s' + x.key}>{SOURCE_LABEL[x.key] || x.key} {x.count}</Tag>)}
                    {(data.lead_by?.tag || []).map((x: any) => <Tag key={'t' + x.key} color={x.key === '客户' ? 'red' : undefined}>{x.key} {x.count}</Tag>)}
                    {(data.lead_by?.level || []).map((x: any) => <Tag key={'l' + x.key} color={x.key === 'precise' ? 'red' : undefined}>{LEVEL_LABEL[x.key] || x.key} {x.count}</Tag>)}
                  </div>
                  <Table
                    size="small"
                    rowKey="id"
                    dataSource={leads}
                    pagination={leads.length > 15 ? { pageSize: 15 } : false}
                    scroll={{ x: 680 }}
                    locale={{ emptyText: '本周「进线跟进」里没有新记录。进线要录进系统，这里才统计得到。' }}
                    columns={[
                      { title: '日期', dataIndex: 'lead_date', width: 90, render: (v: string) => dayjs(v).format('M/D') },
                      { title: '客户', dataIndex: 'name', render: (v: string, r: any) => <span>{v}{r.level === 'precise' && <Tag color="red" style={{ marginLeft: 6 }}>精准</Tag>}</span> },
                      { title: '负责人', dataIndex: 'owner_name', width: 90 },
                      { title: '来源', dataIndex: 'source', width: 80, render: (v: string) => SOURCE_LABEL[v] || v || '-' },
                      // 20261218：进线改成表格以后没有九步进度了，这里看它最新一条状态
                      { title: '最新状态', width: 230, ellipsis: true, render: (_: any, r: any) => (r.sheet_mode
                        ? (r.last_note ? <span title={r.last_note}>{r.last_note}</span> : <span className="muted small">还没写状态</span>)
                        : (r.todo ? <Tag color={r.overdue ? 'red' : 'orange'}>{r.todo}</Tag> : <Tag color="green">已走完</Tag>)) },
                    ]}
                  />
                </Card>
              </Col>
              <Col xs={24} xl={8}>
                <Card title="下周要做的事" size="small">
                  <div className="sub">进线待跟进（{data.lead_todo_total} 条，超时的在前）</div>
                  {(data.lead_todo || []).length === 0 && <div className="muted small">没有卡住的进线</div>}
                  {(data.lead_todo || []).slice(0, 10).map((x: any) => (
                    <div key={x.id} className="todo-row" onClick={() => nav('/admin/leads')}>
                      <span>{x.overdue && <Tag color="red">超时 {x.stalled_days} 天</Tag>}<b>{x.name}</b> <span className="muted small">{x.owner_name}</span></span>
                      <span className="muted small">{x.todo}</span>
                    </div>
                  ))}
                  {corpTodo.length > 0 && (
                    <>
                      <div className="sub" style={{ marginTop: 14 }}>催客户对公转账、开税票（{corpTodo.length} 单）</div>
                      {corpTodo.slice(0, 10).map((x) => (
                        <div key={x.order_id} className="todo-row" onClick={() => openInquiry(x.inquiry_id || undefined)}>
                          <span><Tag color={x.step === 'corp' ? 'orange' : 'blue'}>{x.step === 'corp' ? '催对公' : '开税票'}</Tag><b>{x.customer_name}</b> <span className="muted small">{x.owner_name} · {corpTodoText(x)}</span></span>
                          <span style={{ whiteSpace: 'nowrap' }}>{x.tax_rate > 0 && <span className="muted small">含税 </span>}{tiao(x.amount, x.currency)}</span>
                        </div>
                      ))}
                    </>
                  )}
                  <div className="sub" style={{ marginTop: 14 }}>已开单未到账（要催款）</div>
                  {(data.pending || []).length === 0 && <div className="muted small">没有</div>}
                  {(data.pending || []).slice(0, 10).map((p: any) => (
                    <div key={p.id} className="todo-row" onClick={() => openInquiry(p.inquiry_id)}>
                      <span><b>{p.customer_name}</b> <span className="muted small">{p.owner} · 开单 {p.days} 天</span></span>
                      <span>{tiao(p.total_amount, p.currency)}</span>
                    </div>
                  ))}
                </Card>
              </Col>
            </Row>
          </div>
        )}
      </Spin>
    </PageContainer>
  )
}

const css = `
.wk .kpi .k{color:#666;font-size:13px}
.wk .kpi .v{font-size:28px;font-weight:700;line-height:1.25;margin:4px 0;font-variant-numeric:tabular-nums}
.wk .kpi .v small{font-size:14px;font-weight:400;color:#888}
.wk .kpi .s{color:#888;font-size:12px}
.wk .warn,.wk .kpi .s.warn{color:#d46b08}
.wk .minor{margin-top:12px;color:#555}
.wk .muted{color:#999}
.wk .small{font-size:12px}
.wk .rank{color:#d4380d}
.wk .trend{display:flex;gap:8px;align-items:flex-end;height:170px}
.wk .trend .col{flex:1;min-width:0;display:flex;flex-direction:column;align-items:center;cursor:pointer;height:100%;border-radius:6px;padding:4px 2px}
.wk .trend .col.cur{background:#e6f4ff}
.wk .trend .bars{flex:1;width:100%;display:flex;gap:3px;align-items:flex-end;justify-content:center}
.wk .trend .b{width:40%;max-width:22px;min-height:2px;border-radius:3px 3px 0 0}
.wk .amt{background:#1677ff}
.wk .lead{background:#13c2c2}
.wk .trend .lbl{font-size:12px;color:#666;margin-top:4px}
.wk .trend .num{font-size:11px;color:#999;white-space:nowrap}
.wk .legend{display:flex;gap:16px;font-size:12px;color:#666;margin-top:8px}
.wk .legend i{display:inline-block;width:10px;height:10px;border-radius:2px;margin-right:4px;vertical-align:-1px}
.wk .chips{margin-bottom:10px;display:flex;flex-wrap:wrap;gap:4px}
.wk .sub{font-weight:600;margin-bottom:6px}
.wk .todo-row{display:flex;justify-content:space-between;gap:8px;padding:6px 4px;border-bottom:1px dashed #f0f0f0;cursor:pointer}
.wk .todo-row:hover{background:#fafafa}
`
