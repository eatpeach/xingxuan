import { useEffect, useLayoutEffect, useRef, useState } from 'react'
import { useParams } from 'react-router-dom'
import { Button, Spin, Tag, message } from 'antd'
import { DownloadOutlined, PrinterOutlined } from '@ant-design/icons'
import { api } from '../api'
// @ts-ignore
import html2canvas from 'html2canvas'
// @ts-ignore
import jsPDF from 'jspdf'

/**
 * 送货单 SURAT JALAN 打印 / 下载 PDF 页（20261201）
 * 版式照老板给的 surat_jalan_template.html：A4 竖向，左上 logo + 公司名，右上单据名 / 单号 / 日期，
 * 客户信息，商品表（No / 品名规格 / 数量 / 单位，有几样货就几行），底部签字栏。
 * 单子上绝不出现价格、成本、供应商。
 *
 * 分页自己算：先在屏幕外把所有行排一遍量高度，再一页页装。这样每页都有表头、
 * 一行货不会被切成两半、签字栏不会被拆开，而且屏幕预览 / 打印 / 导出 PDF 三处完全一致。
 */

const COMPANY = 'PT SATU TRADE INDONESIA'
const COMPANY_SUB = '星选建材'
const LOGO = '/logo-xingxuan-sj.png'
const MM = 96 / 25.4
/** 一页能放内容的高度：A4 297mm − 上 14mm − 下 16mm，再留 2mm 余量防止浏览器取整溢出 */
const PAGE_H = (297 - 14 - 16 - 2) * MM

const fmtQty = (q: any) => {
  const n = Number(q)
  return Number.isFinite(n) ? n.toLocaleString('id-ID', { maximumFractionDigits: 4 }) : String(q ?? '')
}

type Item = { name: string; qty: number; unit: string }
/** 每页放第几行到第几行；最后一页带签字栏 */
type Page = { from: number; to: number; tail: boolean }

function Head({ d }: { d: any }) {
  return (
    <>
      <div className="sj-top">
        <div className="sj-brand">
          <img src={LOGO} alt="" onError={(e) => (e.currentTarget.style.display = 'none')} />
          <div className="sj-co">{COMPANY}<small>{COMPANY_SUB}</small></div>
        </div>
        <div className="sj-doc">
          <h1>SURAT JALAN<span>送 货 单</span></h1>
          <div className="sj-meta"><span className="k">No.</span> <b>{d.no}</b></div>
          <div className="sj-meta"><span className="k">日期 Tanggal</span> <b>{d.date}</b></div>
        </div>
      </div>
      <div className="sj-info">
        <div className="cell full"><div className="k">客户名称 Nama Customer</div><div className="v">{d.customer_name}</div></div>
        <div className="cell full"><div className="k">送货地址 Alamat Pengiriman</div><div className="v">{d.address || '—（自提 / Ambil sendiri）'}</div></div>
        <div className="cell left"><div className="k">收货人 Penerima</div><div className="v">{d.receiver_name || '—'}</div></div>
        <div className="cell"><div className="k">电话 Telepon</div><div className="v">{d.receiver_phone || '—'}</div></div>
      </div>
    </>
  )
}

function ContHead({ d, page, total }: { d: any; page: number; total: number }) {
  return (
    <div className="sj-cont">
      <span><b>SURAT JALAN 送货单</b>　No. {d.no}　{d.customer_name}</span>
      <span>续页 {page} / {total}</span>
    </div>
  )
}

const THead = () => (
  <thead>
    <tr>
      <th className="c-no">No</th>
      <th>品名规格<small>Jenis Barang</small></th>
      <th className="c-qty">数量<small>Qty</small></th>
      <th className="c-unit">单位<small>Satuan</small></th>
    </tr>
  </thead>
)

const Row = ({ it, i }: { it: Item; i: number }) => (
  <tr>
    <td className="c-no">{i + 1}</td>
    <td className="c-name">{it.name}</td>
    <td className="c-qty">{fmtQty(it.qty)}</td>
    <td className="c-unit">{it.unit}</td>
  </tr>
)

