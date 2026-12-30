import { useCallback, useEffect, useMemo, useState } from 'react'
import { useParams } from 'react-router-dom'
import { Button, Checkbox, Image, Input, Modal, Spin, message } from 'antd'
import dayjs from 'dayjs'
import { api } from '../api'
import { GpsMap, LalamoveMap } from '../components/DriverMap'

/**
 * 客户进度页 /p/track/:token（20261218）—— 免登录，发给客户的链接
 *
 * 报价 → 付款 → 备货 → 配送 → 签收，像淘宝 / 拼多多的订单物流。中文 / 印尼语切换。
 * 数据全部来自 publicTrack，后端已经去掉成本、毛利、供应商、内部备注（见 backend/api/handlers/track.php 文件头）。
 */

type Lang = 'zh' | 'id'
const T: Record<string, [string, string]> = {
  title: ['订单进度', 'Status Pesanan'],
  quote: ['报价', 'Penawaran'], payment: ['付款', 'Pembayaran'], prepare: ['备货', 'Persiapan'],
  delivery: ['配送', 'Pengiriman'], signed: ['签收', 'Diterima'],
  s_preparing: ['备货中', 'Sedang disiapkan'], s_loaded: ['已装车', 'Sudah dimuat'], s_departed: ['运输中', 'Dalam perjalanan'],
  s_arrived: ['已到达', 'Sudah sampai'], s_signed: ['已签收', 'Sudah diterima'],
  now_quote: ['正在为您报价', 'Kami sedang menyiapkan penawaran harga'],
  now_quote_part: ['部分货品已报价，其余还在询价', 'Sebagian barang sudah ada harga, sisanya masih ditanyakan'],
  now_pay: ['报价已发出，等待付款', 'Penawaran sudah dikirim, menunggu pembayaran'],
  now_ordered: ['订单已生成，等待付款确认', 'Pesanan sudah dibuat, menunggu konfirmasi pembayaran'],
  now_prepare: ['已确认收款，正在备货', 'Pembayaran diterima, barang sedang disiapkan'],
  now_delivery: ['货物正在配送中', 'Barang sedang dalam pengiriman'],
  now_done: ['全部货物已签收，感谢您的信任', 'Semua barang sudah diterima. Terima kasih!'],
  expected: ['预计交付', 'Perkiraan tiba'],
  shipments: ['发货信息', 'Info Pengiriman'], driver: ['司机', 'Sopir'], plate: ['车牌', 'Plat'],
  loc_now: ['司机现在的位置', 'Posisi sopir saat ini'], loc_upd: ['位置更新于', 'Lokasi diperbarui'],
  loc_open: ['用谷歌地图打开', 'Buka di Google Maps'], loc_loading: ['地图加载中…', 'Memuat peta…'],
  loc_live_tip: ['车的图标就是司机，由 Lalamove 实时更新。地图上显示 “This order has been completed”，就是已经送到了。',
    'Ikon kendaraan adalah posisi sopir, diperbarui langsung oleh Lalamove. Jika muncul “Pesanan ini telah diselesaikan”, barang sudah sampai.'],
  loc_near: ['车辆刚出发，稍后显示位置', 'Truk baru berangkat, lokasi akan tampil sebentar lagi'],
  loc_none: ['司机还没有开启位置共享', 'Sopir belum membagikan lokasi'],
  sign_btn: ['确认收货', 'Konfirmasi terima barang'], sign_title: ['确认收货', 'Konfirmasi Terima Barang'],
  sign_name: ['签收人姓名', 'Nama penerima'], sign_issue: ['有少货或破损', 'Ada barang kurang / rusak'],
  sign_note: ['备注（少了什么、哪里破损）', 'Catatan (barang apa yang kurang / rusak)'],
  sign_ok: ['已确认收货，谢谢！', 'Terima kasih, penerimaan sudah dikonfirmasi'],
  signed_by: ['签收人', 'Diterima oleh'], items: ['货品清单', 'Daftar Barang'], priced: ['已报价', 'Sudah ada harga'],
  pricing: ['报价中', 'Menunggu harga'], unit_price: ['单价', 'Harga'], amount: ['金额', 'Jumlah'],
  subtotal: ['小计', 'Subtotal'], tax: ['税 VAT', 'PPN'], total: ['合计', 'Total'], quote_no: ['报价单', 'No. Penawaran'],
  adjusting: ['报价正在调整，以跟单最新发给您的为准', 'Penawaran sedang diperbarui, ikuti yang terbaru dari kami'],
  freight: ['运费', 'Ongkos kirim'], incl_tax: ['已含 VAT', 'Sudah termasuk PPN'], fr_sep: ['运费已单独列出', 'Ongkir dicantumkan terpisah'],
  fr_in: ['运费已含在单价内', 'Ongkir sudah termasuk harga'], fr_absorb: ['免运费', 'Gratis ongkir'], fr_collect: ['运费到付', 'Ongkir dibayar di tempat'],
  pay_wait: ['等待付款', 'Menunggu pembayaran'], pay_done: ['已确认收款', 'Pembayaran diterima'],
  pay_none: ['报价确认后生成订单', 'Pesanan dibuat setelah penawaran disetujui'],
  ev_photo: ['照片', 'Foto'], ev_by_driver: ['司机', 'Sopir'], ev_by_staff: ['客服', 'Admin'], ev_by_customer: ['您', 'Anda'],
  refresh: ['刷新', 'Muat ulang'], help: ['如有问题，请直接联系您的专属跟单。', 'Ada pertanyaan? Hubungi admin kami.'],
  invalid: ['链接无效或已失效，请联系跟单获取新链接', 'Link tidak valid. Silakan minta link baru ke admin kami.'],
  ago_min: ['分钟前', 'menit lalu'], ago_h: ['小时前', 'jam lalu'], just: ['刚刚', 'baru saja'],
}
const STEPS = ['quote', 'payment', 'prepare', 'delivery', 'signed'] as const

