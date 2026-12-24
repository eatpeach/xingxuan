import dayjs from 'dayjs'

/** 供应商成交：几个组件共用的类型和写法。口径见 backend/api/handlers/supplier_deal.php 文件头 */

export interface Pay { id: number; date: string; amount: number; note: string }
export interface Deal {
  date: string
  goods: string
  amount: number
  quote_no: string
  source_no: string
  inquiry_id: number | null
  customer: string
  /** 客户直接付给工厂，没经过我们账户 */
  factory: boolean
  /** guess = 按金额和日期推的 */
  link: '' | 'import' | 'guess' | 'auto' | 'manual' | 'order'
  /** false = 月结的整笔付款，里面有很多张单 */
  whole: boolean
  /** 从一笔付款里拆出来的（一笔付了几张单） */
  split?: boolean
  /** 拆完以后剩下的差额 */
  rest?: boolean
  pays: Pay[]
}
export interface SupplierRow {
  key: string
  name: string
  bank_names: string[]
  category: string
  main_goods: string
  via_agent: boolean
  unknown: boolean
  amount: number
  factory_amount: number
  refund: number
  pay_count: number
  deal_count: number
  share: number
  biggest: Deal | null
  last_date: string
  rebate: string
}
export interface Overview {
  rows: SupplierRow[]
  total: number
  factory_total: number
  refund_total: number
  data_from: string
  data_to: string
  agent_label: string
  can_edit: boolean
}
export interface Payee {
  id: number
  name: string
  kind: string
  supplier_id: number | null
  supplier_name: string | null
  supplier_code: string | null
  title: string
  category: string
  main_goods: string
  via_agent: number
  settle: string
  rebate: string
  terms: string
  remark: string
  pay_count?: number
  amount?: number
  last_date?: string
}

/** 常用品类，只是下拉里的提示，可以自己打 */
export const CATEGORY_HINTS = ['钢材', '彩钢瓦', '电缆电气', '瓷砖', '劳保', '五金工具', '模板木方', '管道阀门', '吊顶隔墙', '油漆防水', '机械设备', '工地围护', '家电家具', '布和袋子', '辅材', '水泥', '其他']

/** 印尼盾按「条」写（1 条 = Rp 1,000,000） */
export function tiao(n: number | null | undefined): string {
  if (n === null || n === undefined || Number.isNaN(n)) return '-'
  const t = n / 1e6
  const d = Math.abs(t) >= 10 ? 1 : 2
  return `${t.toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: d })} 条`
}
export const rp = (n: number) => `Rp ${Math.round(n).toLocaleString('de-DE')}`
export const num = (n: number) => n.toLocaleString('en-US', { maximumFractionDigits: 2 })
export const pct = (n: number) => `${(n * 100).toFixed(n >= 0.1 ? 0 : 1)}%`
/** 今年的只写月-日 */
export const md = (s: string) => (!s ? '-' : dayjs(s).year() === dayjs().year() ? dayjs(s).format('M-D') : dayjs(s).format('YYYY-M-D'))

export const css = `
.sd .muted{color:#8c8c8c}.sd .small{font-size:12px}
.sd .kpi .k{color:#8c8c8c;font-size:13px}.sd .kpi .v{font-size:26px;font-weight:600;line-height:1.35;font-variant-numeric:tabular-nums}
.sd .kpi .s{color:#8c8c8c;font-size:12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.sd .kpi.tap{cursor:pointer}.sd .kpi.on{outline:2px solid var(--sd-main)}
.sd .cats{display:flex;flex-wrap:wrap;gap:8px;margin:16px 0}
.sd .cat{border:1px solid #d9d9d9;border-radius:16px;padding:3px 12px;background:#fff;cursor:pointer;font-size:13px;color:#262626;line-height:22px}
.sd .cat span{color:#8c8c8c;margin-left:6px;font-variant-numeric:tabular-nums}
.sd .cat.on{background:var(--sd-main);border-color:var(--sd-main);color:#fff}.sd .cat.on span{color:rgba(255,255,255,.85)}
.sd .cat.more{border-style:dashed;color:#595959}
.sd .amt{font-weight:600;font-variant-numeric:tabular-nums;white-space:nowrap}
.sd .bar{height:4px;border-radius:0 2px 2px 0;background:#f0f0f0;margin-top:4px}
.sd .bar i{display:block;height:100%;border-radius:0 2px 2px 0;background:var(--sd-main);min-width:1px}
.sd .row-link{cursor:pointer}
.sd .big-goods{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.sd .mcard{background:#fff;border-radius:8px;padding:12px 14px;margin-bottom:10px;cursor:pointer}
.sd .mcard .top{display:flex;justify-content:space-between;gap:12px;align-items:baseline}
.sd .months{display:flex;align-items:flex-end;gap:14px;overflow-x:auto;padding:4px 2px 0}
.sd .months .m{flex:0 0 56px;text-align:center}
.sd .months .plot{height:84px;display:flex;align-items:flex-end;justify-content:center;border-bottom:1px solid #d9d9d9}
.sd .months .plot i{display:block;width:24px;border-radius:4px 4px 0 0;background:var(--sd-main);min-height:1px}
.sd .months .n{font-size:12px;font-variant-numeric:tabular-nums;white-space:nowrap}
.sd .months .t{font-size:12px;color:#8c8c8c;margin-top:4px}
.sd .facts{display:grid;grid-template-columns:auto 1fr;gap:4px 14px;margin-top:10px}
.sd .facts dt{color:#8c8c8c}.sd .facts dd{margin:0}
.sd .up{color:#cf1322}.sd .down{color:#389e0d}
`
