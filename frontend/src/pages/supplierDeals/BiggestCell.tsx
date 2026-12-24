import { Fragment } from 'react'
import { Tag, Tooltip } from 'antd'
import { Deal, md, rp, tiao } from './shared'

/** 一单后面跟的小标：哪种情况要多说一句 */
export function DealTags({ d }: { d: Deal }) {
  return (
    <>
      {d.link === 'guess' && <Tooltip title="按金额和日期推的，没有百分百对上，用之前核对一下"><Tag color="gold" style={{ marginInlineEnd: 4 }}>待核对</Tag></Tooltip>}
      {d.factory && <Tooltip title="客户直接付给工厂，没经过我们账户，按订单含税金额算"><Tag color="purple" style={{ marginInlineEnd: 4 }}>客户直接付</Tag></Tooltip>}
      {!d.whole && !d.rest && <Tooltip title="这家是月结，一笔付款里有很多张单"><Tag style={{ marginInlineEnd: 4 }}>月结整笔</Tag></Tooltip>}
    </>
  )
}

/** 最大的一单：什么货、多少钱、哪天、哪张单 */
export default function BiggestCell({ d, mainGoods, onOpen, withAmount }: { d: Deal | null; mainGoods: string; onOpen: (inquiryId: number) => void; withAmount?: boolean }) {
  if (!d) return <span className="muted">-</span>
  const no = d.quote_no || d.source_no
  const bits = [
    md(d.date),
    d.pays.length > 1 && `分 ${d.pays.length} 次付`,
    no && (d.inquiry_id ? <a onClick={(e) => { e.stopPropagation(); onOpen(d.inquiry_id!) }}>{no}</a> : no),
    d.customer,
  ].filter(Boolean)
  return (
    <div>
      <div className="big-goods">
        {d.goods ? <b>{d.goods}</b> : <span className="muted">没对上单{mainGoods ? `（平时买：${mainGoods}）` : ''}</span>}
        {withAmount && <>{'  '}<Tooltip title={rp(d.amount)}><span className="amt">{tiao(d.amount)}</span></Tooltip></>}
      </div>
      <div className="muted small">
        <DealTags d={d} />
        {bits.map((x, i) => <Fragment key={i}><span style={{ whiteSpace: 'nowrap' }}>{x}{i < bits.length - 1 && ' ·'}</span>{' '}</Fragment>)}
      </div>
    </div>
  )
}