function Tail({ d, count }: { d: any; count: number }) {
  return (
    <div className="sj-tail">
      <div className="sj-total">共 {count} 项 · Total {count} item</div>
      {d.note ? <div className="sj-note"><span className="k">备注 Catatan：</span>{d.note}</div> : null}
      <div className="sj-sign">
        <div><div className="t">PENERIMA<small>收货人签字</small></div><div className="l">( 签名 / Nama &amp; Tanda Tangan )</div></div>
        <div><div className="t">HORMAT KAMI<small>发货方</small></div><div className="l">{COMPANY}</div></div>
      </div>
      <div className="sj-foot">请收货人核对货物数量与规格后签字 · Harap periksa jumlah dan spesifikasi barang sebelum tanda tangan</div>
    </div>
  )
}

export default function DeliveryNotePrintPage() {
  const { id } = useParams<{ id: string }>()
  const [loading, setLoading] = useState(true)
  const [d, setD] = useState<any>(null)
  const [pages, setPages] = useState<Page[] | null>(null)
  const [exporting, setExporting] = useState(false)
  const measureRef = useRef<HTMLDivElement>(null)
  const pagesRef = useRef<HTMLDivElement>(null)

  useEffect(() => {
    let alive = true
    api.get('getDeliveryNote', { id })
      .then((r) => { if (alive) setD(r.data) })
      .catch(() => {})
      .finally(() => alive && setLoading(false))
    return () => { alive = false }
  }, [id])

  const items: Item[] = d?.items || []

  // 量高度 → 装页
  useLayoutEffect(() => {
    if (!d || !measureRef.current) return
    const pack = () => {
      const el = measureRef.current
      if (!el) return
      const h = (sel: string) => (el.querySelector(sel) as HTMLElement | null)?.getBoundingClientRect().height || 0
      const headH = h('.m-head')
      const contH = h('.m-cont')
      const theadH = h('thead')
      const tailH = h('.sj-tail')
      const rowHs = Array.from(el.querySelectorAll('tbody tr')).map((tr) => (tr as HTMLElement).getBoundingClientRect().height)
      const out: Page[] = []
      let from = 0
      let used = headH + theadH
      for (let i = 0; i < rowHs.length; i++) {
        if (used + rowHs[i] > PAGE_H && i > from) {
          out.push({ from, to: i, tail: false })
          from = i
          used = contH + theadH
        }
        used += rowHs[i]
      }
      if (used + tailH <= PAGE_H) {
        out.push({ from, to: rowHs.length, tail: true })
      } else {
        // 签字栏放不下：整块挪到下一页，不拆开
        out.push({ from, to: rowHs.length, tail: false })
        out.push({ from: rowHs.length, to: rowHs.length, tail: true })
      }
      setPages(out)
    }
    pack()
    // logo 加载完高度可能变一点，再装一次
    const img = measureRef.current.querySelector('img')
    if (img && !img.complete) img.addEventListener('load', pack, { once: true })
  }, [d])

  if (loading) return <div style={{ padding: 80, textAlign: 'center' }}><Spin size="large" /></div>
  if (!d) return <div style={{ padding: 24 }}>送货单不存在，或没有权限查看</div>

  const fileName = `SURAT JALAN ${d.no} ${d.customer_name} ${d.date}`.replace(/[\\/:*?"<>|]/g, ' ').replace(/\s+/g, ' ').trim()

  const exportPdf = async () => {
    if (!pagesRef.current) return
    setExporting(true)
    try {
      const pdf = new jsPDF('p', 'mm', 'a4')
      const sheets = Array.from(pagesRef.current.querySelectorAll('.sj-page')) as HTMLElement[]
      for (let i = 0; i < sheets.length; i++) {
        const canvas = await html2canvas(sheets[i], { scale: 2, useCORS: true, backgroundColor: '#ffffff', logging: false })
        if (i > 0) pdf.addPage()
        pdf.addImage(canvas.toDataURL('image/jpeg', 0.95), 'JPEG', 0, 0, 210, 297)
      }
      pdf.save(`${fileName}.pdf`)
    } catch (e: any) {
      message.error('导出失败：' + (e?.message || ''))
    } finally {
      setExporting(false)
    }
  }

  const print = () => {
    // 打印对话框「另存为 PDF」时默认文件名取页面标题
    const old = document.title
    document.title = fileName
    window.print()
    setTimeout(() => { document.title = old }, 1000)
  }

  const total = pages?.length || 1

  return (
    <div className="sj-screen">
      <style>{styles}</style>
      <div className="sj-toolbar no-print">
        <Button type="primary" size="large" icon={<DownloadOutlined />} loading={exporting} disabled={!pages} onClick={exportPdf}>
          下载 PDF
        </Button>
        <Button size="large" icon={<PrinterOutlined />} disabled={!pages} onClick={print}>
          打印
        </Button>
        {d.status === 'void' && <Tag color="red" style={{ textAlign: 'center', fontSize: 14, padding: '4px 0' }}>这张送货单已作废</Tag>}
        <div style={{ fontSize: 12, color: '#8c8c8c', lineHeight: 1.6 }}>
          共 {items.length} 样货、{total} 页。要改内容请回订单的「送货单」里点「编辑」，改完刷新本页。
        </div>
      </div>

      {/* 屏幕外量高度用，不显示、不打印 */}
      <div className="sj-measure" ref={measureRef} aria-hidden>
        <div className="m-head"><Head d={d} /></div>
        <div className="m-cont"><ContHead d={d} page={2} total={2} /></div>
        <table className="sj-table"><THead /><tbody>{items.map((it, i) => <Row key={i} it={it} i={i} />)}</tbody></table>
        <Tail d={d} count={items.length} />
      </div>

      <div ref={pagesRef}>
        {(pages || []).map((p, pi) => (
          <div className={`sj-page${d.status === 'void' ? ' void' : ''}`} key={pi}>
            {pi === 0 ? <Head d={d} /> : <ContHead d={d} page={pi + 1} total={total} />}
            {p.to > p.from && (
              <table className="sj-table">
                <THead />
                <tbody>{items.slice(p.from, p.to).map((it, i) => <Row key={i} it={it} i={p.from + i} />)}</tbody>
              </table>
            )}
            {p.tail && <Tail d={d} count={items.length} />}
            {total > 1 && <div className="sj-pageno">{pi + 1} / {total}</div>}
          </div>
        ))}
      </div>
    </div>
  )
}

const styles = `
.sj-screen { background: #eef0f4; min-height: 100vh; padding: 24px 0; --accent: #1d4ed8; --muted: #6b7280; --line: #d9dce1; --soft: #f5f7fa; }
.sj-screen, .sj-measure { color: #1f2329; font-family: "Noto Sans SC","Noto Sans CJK SC","PingFang SC","Microsoft YaHei",Arial,sans-serif; font-size: 11pt; line-height: 1.45; }
.sj-toolbar { position: fixed; right: 24px; top: 50%; transform: translateY(-50%); z-index: 10; width: 200px; display: flex; flex-direction: column; gap: 10px; padding: 14px; background: #fff; border-radius: 12px; box-shadow: 0 6px 24px rgba(0,0,0,.12); }
.sj-toolbar .ant-btn { width: 100%; }
@media (max-width: 1300px) {
  .sj-toolbar { position: static; transform: none; width: 210mm; max-width: 100%; margin: 0 auto 16px; flex-direction: row; flex-wrap: wrap; align-items: center; box-shadow: none; background: transparent; padding: 0; }
  .sj-toolbar .ant-btn { width: auto; }
}
.sj-page { position: relative; width: 210mm; height: 297mm; margin: 0 auto 16px; background: #fff; padding: 14mm 14mm 16mm; overflow: hidden; box-shadow: 0 2px 12px rgba(0,0,0,.08); box-sizing: border-box; }
.sj-page.void::after { content: "已作废 BATAL"; position: absolute; left: 50%; top: 42%; transform: translate(-50%,-50%) rotate(-24deg); font-size: 64pt; font-weight: 800; color: rgba(220,38,38,.16); white-space: nowrap; pointer-events: none; }
.sj-measure { position: absolute; left: -99999px; top: 0; width: 182mm; visibility: hidden; --accent: #1d4ed8; --muted: #6b7280; --line: #d9dce1; --soft: #f5f7fa; }
.sj-page *, .sj-measure * { box-sizing: border-box; }

.sj-top { display: flex; justify-content: space-between; align-items: flex-end; padding-bottom: 10px; border-bottom: 2.5px solid var(--accent); }
.sj-brand { display: flex; align-items: center; gap: 12px; }
.sj-brand img { height: 54px; width: auto; display: block; }
.sj-co { font-size: 15pt; font-weight: 700; letter-spacing: .3px; }
.sj-co small { display: block; font-size: 8.5pt; font-weight: 400; color: var(--muted); letter-spacing: 0; }
.sj-doc { text-align: right; }
.sj-doc h1 { margin: 0; font-size: 20pt; letter-spacing: 2px; color: var(--accent); line-height: 1.1; font-weight: 700; }
.sj-doc h1 span { display: block; font-size: 10pt; letter-spacing: 6px; color: var(--muted); font-weight: 500; }
.sj-meta { margin-top: 6px; font-size: 10pt; }
.sj-meta b { display: inline-block; min-width: 92px; text-align: left; font-weight: 600; }
.sj-meta .k, .sj-info .k, .sj-note .k { color: var(--muted); }

.sj-info { display: grid; grid-template-columns: 1fr 1fr; margin: 14px 0 16px; border: 1px solid var(--line); border-radius: 6px; overflow: hidden; }
.sj-info .cell { padding: 8px 12px; border-bottom: 1px solid var(--line); }
.sj-info .cell.left { border-right: 1px solid var(--line); }
.sj-info .cell.full { grid-column: 1 / -1; }
.sj-info .cell:nth-last-child(-n+2) { border-bottom: none; }
.sj-info .k { font-size: 8.5pt; }
.sj-info .v { font-weight: 600; white-space: pre-line; word-break: break-word; }

.sj-cont { display: flex; justify-content: space-between; gap: 16px; font-size: 9pt; color: var(--muted); padding-bottom: 8px; margin-bottom: 12px; border-bottom: 1.5px solid var(--accent); }
.sj-cont b { color: var(--accent); }

.sj-table { width: 100%; border-collapse: collapse; }
.sj-table th { background: var(--soft); font-size: 9pt; color: #374151; font-weight: 600; text-align: left; padding: 7px 10px; border-top: 1px solid var(--line); border-bottom: 1px solid var(--line); }
.sj-table th small { display: block; font-weight: 400; color: var(--muted); }
.sj-table td { padding: 8px 10px; border-bottom: 1px solid var(--line); vertical-align: top; }
.sj-table .c-no { width: 10mm; text-align: center; }
.sj-table .c-name { white-space: pre-line; word-break: break-word; }
.sj-table .c-qty { width: 24mm; text-align: right; }
.sj-table .c-unit { width: 26mm; text-align: center; }
.sj-table td.c-qty { font-weight: 700; font-variant-numeric: tabular-nums; }

.sj-total { font-size: 9.5pt; color: var(--muted); padding: 6px 10px 0 calc(10mm + 10px); }
.sj-note { margin-top: 10px; font-size: 9.5pt; color: #374151; white-space: pre-line; word-break: break-word; }
.sj-sign { display: grid; grid-template-columns: 1fr 1fr; gap: 80px; padding: 30px 20px 0; text-align: center; }
.sj-sign .t { font-size: 9.5pt; font-weight: 700; letter-spacing: 1px; }
.sj-sign .t small { display: block; font-weight: 400; color: var(--muted); letter-spacing: 0; }
.sj-sign .l { margin-top: 52px; border-top: 1px solid #9ca3af; padding-top: 4px; font-size: 8.5pt; color: var(--muted); }
.sj-foot { padding-top: 18px; font-size: 8pt; color: var(--muted); text-align: center; }
.sj-pageno { position: absolute; left: 0; right: 0; bottom: 7mm; text-align: center; font-size: 8pt; color: var(--muted); }

@media print {
  .no-print, .sj-measure { display: none !important; }
  html, body { background: #fff !important; }
  .sj-screen { background: #fff; padding: 0; min-height: 0; }
  .sj-page { margin: 0; box-shadow: none; break-after: page; page-break-after: always; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .sj-page:last-child { break-after: auto; page-break-after: auto; }
  @page { size: A4 portrait; margin: 0; }
}
`
