import { FREIGHT_ALGO_NUDGE, freightAlgo, phpRound } from './freight.ts'
import { amountShown, grossOf, priceFactor, priceShown, quoteMoneyCalc } from './priceBasis.ts'

/**
 * 单据出门前的金额自检（20261113，INV20261110001 少开事故之后加的）
 *
 * 报价单 / 发票在导出 PDF、打印之前，前端再按明细独立算一遍，和单据上要印的金额逐项比对。
 * 只要有一项对不上，就不让导出、不让打印，并把原因写在页面顶上。
 * 后端开票时还有一道同样的校验（includes/money_audit.php），这里是最后一道：防止错的数字发到客户手里。
 */

const isCny = (currency?: string) => String(currency || '').toUpperCase() === 'CNY'
const tolOf = (currency?: string) => (isCny(currency) ? 0.02 : 1)
const fmt = (n: number, cur?: string) =>
  (cur === 'CNY' ? '¥' : 'Rp ') + Number(n || 0).toLocaleString(undefined, { maximumFractionDigits: cur === 'CNY' ? 2 : 0 })

/**
 * 单行在单据上印的单价 / 金额：报价单、发票、合同的打印页都用它，和后端 _quoteCustomerLine 一样。
 * 按含税价报的单（price_incl_tax）返回含税数。
 */
export function docLine(data: any, it: any) {
  const f = priceFactor(data)
  const inPrice = (data?.freight_mode || 'collect') === 'in_price'
  const unit = priceShown(Number(inPrice && it.price_with_freight != null ? it.price_with_freight : it.sell_price), f)
  const amount = inPrice && it.line_total != null ? amountShown(Number(it.line_total), f, data?.currency)
    : f > 1 ? phpRound(unit * Number(it.qty), isCny(data?.currency) ? 2 : 0) : unit * Number(it.qty)
  return { unit, amount }
}

export interface DocTotals {
  /** none 不涉税；excl 单价不含税、合计上另加税；incl 单价就是含税价 */
  basis: 'none' | 'excl' | 'incl'
  rate: number
  /** 单独列的那行运费（和单价同一个口径）；0 = 没有这一行 */
  freight: number
  /** 不含税合计 / 税额 / 客户一共付多少 */
  net: number
  tax: number
  grand: number
}

/** 单据合计怎么印，和后端 _quoteCustomerTotals 一样。net：不传就是整单；发票传开票金额（不含税货款） */
export function docTotals(data: any, net: number = Number(data?.total || 0)): DocTotals {
  const rate = Number(data?.tax_rate || 0)
  const cur = data?.currency
  const f = priceFactor(data)
  const freight = data?.freight_mode === 'separate' ? amountShown(Number(data?.freight_amount || 0), f, cur) : 0
  if (rate <= 0) return { basis: 'none', rate: 0, freight, net, tax: 0, grand: net }
  // 存量的「价内含税」老单：总额本身就是含税的
  if (Number(data?.tax_included || 0)) return { basis: 'incl', rate, freight, net: net / (1 + rate), tax: net - net / (1 + rate), grand: net }
  if (f > 1) {
    // 按含税价报的单：客户付的数是准的，不含税货款取整，剩下的都是税——印出来三个数一定对得上
    const grand = grossOf(net, rate, 0, cur)
    const n = phpRound(net, isCny(cur) ? 2 : 0)
    return { basis: 'incl', rate, freight, net: n, tax: phpRound(grand - n, 2), grand }
  }
  return { basis: 'excl', rate, freight, net, tax: net * rate, grand: net + net * rate }
}

export function checkQuoteDoc(data: any): string[] {
  const problems: string[] = []
  if (!data) return problems
  const cur = data.currency
  const tol = tolOf(cur)
  const items: any[] = data.items || []
  // 历史补录的单金额是从老订单直接录的，不按明细重算
  if (data.status === 'confirmed') return problems

  // 含税单拿含税数核对，而且一盾都不能差（客户就是拿 单价 × 数量 + 运费 算的）
  const f = priceFactor(data)
  const total = amountShown(Number(data.total || 0), f, cur)
  const sumTol = f > 1 ? 0.001 : tol
  const sums = docTotals(data)
  const printed = items.reduce((s, it) => s + docLine(data, it).amount, 0) + sums.freight
  if (Math.abs(printed - total) > sumTol) {
    problems.push(`明细金额合计 ${fmt(printed, cur)} 和总额 ${fmt(total, cur)} 对不上`)
  }
  const mode = data.freight_mode || 'collect'
  // 按这张单子自己的分摊算法重算（老单子是算法 1，不能拿新算法去核）
  const algo = freightAlgo(data.freight_algo)
  const calc = quoteMoneyCalc(data, items, algo)
  const re = calc.shown
  if (Math.abs(calc.total_shown - total) > sumTol) {
    problems.push(`按明细重新计算总额应为 ${fmt(calc.total_shown, cur)}，单据上是 ${fmt(total, cur)}`)
  }
  items.forEach((it, i) => {
    const { unit, amount } = docLine(data, it)
    // 加进单价：算法 1 的尾差行本来就对不上，不查；算法 2 起每行都必须对得上（实在凑不平留了尾差的那行，放宽到尾差那么多）
    const tail = Math.abs(it.freight_tail != null ? amountShown(Number(it.freight_tail), f, cur) : (re.lines[i]?.tail ?? 0))
    const slack = mode !== 'in_price' ? 0 : algo >= FREIGHT_ALGO_NUDGE ? tail : Infinity
    if (Math.abs(unit * Number(it.qty) - amount) > tol + slack) {
      problems.push(`第 ${i + 1} 行 单价 × 数量 ≠ 金额`)
    }
  })
  if (data.status === 'to_review') problems.push('报价单有追加物料还在待审批')
  return problems
}

export function checkInvoiceDoc(data: any): string[] {
  const problems = checkQuoteDoc(data).filter((p) => !p.includes('待审批'))
  if (!data) return problems
  const cur = data.currency
  const tol = tolOf(cur)
  const total = Number(data.total || 0)
  if (!data.invoice_no) {
    problems.push(data.invoice_void_at ? '这张发票已作废，请重新开具' : '还没有开发票')
    return problems
  }
  const amt = data.invoice_amount == null || data.invoice_amount === '' ? total : Number(data.invoice_amount)
  if (amt > total + tol) problems.push(`开票金额 ${fmt(amt, cur)} 超过报价总额 ${fmt(total, cur)}`)
  if (amt < total - tol && !Number(data.invoice_partial)) {
    problems.push(`开票金额 ${fmt(amt, cur)} 小于报价总额 ${fmt(total, cur)}，但没有确认过是部分开票，请重新开具`)
  }
  return problems
}
