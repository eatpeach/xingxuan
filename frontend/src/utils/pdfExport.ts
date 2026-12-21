/**
 * 报价单 / 发票 / 合同共用的「导出 PDF」（20261221）。
 *
 * 做法和以前一样：html2canvas 把整张纸截成长图，再按 A4 一页一页放进 jsPDF。
 * 不一样的是在哪里换页：先量出纸上每一行字、表格每一行、标了 data-pdf-keep 的整块在什么位置，
 * 交给 planPages() 算出不会把它们切开的换页点（规则写在 utils/pdfPages.ts 文件头）。
 *
 * 页面上怎么标：
 *   - data-pdf-keep：这一块整块别拆（合计、付款信息、条款、页脚、合同的每一条、签字栏）
 *   - data-pdf-group="名字"：同名的几块合起来算一整块（表格里的 小计 / 税 / 合计 那几行）
 *   - 带 <thead> 的表格：续页顶上自动补印表头；表头和第一行不会分开
 * 一块比半页还高时不硬保，只保证不切进一行字里。
 */
// @ts-ignore
import html2canvas from 'html2canvas'
// @ts-ignore
import jsPDF from 'jspdf'
import { planPages, type Box, type TableBox } from './pdfPages'

/** 量出纸上不能切开的地方（相对纸的顶端，单位是页面上的 CSS 像素） */
export function measurePaper(el: HTMLElement): { width: number; height: number; atoms: Box[]; tables: TableBox[] } {
  const base = el.getBoundingClientRect()
  const rel = (r: DOMRect | ClientRect): Box => ({ top: r.top - base.top, bottom: r.bottom - base.top })
  const atoms: Box[] = []
  const push = (r: DOMRect | ClientRect) => {
    if (r.height > 0.5 && r.width > 0) atoms.push(rel(r))
  }

  // 表格的每一行、图片、整块别拆的块
  el.querySelectorAll('tr, img, svg, canvas, [data-pdf-keep]').forEach((n) => push(n.getBoundingClientRect()))

  // 同名的几块合成一整块
  const groups = new Map<string, Box>()
  el.querySelectorAll('[data-pdf-group]').forEach((n) => {
    const r = n.getBoundingClientRect()
    if (r.height <= 0.5) return
    const k = n.getAttribute('data-pdf-group') || ''
    const b = rel(r)
    const g = groups.get(k)
    groups.set(k, g ? { top: Math.min(g.top, b.top), bottom: Math.max(g.bottom, b.bottom) } : b)
  })
  groups.forEach((b) => atoms.push(b))

  // 每一行字（一段文字折成几行，就是几块）
  const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT)
  const range = document.createRange()
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    if (!(node.nodeValue || '').trim()) continue
    range.selectNodeContents(node)
    const rects = range.getClientRects()
    for (let i = 0; i < rects.length; i++) push(rects[i])
  }
  range.detach?.()

  // 带表头的表格：续页补表头；表头和第一行绑在一起，免得表头单独落在页底
  const tables: TableBox[] = []
  el.querySelectorAll('table').forEach((tb) => {
    const thead = Array.from(tb.children).find((c) => c.tagName === 'THEAD') as HTMLElement | undefined
    if (!thead) return
    const t = rel(tb.getBoundingClientRect())
    const h = rel(thead.getBoundingClientRect())
    tables.push({ top: t.top, bottom: t.bottom, headTop: h.top, headBottom: h.bottom })
    const tbody = Array.from(tb.children).find((c) => c.tagName === 'TBODY')
    const firstRow = tbody?.querySelector('tr')
    if (firstRow) atoms.push({ top: h.top, bottom: rel(firstRow.getBoundingClientRect()).bottom })
  })

  return { width: base.width, height: base.height, atoms, tables }
}

/** 把一张纸导出成 A4 PDF 并下载 */
export async function exportPaperPdf(el: HTMLElement, fileName: string, opts: { margin?: number } = {}): Promise<void> {
  const margin = opts.margin ?? 8 // mm 留白
  // 先量再截：截图不改版面，量到的位置和截出来的图对得上
  const m = measurePaper(el)
  const canvas: HTMLCanvasElement = await html2canvas(el, { scale: 2, useCORS: true, backgroundColor: '#ffffff', logging: false })
  const pdf = new jsPDF('p', 'mm', 'a4')
  const contentW = pdf.internal.pageSize.getWidth() - margin * 2
  const contentH = pdf.internal.pageSize.getHeight() - margin * 2

  const k = canvas.width / m.width // 1 个 CSS 像素 = 图上几个像素
  const pageCss = contentH * (m.width / contentW) // 一页能放多高（CSS 像素）
  const pages = planPages(canvas.height / k, pageCss, m.atoms, m.tables)

  pages.forEach((p, i) => {
    if (i > 0) pdf.addPage()
    const headSy = p.head ? Math.round(p.head.top * k) : 0
    const headPx = p.head ? Math.max(0, Math.round(p.head.bottom * k) - headSy) : 0
    const sy = Math.round(p.start * k)
    const bodyPx = Math.max(1, Math.min(canvas.height, Math.round(p.end * k)) - sy)
    const slice = document.createElement('canvas')
    slice.width = canvas.width
    slice.height = headPx + bodyPx
    const ctx = slice.getContext('2d')!
    ctx.fillStyle = '#ffffff'
    ctx.fillRect(0, 0, slice.width, slice.height)
    if (headPx > 0) ctx.drawImage(canvas, 0, headSy, canvas.width, headPx, 0, 0, canvas.width, headPx)
    ctx.drawImage(canvas, 0, sy, canvas.width, bodyPx, 0, headPx, canvas.width, bodyPx)
    pdf.addImage(slice.toDataURL('image/jpeg', 0.95), 'JPEG', margin, margin, contentW, (slice.height * contentW) / canvas.width)
  })
  pdf.save(fileName)
}
