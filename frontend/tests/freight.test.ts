// 运费分摊单元测试：cd frontend && npm test
// 和 backend/tests/freight_alloc_test.php 用例一致（算法 1 老单子 / 算法 2 / 算法 3 现行 / 读同一个文件对拍）
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { FREIGHT_ALGO_CURRENT, FREIGHT_ALGO_NUDGE, FREIGHT_ALGO_ROUND, FREIGHT_ALGO_TAIL, freightAlgo, freightAllocate, freightRoundStep, phpRound, roundUnit } from '../src/utils/freight.ts'

const near = (a: number, b: number, msg: string) => assert.ok(Math.abs(a - b) < 0.0001, `${msg}：期望 ${b}，实际 ${a}`)
const sumSub = (r: ReturnType<typeof freightAllocate>) => r.lines.reduce((s, l) => s + l.subtotal, 0)
const L = (rows: number[][]) => rows.map(([qty, price]) => ({ qty, price }))
const prices = (r: ReturnType<typeof freightAllocate>) => r.lines.map((l) => l.price_with_freight)
/** 有几行 单价 × 数量 ≠ 小计 */
const broken = (rows: number[][], r: ReturnType<typeof freightAllocate>) =>
  r.lines.filter((l, i) => Math.abs(l.price_with_freight * rows[i][0] - l.subtotal) > 0.0001).length

// ---------- 一、算法 1（老单子，结果不能变） ----------

test('算法 1 · 需求里的例子：A、B 各分 500,000', () => {
  const r = freightAllocate([{ qty: 100, price: 50000 }, { qty: 10, price: 500000 }], 1000000, 'IDR', FREIGHT_ALGO_TAIL)
  near(r.lines[0].alloc, 500000, 'A 分到运费')
  near(r.lines[1].alloc, 500000, 'B 分到运费')
  near(r.lines[0].price_with_freight, 55000, 'A 含运费单价')
  near(r.lines[1].price_with_freight, 550000, 'B 含运费单价')
  near(r.total, 11000000, '总价')
  near(sumSub(r), 11000000, '小计合计')
  assert.equal(r.tail_index, null)
})

test('算法 1 · 只有一行', () => {
  const r = freightAllocate([{ qty: 3, price: 33333 }], 10000, 'IDR', FREIGHT_ALGO_TAIL)
  near(r.lines[0].price_with_freight, 36666, '含运费单价')
  near(r.lines[0].subtotal, 109999, '小计（含尾差）')
  near(r.lines[0].tail, 1, '尾差')
  near(r.total, 109999, '总价')
})

test('算法 1 · 数量是小数', () => {
  const r = freightAllocate([{ qty: 2.5, price: 12000 }, { qty: 7.25, price: 8000 }], 50000, 'IDR', FREIGHT_ALGO_TAIL)
  near(r.lines[0].alloc, 17045.45, 'A 分到运费')
  near(r.lines[0].price_with_freight, 18818, 'A 含运费单价')
  near(r.lines[1].price_with_freight, 12545, 'B 含运费单价')
  near(r.total, 138000, '总价')
  near(sumSub(r), 138000, '小计合计')
  assert.equal(r.tail_index, 1)
})

test('算法 1 · 存在尾差：金额并列给第一行', () => {
  const r = freightAllocate(L([[1, 100], [1, 100], [1, 100]]), 100, 'IDR', FREIGHT_ALGO_TAIL)
  near(r.lines[1].price_with_freight, 133, '含运费单价')
  assert.equal(r.tail_index, 0)
  near(r.lines[0].subtotal, 134, '第一行小计')
  near(sumSub(r), 400, '小计合计')
})

test('算法 1 · 运费为 0', () => {
  const r = freightAllocate([{ qty: 3, price: 1234.5 }, { qty: 2, price: 10 }], 0, 'IDR', FREIGHT_ALGO_TAIL)
  near(r.lines[0].price_with_freight, 1234.5, '含运费单价 = 原单价')
  near(r.lines[0].subtotal, 3703.5, '小计不取整')
  near(r.total, 3723.5, '总价')
  assert.equal(r.tail_index, null)
})

test('算法 1 · 人民币取整到分', () => {
  const r = freightAllocate([{ qty: 3, price: 10 }], 1, 'CNY', FREIGHT_ALGO_TAIL)
  near(r.lines[0].price_with_freight, 10.33, '含运费单价')
  near(r.lines[0].subtotal, 31, '小计')
})

// ---------- 二、算法 2（20261216）：每行 单价 × 数量 = 小计 ----------

test('不传版本号 = 现行算法（20261221 起是 3）', () => {
  assert.equal(FREIGHT_ALGO_CURRENT, 3)
  assert.deepEqual([freightAlgo(null), freightAlgo(2), freightAlgo('3'), freightAlgo(9)], [1, 2, 3, 1])
  const rows = L([[1, 100], [1, 100], [1, 100]])
  assert.deepEqual(freightAllocate(rows, 100), freightAllocate(rows, 100, 'IDR', FREIGHT_ALGO_ROUND))
})

