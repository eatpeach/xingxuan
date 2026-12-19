import { pctText } from '../utils/deposit'
import React, { useEffect, useRef, useState } from 'react'
import { useParams } from 'react-router-dom'
import { Alert, AutoComplete, Button, Form, Input, Modal, Spin, message, Segmented } from 'antd'
import { DownloadOutlined } from '@ant-design/icons'
import { api } from '../api'
import ItemTranslateModal from './inquiry/ItemTranslate'
import { checkInvoiceDoc } from '../utils/docCheck'
import { docTermPlaceDefault, PLACE_DELIVER, PLACE_PICKUP } from '../utils/docTerms'
import { getPrintLang, PRINT_LANGS, pt, setPrintLang, itemName, itemSpec, itemBrand, itemModel, unitText, untranslatedCount, type PrintLang } from './printI18n'
// @ts-ignore
import html2canvas from 'html2canvas'
// @ts-ignore
import jsPDF from 'jspdf'

/**
 * 发票（Invoice）打印 / 下载页 — 极简双语样式
 * 参考样式：顶部大字 INVOICE / BILL TO + PO 信息 / 简洁表格 / 蓝色 TOTAL 条 / 双语条款 / 左下 TRANSFER TO + 右下 HORMAT KAMI
 */
/**
 * 修改发票下方的三条条款（20261209）：结算方式 / 交货期 / 交货地。
 * 只改这一张单；可以从常用写法里选，也可以自己写。运费那一条不在这里改（在商机的报价里改运费方式）。
 */
function DocTermsModal({ quoteId, value, customerAddress, placeDefault, onClose, onSaved }: {
  quoteId: number
  value: { payment: string; lead: string; place: string }
  customerAddress: string
  placeDefault: string
  onClose: () => void
  onSaved: () => void
}) {
  const [form] = Form.useForm()
  const [saving, setSaving] = useState(false)
  const opt = (list: string[]) => list.map((v) => ({ value: v }))
  const submit = async () => {
    const v = await form.validateFields()
    setSaving(true)
    try {
      const r = await api.post('saveQuoteDocTerms', { quote_id: quoteId, ...v })
      if ((r.untranslated || []).length) {
        message.warning('已保存。有条款没能自动翻译成英文 / 印尼文，那两种语言的单据上这一条会先显示中文', 6)
      } else {
        message.success('条款已更新')
      }
      onSaved()
    } finally {
      setSaving(false)
    }
  }
  return (
    <Modal open title="修改条款（只改这一张单）" width={620} okText="保存" confirmLoading={saving} onOk={submit} onCancel={onClose} maskClosable={false}>
      <Alert
        type="info"
        showIcon
        style={{ marginBottom: 14 }}
        message="可以从下拉里选常用写法，也可以直接自己写。英文、印尼文版会自动配好。清空 = 恢复默认。"
      />
      <Form form={form} layout="vertical" initialValues={value}>
        <Form.Item name="payment" label="结算方式" extra="默认：付清全款后发货">
          <AutoComplete
            allowClear
            options={opt(['付清全款后发货', '先付 30% 定金，发货前结清尾款', '先付 50% 定金，发货前结清尾款', '先付 30% 定金，货到结清尾款', '货到付款'])}
          >
            <Input.TextArea autoSize={{ minRows: 1, maxRows: 3 }} placeholder="例：先付 30% 定金，发货前结清尾款" />
          </AutoComplete>
        </Form.Item>
        <Form.Item name="lead" label="交货期" extra="默认：现货">
          <AutoComplete allowClear options={opt(['现货', '付款后 3 天内交货', '付款后 7 天内交货', '付款后 7-15 天内交货'])}>
            <Input.TextArea autoSize={{ minRows: 1, maxRows: 3 }} placeholder="例：付款后 7 天内交货" />
          </AutoComplete>
        </Form.Item>
        <Form.Item name="place" label="交货地" extra={`默认：${placeDefault}。要把地址印上去就写「送货到客户地址：」加上地址`}>
          <AutoComplete
            allowClear
            options={opt([PLACE_DELIVER.cn, ...(customerAddress ? [`送货到客户地址：${customerAddress}`] : []), PLACE_PICKUP.cn])}
          >
            <Input.TextArea autoSize={{ minRows: 1, maxRows: 3 }} placeholder="例：送货到客户地址：Jl. ..." />
          </AutoComplete>
        </Form.Item>
      </Form>
    </Modal>
  )
}