function getLang(): Lang {
  try { const l = localStorage.getItem('track_lang'); if (l === 'zh' || l === 'id') return l } catch { /* 无痕模式 */ }
  return (navigator.language || '').toLowerCase().startsWith('zh') ? 'zh' : 'id'
}

export default function TrackPage() {
  const { token = '' } = useParams()
  const [lang, setLang] = useState<Lang>(getLang)
  const t = (k: string) => (T[k] ? T[k][lang === 'zh' ? 0 : 1] : k)
  const [data, setData] = useState<any>(null)
  const [err, setErr] = useState('')
  const [loading, setLoading] = useState(true)
  const [signFor, setSignFor] = useState<any>(null)

  const load = useCallback(() => {
    api.get('publicTrack', { token })
      .then((r: any) => { setData(r.data); setErr('') })
      .catch(() => setErr('invalid'))
      .finally(() => setLoading(false))
  }, [token])
  useEffect(load, [load])
  // 有车在路上就半分钟刷新一次。自己刷新的不算「客户打开过」；手机一时没网就留着上一次的内容，不弹错、不变成「链接无效」
  const onRoad = !!data?.shipments?.some((s: any) => s.status === 'departed')
  useEffect(() => {
    if (!onRoad) return
    const poll = () => {
      if (document.hidden) return
      fetch(`/api/handler.php?action=publicTrack&poll=1&token=${encodeURIComponent(token)}`)
        .then(async (r) => {
          if (r.status === 404) { setErr('invalid'); return }
          const j = await r.json()
          if (j?.success && j.data) setData(j.data)
        })
        .catch(() => {})
    }
    const id = setInterval(poll, 30000)
    document.addEventListener('visibilitychange', poll)
    return () => { clearInterval(id); document.removeEventListener('visibilitychange', poll) }
  }, [onRoad, token])
  useEffect(() => { try { localStorage.setItem('track_lang', lang) } catch { /* ignore */ } document.title = `${t('title')} · ${data?.company || ''}` }, [lang, data])

  const money = (n: number, cur = 'IDR') => {
    const s = Math.round(n).toLocaleString(lang === 'id' ? 'id-ID' : 'en-US')
    return cur === 'CNY' ? `¥ ${s}` : `Rp ${s}`
  }
  const ago = (at: string) => {
    if (!at || !data?.now) return ''
    const m = Math.max(0, dayjs(data.now).diff(dayjs(at), 'minute'))
    if (m < 1) return t('just')
    if (m < 60) return `${m} ${t('ago_min')}`
    return `${Math.floor(m / 60)} ${t('ago_h')}`
  }

  const headline = useMemo(() => {
    if (!data) return ''
    const st = data.steps
    if (st.signed === 'done') return t('now_done')
    if (st.delivery === 'current') return t('now_delivery')
    if (st.prepare === 'current') return t('now_prepare')
    if (st.payment === 'current') return data.payment.ordered ? t('now_ordered') : t('now_pay')
    return data.quote ? t('now_quote_part') : t('now_quote')
  }, [data, lang])

  if (loading) return <div className="tk-center"><style>{css}</style><Spin size="large" /></div>
  if (err || !data) return <div className="tk-center"><style>{css}</style><div className="tk-err">{t('invalid')}</div></div>

  const q = data.quote
  const cur = q?.currency || 'IDR'
  return (
    <div className="tk">
      <style>{css}</style>
      <header>
        <div className="top">
          <b>{data.company}</b>
          <div className="lang">
            <button className={lang === 'zh' ? 'on' : ''} onClick={() => setLang('zh')}>中文</button>
            <button className={lang === 'id' ? 'on' : ''} onClick={() => setLang('id')}>Bahasa</button>
          </div>
        </div>
        <div className="sub">{t('title')} · {data.inquiry.no}</div>
        <h1>{data.inquiry.title || data.inquiry.no}</h1>
        <div className="now">{headline}</div>
        {data.inquiry.expected_at && data.steps.signed !== 'done' && (
          <div className="exp">{t('expected')}：{dayjs(data.inquiry.expected_at).format('YYYY-MM-DD')}</div>
        )}
        <ol className="steps">
          {STEPS.map((k, i) => (
            <li key={k} className={data.steps[k]}>
              <span className="dot">{data.steps[k] === 'done' ? '✓' : i + 1}</span>
              <span className="lbl">{t(k)}</span>
            </li>
          ))}
        </ol>
      </header>

      <main>
        {data.shipments.length > 0 && (
          <section>
            <h2>{t('shipments')}</h2>
            {data.shipments.map((s: any) => (
              <div className="card ship" key={s.id}>
                <div className="row1">
                  <b>{s.title}</b>
                  <span className={'chip ' + s.status}>{t('s_' + s.status)}</span>
                </div>
                {s.items_text && <div className="muted pre">{s.items_text}</div>}
                {(s.driver_name || s.plate_no) && (
                  <div className="drv">
                    {s.driver_name && <span>{t('driver')}：{s.driver_name}</span>}
                    {s.plate_no && <span className="plate">{s.plate_no}</span>}
                    {s.vehicle && <span className="muted">{s.vehicle}</span>}
                    {s.driver_phone && <a href={`tel:${s.driver_phone}`}>📞 {s.driver_phone}</a>}
                  </div>
                )}
                {s.eta_text && s.status !== 'signed' && <div className="muted">{t('expected')}：{s.eta_text}</div>}
                {s.status === 'departed' && (
                  s.live_map ? (
                    <div className="map">
                      <div className="h"><b>📍 {t('loc_now')}</b></div>
                      <LalamoveMap url={s.live_map} lang={lang} loading={t('loc_loading')} title={t('loc_now')} />
                      <div className="muted small">{t('loc_live_tip')}</div>
                    </div>
                  ) : s.location ? (
                    <div className="map">
                      <div className="h"><b>📍 {t('loc_now')}</b><span className="muted small">{t('loc_upd')} {ago(s.location.at)}</span></div>
                      <GpsMap lat={s.location.lat} lng={s.location.lng} lang={lang} loading={t('loc_loading')} title={t('loc_now')} />
                      <a className="small" href={`https://www.google.com/maps?q=${s.location.lat},${s.location.lng}`} target="_blank" rel="noreferrer">{t('loc_open')}</a>
                    </div>
                  ) : <div className="loc off">📍 {t(s.location_hidden_reason === 'no_signal' ? 'loc_none' : 'loc_near')}</div>
                )}
                {s.status === 'signed' && (
                  <div className={'signed' + (s.sign_issue ? ' issue' : '')}>
                    {t('signed_by')}：{s.signed_name} · {dayjs(s.signed_at).format('MM-DD HH:mm')}
                    {s.sign_note && <div>{s.sign_note}</div>}
                  </div>
                )}
                <ul className="tl">
                  {[...s.events].reverse().map((e: any) => (
                    <li key={e.id}>
                      <span className="at">{dayjs(e.at).format('MM-DD HH:mm')}</span>
                      <span className="what">
                        {e.kind === 'photo' ? t('ev_photo') : e.status ? t('s_' + e.status) : ''}
                        {e.note && <span className="note">{e.kind === 'status' || e.kind === 'note' ? (e.status ? ' · ' : '') + e.note : ''}</span>}
                        <span className="by"> · {t('ev_by_' + e.actor)}</span>
                        {e.photo && <div className="ph"><Image src={e.photo} width={96} height={96} style={{ objectFit: 'cover', borderRadius: 6 }} /></div>}
                      </span>
                    </li>
                  ))}
                </ul>
                {['departed', 'arrived'].includes(s.status) && (
                  <Button type="primary" block size="large" onClick={() => setSignFor(s)}>{t('sign_btn')}</Button>
                )}
              </div>
            ))}
          </section>
        )}

        <section>
          <h2>{t('payment')}</h2>
          <div className="card">
            {data.payment.paid ? (
              <div className="ok">✓ {t('pay_done')} · {dayjs(data.payment.paid_at).format('YYYY-MM-DD')}</div>
            ) : q ? <div className="wait">{t('pay_wait')}</div> : <div className="muted">{t('pay_none')}</div>}
          </div>
        </section>

        <section>
          <h2>{t('items')}{q && <span className="muted small"> · {t('quote_no')} {q.no}</span>}</h2>
          {q?.adjusting && <div className="note-box">{t('adjusting')}</div>}
          <div className="card items">
            {data.items.map((it: any, i: number) => (
              <div className="it" key={i}>
                <div className="l">
                  <div><b>{it.name}</b> {it.spec && <span className="muted">{it.spec}</span>}</div>
                  <div className="muted small">{it.qty} {it.unit}{it.priced ? ` × ${money(it.price, cur)}` : ''}</div>
                </div>
                <div className="r">
                  {it.priced ? <b>{money(it.amount, cur)}</b> : <span className="chip preparing">{t('pricing')}</span>}
                </div>
              </div>
            ))}
            {/* 运费单独列一行（20261230） */}
            {q && Number(q.freight) > 0 && (
              <div className="it">
                <div className="l"><b>{t('freight')}</b></div>
                <div className="r"><b>{money(q.freight, cur)}</b></div>
              </div>
            )}
            {q && (
              <div className="sum">
                {q.tax_rate > 0 && !q.tax_included && <div><span>{t('subtotal')}</span><span>{money(q.total, cur)}</span></div>}
                {q.tax_rate > 0 && !q.tax_included && <div><span>{t('tax')} {+(q.tax_rate * 100).toFixed(2)}%</span><span>{money(q.tax, cur)}</span></div>}
                <div className="g"><span>{t('total')}</span><span>{money(q.grand_total, cur)}</span></div>
                {q.tax_rate > 0 && q.tax_included && <div className="muted small"><span>{t('incl_tax')} {+(q.tax_rate * 100).toFixed(2)}%</span><span>{money(q.tax, cur)}</span></div>}
                <div className="muted small">{t(q.freight_mode === 'in_price' ? 'fr_in' : q.freight_mode === 'separate' ? 'fr_sep' : q.freight_mode === 'absorb' ? 'fr_absorb' : 'fr_collect')}</div>
              </div>
            )}
          </div>
        </section>

        <footer>
          <Button onClick={() => { setLoading(true); load() }}>{t('refresh')}</Button>
          <div className="muted small">{t('help')}</div>
        </footer>
      </main>

      <SignModal ship={signFor} token={token} t={t} onClose={() => setSignFor(null)} onDone={() => { setSignFor(null); message.success(t('sign_ok')); load() }} />
    </div>
  )
}

