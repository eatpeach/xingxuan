/**
 * 钱是怎么付的（20261224）：确认到账时选 对公 / 对私 / 人民币。
 * 含义和规则见 backend/api/handlers/deal_confirm.php 文件头；和开单时约定的「付款方式」（payment_channel）是两回事。
 */
export type PayVia = '' | 'company' | 'private_idr' | 'private_cny' | 'factory'
/** 对公转账：空 = 不涉及 / wait 还没转，要催 / done 转过来了 / none 不用补 */
export type CorpState = '' | 'wait' | 'done' | 'none'

export const PAY_VIA_OPTIONS: { value: PayVia; label: string }[] = [
  { value: 'company', label: '对公付款' },
  { value: 'private_idr', label: '对私付款' },
  { value: 'private_cny', label: '人民币付款' },
]
const SHORT: Record<string, string> = { company: '对公', private_idr: '对私', private_cny: '人民币' }
export const payViaShort = (v?: string) => SHORT[v || ''] || ''

/** 先付了私账 / 人民币 */
export const isPrepaid = (v?: string) => v === 'private_idr' || v === 'private_cny'

/**
 * 打开「确认到账」时先选好什么：开单时说好走私账的直接选好（不用补对公）；
 * 其余一律不预选，让人看一眼再点 —— 预选成「对公」的话，先付了私账的单顺手就点过去了，没人会去催
 */
export function initialPay(channel?: string): { via: PayVia; corp: CorpState } {
  return isPrepaid(channel) ? { via: channel as PayVia, corp: 'none' } : { via: '', corp: 'wait' }
}

/** 说好对公、加了 PPN 的单选「不用补对公」= 税票不开了，要写一句原因（后端同一条规则） */
export const payNoteRequired = (channel: string | undefined, taxRate: number | undefined, corp: CorpState) =>
  corp === 'none' && !isPrepaid(channel) && Number(taxRate || 0) > 0

/** 列表里的小标。没记过付款方式的返回 null */
export function payTag(via?: string, corp?: string): { text: string; color?: string } | null {
  const s = payViaShort(via)
  if (!s) return null
  if (corp === 'wait') return { text: `${s}·等对公`, color: 'orange' }
  if (corp === 'done') return { text: '对公已到', color: 'green' }
  return { text: s }
}

export interface CorpTodoItem {
  /** corp 催客户对公转账 / tax 对公到了，要开税票 */
  step: 'corp' | 'tax'
  order_id: number
  order_no: string
  inquiry_id: number | null
  inquiry_title: string
  customer_name: string
  customer_code: string
  owner_name: string
  currency: string
  /** 订单金额（不含 PPN） */
  net: number
  /** 含 PPN，客户对公要转的总额 */
  amount: number
  tax_rate: number
  payment_channel: string
  pay_via: PayVia
  corp_state: CorpState
  corp_note: string
  confirmed_at: string
  corp_at: string | null
  days: number
  can_operate: boolean
}

const round = (n: number) => Math.round(n)
/** 印尼盾按「条」，人民币照常；几种币种用 + 连起来 */
export function sumText(items: { currency: string; amount: number }[]): string {
  const m = new Map<string, number>()
  for (const x of items) m.set(x.currency || 'IDR', (m.get(x.currency || 'IDR') || 0) + Number(x.amount || 0))
  return [...m.entries()].map(([c, n]) => {
    if (c === 'CNY') return `¥ ${round(n).toLocaleString('en-US')}`
    const t = n / 1e6
    return `${t.toFixed(Math.abs(t) >= 10 ? 1 : 2).replace(/\.0+$|(\.\d*?)0+$/, '$1')} 条`
  }).join(' + ')
}

/** 等了几天：当天写「今天」 */
export const waitedText = (days: number) => (days <= 0 ? '今天' : `${days} 天`)

/** 周报、提醒里的一句话 */
export function corpTodoText(x: CorpTodoItem): string {
  return x.step === 'corp'
    ? `${x.days > 0 ? `${x.days} 天前` : '今天'}先付了${isPrepaid(x.pay_via) ? (x.pay_via === 'private_cny' ? '人民币' : '私账') : '款'}，对公还没转`
    : '对公到了，税票还没开'
}
