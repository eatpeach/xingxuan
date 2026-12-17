/**
 * 成本与毛利核算（和后端 backend/includes/costing.php 是同一套算法，改一边必须改另一边）
 * 只按「毛利」算，没有「加价率」这一项。
 *
 *   报价金额 = 数量 × 报价单价（分摊运费之前的货物单价 sell_price；毛利只算货物，运费不算利润）
 *   成本金额 = 数量 × 供应商成本单价
 *   毛利额   = 报价金额 − 成本金额
 *   毛利率   = 毛利额 ÷ 报价金额（以卖价为分母）
 *   整单毛利率 = 毛利额合计 ÷ 报价合计（不是各行毛利率求平均）
 *
 * 成本没填就是没填，不当 0 去算：成本金额 / 毛利额 / 毛利率都是 null，页面显示「未填成本」；
 * 有一行没填，整单的成本合计 / 毛利就不出数。报价金额为 0 时毛利率是 null，页面显示「-」。
 * 这里的数都保留原始精度，取整只在显示时做（印尼盾不带小数，百分比 2 位）。
 * 后端是权威结果，这里只为编辑时实时预览。
 */

import { phpRound } from './freight.ts'

/** 建单时系统自动把成本价写成售价的入口（历史导入 / 快速开票 / 散客报价），那不是真成本 */
export const COSTING_PLACEHOLDER_TYPES = ['imported', 'imported_batch', 'casual', 'direct']

export interface CostingItem {
  qty?: number | string | null
  sell_price?: number | string | null
  cost_price?: number | string | null
  source_supplier_quote_item_id?: number | string | null
}

export interface CostingLine {
  qty: number
  unit_price: number
  quote_amount: number
  has_cost: boolean
  cost_price: number | null
  cost_amount: number | null
  profit: number | null
  /** 百分数：9.0909… 表示 9.09% */
  margin_pct: number | null
}

export interface CostingSummary {
  lines: number
  missing_cost_lines: number
  complete: boolean
  quote_total: number
  cost_total: number | null
  profit_total: number | null
  margin_pct: number | null
}

const num = (v: unknown) => {
  const n = Number(v)
  return Number.isFinite(n) ? n : 0
}

export function costingQuoteType(markupStrategy: unknown): string {
  let m: any = markupStrategy
  if (typeof m === 'string' && m !== '') {
    try {
      m = JSON.parse(m)
    } catch {
      return ''
    }
  }
  return m && typeof m === 'object' ? String(m.type ?? '') : ''
}

export function costingTaxDivisor(taxIncluded: unknown, taxRate: unknown): number {
  const rate = num(taxRate)
  return Number(taxIncluded) === 1 && rate > 0 ? 1 + rate : 1
}

export function costingHasCost(item: CostingItem, quoteType = ''): boolean {
  const raw = item.cost_price
  if (raw === null || raw === undefined || raw === '') return false
  const cost = Number(raw)
  if (!Number.isFinite(cost) || cost <= 0) return false
  if (
    COSTING_PLACEHOLDER_TYPES.includes(quoteType) &&
    !Number(item.source_supplier_quote_item_id) &&
    Math.abs(cost - num(item.sell_price)) < 0.005
  ) {
    return false
  }
  return true
}

export function costingLine(item: CostingItem, quoteType = '', taxDivisor = 1): CostingLine {
  const qty = num(item.qty)
  const unit = num(item.sell_price) / (taxDivisor > 0 ? taxDivisor : 1)
  const quote = qty * unit
  const has = costingHasCost(item, quoteType)
  const cost = has ? Number(item.cost_price) : null
  const costAmt = cost === null ? null : qty * cost
  const profit = costAmt === null ? null : quote - costAmt
  return {
    qty,
    unit_price: unit,
    quote_amount: quote,
    has_cost: has,
    cost_price: cost,
    cost_amount: costAmt,
    profit,
    margin_pct: profit !== null && Math.abs(quote) > 1e-9 ? (profit / quote) * 100 : null,
  }
}

export function costingSummary(lines: CostingLine[]): CostingSummary {
  let quote = 0
  let cost = 0
  let missing = 0
  for (const l of lines) {
    quote += l.quote_amount
    if (l.has_cost) cost += l.cost_amount || 0
    else missing++
  }
  const complete = lines.length > 0 && missing === 0
  const profit = complete ? quote - cost : null
  return {
    lines: lines.length,
    missing_cost_lines: missing,
    complete,
    quote_total: quote,
    cost_total: complete ? cost : null,
    profit_total: profit,
    margin_pct: profit !== null && Math.abs(quote) > 1e-9 ? (profit / quote) * 100 : null,
  }
}

const NO_COST = '未填成本'

/** 显示用：金额取整（印尼盾不带小数，人民币 2 位）。null → 「未填成本」 */
export function fmtCostingMoney(v: number | null | undefined, currency = 'IDR', empty = NO_COST): string {
  if (v === null || v === undefined || !Number.isFinite(v)) return empty
  const cny = String(currency).toUpperCase() === 'CNY'
  const abs = Math.abs(v)
  // 取整和后端 number_format() 一致（用 phpRound，不用 toFixed / Math.round：x.xx5 这种数两边会差一位）
  const s = cny
    ? phpRound(abs, 2).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    : phpRound(abs, 0).toLocaleString('en-US')
  // 四舍五入后是 0 就不带负号（-0.3 盾显示成 0，不显示 -0）
  return (v < 0 && Number(s.replace(/,/g, '')) !== 0 ? '-' : '') + s
}

/** 显示用：毛利率 2 位小数。没填成本 → 「未填成本」；报价金额为 0 → 「-」 */
export function fmtCostingPct(pct: number | null | undefined, hasCost = true): string {
  if (!hasCost) return NO_COST
  if (pct === null || pct === undefined || !Number.isFinite(pct)) return '-'
  return phpRound(pct, 2).toFixed(2) + '%'
}

/** 订单 / 报价单的整单毛利（后端 costingSummary 的结果）拿来显示 */
export function summaryText(s: CostingSummary | null | undefined, currency = 'IDR') {
  if (!s || !s.lines) return { profit: '-', pct: '-', negative: false, missing: 0 }
  if (!s.complete) {
    const t = s.missing_cost_lines >= s.lines ? NO_COST : `${s.missing_cost_lines} 行未填成本`
    return { profit: t, pct: t, negative: false, missing: s.missing_cost_lines }
  }
  return {
    profit: fmtCostingMoney(s.profit_total, currency),
    pct: fmtCostingPct(s.margin_pct, true),
    negative: (s.profit_total || 0) < 0,
    missing: 0,
  }
}
