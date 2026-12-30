import { FREIGHT_ALGO_CURRENT, freightAllocate, phpRound } from './freight.ts'
import type { FreightResult } from './freight.ts'

/**
 * 按含税价报的单（20261230）—— 和后端 backend/includes/price_basis.php 是同一套，改一边必须改另一边
 *
 * 起因：跟单给客户报的是含税价（39,000 / 张），系统只认不含税价，他得先自己 ÷ 1.11 填 35,135.14，
 * 系统再 × 1.11 加回来，合计差几盾到几十盾；客户拿计算器按「单价 × 数量 + 运费」算，对不上就不认。
 *
 * 报价单 / 商机上的 price_incl_tax = 1：页面上填的、单据上印的单价 / 成本 / 运费都是含税数，合计 = 各行相加，不再另外加税。
 * 🔴 接口来回传的、库里存的永远是【不含税】的数（÷ 1.11 不取整），页面显示前用 priceShown / amountShown 换成含税；
 *    往接口里提交价格时，填的是含税数就必须带 price_incl_tax: 1，由后端换算。
 */

const isCny = (cur?: string) => String(cur || '').toUpperCase() === 'CNY'

/** 这张单（报价单 / 商机）是不是按含税价报的。不涉税的单谈不上含税价 */
export const inclOn = (q: any): boolean =>
  Number(q?.price_incl_tax || 0) === 1 && Number(q?.tax_rate || 0) > 0 && Number(q?.tax_included || 0) !== 1

/** 不含税 × 这个数 = 单据上的数。含税单 1.11，其余 1 */
export const priceFactor = (q: any): number => (inclOn(q) ? 1 + Number(q.tax_rate) : 1)

/** 单价：接口给的不含税数 → 给人看、给人填的数 */
export const priceShown = (net: number, f: number): number => (f > 1 ? phpRound(net * f, 2) : net)

/** 金额（每行金额、运费、合计）：接口给的不含税数 → 单据上的数 */
export const amountShown = (net: number, f: number, cur?: string): number => (f > 1 ? phpRound(net * f, isCny(cur) ? 2 : 0) : net)

/** 整单总额：单据上的数 → 不含税总额（和后端入库的一样） */
export const totalStored = (shown: number, f: number, cur?: string): number => (f > 1 ? phpRound(shown / f, isCny(cur) ? 4 : 2) : shown)

/** 客户一共要付多少（含税）。和后端 _orderGrossOf 一样 */
export function grossOf(net: number, taxRate: unknown, taxIncluded: unknown, cur?: string): number {
  const rate = Number(taxRate || 0) > 0 && !Number(taxIncluded || 0) ? Number(taxRate) : 0
  return phpRound(Number(net || 0) * (1 + rate), isCny(cur) ? 2 : 0)
}

/** 小数位数（最多数到 3 位就够判断了） */
function decimals(n: number): number {
  for (let d = 0; d < 3; d++) if (Math.abs(n * 10 ** d - Math.round(n * 10 ** d)) < 1e-6) return d
  return 3
}

/**
 * 不含税 → 含税，顺便还原成当初报的那个整数。
 * 以前是拿含税价 ÷ 1.11 取整填的（35,135.14、或者砍成 35,135），乘回来是 39,000.0054、38,999.85，
 * 在取整误差的范围里找最整的那个数，就是当初的 39,000。本来就很整的不含税价（36,000）照实换算（39,960）。
 */
export function grossSnap(net: number, f: number): number {
  const x = net * f
  const exact = phpRound(x, 2)
  if (!(net > 0) || f <= 1) return exact
  const dec = decimals(net)
  if (dec > 2 || (dec === 0 && net % 10 === 0)) return exact
  const tol = Math.min((dec === 0 ? 1 : dec === 1 ? 0.1 : 0.01) * f, Math.max(0.0112, x * 3e-4)) + 1e-9
  for (const grid of [100000, 50000, 10000, 5000, 1000, 500, 100, 50, 10, 5, 1, 0.5, 0.1]) {
    const m = Math.round(x / grid) * grid
    if (m > 0 && Math.abs(m - x) <= tol) return phpRound(m, 2)
  }
  return exact
}

/**
 * 这些不含税单价像不像是「含税价 ÷ 1.11」填进来的：带小数、乘回去又正好是整十以上的数。
 * 只用来提示「要不要改成直接按含税价」，不会自动改任何数。
 */
export function looksDividedByTax(prices: number[], rate: number): boolean {
  const odd = prices.filter((p) => p > 0 && decimals(p) > 0)
  if (!(rate > 0) || !odd.length) return false
  return odd.every((p) => {
    const g = p * (1 + rate)
    return Math.abs(g - Math.round(g / 10) * 10) <= 0.0112
  })
}

export interface QuoteMoney {
  factor: number
  mode: string
  /** 分摊结果：全是单据上的数（含税单就是含税数） */
  shown: FreightResult
  /** 单独列的那行运费（单据上的数）；没有就是 0 */
  freight_line: number
  /** 单据上「货品 + 运费」合计：含税单 = 客户要付的总额；不含税单 = 加税前的合计 */
  total_shown: number
  /** 入库的不含税总额 */
  total: number
}

/** 一张报价单的钱怎么算（接口给的不含税明细）：和后端 quoteMoneyCalc 一样 */
export function quoteMoneyCalc(q: any, items: any[], algo: number = FREIGHT_ALGO_CURRENT): QuoteMoney {
  const f = priceFactor(q)
  return moneyOf(
    items.map((it) => ({ qty: Number(it.qty) || 0, price: priceShown(Number(it.sell_price) || 0, f) })),
    q?.freight_mode || 'collect',
    amountShown(Number(q?.freight_amount || 0), f, q?.currency),
    f, q?.currency, algo,
  )
}

/** 同上，但传进来的就是单据上的数（编辑页、报价页里正在填的数） */
export function moneyOf(lines: { qty: number; price: number }[], mode: string, freightShown: number, f: number, cur?: string, algo: number = FREIGHT_ALGO_CURRENT): QuoteMoney {
  const freight = mode === 'in_price' || mode === 'separate' ? phpRound(Number(freightShown) || 0, f > 1 && !isCny(cur) ? 0 : 2) : 0
  const res = freightAllocate(lines, mode === 'in_price' ? freight : 0, cur || 'IDR', algo, f > 1)
  const line = mode === 'separate' ? freight : 0
  const shown = line > 0 ? phpRound(res.total + line, 2) : res.total
  return { factor: f, mode, shown: res, freight_line: line, total_shown: shown, total: totalStored(shown, f, cur) }
}
