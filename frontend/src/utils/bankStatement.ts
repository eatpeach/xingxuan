/**
 * 银行流水解析（工行印尼，网银下载的「账户明细」CSV），给「供应商成交」导入用。
 *
 * 🔴 只在浏览器里跑：流水里有工资、税、账户余额，这些一个数字都不发到服务器。
 *    这里只取 5 样：时间、对方户名、收入、支出、和文件里的合计（用来核对没漏行）；余额、对方账号根本不读。
 *
 * 文件长这样：UTF-16、Tab 分隔、每个格子引号里末尾多一个 Tab；前几行是账户信息，然后一行表头，最后一行「合计金额」；
 * 数字是印尼写法（点是千位、逗号是小数），日期是 日-月-年。
 */

export interface StatementRow {
  /** 2026-01-31 09:30:00 */
  at: string
  name: string
  /** 正 = 付出去，负 = 收进来 */
  amount: number
}

export interface Statement {
  rows: StatementRow[]
  /** 这份流水是哪天到哪天的 */
  from: string
  to: string
  /** 逐行加起来和文件里「合计金额」一不一样；文件里没有合计行 = null */
  totalsOk: boolean | null
}

export interface PayeeGroup {
  name: string
  out: StatementRow[]
  back: StatementRow[]
  outTotal: number
  backTotal: number
}

/** 按文件头判断编码：网银给的是 UTF-16，用 Excel 另存过的可能是 UTF-8 或 GBK */
export function decodeStatement(buf: ArrayBuffer): string {
  const b = new Uint8Array(buf)
  if (b[0] === 0xff && b[1] === 0xfe) return new TextDecoder('utf-16le').decode(buf)
  if (b[0] === 0xfe && b[1] === 0xff) return new TextDecoder('utf-16be').decode(buf)
  try {
    return new TextDecoder('utf-8', { fatal: true }).decode(buf)
  } catch {
    return new TextDecoder('gb18030').decode(buf)
  }
}

/** 印尼写法 1.234.567,89；也认 1,234,567.89 */
export function parseMoney(s: string): number {
  const t = s.replace(/[^\d.,-]/g, '')
  if (!/\d/.test(t)) return 0
  const m = t.match(/[.,](\d{1,2})$/)
  const dec = m ? m[1] : ''
  const int = (m ? t.slice(0, -m[0].length) : t).replace(/[.,]/g, '')
  return Number(dec ? `${int}.${dec}` : int)
}

const pad = (s: string) => s.padStart(2, '0')

/** 31-01-2026 09:30:00 / 2026-01-31 09:30 → 2026-01-31 09:30:00；认不出返回空 */
export function parseTime(s: string): string {
  const t = s.trim()
  let m = t.match(/^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?)?/)
  let ymd = m ? [m[3], m[2], m[1]] : null
  if (!m) {
    m = t.match(/^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?)?/)
    ymd = m ? [m[1], m[2], m[3]] : null
  }
  if (!m || !ymd) return ''
  return `${ymd[0]}-${pad(ymd[1])}-${pad(ymd[2])} ${pad(m[4] || '12')}:${m[5] || '00'}:${m[6] || '00'}`
}

/** 拆成格子：引号里可以有分隔符和换行 */
function toCells(text: string, sep: string): string[][] {
  const recs: string[][] = []
  let rec: string[] = []
  let cur = ''
  let q = false
  const cell = () => { rec.push(cur.replace(/\s+/g, ' ').trim()); cur = '' }
  for (let i = 0; i < text.length; i++) {
    const c = text[i]
    if (c === '"') {
      if (q && text[i + 1] === '"') { cur += '"'; i++ } else q = !q
    } else if (c === sep && !q) cell()
    else if (c === '\n' && !q) { cell(); recs.push(rec); rec = [] }
    else if (c !== '\r') cur += c
  }
  if (cur !== '' || rec.length) { cell(); recs.push(rec) }
  return recs
}

