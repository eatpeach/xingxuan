import type React from 'react'

/**
 * 从粘贴事件里取文件（20261126）：微信 / 截图工具复制的图片、从文件夹复制的 PDF / Excel 都算。
 * 取到就拦住默认粘贴并返回文件；只是普通文字则返回 null，照常粘进文本框。
 */
export function pastedFile(e: React.ClipboardEvent): File | null {
  const cd = e.clipboardData
  const items = Array.from(cd?.items || [])
  // 从 Excel / Word 复制表格时，剪贴板里既有文字又带一张表格截图 —— 这种按文字处理，别当成图片去识别
  const types = Array.from(cd?.types || [])
  if ((cd?.getData('text/plain') || '').trim() && (types.includes('text/html') || types.includes('text/rtf'))) return null
  const it = items.find((x) => x.kind === 'file')
  const f = it?.getAsFile()
  if (!f) return null
  e.preventDefault()
  // 截图粘贴进来文件名都是 image.png，补个时间免得看不出是哪张
  const ext = (f.type.split('/')[1] || 'png').replace('jpeg', 'jpg')
  return f.name && f.name !== 'image.png' ? f : new File([f], `粘贴的图片-${Date.now()}.${ext}`, { type: f.type })
}
