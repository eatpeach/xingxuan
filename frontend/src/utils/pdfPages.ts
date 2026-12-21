/**
 * 导出 PDF 时在哪里换页（20261221）。
 *
 * 报价单 / 发票 / 合同导出 PDF 是「整张纸截成一张长图 → 按 A4 高度切」。以前是死切：
 * 正好切到哪儿算哪儿，金额、表格行会被拦腰切成上下两半，分在两页上（客户看到的就是一行字上半截在第一页、下半截在第二页）。
 *
 * 现在的规则：
 *   1) 一页装不下时，往上找最近的「能切的地方」：不切进任何一行字、表格的任何一行、标了「整块别拆」的块（合计、付款信息、页脚）；
 *   2) 为了不拆而留白最多留半页；一块东西比半页还高（比如很长的备注），就退一步，只保证不切进一行字里；
 *   3) 新的一页如果是从表格中间开始的，顶上再印一遍表头；
 *   4) 表头不会单独落在页底（表头和第一行货品算一整块）；
 *   5) 内容都放完了，剩下的只是纸张底部的留白，就不再多出一张空白页。
 *
 * 这里只做「算切点」，纯函数，不碰页面，方便测试（tests/pdfPages.test.ts）。
 * 量页面、画 PDF 在 utils/pdfExport.ts。坐标单位随调用方（pdfExport 里用的是页面上的 CSS 像素）。
 */

export interface Box {
  top: number
  bottom: number
}

/** 一张带表头的表格：表格从 top 到 bottom，表头从 headTop 到 headBottom */
export interface TableBox extends Box {
  headTop: number
  headBottom: number
}

export interface PageSlice {
  /** 这一页从原图的哪里开始、到哪里结束 */
  start: number
  end: number
  /** 这一页顶上要补印的表头（原图里的位置）；没有就是不用补 */
  head?: Box
}

const EPS = 0.5

/**
 * @param total   整张纸的高度
 * @param pageH   一页能放多高的内容
 * @param atoms   不能从中间切开的块（一行字、表格一行、整块别拆的块）
 * @param tables  带表头的表格（用来在续页上补表头）
 * @param minFill 为了不拆，一页至少要装满多少（0.5 = 最多留半页空白）
 */
export function planPages(total: number, pageH: number, atoms: Box[], tables: TableBox[] = [], minFill = 0.5): PageSlice[] {
  const pages: PageSlice[] = []
  if (!(total > 0) || !(pageH > 0)) return [{ start: 0, end: Math.max(0, total) }]
  // 最后一块内容的底；再往下只是纸的留白，多出来也不值得单开一页
  const contentEnd = atoms.reduce((m, a) => Math.max(m, a.bottom), 0)
  const tail = contentEnd > 0 ? Math.min(total, contentEnd + 24) : total
  let start = 0
  while (start < total - EPS) {
    // 从表格中间开始的页：顶上补表头（表头太高、占掉半页以上的就不补了）
    const t = tables.find((x) => start > x.headBottom + EPS && start < x.bottom - EPS)
    const headH = t ? t.headBottom - t.headTop : 0
    const head = t && headH > 0 && headH < pageH / 2 ? { top: t.headTop, bottom: t.headBottom } : undefined
    const avail = pageH - (head ? headH : 0)
    if (start + avail >= total - EPS) {
      pages.push({ start, end: total, head })
      break
    }
    if (contentEnd > 0 && start + avail >= contentEnd - EPS) {
      pages.push({ start, end: Math.min(tail, start + avail), head })
      break
    }
    const floor = start + avail * minFill
    let cut = start + avail
    // 切点落在哪块东西中间，就退到那块东西的顶上；退完可能又落进别的块里，所以反复找，直到不再动。
    // 顶上已经高于 floor 的块（太高了，整块挪下去要空掉大半页）不管它，交给它里面的小块（一行字）去保证。
    let moved = true
    while (moved) {
      moved = false
      for (const a of atoms) {
        if (a.top < cut - EPS && a.bottom > cut + EPS && a.top >= floor) {
          cut = a.top
          moved = true
        }
      }
    }
    pages.push({ start, end: cut, head })
    start = cut
  }
  return pages
}

/** 检查用：哪些块被某个切点从中间切开了（测试和导出后自检用） */
export function cutThrough(pages: PageSlice[], atoms: Box[]): Box[] {
  const cuts = pages.slice(0, -1).map((p) => p.end)
  return atoms.filter((a) => cuts.some((c) => a.top < c - EPS && a.bottom > c + EPS))
}
