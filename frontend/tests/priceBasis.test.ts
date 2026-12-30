// 按含税价报的单：换算、合计、单据自检、定金。cd frontend && npm test
// 后端同一套在 backend/tests/price_basis_test.php。数字是编的（结构照着真实出过错的单子：4 行板材 + 几车运费）
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { amountShown, grossOf, grossSnap, inclOn, looksDividedByTax, moneyOf, priceFactor, priceShown, quoteMoneyCalc, totalStored } from '../src/utils/priceBasis.ts'
import { checkInvoiceDoc, checkQuoteDoc, docLine, docTotals } from '../src/utils/docCheck.ts'
import { depositByDue, depositByNet, depositByPct } from '../src/utils/deposit.ts'

const F = 1.11
const ROWS: [number, number][] = [[2800, 38000], [1500, 52500], [400, 66000], [400, 78000]]
const GOODS = 242750000
const FREIGHT = 18400000

/** 后端存好的样子：全部不含税、不取整 */
function saved(rows: [number, number][], mode: string, freight: number, extra: any = {}) {
  const m = moneyOf(rows.map(([qty, price]) => ({ qty, price })), mode, freight, F, 'IDR')
  return {
    currency: 'IDR', status: 'sent', tax_rate: 0.11, tax_included: 0, price_incl_tax: 1, freight_algo: 4, freight_mode: mode,
    freight_amount: freight / F, total: m.total,
    items: rows.map(([qty, price], i) => ({
      qty, sell_price: price / F, price_with_freight: m.shown.lines[i].price_with_freight / F, line_total: m.shown.lines[i].subtotal / F, freight_tail: m.shown.lines[i].tail / F,
    })),
    ...extra,
  }
}

test('只有加 PPN 的单才谈得上含税价', () => {
  assert.equal(inclOn({ price_incl_tax: 1, tax_rate: 0.11, tax_included: 0 }), true)
  assert.equal(inclOn({ price_incl_tax: 1, tax_rate: 0 }), false)
  assert.equal(inclOn({ price_incl_tax: 0, tax_rate: 0.11 }), false)
  assert.equal(priceFactor({ price_incl_tax: 0, tax_rate: 0.11 }), 1)
})

test('任意含税单价：÷ 1.11 存进去、× 1.11 取出来，一定还是原来那个数', () => {
  for (const p of [1, 7, 95, 101, 333.33, 1234.5, 38000, 52500, 66000, 78000, 999999, 12345678.9]) assert.equal(priceShown(p / F, F), p)
  for (let i = 1; i < 60000; i += 7) assert.equal(priceShown(i / F, F), i)
})

test('任意含税总额：存 2 位小数的不含税总额，乘回去一盾不差', () => {
  for (let i = 0; i < 20000; i++) {
    const g = 1000 + i * 48611
    assert.equal(grossOf(totalStored(g, F, 'IDR'), 0.11, 0, 'IDR'), g)
  }
  for (let i = 1; i < 20000; i += 3) {
    const g = i / 100
    assert.equal(grossOf(totalStored(g, F, 'CNY'), 0.11, 0, 'CNY'), g)
  }
})

test('客户怎么算，系统就是多少：242,750,000 + 18,400,000 = 261,150,000', () => {
  for (const mode of ['separate', 'in_price']) {
    const q = saved(ROWS, mode, FREIGHT)
    const t = docTotals(q)
    assert.equal(t.grand, GOODS + FREIGHT, mode)
    assert.equal(t.basis, 'incl')
    assert.equal(t.net + t.tax, t.grand, '不含税 + 税 = 含税')
    assert.equal(t.net, 235270270)
    assert.deepEqual(checkQuoteDoc(q), [], mode)
    const printed = q.items.reduce((s: number, it: any) => s + docLine(q, it).amount, 0) + t.freight
    assert.equal(printed, t.grand, `${mode}：单据上各行加起来就是合计`)
  }
})

test('单独列一行：单价就是报的那个价；加进单价：单价是整百', () => {
  const a = saved(ROWS, 'separate', FREIGHT)
  assert.deepEqual(a.items.map((it: any) => docLine(a, it).unit), [38000, 52500, 66000, 78000])
  assert.deepEqual(a.items.map((it: any) => docLine(a, it).amount), [106400000, 78750000, 26400000, 31200000])
  assert.equal(docTotals(a).freight, FREIGHT)
  const b = saved(ROWS, 'in_price', FREIGHT)
  assert.deepEqual(b.items.map((it: any) => docLine(b, it).unit), [40900, 56500, 70900, 83800])
  assert.equal(docTotals(b).freight, 0)
})