test('多行、取整后差 57：旧算法第一行对不上，新算法每行都对得上', () => {
  const rows = [[200, 25000], [1, 1100000], [1, 590000], [25, 24000], [2, 40000], [500, 2700], [30, 5800], [60, 4600]]
  const old = freightAllocate(L(rows), 1300000, 'IDR', FREIGHT_ALGO_TAIL)
  near(old.lines[0].subtotal, 5708743, '旧算法第一行小计（200 × 28,544 应是 5,708,800）')
  assert.equal(broken(rows, old), 1, 'IDR', FREIGHT_ALGO_NUDGE)
  const r = freightAllocate(L(rows), 1300000, 'IDR', FREIGHT_ALGO_NUDGE)
  assert.equal(broken(rows, r), 0)
  assert.equal(r.tail_index, null)
  near(r.total, 10470000, '总价')
  near(sumSub(r), 10470000, '小计合计')
  near(r.lines.reduce((s, l) => s + l.alloc, 0), 1300000, '各行运费合计')
  assert.deepEqual(prices(r), [28544, 1255944, 673642, 27402, 45672, 3083, 6622, 5251])
  near(r.lines[0].subtotal, 5708800, '第 1 行小计')
  near(r.lines[0].alloc, 708800, '第 1 行运费是整数')
})

test('三行各 1 × 100，运费 100：靠前的那行单价 +1', () => {
  const r = freightAllocate(L([[1, 100], [1, 100], [1, 100]]), 100, 'IDR', FREIGHT_ALGO_NUDGE)
  assert.deepEqual(prices(r), [134, 133, 133])
  assert.equal(r.tail_index, null)
  near(sumSub(r), 400, '小计合计')
})

test('要一行加、一行减才凑得平', () => {
  const rows = [[30, 1000], [50, 2013]]
  const r = freightAllocate(L(rows), 10000, 'IDR', FREIGHT_ALGO_NUDGE)
  assert.deepEqual(prices(r), [1075, 2168])
  assert.equal(broken(rows, r), 0)
  near(sumSub(r), 140650, '小计合计')
})

test('凑不平的：只有一行 3 个，还是留尾差 1', () => {
  const r = freightAllocate(L([[3, 33333]]), 10000, 'IDR', FREIGHT_ALGO_NUDGE)
  near(r.lines[0].price_with_freight, 36666, '含运费单价')
  near(r.lines[0].subtotal, 109999, '小计')
  near(r.lines[0].tail, 1, '尾差')
})

test('小数数量的行不参与微调，由整数数量的行凑平', () => {
  const r = freightAllocate(L([[2.5, 12000], [7.25, 8000], [4, 15000]]), 50000, 'IDR', FREIGHT_ALGO_NUDGE)
  assert.deepEqual(prices(r), [16054, 10703, 20067])
  assert.equal(r.tail_index, null)
  near(sumSub(r), 198000, '小计合计')
})

test('人民币：3 × 10.00 和 1 × 5.00，运费 1.00', () => {
  const rows = [[3, 10], [1, 5]]
  const r = freightAllocate(L(rows), 1, 'CNY', FREIGHT_ALGO_NUDGE)
  assert.deepEqual(prices(r), [10.29, 5.13])
  assert.equal(broken(rows, r), 0, 'IDR', FREIGHT_ALGO_NUDGE)
  near(sumSub(r), 36, '小计合计')
})

test('底线一：一行最多调 1%——大数量行的差额不能压到便宜小件上', () => {
  const r = freightAllocate(L([[20000, 23969], [1, 1700]]), 250000, 'IDR', FREIGHT_ALGO_NUDGE)
  near(r.lines[1].price_with_freight, 1701, '小件单价')
  assert.equal(r.tail_index, 0)
  near(sumSub(r), 479631700, '总价不变')
})

test('底线二：往下调不能低于原单价——换个方向凑', () => {
  const rows = [[3, 1700], [1, 7700], [300, 2550000], [2000, 86583], [1000, 19600], [250, 131000]]
  const r = freightAllocate(L(rows), 1551000, 'IDR', FREIGHT_ALGO_NUDGE)
  assert.equal(r.lines.filter((l, i) => l.price_with_freight < rows[i][1]).length, 0)
  assert.equal(broken(rows, r), 0)
  assert.equal(r.tail_index, null)
  near(sumSub(r), 992079800, '小计合计')
})

test('运费为 0：原样返回', () => {
  const r = freightAllocate(L([[3, 1234.5], [2, 10]]), 0, 'IDR', FREIGHT_ALGO_NUDGE)
  near(r.lines[0].price_with_freight, 1234.5, '含运费单价 = 原单价')
  near(r.total, 3723.5, '总价')
})

