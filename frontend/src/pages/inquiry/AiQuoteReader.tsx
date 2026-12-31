import React, { useEffect, useRef, useState } from 'react'
import { Alert, Button, Image, Input, Modal, Space, Typography, Upload, message } from 'antd'
import { PictureOutlined } from '@ant-design/icons'
import { api } from '../../api'
import { pastedFile } from '../../utils/pastedFile'

/**
 * 识别供应商报价单，自动填成本价（20261230）。「代录入报价」和「指定供应商」两个窗口共用。
 *
 * 只负责识别和说明结果，不存任何东西：对上的行交给 onRead，由外面填进表里。
 * 后端（includes/ai_read.php）让两个模型各读一遍再逐行核对，拿不准的行放在 doubts 里 ——
 * 外面必须把这些行标黄（DoubtLine + rowClassName="ai-doubt"），保存前用 confirmDoubts 再提醒一次。
 */

export interface AiQuoteItem {
  inquiry_item_id: number
  supplier_price: number
  brand: string
  model: string
  lead_time: string
  remark: string
  /** 报价单上的原文 */
  src?: string
  src_price?: string
  src_unit?: string
  src_qty?: string
}

export interface AiQuoteResult {
  items: AiQuoteItem[]
  /** 按询价行 id：这一行哪里拿不准 */
  doubts: Record<number, string[]>
  remark: string
}

interface Summary {
  matched: number
  total: number
  doubtRows: number
  notes: string[]
  unmatched: any[]
  okText: string
}

const num = (n: any) => Number(n || 0).toLocaleString('en-US', { maximumFractionDigits: 2 })

export default function AiQuoteReader({
  inquiryId,
  onRead,
  rows = 4,
}: {
  inquiryId: number
  onRead: (r: AiQuoteResult) => void
  /** 粘贴框几行高 */
  rows?: number
}) {
  const [text, setText] = useState('')
  const [busy, setBusy] = useState(false)
  const [sec, setSec] = useState(0)
  const [sum, setSum] = useState<Summary | null>(null)
  /** 刚识别的那张图，标黄的行可以点开对着看 */
  const [pic, setPic] = useState('')
  const alive = useRef(true)
  useEffect(() => {
    alive.current = true
    return () => {
      alive.current = false
    }
  }, [])
  useEffect(() => () => void (pic && URL.revokeObjectURL(pic)), [pic])
  // 识别要几十秒，数着秒让人知道没卡住
  useEffect(() => {
    if (!busy) return
    setSec(0)
    const t = window.setInterval(() => setSec((s) => s + 1), 1000)
    return () => window.clearInterval(t)
  }, [busy])

  const run = async (fill: (fd: FormData) => Promise<void> | void) => {
    setBusy(true)
    setSum(null)
    try {
      const fd = new FormData()
      await fill(fd)
      fd.append('inquiry_id', String(inquiryId))
      const res = await api.upload('aiParseSupplierQuoteForInquiry', fd)
      if (!alive.current) return
      const items: AiQuoteItem[] = res.items || []
      // PHP 的空数组传过来是 []，有内容时是 {id: [...]}
      const doubts: Record<number, string[]> = Array.isArray(res.doubts) ? {} : res.doubts || {}
      const notes: string[] = [...(res.notes || [])]
      if (res.fallback_model) notes.push(`平时用的识别模型这次没用上，改用 ${res.fallback_model} 识别的，多核对一眼`)
      const okText = res.total_ok
        ? `各行加起来和报价单上的总价 ${num(res.subtotal)} 一致`
        : res.mode === 'table'
          ? '表格是逐行直接读的'
          : res.info?.check_model
            ? '两个模型各读一遍，读出来的一样'
            : ''
      setSum({
        matched: items.length,
        total: res.total_inquiry_items || 0,
        doubtRows: Object.keys(doubts).length,
        notes,
        unmatched: res.unmatched || [],
        okText,
      })
      if (!items.length) {
        message.warning('没认出能对上的行')
        return
      }
      onRead({ items, doubts, remark: String(res.remark || '') })
    } catch (e: any) {
      message.error(e?.response?.data?.message || e?.message || '识别失败')
    } finally {
      if (alive.current) setBusy(false)
    }
  }

  const readFile = (file: File) => {
    if (busy) return void message.info('上一张还在识别，等它完成再来')
    if (file.size > 30 * 1024 * 1024) return void message.error('文件不能超过 30MB')
    setPic(file.type.startsWith('image/') ? URL.createObjectURL(file) : '')
    run(async (fd) => {
      const { appendFilesToForm } = await import('../../utils/pdfToImages')
      await appendFilesToForm(fd, file).catch((e: any) => {
        throw new Error('文件打不开：' + (e?.message || ''))
      })
    })
  }

  return (
    <div>
      <div style={{ background: '#f0f5ff', padding: 12, borderRadius: 6, borderLeft: '3px solid #1d57e0' }}>
        <Space wrap size={10}>
          <Typography.Text strong style={{ color: '#1d57e0' }}>识别供应商报价单，自动填成本价</Typography.Text>
          <Upload accept="image/*,.pdf,.xlsx,.csv,.txt" showUploadList={false} beforeUpload={(f) => { readFile(f); return false }}>
            <Button size="small" type="primary" ghost icon={<PictureOutlined />} loading={busy}>
              {busy ? '正在识别' : '上传图片 / PDF / Excel'}
            </Button>
          </Upload>
          {busy && (
            <span style={{ fontSize: 12, color: '#595959' }}>两个模型各读一遍，一般十几秒，已经 {sec} 秒</span>
          )}
        </Space>
        <Input.TextArea
          rows={rows}
          value={text}
          onChange={(e) => setText(e.target.value)}
          onPaste={(e) => {
            const f = pastedFile(e)
            if (f) readFile(f)
          }}
          placeholder={'在这里直接粘贴：微信里复制的图片、截图（Ctrl+V 后自动识别），或者供应商发的文字、从 Excel 复制的表格。有 Excel / PDF 就直接传文件，比拍照准'}
          style={{ marginTop: 8 }}
        />
        {text.trim() !== '' && (
          <div style={{ marginTop: 6, textAlign: 'right' }}>
            <Button size="small" type="primary" loading={busy} onClick={() => { setPic(''); run((fd) => fd.append('text', text.trim())) }}>
              识别粘贴的文字
            </Button>
          </div>
        )}
      </div>

      {sum && (
        <Alert
          style={{ marginTop: 10 }}
          showIcon
          type={sum.doubtRows || sum.notes.length || sum.unmatched.length ? 'warning' : 'success'}
          message={
            `对上 ${sum.matched} / ${sum.total} 行` +
            (sum.doubtRows ? `，其中 ${sum.doubtRows} 行拿不准，下面标黄了，对着报价单看一眼` : sum.okText ? `，${sum.okText}` : '')
          }
          action={<PicLink url={pic} />}
          description={
            sum.notes.length || sum.unmatched.length ? (
              <ul style={{ margin: 0, paddingLeft: 18 }}>
                {sum.notes.map((n, i) => (
                  <li key={i}>{n}</li>
                ))}
                {sum.unmatched.length > 0 && (
                  <li>
                    报价单上有 {sum.unmatched.length} 行没对上询价单，需要的话手填：
                    {sum.unmatched
                      .slice(0, 8)
                      .map((u) => `${[u.product_name, u.spec].filter(Boolean).join(' ')}${u.supplier_price ? ` ${num(u.supplier_price)}` : ''}${u.unit ? ` / ${u.unit}` : ''}`)
                      .join('；')}
                    {sum.unmatched.length > 8 ? ' 等' : ''}
                  </li>
                )}
              </ul>
            ) : undefined
          }
        />
      )}
    </div>
  )
}

