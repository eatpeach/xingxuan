// 成本与毛利核算测试：cd frontend && npm test
// 和 backend/tests/costing_test.php 的「一、算得对」「二、没填成本 / 报价为 0」是同一批用例
import { test } from 'node:test'
import assert from 'node:assert/strict'
import {
  costingHasCost,
  costingLine,
  costingQuoteType,
  costingSummary,
  costingTaxDivisor,
  fmtCostingMoney,
  fmtCostingPct,
  summaryText,
} from '../src/utils/costing.ts'

const near = (a: number | null, b: number, msg: string) =>
  assert.ok(a !== null && Math.abs(a - b) < 0.0001, `${msg}：期望 ${b}，实际 ${a}`)
const L = (qty: number, cost: number | string | null, sell: number, extra: object = {}) => ({ qty, cost_price: cost, sell_price: sell, ...extra })

test('验收 1：数量 100、成本 10,000、报价 11,000', () => {
  const a = costingLine(L(100, 10000, 11000))
  near(a.quote_amount, 1100000, '报价金额')
  near(a.cost_amount, 1000000, '成本金额')
  near(a.profit, 100000, '毛利额')
  assert.equal(fmtCostingPct(a.margin_pct), '9.09%')
})

test('验收 2：再加一行，整单毛利率 6.98%（不是各行平均的 6.93%）', () => {
  const a = costingLine(L(100, 10000, 11000))
  const b = costingLine(L(50, 20000, 21000))
  near(b.profit, 50000, '第二行毛利额')
  assert.equal(fmtCostingPct(b.margin_pct), '4.76%')
  const s = costingSummary([a, b])
  near(s.quote_total, 2150000, '报价合计')
  near(s.cost_total, 2000000, '成本合计')
  near(s.profit_total, 150000, '毛利额合计')
  assert.equal(fmtCostingPct(s.margin_pct), '6.98%')
  assert.equal((((a.margin_pct || 0) + (b.margin_pct || 0)) / 2).toFixed(2), '6.93')
})

test('验收 3：数量 1、成本 9,000、报价 10,000 → 毛利 1,000，毛利率 10.00%', () => {
  const c = costingLine(L(1, 9000, 10000))
  near(c.profit, 1000, '毛利额')
  assert.equal(fmtCostingPct(c.margin_pct), '10.00%')
})

test('低于成本：毛利是负数', () => {
  const n = costingLine(L(10, 12000, 11000))
  near(n.profit, -10000, '毛利额')
  assert.equal(fmtCostingPct(n.margin_pct), '-9.09%')
  assert.equal(fmtCostingMoney(n.profit), '-10,000')
})

test('内部保持原始精度，只在显示时取整', () => {
  const p = costingLine(L(3, 3333.3333, 5000.5))
  near(p.cost_amount, 9999.9999, '成本金额（没被取整）')
  assert.equal(fmtCostingMoney(p.cost_amount, 'IDR'), '10,000')
  assert.equal(fmtCostingMoney(1234.5, 'CNY'), '1,234.50')
  assert.equal(fmtCostingMoney(-0.3, 'IDR'), '0')
  assert.equal(fmtCostingPct(6.975), '6.98%') // 和后端 number_format 一致，不是 toFixed 的 6.97
  assert.equal(fmtCostingPct(-0.001), '0.00%')
})

test('成本为空：算作没填，不当 0 去算，显示「未填成本」', () => {
  for (const v of [null, '', 0, undefined as any, 'abc']) {
    const e = costingLine(L(5, v, 1000))
    assert.equal(e.has_cost, false)
    assert.equal(e.cost_amount, null)
    assert.equal(e.profit, null)
    assert.equal(e.margin_pct, null)
    assert.equal(fmtCostingMoney(e.cost_amount), '未填成本')
    assert.equal(fmtCostingPct(e.margin_pct, e.has_cost), '未填成本')
  }
  const s = costingSummary([costingLine(L(100, 10000, 11000)), costingLine(L(5, null, 1000))])
  assert.equal(s.complete, false)
  assert.equal(s.missing_cost_lines, 1)
  assert.equal(s.cost_total, null)
  assert.equal(s.profit_total, null)
  assert.equal(s.margin_pct, null)
  near(s.quote_total, 1105000, '报价合计照常有数')
})

test('报价金额为 0：毛利率显示「-」，不除以 0', () => {
  const z = costingLine(L(5, 1000, 0))
  assert.equal(z.margin_pct, null)
  assert.equal(fmtCostingPct(z.margin_pct, z.has_cost), '-')
  near(z.profit, -5000, '毛利额照算')
  const z0 = costingLine(L(0, 1000, 1000))
  assert.equal(z0.margin_pct, null)
  assert.equal(costingSummary([z, z0]).margin_pct, null)
  assert.equal(costingSummary([]).complete, false)
  const all = JSON.stringify([z, z0, costingSummary([z]), costingSummary([]), costingLine({})])
  assert.ok(!/nan|infinity/i.test(all), all)
  // 乱七八糟的输入也不出 NaN
  const junk = costingLine({ qty: 'x' as any, sell_price: undefined, cost_price: Infinity as any })
  assert.ok(Number.isFinite(junk.quote_amount) && junk.has_cost === false)
  assert.equal(fmtCostingMoney(NaN), '未填成本')
  assert.equal(fmtCostingPct(Infinity), '-')
})

test('系统自动填的「成本价 = 售价」不算真成本（历史导入 / 快速开票 / 散客报价）', () => {
  for (const t of ['imported', 'imported_batch', 'casual', 'direct']) {
    assert.equal(costingHasCost(L(1, 5000, 5000), t), false, t)
  }
  assert.equal(costingHasCost(L(1, 4200, 5000), 'imported'), true)
  assert.equal(costingHasCost(L(1, 5000, 5000, { source_supplier_quote_item_id: 9 }), 'imported'), true)
  assert.equal(costingHasCost(L(1, 5000, 5000), 'none'), true) // 对比表不加价：真的零毛利
  near(costingLine(L(1, 5000, 5000), 'none').profit, 0, '零毛利')
  assert.equal(costingQuoteType('{"type":"casual"}'), 'casual')
  assert.equal(costingQuoteType({ type: 'flat_pct' }), 'flat_pct')
  assert.equal(costingQuoteType(null), '')
  assert.equal(costingQuoteType('不是 JSON'), '')
})

test('存量「价内含税」的单先换算成不含税', () => {
  const t = costingLine(L(1, 9000, 11100), '', costingTaxDivisor(1, 0.11))
  near(t.unit_price, 10000, '不含税单价')
  near(t.profit, 1000, '毛利额')
  assert.equal(fmtCostingPct(t.margin_pct), '10.00%')
  assert.equal(costingTaxDivisor(0, 0.11), 1)
  assert.equal(costingTaxDivisor(1, 0), 1)
})

test('订单列表上的显示文字', () => {
  const full = costingSummary([costingLine(L(100, 10000, 11000)), costingLine(L(50, 20000, 21000))])
  assert.deepEqual(summaryText(full), { profit: '150,000', pct: '6.98%', negative: false, missing: 0 })
  const loss = costingSummary([costingLine(L(10, 12000, 11000))])
  assert.equal(summaryText(loss).negative, true)
  const part = costingSummary([costingLine(L(1, 9000, 10000)), costingLine(L(1, null, 10000))])
  assert.equal(summaryText(part).profit, '1 行未填成本')
  const none = costingSummary([costingLine(L(1, null, 10000))])
  assert.equal(summaryText(none).profit, '未填成本')
  assert.equal(summaryText(null).profit, '-')
})
