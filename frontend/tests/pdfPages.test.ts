import { test } from 'node:test'
import assert from 'node:assert/strict'
import { planPages, cutThrough, type Box } from '../src/utils/pdfPages.ts'

// 一页 1000 高；纸上从 0 开始一行一行往下排，每行 30 高
const lines = (from: number, n: number, h = 30): Box[] => Array.from({ length: n }, (_, i) => ({ top: from + i * h, bottom: from + (i + 1) * h }))

test('一页装得下：只有一页', () => {
  assert.deepEqual(planPages(800, 1000, lines(0, 20)), [{ start: 0, end: 800, head: undefined }])
})

test('不会把一行字切成上下两半（以前死切在 1000，正好切进 990~1020 那一行）', () => {
  const atoms = lines(0, 50, 30).map((b) => ({ top: b.top + 0, bottom: b.bottom })) // 0~1500
  const shifted = atoms.map((b) => ({ top: b.top + 0, bottom: b.bottom }))
  const pages = planPages(1500, 1000, shifted)
  assert.equal(pages[0].end, 990)
  assert.deepEqual(cutThrough(pages, shifted), [])
  assert.equal(pages[pages.length - 1].end, 1500)
})

test('合计整块挪到下一页，不拆开', () => {
  const rows = lines(0, 30, 30) // 0~900 货品行
  const totals = { top: 900, bottom: 1050 } // 小计 / VAT / 总计
  const atoms = [...rows, totals, ...lines(900, 5, 30)]
  const pages = planPages(1300, 1000, atoms)
  assert.equal(pages[0].end, 900)
  assert.equal(pages[1].start, 900)
  assert.deepEqual(cutThrough(pages, atoms), [])
})

test('一块比半页还高：不硬挪，只保证不切进一行字', () => {
  const big = { top: 200, bottom: 1400 } // 很长的备注
  const atoms = [big, ...lines(200, 40, 30)]
  const pages = planPages(1500, 1000, atoms)
  assert.equal(pages[0].end, 980) // 980~1010 那一行整行挪下去，大块本身被拆开
  assert.deepEqual(cutThrough(pages, lines(200, 40, 30)), [])
})

test('续页从表格中间开始：顶上补表头，这一页能放的内容相应少一点', () => {
  const table = { top: 100, bottom: 2200, headTop: 100, headBottom: 140 }
  const rows = lines(140, 69, 30) // 140~2210
  const atoms = [{ top: 100, bottom: 170 }, ...rows]
  const pages = planPages(2210, 1000, atoms, [table])
  assert.equal(pages[0].head, undefined)
  assert.equal(pages[0].end, 980)
  assert.deepEqual(pages[1].head, { top: 100, bottom: 140 })
  assert.ok(pages[1].end - pages[1].start <= 960)
  assert.deepEqual(cutThrough(pages, atoms), [])
})

test('表头不会单独落在页底', () => {
  const table = { top: 960, bottom: 1500, headTop: 960, headBottom: 995 }
  const atoms = [...lines(0, 32, 30), { top: 960, bottom: 1025 }, ...lines(995, 17, 30)]
  const pages = planPages(1500, 1000, atoms, [table])
  assert.equal(pages[0].end, 960)
  assert.equal(pages[1].head, undefined) // 第二页本来就从表头开始，不用补
})

test('每一页都往前走，最后一页到底，不会死循环', () => {
  const atoms = [{ top: 0, bottom: 5000 }] // 一整块比好几页还高
  const pages = planPages(5000, 1000, atoms)
  assert.equal(pages.length, 5)
  for (let i = 1; i < pages.length; i++) assert.equal(pages[i].start, pages[i - 1].end)
  assert.equal(pages[pages.length - 1].end, 5000)
})

test('内容放完了只剩纸底留白：不多出一张空白页', () => {
  const atoms = lines(0, 33, 30) // 内容到 990，纸一直到 1060（底部留白）
  const pages = planPages(1060, 1000, atoms)
  assert.equal(pages.length, 1)
  assert.ok(pages[0].end >= 990 && pages[0].end <= 1000)
  // 一页装得下时照旧整张给（留白也保留）
  assert.deepEqual(planPages(900, 1000, lines(0, 20)), [{ start: 0, end: 900, head: undefined }])
})