/** 「看原图」：点开就能放大、拖着看 */
export function PicLink({ url }: { url: string }) {
  const [open, setOpen] = useState(false)
  if (!url) return null
  return (
    <>
      <a onClick={() => setOpen(true)}>看原图</a>
      <Image src={url} style={{ display: 'none' }} preview={{ visible: open, onVisibleChange: setOpen, zIndex: 10020 }} />
    </>
  )
}

const same = (s: string) => s.toLowerCase().replace(/[\s·*×x\-—_()（）,，.]/g, '')

/** 报价单上这一行原来怎么写的：写法和询价单不一样（印尼语、别名）、或者标黄的行才显示，好让人一眼核对有没有对错行 */
export function SrcLine({ it, name, doubt }: { it?: AiQuoteItem; name: string; doubt?: string[] }) {
  if (!it?.src || (!doubt?.length && same(it.src) === same(name))) return null
  return (
    <div style={{ fontSize: 12, lineHeight: 1.5, color: '#8c8c8c' }}>
      报价单上写的：{[it.src, [it.src_qty, it.src_unit].filter(Boolean).join(' '), it.src_price && `单价 ${it.src_price}`].filter(Boolean).join(' · ')}
    </div>
  )
}

/** 标黄的行下面那几句话：哪里拿不准，看过了点一下就不标了 */
export function DoubtLine({ doubt, onSeen }: { doubt?: string[]; onSeen: () => void }) {
  if (!doubt?.length) return null
  return (
    <div style={{ fontSize: 12, lineHeight: 1.5, color: '#ad6800', marginTop: 2 }}>
      {doubt.map((d, i) => (
        <div key={i}>⚠ {d}</div>
      ))}
      <a onClick={onSeen} style={{ fontSize: 12 }}>看过了，没问题</a>
    </div>
  )
}

/** 保存前：还有标黄的行没看过就问一句。没有就直接往下走 */
export function confirmDoubts(count: number, go: () => void) {
  if (count <= 0) return go()
  Modal.confirm({
    title: `还有 ${count} 行标黄的没看过`,
    content: '这些行 AI 拿不准，单价或单位可能是错的。对着报价单看一眼再保存。',
    okText: '看过了，保存',
    cancelText: '再看看',
    zIndex: 10010,
    onOk: go,
  })
}
