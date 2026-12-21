// 单据出门前金额自检的测试：cd frontend && npm test
// 用 INV20261110001 事故的真实数据：明细合计 9,490,000，开票金额却沿用了旧的 4,300,000
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { checkInvoiceDoc, checkQuoteDoc } from '../src/utils/docCheck.ts'

const items = [
  { qty: 1, sell_price: 4700000, price_with_freight: 4700000, line_total: 4700000 },
  { qty: 2, sell_price: 330000, price_with_freight: 330000, line_total: 660000 },
  { qty: 6, sell_price: 180000, price_with_freight: 180000, line_total: 1080000 },
  { qty: 50, sell_price: 61000, price_with_freight: 61000, line_total: 3050000 },
]
const base = { currency: 'IDR', total: 9490000, freight_mode: 'collect', freight_amount: 0, status: 'draft', items, invoice_no: 'INV1' }

test('事故发票：开票金额沿用旧的 4,300,000 且没确认部分开票 → 拦截', () => {
  const p = checkInvoiceDoc({ ...base, invoice_amount: 4300000, invoice_partial: 0 })
  assert.ok(p.some((x) => x.includes('没有确认过是部分开票')), p.join(' | '))
})

test('正确的全额发票 → 通过', () => {
  assert.deepEqual(checkInvoiceDoc({ ...base, invoice_amount: 9490000, invoice_partial: 0 }), [])
})

test('确认过的定金发票（50%）→ 通过', () => {
  assert.deepEqual(checkInvoiceDoc({ ...base, invoice_amount: 4745000, invoice_partial: 1 }), [])
})

test('开票金额超过总额 → 拦截', () => {
  assert.ok(checkInvoiceDoc({ ...base, invoice_amount: 9990000 }).length > 0)
})

test('已作废的发票 → 拦截', () => {
  assert.ok(checkInvoiceDoc({ ...base, invoice_no: '', invoice_void_at: '2026-11-10' }).length > 0)
})

test('报价总额和明细对不上 → 拦截', () => {
  assert.ok(checkQuoteDoc({ ...base, total: 4300000 }).length > 0)
})

test('加进单价：含运费小计合计 = 总额 → 通过', () => {
  const q = {
    currency: 'IDR', total: 11000000, freight_mode: 'in_price', freight_amount: 1000000, status: 'sent',
    items: [
      { qty: 100, sell_price: 50000, price_with_freight: 55000, line_total: 5500000 },
      { qty: 10, sell_price: 500000, price_with_freight: 550000, line_total: 5500000 },
    ],
  }
  assert.deepEqual(checkQuoteDoc(q), [])
})

test('加进单价：某行小计被改坏 → 拦截', () => {
  const q = {
    currency: 'IDR', total: 11000000, freight_mode: 'in_price', freight_amount: 1000000, status: 'sent',
    items: [
      { qty: 100, sell_price: 50000, price_with_freight: 55000, line_total: 5000000 },
      { qty: 10, sell_price: 500000, price_with_freight: 550000, line_total: 5500000 },
    ],
  }
  assert.ok(checkQuoteDoc(q).length > 0)
})

// ---------- 运费分摊算法版本（20261216）：老单子按算法 1 核，新单子按算法 2 核 ----------

const freightItems = (rows: number[][]) => rows.map(([qty, sell_price, price_with_freight, line_total, freight_tail]) => ({ qty, sell_price, price_with_freight, line_total, freight_tail }))

test('老单子（没有 freight_algo）：尾差那行 单价 × 数量 ≠ 金额，照旧放行', () => {
  // 3 × 33,333 + 运费 10,000：含运费单价 36,666，小计 109,999（含尾差 1）
  const q = { currency: 'IDR', total: 109999, freight_mode: 'in_price', freight_amount: 10000, status: 'sent', items: freightItems([[3, 33333, 36666, 109999, 1]]) }
  assert.deepEqual(checkQuoteDoc(q), [])
  // 尾差很大的老单子也不拦（旧算法本来就这样）
  const big = {
    currency: 'IDR', total: 10470000, freight_mode: 'in_price', freight_amount: 1300000, status: 'sent',
    items: freightItems([[200, 25000, 28544, 5708743, -57], [1, 1100000, 1255943, 1255943, 0], [1, 590000, 673642, 673642, 0], [25, 24000, 27402, 685050, 0],
      [2, 40000, 45671, 91342, 0], [500, 2700, 3083, 1541500, 0], [30, 5800, 6622, 198660, 0], [60, 4600, 5252, 315120, 0]]),
  }
  assert.deepEqual(checkQuoteDoc(big), [])
})

