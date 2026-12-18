/**
 * 进线表格（20261218）的粘贴导入：把从 Excel / 在线表格复制出来的内容认成一行一行的进线。
 * 纯函数，不依赖页面，tests/leadSheet.test.ts 里有用例。
 */

/** 表头文字 → 后端字段名 */
export const LEAD_TITLE_TO_KEY: Record<string, string> = {
  日期: 'lead_date', 进线来源: 'src_channel', 对接人: 'handler', 名称: 'name', 联系方式: 'contact',
  需求标签: 'lead_type', 需求描述: 'demand', 进线平台: 'source', 备注: 'remark',
}

/** 把各种写法的日期认成 2026-12-18；认不出来返回空串。只写了月日的（12.18、12月18日）按 year 那一年算 */
export function parseLeadDate(raw: string, year: number = new Date().getFullYear()): string {
  const s = String(raw ?? '').trim()
  if (!s) return ''
  let y = 0
  let mo = 0
  let d = 0
  const full = s.match(/^(\d{4})[-/.年](\d{1,2})[-/.月](\d{1,2})/)
  const md = s.match(/^(\d{1,2})[./月-](\d{1,2})日?$/)
  if (full) { y = Number(full[1]); mo = Number(full[2]); d = Number(full[3]) }
  else if (md) { y = year; mo = Number(md[1]); d = Number(md[2]) }
  else return ''
  const dt = new Date(Date.UTC(y, mo - 1, d))
  if (dt.getUTCFullYear() !== y || dt.getUTCMonth() !== mo - 1 || dt.getUTCDate() !== d) return ''
  return `${y}-${String(mo).padStart(2, '0')}-${String(d).padStart(2, '0')}`
}

/** 复制出来的内容（Tab 分列；格子里有换行或引号时整格带引号）拆成二维数组，空行丢掉 */
export function parseTsv(text: string): string[][] {
  const rows: string[][] = []
  let row: string[] = []
  let cell = ''
  let quoted = false
  const s = String(text ?? '').replace(/\r\n?/g, '\n')
  for (let i = 0; i < s.length; i++) {
    const ch = s[i]
    if (quoted) {
      if (ch === '"') {
        if (s[i + 1] === '"') { cell += '"'; i++ } else quoted = false
      } else cell += ch
    } else if (ch === '"' && cell === '') quoted = true
    else if (ch === '\t') { row.push(cell); cell = '' }
    else if (ch === '\n') { row.push(cell); rows.push(row); row = []; cell = '' }
    else cell += ch
  }
  if (cell !== '' || row.length) { row.push(cell); rows.push(row) }
  return rows.filter((r) => r.some((c) => c.trim() !== ''))
}

/**
 * 粘贴进来的表格（第一行是表头）→ 要导入的行。
 * 认得出的列见 LEAD_TITLE_TO_KEY；从第一个「状态…」表头起，往右全部当状态格（原表只有前两列写了表头）。
 */
export function tsvToImportRows(text: string, year?: number): any[] {
  const grid = parseTsv(text)
  if (grid.length < 2) return []
  const head = grid[0].map((h) => h.trim())
  const firstNote = head.findIndex((h) => /^状态/.test(h))
  return grid.slice(1).map((r) => {
    const o: any = { notes: [] as string[] }
    head.forEach((h, i) => {
      const k = LEAD_TITLE_TO_KEY[h]
      if (k) o[k] = k === 'lead_date' ? parseLeadDate(r[i] ?? '', year) : (r[i] ?? '').trim()
    })
    if (firstNote >= 0) o.notes = r.slice(firstNote).map((x) => (x ?? '').trim())
    while (o.notes.length && o.notes[o.notes.length - 1] === '') o.notes.pop()
    return o
  })
}