function SignModal({ ship, token, t, onClose, onDone }: { ship: any; token: string; t: (k: string) => string; onClose: () => void; onDone: () => void }) {
  const [name, setName] = useState('')
  const [issue, setIssue] = useState(false)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  useEffect(() => { if (ship) { setIssue(false); setNote('') } }, [ship])
  return (
    <Modal open={!!ship} title={t('sign_title')} onCancel={onClose} okText={t('sign_btn')} confirmLoading={busy}
      okButtonProps={{ disabled: !name.trim() || (issue && !note.trim()) }}
      onOk={() => {
        setBusy(true)
        api.post('publicTrackSign', { token, shipment_id: ship.id, name, issue: issue ? 1 : 0, note })
          .then(onDone).catch(() => {}).finally(() => setBusy(false))
      }}>
      <div style={{ display: 'grid', gap: 12 }}>
        <div><div style={{ marginBottom: 4 }}>{t('sign_name')}</div><Input size="large" value={name} onChange={(e) => setName(e.target.value)} maxLength={60} /></div>
        <Checkbox checked={issue} onChange={(e) => setIssue(e.target.checked)}>{t('sign_issue')}</Checkbox>
        {issue && <Input.TextArea rows={3} value={note} onChange={(e) => setNote(e.target.value)} placeholder={t('sign_note')} maxLength={500} />}
      </div>
    </Modal>
  )
}