export function parseStatement(text: string): Statement {
  const headLine = text.split(/\r?\n/).find((l) => l.includes('交易时间') && l.includes('对方户名')) || ''
  const sep = headLine.includes('\t') ? '\t' : headLine.includes(';') ? ';' : ','
  const recs = toCells(text.replace(/^\ufeff/, ''), sep)
  const h = recs.findIndex((r) => r.includes('交易时间') && r.includes('对方户名'))
  if (h < 0) throw new Error('认不出这份文件。要工行网银（中文界面）下载的账户明细 CSV，里面有「交易时间」「对方户名」这两列')
  const col = (n: string) => recs[h].indexOf(n)
  const [cAt, cIn, cOut, cName] = [col('交易时间'), col('收入金额'), col('支出金额'), col('对方户名')]
  if (cIn < 0 || cOut < 0) throw new Error('这份流水里没有「收入金额」「支出金额」两列')

  const rows: StatementRow[] = []
  let sumIn = 0
  let sumOut = 0
  let total: [number, number] | null = null
  for (const r of recs.slice(h + 1)) {
    if ((r[0] || '').startsWith('合计')) { total = [parseMoney(r[cIn] || ''), parseMoney(r[cOut] || '')]; continue }
    const at = parseTime(r[cAt] || '')
    if (!at) continue
    const vIn = parseMoney(r[cIn] || '')
    const vOut = parseMoney(r[cOut] || '')
    sumIn += vIn
    sumOut += vOut
    const name = r[cName] || ''
    if (vOut) rows.push({ at, name, amount: vOut })
    if (vIn) rows.push({ at, name, amount: -vIn })
  }
  if (!rows.length) throw new Error('这份流水里一笔交易都没有')

  let from = ''
  let to = ''
  for (const r of recs.slice(0, h)) {
    const m = r.join(' ').match(/(\d{1,4}[-/.]\d{1,2}[-/.]\d{1,4})\s*(?:到|至|~)\s*(\d{1,4}[-/.]\d{1,2}[-/.]\d{1,4})/)
    if (m) { from = parseTime(m[1]).slice(0, 10); to = parseTime(m[2]).slice(0, 10) }
  }
  const days = rows.map((r) => r.at.slice(0, 10)).sort()
  return {
    rows,
    from: from || days[0],
    to: to || days[days.length - 1],
    totalsOk: total ? Math.abs(total[0] - sumIn) < 1 && Math.abs(total[1] - sumOut) < 1 : null,
  }
}

/** 付过钱的户名，一家一组（只收过钱、没付过钱的是客户，不管）。没有户名的是税和手续费，也不管 */
export function groupPayees(rows: StatementRow[]): PayeeGroup[] {
  const g = new Map<string, PayeeGroup>()
  for (const r of rows) {
    if (r.amount <= 0 || !r.name) continue
    const x = g.get(r.name) || { name: r.name, out: [], back: [], outTotal: 0, backTotal: 0 }
    x.out.push(r)
    x.outTotal += r.amount
    g.set(r.name, x)
  }
  for (const r of rows) {
    const x = r.amount < 0 ? g.get(r.name) : undefined
    if (!x) continue
    x.back.push(r)
    x.backTotal -= r.amount
  }
  return [...g.values()].sort((a, b) => b.outTotal - a.outTotal)
}

/** 以前导过的日期段和这份之间漏了哪几天；没漏返回 null */
export function missingDays(done: Array<{ date_from: string; date_to: string }>, from: string, to: string): [string, string] | null {
  if (!done.length) return null
  const next = (d: string, n: number) => new Date(Date.parse(d + 'T00:00:00Z') + n * 86400000).toISOString().slice(0, 10)
  const before = done.filter((x) => x.date_from <= to).map((x) => x.date_to).sort().pop()
  if (before && next(before, 1) < from) return [next(before, 1), next(from, -1)]
  const after = done.filter((x) => x.date_from > to).map((x) => x.date_from).sort()[0]
  if (!before && after && next(to, 1) < after) return [next(to, 1), next(after, -1)]
  return null
}