export default function InvoicePrintPage({ service = false }: { service?: boolean }) {
  const { id } = useParams<{ id: string }>()
  // 服务费板块的发票也用这张打印页：数据从 getServiceInvoice 取（字段名和报价单一致），其余逻辑完全一样
  // 发票是给客户的出口：取数带 view=customer，成本 / 毛利 / 供货来源服务端就不返回
  const loadDoc = () => (service ? api.get('getServiceInvoice', { id, shape: 'quote' }) : api.get('getCustomerQuote', { id, view: 'customer' }))
  const transKind = service ? 'service' : undefined
  const [loading, setLoading] = useState(true)
  const [data, setData] = useState<any>(null)
  const [termsOpen, setTermsOpen] = useState(false)
  const [settings, setSettings] = useState<Record<string, string>>({})
  const [customer, setCustomer] = useState<any>(null)
  const [exporting, setExporting] = useState(false)
  // 语言优先级：链接上的 ?lang= > 开票时选的 invoice_lang > 最近一次打印用的
  const urlLang = new URLSearchParams(window.location.search).get('lang')
  const [lang, setLang] = useState<PrintLang>(
    urlLang === 'cn' || urlLang === 'en' || urlLang === 'id' ? urlLang : getPrintLang(),
  )
  const paperRef = useRef<HTMLDivElement>(null)
  // 选了印尼语 / 英文但物品名还没确认译名：直接在这页弹出译名对照表，确认后物品名立刻换成译名
  const [transOpen, setTransOpen] = useState(false)
  const transAsked = useRef<Record<string, boolean>>({})
  const reloadItems = () => loadDoc().then((r) => setData(r.data))
  // 切到印尼语 / 英文：没翻完的行自动在后台翻译（物品名 / 规格 / 尺寸单位 / 品牌型号），翻完直接显示；
  // 翻完还有中文（极少数）才弹对照表让人补
  const [autoTranslating, setAutoTranslating] = useState(false)
  useEffect(() => {
    if (!data || lang === 'cn' || transAsked.current[lang]) return
    if (untranslatedCount(data.items || [], lang) === 0) return
    transAsked.current[lang] = true
    setAutoTranslating(true)
    api
      .post('translateQuoteItems', { quote_id: Number(id), lang, kind: transKind })
      .then(() => loadDoc())
      .then((r) => {
        setData(r.data)
        if (untranslatedCount(r.data?.items || [], lang) > 0) setTransOpen(true)
      })
      .catch(() => setTransOpen(true))
      .finally(() => setAutoTranslating(false))
  }, [data, lang])
  const L = (k: Parameters<typeof pt>[1]) => pt(lang, k)

  useEffect(() => {
    let alive = true
    ;(async () => {
      try {
        const [q, st] = await Promise.all([
          loadDoc(),
          api.get('listSettings'),
        ])
        if (!alive) return
        setData(q.data)
        if (!urlLang && ['cn', 'en', 'id'].includes(q.data?.invoice_lang)) setLang(q.data.invoice_lang as PrintLang)
        const sm: Record<string, string> = Object.fromEntries(
          (st.items || []).map((s: any) => [s.key, s.value]),
        )
        setSettings(sm)
        if (q.data?.customer_id) {
          const c = await api.get('getCustomer', { id: q.data.customer_id })
          if (alive) setCustomer(c.data)
        }
      } finally {
        if (alive) setLoading(false)
      }
    })()
    return () => {
      alive = false
    }
  }, [id])

  if (loading) return <div style={{ padding: 80, textAlign: 'center' }}><Spin size="large" /></div>
  if (!data) return <div style={{ padding: 24 }}>{pt(lang, 'quoteNotFound')}</div>
  if (!data.invoice_no) {
    return (
      <div style={{ padding: 80, textAlign: 'center' }}>
        <div style={{ fontSize: 16, color: '#8c8c8c' }}>{pt(lang, 'invoiceNotIssued')}</div>
        <div style={{ marginTop: 12, fontSize: 13, color: '#bfbfbf' }}>{pt(lang, 'invoiceHint')}</div>
      </div>
    )
  }

  // 开票金额优先用快照（部分开票时 < 报价总额），老发票没这列就回落报价总额
  const total = Number(data.invoice_amount || data.total || 0)
  // 只有开票金额确实小于合同总额才算部分开票（原来只要存了金额就当部分，全额发票也会印「合同总额」行）
  const isPartial = Number(data.invoice_amount || 0) > 0 && Number(data.invoice_amount) < Number(data.total || 0) - 0.005
  const partialPct = isPartial ? (Number(data.invoice_amount) / Number(data.total)) * 100 : 100
  const currency = (data.currency || 'IDR') as 'IDR' | 'CNY'
  const sym = currency === 'IDR' ? 'Rp' : '¥'
  const fmt = (n: number) =>
    currency === 'IDR'
      ? Math.round(n).toLocaleString('id-ID')
      : n.toLocaleString(undefined, { minimumFractionDigits: 2 })

  // 税率 0 = 不涉税；否则一律在开票金额基础上加税（与报价单同一套算法）。
  // 原先这里写死 taxAmount = total - netAmount，价外加税时恒等于 0，
  // 发票就永远不加 VAT——报价单加了、发票没加，两张单据对不上。
  const taxIncluded = !!Number(data.tax_included ?? 1)
  const taxRate = Number(data.tax_rate ?? 0.11)
  // 运费（20261112）：加进单价时客户只看含运费单价；到付 / 免运费写进条款
  const freightMode = data.freight_mode || 'collect'
  const inPrice = freightMode === 'in_price'
  const unitPrice = (it: any) => Number(inPrice && it.price_with_freight != null ? it.price_with_freight : it.sell_price)
  const lineAmount = (it: any) =>
    inPrice && it.line_total != null ? Number(it.line_total) : Number(it.sell_price) * Number(it.qty)
  const freightKey = inPrice ? 'freightIncluded' : freightMode === 'absorb' ? 'freightFree' : 'freightCollect'
  const isFactory = data.payment_channel === 'factory'
  // 出门前自检：金额对不上就不许导出 / 打印（20261113）
  const docProblems = checkInvoiceDoc(data)
  // 选了印尼语 / 英文：单据上必须全部是该语言，还有中文或没翻完的行一律不许导出（20261113）
  const langBlocked = lang !== 'cn' && (autoTranslating || untranslatedCount(data.items || [], lang) > 0)
  const exportBlocked = docProblems.length > 0 || langBlocked
  const hasTax = taxRate > 0
  const netAmount = !hasTax ? total : taxIncluded ? total / (1 + taxRate) : total
  const taxAmount = !hasTax ? 0 : taxIncluded ? total - netAmount : total * taxRate
  const grandTotal = !hasTax || taxIncluded ? total : total + taxAmount
  // 整单（部分开票时也要印整单总金额）
  const fullTotal = Number(data.total || 0)
  const fullNet = !hasTax ? fullTotal : taxIncluded ? fullTotal / (1 + taxRate) : fullTotal
  const fullGross = !hasTax || taxIncluded ? fullTotal : fullTotal + fullTotal * taxRate
  // PPh 23：客户从货款里代扣，按 DPP（不含 PPN）计。用开票时存下的金额，不在这里重算 ——
  // 以后税率设置变了，旧发票上的扣款不能跟着变
  const pphRate = Number(data.invoice_pph_rate || 0)
  const pphAmount = Number(data.invoice_pph_amount || 0)
  const hasPph = pphRate > 0 && pphAmount > 0
  const amountDue = grandTotal - pphAmount

  // 开票主体优先用开票时的快照，回落到系统设置
  const entityName = data.invoice_entity_name || settings.company_name || '星选建材'
  const entityLogo = data.invoice_entity_logo_path
    ? '/storage/' + String(data.invoice_entity_logo_path).replace(/^\/+/, '')
    : settings.pdf_logo_path
      ? '/storage/' + String(settings.pdf_logo_path).replace(/^\/+/, '')
      : '/storage/brand/logo.png'
  const hideBrokenImg = (e: React.SyntheticEvent<HTMLImageElement>) => {
    e.currentTarget.style.display = 'none'
  }

  // 日期格式 11/05/2026
  const formatDate = (s: string) => {
    if (!s) return ''
    const d = new Date(s.replace(' ', 'T'))
    const dd = String(d.getDate()).padStart(2, '0')
    const mm = String(d.getMonth() + 1).padStart(2, '0')
    const yyyy = d.getFullYear()
    return `${dd}/${mm}/${yyyy}`
  }

  const isPaid = !!data.paid_at

  // 默认条款：中文 / English / Bahasa 三语（system_settings.invoice_terms 可覆盖：
  // JSON 数组，每条 [中文, 印尼文] 或 [中文, 英文, 印尼文]；只有两列时英文版回落显示印尼文）
  const placeDef = docTermPlaceDefault(data.invoice_issued_at)
  const defaultTerms: string[][] = [
    ['结算方式：付清全款后发货', 'Payment terms: full payment before shipment.', 'Cara pembayaran: dilunasi sebelum pengiriman.'],
    ['交货期：现货。', 'Delivery: ready stock.', 'Waktu pengiriman: barang ready stock.'],
    ['按照中国标准，如有异议应当天提出。', 'Products follow Chinese standards; any objection must be raised on the same day.', 'Standarisasi China, keberatan diajukan pada hari yang sama.'],
    // 20261219：默认送货到客户指定地址；这之前开的发票仍是工厂自提（见 utils/docTerms.ts）
    [`交货地：${placeDef.cn}。`, `Place of delivery: ${placeDef.en}`, `Tempat penyerahan barang: ${placeDef.id}`],
    ['付款在银行账户收到后视为有效。', 'Payment is valid once received in our bank account.', 'Pembayaran dianggap sah setelah diterima di rekening bank.'],
  ]
  let terms = defaultTerms
  if (settings.invoice_terms) {
    try {
      const parsed = JSON.parse(settings.invoice_terms)
      if (Array.isArray(parsed) && parsed.every((x) => Array.isArray(x) && (x.length === 2 || x.length === 3))) {
        terms = parsed
      }
    } catch {}
  }
  // 服务费发票的条款：没有发货 / 交货地这些，只留付款相关的
  const serviceTerms: string[][] = [
    ['本发票为服务费，不涉及货物交付。', 'This invoice is for service fees; no goods delivery is involved.', 'Faktur ini untuk biaya jasa, tidak termasuk pengiriman barang.'],
    ['请于付款到期日前付清。', 'Please settle the payment before the due date.', 'Mohon dilunasi sebelum tanggal jatuh tempo.'],
    ['付款在银行账户收到后视为有效。', 'Payment is valid once received in our bank account.', 'Pembayaran dianggap sah setelah diterima di rekening bank.'],
  ]
  // 20261209：结算方式 / 交货期 / 交货地 三条每张单可以单独改（存在 doc_terms，后端已配好英文 / 印尼文）。
  // 按中文开头认是哪一条，所以即使系统设置里换过整套条款、调过顺序也能对上
  let docTerms: Record<string, { cn: string; en?: string; id?: string }> = {}
  try { docTerms = (typeof data.doc_terms === 'string' ? JSON.parse(data.doc_terms || '{}') : data.doc_terms) || {} } catch { /* 存坏了就当没改过 */ }
  const DOC_TERM_KEYS: { key: string; cn: string; en: string; id: string }[] = [
    { key: 'payment', cn: '结算方式：', en: 'Payment terms: ', id: 'Cara pembayaran: ' },
    { key: 'lead', cn: '交货期：', en: 'Delivery: ', id: 'Waktu pengiriman: ' },
    { key: 'place', cn: '交货地：', en: 'Place of delivery: ', id: 'Tempat penyerahan barang: ' },
  ]
  const period = (v: string, dot: string) => (/[。.!！]$/.test(v) ? v : v + dot)
  terms = terms.map((t) => {
    const k = DOC_TERM_KEYS.find((x) => String(t[0]).startsWith(x.cn))
    const ov = k && docTerms[k.key]
    if (!k || !ov?.cn) return t
    // 英文 / 印尼文还没翻出来的，先显示中文，总比印一条不对的默认条款强
    return [k.cn + period(ov.cn, '。'), ov.en ? k.en + period(ov.en, '.') : k.cn + ov.cn, ov.id ? k.id + period(ov.id, '.') : k.cn + ov.cn]
  })
  const docTermUntranslated = lang !== 'cn' && DOC_TERM_KEYS.some((k) => docTerms[k.key]?.cn && !(lang === 'en' ? docTerms[k.key]?.en : docTerms[k.key]?.id))
  const termText = (t: string[]) => (lang === 'cn' ? t[0] : lang === 'en' ? t[1] : t[t.length - 1])

  const exportPdf = async () => {
    if (exportBlocked) return // 金额自检没通过 / 还有中文没翻，不许导出
    if (!paperRef.current) return
    setExporting(true)
    try {
      const el = paperRef.current
      const canvas = await html2canvas(el, {
        scale: 2,
        useCORS: true,
        backgroundColor: '#ffffff',
        logging: false,
      })
      const imgData = canvas.toDataURL('image/jpeg', 0.95)

      const pdf = new jsPDF('p', 'mm', 'a4')
      const pageW = pdf.internal.pageSize.getWidth()
      const pageH = pdf.internal.pageSize.getHeight()
      const margin = 8 // mm 留白
      const contentW = pageW - margin * 2
      const contentH = pageH - margin * 2

      // 按内容区宽度等比缩放
      const imgW = contentW
      const imgH = (canvas.height * imgW) / canvas.width

      if (imgH <= contentH) {
        // 单页
        pdf.addImage(imgData, 'JPEG', margin, margin, imgW, imgH)
      } else {
        // 超长 → 按页切片
        const pageImgHCanvas = (canvas.width * contentH) / contentW // 每页对应原图高度
        const totalPages = Math.ceil(canvas.height / pageImgHCanvas)
        for (let i = 0; i < totalPages; i++) {
          if (i > 0) pdf.addPage()
          const sy = i * pageImgHCanvas
          const sh = Math.min(pageImgHCanvas, canvas.height - sy)
          // 截当前页
          const slice = document.createElement('canvas')
          slice.width = canvas.width
          slice.height = sh
          const ctx = slice.getContext('2d')!
          ctx.fillStyle = '#ffffff'
          ctx.fillRect(0, 0, slice.width, slice.height)
          ctx.drawImage(canvas, 0, sy, canvas.width, sh, 0, 0, canvas.width, sh)
          const sliceData = slice.toDataURL('image/jpeg', 0.95)
          const sliceH = (sh * imgW) / canvas.width
          pdf.addImage(sliceData, 'JPEG', margin, margin, imgW, sliceH)
        }
      }
      pdf.save(`${data.invoice_no}.pdf`)
    } catch (e: any) {
      message.error('导出失败：' + (e?.message || ''))
    } finally {
      setExporting(false)
    }
  }

  return (
    <div className="doc-page">
      <style>{styles}</style>

      {/* 悬浮在窗口右侧，不占纸张版面 */}
      {docProblems.length > 0 && (
        <div className="no-print" style={{ background: '#fff1f0', border: '2px solid #ff4d4f', color: '#a8071a', padding: '12px 18px', fontSize: 14, lineHeight: 1.8 }}>
          <b>金额自检没通过，已禁止导出和打印，不要把这张单发给客户：</b>
          {docProblems.map((p, i) => (
            <div key={i}>· {p}</div>
          ))}
          <div style={{ fontSize: 12, color: '#cf1322' }}>请回到商机里修正（修改报价单保存一次 / 重新开发票），或联系管理员。</div>
          {/* 浏览器自带的打印（Ctrl+P）也挡掉：打印时整张纸不输出 */}
          <style>{'@media print { .doc-paper { display: none !important; } }'}</style>
        </div>
      )}
      {autoTranslating && (
        <div className="no-print" style={{ background: '#e6f4ff', border: '1px solid #91caff', color: '#0958d9', padding: '8px 14px', textAlign: 'center', fontSize: 13 }}>
          正在把物品名、规格、单位、品牌型号翻译成{lang === 'id' ? '印尼文' : '英文'}…
        </div>
      )}
      {!autoTranslating && lang !== 'cn' && untranslatedCount(data.items || [], lang) > 0 && (
        <div className="no-print" style={{ background: '#fffbe6', border: '1px solid #ffe58f', color: '#ad6800', padding: '8px 14px', textAlign: 'center', fontSize: 13 }}>
          有 {untranslatedCount(data.items || [], lang)} 行物品自动翻译后还有中文，已禁止导出，请补一下。
          <style>{'@media print { .doc-paper { display: none !important; } }'}</style>
          <Button size="small" type="primary" style={{ marginLeft: 10 }} onClick={() => setTransOpen(true)}>
            现在翻译
          </Button>
        </div>
      )}
      {(lang === 'id' || lang === 'en') && (
        <ItemTranslateModal
          quoteId={Number(id)}
          lang={lang}
          kind={transKind}
          lockLang
          open={transOpen}
          confirmText="确认译名"
          onClose={() => setTransOpen(false)}
          onConfirmed={reloadItems}
        />
      )}
      <div className="doc-toolbar no-print">
        <Button type="primary" size="large" icon={<DownloadOutlined />} loading={exporting} disabled={exportBlocked} onClick={exportPdf}>
          {L('exportPdf')}
        </Button>
        <Segmented
          value={lang}
          onChange={(v) => {
            setLang(v as PrintLang)
            setPrintLang(v as PrintLang)
          }}
          options={PRINT_LANGS.map((o) => ({ label: o.label, value: o.value }))}
        />
        {!data.is_service && (
          <Button size="large" onClick={() => setTermsOpen(true)}>修改条款</Button>
        )}
      </div>
      {docTermUntranslated && (
        <div className="no-print" style={{ background: '#fffbe6', border: '1px solid #ffe58f', color: '#ad6800', padding: '8px 14px', textAlign: 'center', fontSize: 13 }}>
          有条款还没翻译成当前语言，单据上这一条会显示中文。点「修改条款」重新保存一次可再翻译。
        </div>
      )}
      {termsOpen && (
        <DocTermsModal
          quoteId={Number(id)}
          value={{
            payment: docTerms.payment?.cn || '付清全款后发货',
            lead: docTerms.lead?.cn || '现货',
            place: docTerms.place?.cn || placeDef.cn,
          }}
          customerAddress={String(data.invoice_customer_address || data.customer_address || '').trim()}
          placeDefault={placeDef.cn}
          onClose={() => setTermsOpen(false)}
          onSaved={() => { setTermsOpen(false); reloadItems() }}
        />
      )}

      <div className="doc-paper" ref={paperRef}>
        {/* 抬头：左 主体 / 右 定位语 */}
        <div className="i-head">
          <div className="i-head-l">
            <img className="i-logo" src={entityLogo} alt="" onError={hideBrokenImg} />
            <div className="i-org-name">{entityName}</div>
          </div>
          <div className="i-head-r">
            {data.invoice_entity_tax_no ? `NPWP ${data.invoice_entity_tax_no}` : L('companySlogan')}
          </div>
        </div>
        <div className="i-rule" />

        {/* 单号 / 收票方 */}
        <div className="i-title-row">
          <div>
            <div className="i-kind">{L('invoiceLabel')}</div>
            <div className="i-no">{data.invoice_no}</div>
          </div>
          {/* 买方抬头优先用开票时的快照，客户档案后来改名也不影响已开发票 */}
          <div className="i-billto">
            <div className="i-billto-name">
              {data.invoice_customer_name || customer?.company || customer?.name || '-'}
            </div>
            {(data.invoice_customer_tax_no || customer?.tax_no) && (
              <div className="i-billto-sub">
                NPWP {data.invoice_customer_tax_no || customer?.tax_no}
              </div>
            )}
            {(data.invoice_customer_address || customer?.address) && (
              <div className="i-billto-sub">{data.invoice_customer_address || customer?.address}</div>
            )}
            {(data.invoice_customer_phone || customer?.phone) && (
              <div className="i-billto-sub">{data.invoice_customer_phone || customer?.phone}</div>
            )}
          </div>
        </div>

        {/* 日期 */}
        <div className="i-dates">
          <div>
            <span className="k">{L('date')}:</span> <strong>{formatDate(data.invoice_issued_at || '')}</strong>
          </div>
          {data.invoice_due_at && (
            <div>
              <span className="k">{L('dueDate')}:</span> <strong>{formatDate(data.invoice_due_at)}</strong>
            </div>
          )}
        </div>

        {/* 明细：全边框 + 浅灰表头，与报价单同一套版式 */}
        <table className="i-table">
          <thead>
            <tr>
              <th>{L('itemName')}</th>
              <th className="center" style={{ width: 76 }}>{L('colQty')}</th>
              <th className="num" style={{ width: 150 }}>{L('colUnitPrice')}</th>
              <th className="num" style={{ width: 150 }}>{L('colAmount')}</th>
            </tr>
          </thead>
          <tbody>
            {(data.items || []).map((it: any, idx: number) => {
              const name = itemName(it, lang)
              const sub = it.show_brand
                ? [itemBrand(it, lang), itemModel(it, lang), itemSpec(it, lang)].filter(Boolean).join(' · ')
                : itemSpec(it, lang)
              return (
                <tr key={it.id || idx}>
                  <td>
                    {name}
                    {sub && <span className="i-sub"> {sub}</span>}
                  </td>
                  <td className="center">
                    {Number(it.qty).toLocaleString()} {unitText(it.unit, lang)}
                  </td>
                  <td className="num">{sym}{fmt(unitPrice(it))}</td>
                  <td className="num">{sym}{fmt(lineAmount(it))}</td>
                </tr>
              )
            })}
          </tbody>
        </table>

        {/* 合计：右侧窄栏；已付款印章占左边空位（跟着表格走，不用绝对定位免得压到抬头） */}
        <div className="i-totals-wrap">
          {isPaid && <div className="stamp-paid">{L('paid')}</div>}
          <div className="i-totals">
            {isPartial ? (
              <>
                {/* 定金 / 分期（20261125）：先整单（小计、VAT、订单总金额），再这次要付多少、还剩多少。
                    原来只印这次的金额再加税，客户看不到整单总额，比例也是按不含税货款算的 */}
                {hasTax && (
                  <>
                    <div className="i-total-row">
                      <span>{L('subtotal')}</span>
                      <span>{sym}{fmt(fullNet)}</span>
                    </div>
                    <div className="i-total-row">
                      <span>VAT {(taxRate * 100).toFixed((taxRate * 100) % 1 === 0 ? 0 : 2)}%</span>
                      <span>{sym}{fmt(fullGross - fullNet)}</span>
                    </div>
                  </>
                )}
                <div className="i-total-row" style={{ fontWeight: 700, borderTop: '1px solid #d9d9d9', paddingTop: 6 }}>
                  <span>{L('orderTotal')}</span>
                  <span>{sym}{fmt(fullGross)}</span>
                </div>
                <div className="i-grand">
                  <span>{L('depositDue').replace('{p}', pctText(partialPct))}</span>
                  <span className="v">{sym}{fmt(grandTotal)}</span>
                </div>
                {hasTax && (
                  <div className="i-total-row" style={{ fontSize: 11, color: '#8c8c8c' }}>
                    <span>{L('ofWhich')} {sym}{fmt(netAmount)} + VAT {sym}{fmt(taxAmount)}</span>
                    <span />
                  </div>
                )}
                <div className="i-total-row">
                  <span>{L('balanceDue')}</span>
                  <span>{sym}{fmt(fullGross - grandTotal)}</span>
                </div>
              </>
            ) : (
              <>
            {/* 不涉税（税率 0）时，小计和 VAT 两行都不印 */}
            {hasTax && (
              <>
                <div className="i-total-row">
                  <span>{L('subtotal')}</span>
                  <span>{sym}{fmt(netAmount)}</span>
                </div>
                <div className="i-total-row">
                  <span>VAT {(taxRate * 100).toFixed((taxRate * 100) % 1 === 0 ? 0 : 2)}%</span>
                  <span>{sym}{fmt(taxAmount)}</span>
                </div>
              </>
            )}
            <div className="i-grand">
              <span>{L('grandTotal')}</span>
              {/* 价外加税时合计 = 开票金额 + 税，不能再用 total */}
              <span className="v">{sym}{fmt(grandTotal)}</span>
            </div>
              </>
            )}
            {/* PPh 是从合计里往下扣的，所以印在 GRAND TOTAL 之后，再给出客户实际要付的数 */}
            {hasPph && (
              <>
                <div className="i-total-row" style={{ marginTop: 6 }}>
                  <span>{L('pphWithheld')} ({(pphRate * 100).toFixed(0)}%)</span>
                  <span>- {sym}{fmt(pphAmount)}</span>
                </div>
                <div className="i-grand" style={{ borderTopStyle: 'dashed' }}>
                  <span>{L('amountDue')}</span>
                  <span className="v">{sym}{fmt(amountDue)}</span>
                </div>
              </>
            )}
          </div>
        </div>

        {/* 付款信息块：客户直付工厂时不印我方任何银行账号（也不能回落到系统设置的账号） */}
        {isFactory ? (
          <div className="i-pay">
            <div className="i-pay-title">{L('paymentInfo')}</div>
            <div>{L('payToFactory')}</div>
          </div>
        ) : (
        <div className="i-pay">
          <div className="i-pay-title">{L('paymentInfo')}</div>
          <div className="i-pay-kv">
            <span>{L('accountNo')}</span>
            <strong>{data.invoice_bank_account_no || settings.bank_account_no || '-'}</strong>
          </div>
          <div className="i-pay-kv">
            <span>{L('bankLabel')}</span>
            <strong>
              {[data.invoice_bank_name || settings.bank_name, data.invoice_bank_branch]
                .filter(Boolean)
                .join(' · ') || '-'}
            </strong>
          </div>
          <div className="i-pay-kv">
            <span>{L('accountName')}</span>
            <strong>{data.invoice_bank_account_name || settings.bank_account_name || '-'}</strong>
          </div>
          {(data.invoice_bank_swift || settings.bank_swift) && (
            <div className="i-pay-kv">
              <span>SWIFT</span>
              <strong>{data.invoice_bank_swift || settings.bank_swift}</strong>
            </div>
          )}
        </div>
        )}

        {/* 条款 */}
        <div className="i-terms">
          {!data.is_service && <div>* {L(freightKey)}</div>}
          {(data.is_service ? serviceTerms : terms).map((t, i) => (
            <div key={i}>* {termText(t)}</div>
          ))}
          {data.is_service && data.remark && <div style={{ whiteSpace: 'pre-wrap' }}>* {data.remark}</div>}
        </div>

        {/* 页脚 */}
        <div className="i-foot">
          <img className="i-foot-logo" src={entityLogo} alt="" onError={hideBrokenImg} />
          <span>
            {entityName}
            {(data.invoice_entity_phone || settings.company_phone) &&
              ` | ${data.invoice_entity_phone || settings.company_phone}`}
            {(data.invoice_entity_address || settings.company_address) &&
              ` | ${data.invoice_entity_address || settings.company_address}`}
          </span>
        </div>
      </div>
    </div>
  )
}