// ---------- 三、和后端对拍 ----------

// ---------- 二之二、算法 3（20261221 起，现行）：含运费单价凑整百，不少收运费 ----------
test('跟单 12-21 那张单（运费 3,700,000）：单价都是整百，不少收，只多 6,800', () => {
  const rows = [[10, 693000], [20, 83600], [200, 11400], [250, 52000], [4, 40000], [20, 150000], [89, 350000]]
  const r = freightAllocate(L(rows), 3700000)
  assert.deepEqual(prices(r), [737000, 88900, 12200, 55300, 42500, 159500, 372200])
  assert.equal(broken(rows, r), 0)
  near(r.total, 61898800, '总价')
  near(r.rounding, 6800, '凑整多收')
  near(sumSub(r), r.total, '小计合计 = 总价')
  assert.equal(r.tail_index, null)
})

test('档位：整百，但不超过单价的 1%，也不能让大数量的行一档多收超过运费的 5%', () => {
  assert.deepEqual([freightRoundStep(12126, 1, 1, 1e9), freightRoundStep(9999, 1, 1, 1e9), freightRoundStep(999, 1, 1, 1e9), freightRoundStep(10000, 1, 1, 1e9)], [100, 10, 1, 100])
  assert.equal(freightRoundStep(23981.5, 1, 20000, 250000), 1)
  assert.equal(freightRoundStep(10, 0.01, 3, 1), 0.01)
  const r = freightAllocate(L([[10, 5000], [10, 800]]), 2000)
  assert.deepEqual(prices(r), [5180, 827])
})

test('凑完不能低于原单价；没有运费原样', () => {
  const r = freightAllocate(L([[1, 16140], [1000, 50000]]), 10000)
  assert.ok(r.lines[0].price_with_freight >= 16140)
  const z = freightAllocate(L([[3, 1234.5], [2, 10]]), 0)
  near(z.total, 3723.5, '没运费总价')
  near(z.rounding, 0, '没运费不凑整')
})

test('取整和后端 PHP 的 round() 一致（Math.round 在这些数上会少进一位）', () => {
  assert.equal(phpRound(254.955, 2), 254.96)
  assert.equal(phpRound(33643.425, 2), 33643.43)
  assert.equal(phpRound(25495.499999999996), 25496)
  assert.equal(phpRound(-0.5), -1)
  assert.equal(phpRound(1.005, 2), 1.01)
  assert.equal(phpRound(2.5), 3)
  assert.equal(phpRound(109998.4), 109998)
})

test('对拍：125 张合成单子，三种算法的结果和后端逐个数相同', () => {
  // 和 backend/tests/freight_alloc_test.php 读的是同一个文件，期望值是后端算出来定格的
  const cases: any[] = JSON.parse(readFileSync(new URL('../../backend/tests/freight_cases.json', import.meta.url), 'utf8'))
  assert.equal(cases.length, 125)
  for (const c of cases) {
    for (const algo of [FREIGHT_ALGO_TAIL, FREIGHT_ALGO_NUDGE, FREIGHT_ALGO_ROUND]) {
      const r = freightAllocate(L(c.lines), c.freight, c.currency, algo)
      const e = c.expect[String(algo)]
      const where = `${c.name}（算法 ${algo}）`
      if (algo === FREIGHT_ALGO_ROUND) {
        near(r.rounding, e.rounding, `${where} 凑整多收`)
        assert.ok(r.rounding >= -0.0001, `${where} 少收了运费`)
        r.lines.forEach((l, i) => {
          const [q, p] = c.lines[i]
          assert.ok(l.price_with_freight >= p - 1e-9, `${where} 第 ${i + 1} 行低于原单价`)
          if (q > 0 && c.freight > 0 && roundUnit(c.currency) >= 1) {
            const exact = p + c.freight * (l.goods / r.goods_total) / q
            const st = freightRoundStep(exact, 1, q, c.freight)
            assert.ok(Math.abs(l.price_with_freight % st) < 1e-6, `${where} 第 ${i + 1} 行没凑到档位`)
          }
        })
      }
      near(r.total, e.total, `${where} 总价`)
      assert.equal(r.tail_index, e.tail_index, `${where} 尾差行`)
      assert.equal(r.lines.length, e.lines.length, `${where} 行数`)
      r.lines.forEach((l, i) => {
        near(l.price_with_freight, e.lines[i][0], `${where} 第 ${i + 1} 行含运费单价`)
        near(l.subtotal, e.lines[i][1], `${where} 第 ${i + 1} 行小计`)
        near(l.tail, e.lines[i][2], `${where} 第 ${i + 1} 行尾差`)
        near(l.alloc, e.lines[i][3], `${where} 第 ${i + 1} 行运费`)
      })
      near(sumSub(r), r.total, `${where} 小计合计 = 总价`)
    }
  }
})