test('新单子（算法 2）：每行都对得上 → 通过', () => {
  const q = {
    currency: 'IDR', total: 10470000, freight_mode: 'in_price', freight_amount: 1300000, status: 'sent', freight_algo: 2,
    items: freightItems([[200, 25000, 28544, 5708800, 0], [1, 1100000, 1255944, 1255944, 0], [1, 590000, 673642, 673642, 0], [25, 24000, 27402, 685050, 0],
      [2, 40000, 45672, 91344, 0], [500, 2700, 3083, 1541500, 0], [30, 5800, 6622, 198660, 0], [60, 4600, 5251, 315060, 0]]),
  }
  assert.deepEqual(checkQuoteDoc(q), [])
})

test('新单子（算法 2）：某行 单价 × 数量 ≠ 金额 → 拦截', () => {
  // 第一行小计被改成旧算法的 5,708,743（少 57），最后一行多 57，合计还是对的——合计查不出来，逐行才查得出来
  const q = {
    currency: 'IDR', total: 10470000, freight_mode: 'in_price', freight_amount: 1300000, status: 'sent', freight_algo: 2,
    items: freightItems([[200, 25000, 28544, 5708743, 0], [1, 1100000, 1255944, 1255944, 0], [1, 590000, 673642, 673642, 0], [25, 24000, 27402, 685050, 0],
      [2, 40000, 45672, 91344, 0], [500, 2700, 3083, 1541500, 0], [30, 5800, 6622, 198660, 0], [60, 4600, 5251, 315117, 0]]),
  }
  const p = checkQuoteDoc(q)
  assert.ok(p.some((x) => x.includes('第 1 行 单价 × 数量 ≠ 金额')), p.join(' | '))
})

test('新单子（算法 2）：实在凑不平、留了尾差的那行 → 通过', () => {
  // 只有一行 3 个，运费 10,000 除不尽，后端留尾差 1 并记在 freight_tail 上
  const q = { currency: 'IDR', total: 109999, freight_mode: 'in_price', freight_amount: 10000, status: 'sent', freight_algo: 2, items: freightItems([[3, 33333, 36666, 109999, 1]]) }
  assert.deepEqual(checkQuoteDoc(q), [])
})


test('算法 3（20261221 起）：单价凑整百、总价比货品 + 运费多一点 → 通过；拿算法 2 去核就对不上', async () => {
  const { freightAllocate, FREIGHT_ALGO_ROUND } = await import('../src/utils/freight.ts')
  const rows = [[10, 693000], [20, 83600], [200, 11400], [250, 52000], [4, 40000], [20, 150000], [89, 350000]]
  const r = freightAllocate(rows.map(([qty, price]) => ({ qty, price })), 3700000, 'IDR', FREIGHT_ALGO_ROUND)
  const q: any = {
    currency: 'IDR', total: r.total, freight_mode: 'in_price', freight_amount: 3700000, status: 'sent', freight_algo: 3,
    items: rows.map(([qty, price], i) => ({ qty, sell_price: price, price_with_freight: r.lines[i].price_with_freight, line_total: r.lines[i].subtotal, freight_tail: 0 })),
  }
  assert.deepEqual(checkQuoteDoc(q), [])
  // 单子存的是算法 3，要是被当成算法 2 去核（比如 freightAlgo 不认识 3），总价就会差 6,800
  const p = checkQuoteDoc({ ...q, freight_algo: 2 })
  assert.ok(p.some((x) => x.includes('按明细重新计算总额')), p.join(' | '))
  // 某行金额被改了（差 100，超过 1 盾的容差）→ 拦截
  const bad = { ...q, items: q.items.map((it: any, i: number) => (i === 0 ? { ...it, line_total: it.line_total + 100 } : it)) }
  assert.ok(checkQuoteDoc(bad).length > 0)
})