const BRAND = '#1d57e0'

const styles = `
.doc-page { background: #eef0f4; min-height: 100vh; padding: 24px; font-family: "PingFang SC","Microsoft YaHei",-apple-system,sans-serif; }
/* 悬浮工具栏：贴窗口右侧垂直居中，纸张保持整页居中不被挤 */
.doc-toolbar {
  position: fixed; right: 24px; top: 50%; transform: translateY(-50%); z-index: 10;
  width: 190px; display: flex; flex-direction: column; gap: 10px;
  padding: 14px; background: #fff; border-radius: 12px;
  box-shadow: 0 6px 24px rgba(0,0,0,.12);
}
.doc-toolbar .ant-btn, .doc-toolbar .ant-segmented { width: 100%; }
/* 纸张 820px + 悬浮层 190px + 间距，窄于此就落回纸张上方 */
@media (max-width: 1320px) {
  .doc-toolbar {
    position: static; transform: none; width: 820px; max-width: 100%;
    margin: 0 auto 16px; flex-direction: row; align-items: center;
    justify-content: flex-end; box-shadow: none; background: transparent; padding: 0;
  }
  .doc-toolbar .ant-btn, .doc-toolbar .ant-segmented { width: auto; }
}
/* ===== 纸张：与报价单 QuotePrint 同一套版式（蓝分隔线 + 全边框浅灰表头 + 付款信息块 + 品牌页脚） ===== */
.doc-paper {
  width: 820px; margin: 0 auto; background: #fff; color: #333;
  box-shadow: 0 4px 24px rgba(0,32,96,.10); position: relative;
  padding: 44px 48px 36px; font-size: 13px; line-height: 1.45;
  font-variant-numeric: tabular-nums;
}

.i-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 18px; }
.i-head-l { display: flex; align-items: center; min-width: 0; }
.i-logo { height: 50px; margin-right: 12px; object-fit: contain; }
.i-org-name { font-size: 22px; font-weight: 800; letter-spacing: 1px; line-height: 1.2; }
.i-head-r { font-size: 12px; color: #666; text-align: right; line-height: 1.5; flex-shrink: 0; padding-left: 20px; }
.i-rule { border-top: 2px solid ${BRAND}; margin-bottom: 14px; }

.i-title-row { display: flex; justify-content: space-between; align-items: flex-start; gap: 30px; margin-bottom: 14px; }
.i-kind { font-size: 12px; color: #666; margin-bottom: 2px; }
.i-no { font-size: 20px; font-weight: bold; color: ${BRAND}; }
.i-billto { text-align: right; min-width: 0; }
.i-billto-name { font-size: 15px; font-weight: bold; }
.i-billto-sub { font-size: 12px; color: #888; margin-top: 2px; overflow-wrap: anywhere; }

.i-dates { display: flex; gap: 40px; margin-bottom: 14px; font-size: 13px; color: #555; }
.i-dates .k { color: #666; }

/* 全边框 + 浅灰表头，与报价单 q-table 同一套（原蓝底斑马纹已按 24 号单对齐掉） */
.i-table { width: 100%; border-collapse: collapse; table-layout: fixed; word-break: keep-all; overflow-wrap: anywhere; }
.i-table th, .i-table td { border: 1px solid #333; padding: 8px 10px; text-align: left; vertical-align: top; line-height: 1.45; }
.i-table th { background: #f5f5f5; font-weight: 600; font-size: 14px; }
.i-table td { font-size: 13px; }
.i-table .num { text-align: right; white-space: nowrap; }
.i-table .center { text-align: center; }
.i-sub { color: #888; font-size: 12px; }

.i-totals-wrap { display: flex; justify-content: flex-end; align-items: center; margin-top: 16px; }
.i-totals { width: 360px; }
.i-total-row { display: flex; justify-content: space-between; padding: 6px 0; border-bottom: 1px solid #eee; font-size: 13px; }
.i-grand { display: flex; justify-content: space-between; align-items: baseline; padding: 10px 0 0; font-size: 15px; font-weight: bold; }
.i-grand .v { color: ${BRAND}; }

.i-sign { margin-top: 22px; text-align: right; }
.i-sign-role { font-size: 10.5px; letter-spacing: 1.6px; color: #8c8c8c; }
.i-sign-line { width: 190px; height: 1px; background: #d9d9d9; margin: 40px 0 7px auto; }
.i-sign-name { font-size: 11.5px; color: #595959; }

.i-pay { margin-top: 20px; padding: 12px 14px; background: #fafafa; border: 1px solid #e5e5e5; border-radius: 4px; font-size: 12px; }
.i-pay-title { color: ${BRAND}; font-weight: bold; margin-bottom: 8px; }
.i-pay-kv { display: flex; gap: 8px; line-height: 1.9; }
.i-pay-kv span { color: #999; min-width: 62px; flex-shrink: 0; }
.i-pay-kv strong { color: #333; overflow-wrap: anywhere; }

.i-terms { margin-top: 16px; font-size: 11px; color: #666; line-height: 1.7; }

.i-foot { border-top: 2px solid ${BRAND}; margin-top: 28px; padding-top: 12px; display: flex; align-items: center; gap: 10px; font-size: 13px; color: #666; }
.i-foot-logo { height: 36px; object-fit: contain; }

.stamp-paid { margin: 0 auto 0 24px; transform: rotate(-14deg); border: 3px solid #52c41a; color: #52c41a; font-size: 26px; font-weight: 900; letter-spacing: 3px; padding: 5px 18px; border-radius: 6px; opacity: .8; }

@media print {
  .doc-page { background: #fff; padding: 0; }
  .no-print { display: none !important; }
  .doc-paper { box-shadow: none; width: 100%; padding: 20px; }
  .i-table tr, .i-table thead { page-break-inside: avoid; }
}
`