const css = `
.tk{min-height:100vh;background:#f2f4f7;color:#1f2329;font:15px/1.5 -apple-system,"PingFang SC","Microsoft YaHei",Roboto,sans-serif}
.tk-center{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:#f2f4f7}
.tk-err{max-width:360px;text-align:center;color:#555;font-size:16px}
.tk header{background:linear-gradient(160deg,#0f3d8c,#1664d9);color:#fff;padding:14px 16px 18px}
.tk .top{display:flex;justify-content:space-between;align-items:center;max-width:720px;margin:0 auto}
.tk .lang{display:flex;background:rgba(255,255,255,.15);border-radius:16px;padding:2px}
.tk .lang button{border:0;background:none;color:#fff;padding:4px 10px;border-radius:14px;font-size:13px;cursor:pointer;min-height:32px}
.tk .lang button.on{background:#fff;color:#1664d9;font-weight:600}
.tk header .sub,.tk header h1,.tk header .now,.tk header .exp,.tk .steps{max-width:720px;margin-left:auto;margin-right:auto}
.tk header .sub{margin-top:14px;opacity:.75;font-size:13px}
.tk header h1{color:#fff;font-size:22px;line-height:1.25;margin:2px auto 10px}
.tk header .now{font-size:17px;font-weight:600}
.tk header .exp{opacity:.85;font-size:13px;margin-top:2px}
.tk .steps{list-style:none;padding:0;display:flex;margin-top:16px}
.tk .steps li{flex:1;display:flex;flex-direction:column;align-items:center;position:relative;font-size:12px;opacity:.6}
.tk .steps li:not(:last-child)::after{content:"";position:absolute;top:13px;left:calc(50% + 15px);right:calc(-50% + 15px);height:2px;background:rgba(255,255,255,.35)}
.tk .steps li.done:not(:last-child)::after{background:#fff}
.tk .steps .dot{width:28px;height:28px;border-radius:50%;border:2px solid rgba(255,255,255,.6);display:flex;align-items:center;justify-content:center;font-weight:700;margin-bottom:4px}
.tk .steps li.done,.tk .steps li.current{opacity:1}
.tk .steps li.done .dot{background:#fff;color:#1664d9;border-color:#fff}
.tk .steps li.current .dot{background:#ffb020;border-color:#ffb020;color:#fff;box-shadow:0 0 0 4px rgba(255,176,32,.3)}
.tk main{max-width:720px;margin:0 auto;padding:12px 12px 32px}
.tk h2{font-size:16px;margin:14px 4px 8px}
.tk .card{background:#fff;border-radius:12px;padding:14px;margin-bottom:10px;box-shadow:0 1px 2px rgba(0,0,0,.04)}
.tk .muted{color:#8a8f99}.tk .small{font-size:12px}.tk .pre{white-space:pre-wrap}
.tk .row1{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:4px}
.tk .chip{font-size:12px;padding:2px 8px;border-radius:10px;background:#eef1f5;color:#555;white-space:nowrap}
.tk .chip.departed{background:#e6f0ff;color:#1664d9}.tk .chip.arrived{background:#fff4e0;color:#c77700}
.tk .chip.signed{background:#e8f7ee;color:#18884a}.tk .chip.preparing{background:#f3f3f3;color:#888}
.tk .drv{display:flex;flex-wrap:wrap;gap:6px 12px;align-items:center;margin:8px 0}
.tk .plate{background:#1f2329;color:#fff;font-weight:700;padding:1px 8px;border-radius:4px;letter-spacing:1px}
.tk .loc{border-radius:8px;padding:10px 12px;margin:8px 0}
.tk .loc.off{background:#f6f7f9;color:#8a8f99}
.tk .map{margin:10px 0 14px}
.tk .map .h{display:flex;justify-content:space-between;align-items:baseline;gap:8px;margin-bottom:6px;color:#1664d9}
.tk .map>.small{display:block;margin-top:6px}
.tk .signed{background:#e8f7ee;color:#18884a;border-radius:8px;padding:8px 12px;margin:8px 0}
.tk .signed.issue{background:#fff1f0;color:#c4302b}
.tk .tl{list-style:none;padding:0;margin:10px 0}
.tk .tl li{display:flex;gap:10px;padding:6px 0 6px 14px;border-left:2px solid #e4e7ec;position:relative;font-size:13px}
.tk .tl li::before{content:"";position:absolute;left:-6px;top:11px;width:10px;height:10px;border-radius:50%;background:#c9ced6}
.tk .tl li:first-child::before{background:#1664d9}
.tk .tl .at{color:#8a8f99;white-space:nowrap;font-variant-numeric:tabular-nums}
.tk .tl .by{color:#b0b5bd}.tk .tl .ph{margin-top:6px}
.tk .ok{color:#18884a;font-weight:600}.tk .wait{color:#c77700;font-weight:600}
.tk .note-box{background:#fff8e6;color:#8a5a00;border-radius:8px;padding:8px 12px;margin-bottom:8px;font-size:13px}
.tk .items .it{display:flex;justify-content:space-between;gap:10px;padding:10px 0;border-bottom:1px solid #f0f1f3}
.tk .items .it:last-of-type{border-bottom:0}
.tk .items .r{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
.tk .sum{border-top:1px solid #e4e7ec;margin-top:6px;padding-top:8px}
.tk .sum>div{display:flex;justify-content:space-between;padding:2px 0;font-variant-numeric:tabular-nums}
.tk .sum .g{font-size:17px;font-weight:700;color:#d4380d}
.tk footer{text-align:center;margin-top:18px;display:grid;gap:8px;justify-items:center}
`
