import { test } from 'node:test'
import assert from 'node:assert/strict'
import { decodeStatement, groupPayees, missingDays, parseMoney, parseStatement, parseTime } from '../src/utils/bankStatement.ts'

// 户名、金额全是编的。格式照工行网银：Tab 分隔、引号里末尾多一个 Tab、最后一行合计
const q = (s: string) => (s === '' ? '' : `"${s}\t"`)
const line = (c: string[]) => c.map(q).join('\t') + '\t'
const HEAD = '序号\t交易时间\t起息日期\t业务类型\t摘要\t备注\t收入金额\t支出金额\t余额\t凭证号\t对方账户\t对方户名\t交易场所\t'
const FILE = [
  '户名：\t"CONTOH DAGANG,PT\t"\t',
  '日期：\t"01-08-2026 到 31-08-2026\t"\t',
  HEAD,
  line(['1', '02-08-2026 09:30:00', '02-08-2026', '', 'a', 'a', '', '250.000.000,00', '900.000.000,00', '', '111', 'BAJA CONTOH INDONESIA', '']),
  line(['2', '02-08-2026 09:31:10', '02-08-2026', '', 'a', 'a', '', '4.500.000,50', '895.499.999,50', '', '111', 'BAJA CONTOH INDONESIA', '']),
  line(['3', '05-08-2026 14:00:00', '05-08-2026', '', '工资', '工资', '', '3.000.000,00', '892.499.999,50', '', '222', 'BUDI KARYAWAN', '']),
  line(['4', '06-08-2026 10:00:00', '06-08-2026', '', '退款', '退款', '1.000.000,00', '', '893.499.999,50', '', '111', 'BAJA  CONTOH INDONESIA', '']),
  line(['5', '07-08-2026 10:00:00', '07-08-2026', '', '货款', '货款', '77.000.000,00', '', '970.499.999,50', '', '333', 'PELANGGAN SAJA', '']),
  line(['6', '08-08-2026 10:00:00', '08-08-2026', '', '利息税', '利息税', '', '1.234,56', '970.498.764,94', '', '', '', '']),
  '合计金额\t\t\t\t\t\t"78.000.000,00\t"\t"257.501.235,06\t"\t\t\t\t\t\t',
  '',
].join('\r\n')

test('金额：印尼写法、英文写法、空格子', () => {
  assert.equal(parseMoney('1.234.567,89'), 1234567.89)
  assert.equal(parseMoney('250.000.000,00'), 250000000)
  assert.equal(parseMoney('1,234,567.89'), 1234567.89)
  assert.equal(parseMoney('1.234.567'), 1234567)
  assert.equal(parseMoney('0,00'), 0)
  assert.equal(parseMoney(''), 0)
})

test('时间：日-月-年 换成 年-月-日', () => {
  assert.equal(parseTime('02-08-2026 09:30:00'), '2026-08-02 09:30:00')
  assert.equal(parseTime('2026-08-02 9:30'), '2026-08-02 09:30:00')
  assert.equal(parseTime('合计'), '')
})

test('整份流水：行数、收支方向、日期段、合计都对', () => {
  const s = parseStatement(FILE)
  assert.equal(s.rows.length, 6)
  assert.deepEqual(s.rows[0], { at: '2026-08-02 09:30:00', name: 'BAJA CONTOH INDONESIA', amount: 250000000 })
  assert.equal(s.rows[3].amount, -1000000)
  assert.equal(s.from, '2026-08-01')
  assert.equal(s.to, '2026-08-31')
  assert.equal(s.totalsOk, true)
})

test('漏了一行：合计对不上要说出来', () => {
  const s = parseStatement(FILE.split('\r\n').filter((l) => !l.includes('BUDI')).join('\r\n'))
  assert.equal(s.totalsOk, false)
})

test('余额和对方账号不会被带出来', () => {
  const t = JSON.stringify(parseStatement(FILE))
  assert.ok(!t.includes('900000000') && !t.includes('892499999') && !t.includes('"111"'))
})

test('按户名归组：退回来的算到同一家；只收钱的客户、没户名的税不进来', () => {
  const g = groupPayees(parseStatement(FILE).rows)
  assert.deepEqual(g.map((x) => x.name), ['BAJA CONTOH INDONESIA', 'BUDI KARYAWAN'])
  assert.equal(g[0].outTotal, 254500000.5)
  assert.equal(g[0].backTotal, 1000000)
  assert.equal(g[0].back.length, 1)
})

test('编码：UTF-16（网银原文件）和 UTF-8（Excel 另存）都能读', () => {
  const u16 = new Uint8Array(2 + FILE.length * 2)
  u16[0] = 0xff; u16[1] = 0xfe
  for (let i = 0; i < FILE.length; i++) { const c = FILE.charCodeAt(i); u16[2 + i * 2] = c & 255; u16[3 + i * 2] = c >> 8 }
  assert.equal(parseStatement(decodeStatement(u16.buffer)).rows.length, 6)
  assert.equal(parseStatement(decodeStatement(new TextEncoder().encode(FILE).buffer as ArrayBuffer)).rows.length, 6)
})

test('不是流水的文件：直接说认不出，不瞎导', () => {
  assert.throws(() => parseStatement('a,b,c\n1,2,3'), /认不出/)
})

test('中间漏导了几天要提醒', () => {
  const done = [{ date_from: '2026-08-01', date_to: '2026-12-23' }]
  assert.deepEqual(missingDays(done, '2027-01-05', '2027-01-31'), ['2026-12-24', '2027-01-04'])
  assert.equal(missingDays(done, '2026-12-24', '2027-01-31'), null)
  assert.equal(missingDays(done, '2026-12-01', '2026-12-31'), null)
  assert.deepEqual(missingDays(done, '2026-01-01', '2026-06-30'), ['2026-07-01', '2026-07-31'])
  assert.equal(missingDays([], '2026-08-01', '2026-08-31'), null)
})