test('没有运费的含税单：2,600 × 39,000 = 101,400,000，不再是 101,400,014', () => {
  const q = saved([[2600, 39000]], 'collect', 0)
  assert.equal(docTotals(q).grand, 101400000)
  assert.deepEqual(checkQuoteDoc(q), [])
  // 以前的填法：35,135.14 × 2,600 × 1.11
  assert.equal(grossOf(35135.14 * 2600, 0.11, 0, 'IDR'), 101400014)
})

test('含税单的自检一盾都不放过；不含税单照旧 1 盾容差', () => {
  const q = saved(ROWS, 'separate', FREIGHT)
  assert.ok(checkQuoteDoc({ ...q, total: q.total + 1 }).length > 0)
  assert.ok(checkQuoteDoc({ ...q, freight_amount: (FREIGHT + 1) / F }).length > 0)
  const bad = { ...q, items: q.items.map((it: any, i: number) => (i === 0 ? { ...it, sell_price: 38001 / F } : it)) }
  assert.ok(checkQuoteDoc(bad).length > 0)
})

test('发票：全额、30% 定金、按整数金额收，客户付的数都是整的，加起来不差', () => {
  const q = saved(ROWS, 'separate', FREIGHT, { invoice_no: 'INV1' })
  assert.deepEqual(checkInvoiceDoc({ ...q, invoice_amount: q.total }), [])
  const p = depositByPct(q.total, 30, 0.11, false, 'IDR')
  assert.equal(p.grossTotal, 261150000)
  assert.equal(p.due, 78345000)
  assert.equal(p.remaining, 261150000 - 78345000)
  assert.equal(depositByNet(q.total, p.net, 0.11, false, 'IDR').due, 78345000)
  for (const due of [1, 999, 100000000, 123456789, 261149999]) {
    const c = depositByDue(q.total, due, 0.11, false, 'IDR')
    assert.equal(c.due, due)
    assert.equal(depositByNet(q.total, c.net, 0.11, false, 'IDR').due, due, '存库后再读出来还是这个数')
  }
  assert.deepEqual(checkInvoiceDoc({ ...q, invoice_amount: p.net, invoice_partial: 1 }), [])
})

test('不含税的老单子、不涉税的单子：打印合计和以前一样', () => {
  const t = docTotals({ currency: 'IDR', total: 235310000, tax_rate: 0.11, tax_included: 0 })
  assert.deepEqual([t.basis, t.net, Math.round(t.tax), Math.round(t.grand)], ['excl', 235310000, 25884100, 261194100])
  assert.deepEqual(docTotals({ currency: 'IDR', total: 1000, tax_rate: 0 }), { basis: 'none', rate: 0, freight: 0, net: 1000, tax: 0, grand: 1000 })
  const old = docTotals({ currency: 'IDR', total: 1110, tax_rate: 0.11, tax_included: 1 })
  assert.deepEqual([old.basis, Math.round(old.net), old.grand], ['incl', 1000, 1110])
})

test('不含税单也能把运费单独列一行', () => {
  const q: any = { currency: 'IDR', status: 'sent', tax_rate: 0.11, tax_included: 0, price_incl_tax: 0, freight_algo: 4, freight_mode: 'separate', freight_amount: 500000, total: 1500000,
    items: [{ qty: 10, sell_price: 100000, price_with_freight: 100000, line_total: 1000000 }] }
  assert.deepEqual(checkQuoteDoc(q), [])
  assert.equal(quoteMoneyCalc(q, q.items).total, 1500000)
  assert.equal(docTotals(q).freight, 500000)
  assert.ok(checkQuoteDoc({ ...q, total: 1000000 }).length > 0)
})

test('以前 ÷ 1.11 填的价，换回来就是当初报的整数', () => {
  assert.deepEqual([34234.23, 47297.3, 59459.46, 70270.27, 32882.88, 34234, 16576576].map((n) => grossSnap(n, F)), [38000, 52500, 66000, 78000, 36500, 38000, 18400000])
  // 本来就是不含税的整数价：照实换算，不去凑
  assert.deepEqual([36000, 900, 1000000].map((n) => grossSnap(n, F)), [39960, 999, 1110000])
  // 便宜小件不乱凑
  assert.equal(grossSnap(85, F), 94.35)
  assert.equal(looksDividedByTax([34234.23, 47297.3, 59459.46, 70270.27], 0.11), true)
  assert.equal(looksDividedByTax([36000, 45000], 0.11), false)
  assert.equal(looksDividedByTax([1234.5, 45000], 0.11), false)
  assert.equal(looksDividedByTax([34234.23], 0), false)
})

test('人民币含税单：到分', () => {
  const m = moneyOf([{ qty: 7, price: 33.33 }, { qty: 3, price: 12.5 }], 'separate', 20.05, F, 'CNY')
  assert.equal(m.total_shown, 290.86)
  assert.equal(grossOf(m.total, 0.11, 0, 'CNY'), 290.86)
  assert.equal(amountShown(20.05 / F, F, 'CNY'), 20.05)
})
