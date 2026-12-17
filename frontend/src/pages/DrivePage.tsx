import { useCallback, useEffect, useRef, useState } from 'react'
import { useParams } from 'react-router-dom'
import { Button, Image, Input, Spin, message } from 'antd'
import dayjs from 'dayjs'
import { api } from '../api'

/**
 * 司机发货页 /p/drive/:token（20261218）—— 免登录，发给供应商 / 司机
 *
 * 填车牌、点进度（装好了 → 出发 → 到了）、共享位置、拍照。不用装 App，默认印尼语。
 * 发车前拍的照片只有我们自己看得到；出发以后拍的（到货、卸货）客户也看得到。
 * 位置只在这个页面开着的时候上报（手机锁屏 / 切到别的 App 就停了），所以页面上一直提醒司机别关。
 */

type Lang = 'id' | 'zh'
const T: Record<string, [string, string]> = {
  head: ['Pengiriman', '发货'], items: ['Muatan', '装的货'], dest: ['Alamat tujuan', '送货地址'], map: ['Buka di Google Maps', '用 Google 地图导航'],
  info: ['Data sopir & kendaraan', '司机和车辆'], name: ['Nama sopir', '司机姓名'], phone: ['No. HP', '电话'],
  plate: ['Nomor plat', '车牌号'], vehicle: ['Jenis kendaraan (CDD, pickup, dll)', '车型（CDD、皮卡等）'], save: ['Simpan', '保存'],
  progress: ['Status', '进度'], b_loaded: ['✅ Barang sudah dimuat', '✅ 货已装好'], b_departed: ['🚚 Berangkat sekarang', '🚚 现在出发'],
  b_arrived: ['📍 Sudah sampai tujuan', '📍 已到达'], s_preparing: ['Menunggu dimuat', '等待装货'], s_loaded: ['Sudah dimuat', '已装车'],
  s_departed: ['Dalam perjalanan', '运输中'], s_arrived: ['Sudah sampai', '已到达'], s_signed: ['Sudah diterima pelanggan', '客户已签收'],
  s_cancelled: ['Dibatalkan', '已取消'],
  loc: ['Lokasi', '位置'], loc_on: ['Mulai bagikan lokasi', '开始共享位置'], loc_off: ['Berhenti', '停止'],
  loc_sending: ['Lokasi aktif · terakhir terkirim', '位置共享中 · 最后上报'], loc_keep: ['Jangan tutup halaman ini selama perjalanan. Lokasi berhenti kalau layar dikunci.', '路上请不要关掉这个页面；锁屏后位置会停止上报。'],
  loc_denied: ['Izin lokasi ditolak. Aktifkan lokasi di pengaturan browser.', '没有位置权限，请在浏览器设置里打开定位。'],
  photo: ['Foto', '照片'], take: ['📷 Ambil foto', '📷 拍照'], photo_hint: ['Foto sebelum berangkat (muat barang) hanya untuk admin. Foto setelah berangkat (bongkar / serah terima) dilihat pelanggan.', '出发前拍的（装货）只给公司看；出发后拍的（卸货、交货）客户也看得到。'],
  need_plate: ['Isi nomor plat dulu, lalu tekan Simpan', '先填车牌号并保存'], saved: ['Tersimpan', '已保存'], uploaded: ['Foto terkirim', '照片已上传'],
  done: ['Pengiriman ini sudah selesai. Terima kasih!', '这车货已经结束，谢谢！'], invalid: ['Link tidak valid', '链接无效'],
}
const FLOW = ['loaded', 'departed', 'arrived'] as const
const RANK: Record<string, number> = { preparing: 0, loaded: 1, departed: 2, arrived: 3, signed: 4 }

/** 手机照片动辄 5MB，压到长边 1600 再传（印尼的流量贵） */
function compress(file: File): Promise<Blob> {
  return new Promise((resolve) => {
    const img = new window.Image()
    const url = URL.createObjectURL(file)
    img.onload = () => {
      const k = Math.min(1, 1600 / Math.max(img.width, img.height))
      const c = document.createElement('canvas')
      c.width = Math.round(img.width * k)
      c.height = Math.round(img.height * k)
      c.getContext('2d')!.drawImage(img, 0, 0, c.width, c.height)
      URL.revokeObjectURL(url)
      c.toBlob((b) => resolve(b || file), 'image/jpeg', 0.82)
    }
    img.onerror = () => { URL.revokeObjectURL(url); resolve(file) }
    img.src = url
  })
}

export default function DrivePage() {
  const { token = '' } = useParams()
  const [lang, setLang] = useState<Lang>(() => { try { return (localStorage.getItem('drive_lang') as Lang) || 'id' } catch { return 'id' } })
  const t = (k: string) => (T[k] ? T[k][lang === 'id' ? 0 : 1] : k)
  const [d, setD] = useState<any>(null)
  const [err, setErr] = useState(false)
  const [form, setForm] = useState({ driver_name: '', driver_phone: '', plate_no: '', vehicle: '' })
  const [busy, setBusy] = useState('')
  const [sharing, setSharing] = useState(false)
  const [lastSent, setLastSent] = useState('')
  const [locErr, setLocErr] = useState('')
  const watchId = useRef<number | null>(null)
  const lastPost = useRef(0)
  const wake = useRef<any>(null)
  const fileRef = useRef<HTMLInputElement>(null)

  const apply = (v: any) => {
    setD(v)
    setForm({ driver_name: v.driver_name || '', driver_phone: v.driver_phone || '', plate_no: v.plate_no || '', vehicle: v.vehicle || '' })
  }
  const load = useCallback(() => {
    api.get('publicDriverGet', { token }).then((r: any) => apply(r.data)).catch(() => setErr(true))
  }, [token])
  useEffect(load, [load])
  useEffect(() => { try { localStorage.setItem('drive_lang', lang) } catch { /* ignore */ } }, [lang])
  useEffect(() => () => stopShare(), [])

  const save = (extra: Record<string, any> = {}) => {
    setBusy(extra.status || 'save')
    return api.post('publicDriverUpdate', { token, ...form, ...extra })
      .then((r: any) => { apply(r.data); message.success(t('saved')) })
      .catch(() => {})
      .finally(() => setBusy(''))
  }

  const send = (pos: GeolocationPosition) => {
    const now = Date.now()
    if (now - lastPost.current < 30000) return   // 半分钟报一次就够
    lastPost.current = now
    api.post('publicDriverLocation', { token, lat: pos.coords.latitude, lng: pos.coords.longitude })
      .then((r: any) => { setLastSent(dayjs().format('HH:mm')); if (r.stop) stopShare() })
      .catch(() => {})
  }
  const startShare = async () => {
    setLocErr('')
    if (!navigator.geolocation) { setLocErr(t('loc_denied')); return }
    lastPost.current = 0
    watchId.current = navigator.geolocation.watchPosition(send, () => { setLocErr(t('loc_denied')); stopShare() },
      { enableHighAccuracy: true, maximumAge: 20000, timeout: 30000 })
    setSharing(true)
    try { wake.current = await (navigator as any).wakeLock?.request('screen') } catch { /* 有的手机不支持，不要紧 */ }
  }
  function stopShare() {
    if (watchId.current !== null) navigator.geolocation.clearWatch(watchId.current)
    watchId.current = null
    setSharing(false)
    try { wake.current?.release() } catch { /* ignore */ }
  }

  const upload = async (f?: File) => {
    if (!f) return
    setBusy('photo')
    try {
      const blob = await compress(f)
      const fd = new FormData()
      fd.append('token', token)
      fd.append('file', blob, 'foto.jpg')
      const r: any = await api.upload('publicDriverPhoto', fd)
      apply(r.data)
      message.success(t('uploaded'))
    } catch { /* 拦截器已提示 */ } finally {
      setBusy('')
      if (fileRef.current) fileRef.current.value = ''
    }
  }

  if (err) return <div className="dv-c"><style>{css}</style>{t('invalid')}</div>
  if (!d) return <div className="dv-c"><style>{css}</style><Spin size="large" /></div>

  const rank = RANK[d.status] ?? 0
  const next = FLOW.find((s) => RANK[s] > rank)
  const photos = (d.events || []).filter((e: any) => e.photo)
  return (
    <div className="dv">
      <style>{css}</style>
      <header>
        <div className="top"><b>{d.company}</b>
          <div className="lang">
            <button className={lang === 'id' ? 'on' : ''} onClick={() => setLang('id')}>Bahasa</button>
            <button className={lang === 'zh' ? 'on' : ''} onClick={() => setLang('zh')}>中文</button>
          </div>
        </div>
        <h1>{t('head')} · {d.title}</h1>
        <div className="st">{t('s_' + d.status)}</div>
      </header>
      <main>
        {d.locked && <div className="card done">{t('done')}</div>}
        {d.items_text && <div className="card"><div className="k">{t('items')}</div><div className="pre">{d.items_text}</div></div>}
        {d.dest_text && (
          <div className="card"><div className="k">{t('dest')}</div><div className="pre">{d.dest_text}</div>
            <a className="map" href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(d.dest_text)}`} target="_blank" rel="noreferrer">🗺️ {t('map')}</a>
          </div>
        )}

        {!d.locked && (
          <>
            <div className="card">
              <div className="k">{t('info')}</div>
              <div className="grid">
                <label><span>{t('plate')}</span><Input size="large" placeholder="B 1234 XYZ" value={form.plate_no} onChange={(e) => setForm({ ...form, plate_no: e.target.value.toUpperCase() })} maxLength={20} /></label>
                <label><span>{t('name')}</span><Input size="large" value={form.driver_name} onChange={(e) => setForm({ ...form, driver_name: e.target.value })} maxLength={60} /></label>
                <label><span>{t('phone')}</span><Input size="large" inputMode="tel" value={form.driver_phone} onChange={(e) => setForm({ ...form, driver_phone: e.target.value })} maxLength={40} /></label>
                <label><span>{t('vehicle')}</span><Input size="large" value={form.vehicle} onChange={(e) => setForm({ ...form, vehicle: e.target.value })} maxLength={60} /></label>
              </div>
              <Button size="large" block style={{ marginTop: 10 }} loading={busy === 'save'} onClick={() => save()}>{t('save')}</Button>
            </div>

            <div className="card">
              <div className="k">{t('progress')}</div>
              <ul className="flow">
                {FLOW.map((s) => <li key={s} className={RANK[s] <= rank ? 'on' : ''}>{RANK[s] <= rank ? '✓ ' : '○ '}{t('s_' + s)}</li>)}
              </ul>
              {next && (
                <Button type="primary" size="large" block className="big" loading={busy === next}
                  disabled={next === 'departed' && !form.plate_no.trim()}
                  onClick={() => save({ status: next }).then(() => { if (next === 'departed' && !sharing) startShare() })}>
                  {t('b_' + next)}
                </Button>
              )}
              {next === 'departed' && !form.plate_no.trim() && <div className="warn">{t('need_plate')}</div>}
            </div>

            <div className="card">
              <div className="k">{t('loc')}</div>
              {sharing ? (
                <>
                  <div className="live">● {t('loc_sending')} {lastSent || '…'}</div>
                  <div className="muted">{t('loc_keep')}</div>
                  <Button block style={{ marginTop: 8 }} onClick={stopShare}>{t('loc_off')}</Button>
                </>
              ) : (
                <Button type="primary" ghost size="large" block onClick={startShare}>📍 {t('loc_on')}</Button>
              )}
              {locErr && <div className="warn">{locErr}</div>}
            </div>

            <div className="card">
              <div className="k">{t('photo')}</div>
              <div className="muted">{t('photo_hint')}</div>
              <input ref={fileRef} type="file" accept="image/*" capture="environment" style={{ display: 'none' }} onChange={(e) => upload(e.target.files?.[0])} />
              <Button size="large" block style={{ marginTop: 8 }} loading={busy === 'photo'} onClick={() => fileRef.current?.click()}>{t('take')}</Button>
            </div>
          </>
        )}
        {photos.length > 0 && (
          <div className="card"><div className="photos">
            <Image.PreviewGroup>
              {photos.map((e: any, i: number) => <Image key={i} src={e.photo} width={88} height={88} style={{ objectFit: 'cover', borderRadius: 6 }} />)}
            </Image.PreviewGroup>
          </div></div>
        )}
      </main>
    </div>
  )
}

const css = `
.dv{min-height:100vh;background:#f2f4f7;color:#1f2329;font:16px/1.5 -apple-system,Roboto,"PingFang SC","Microsoft YaHei",sans-serif}
.dv-c{min-height:100vh;display:flex;align-items:center;justify-content:center;font-size:17px;color:#555}
.dv header{background:#0f3d8c;color:#fff;padding:14px 16px 16px}
.dv .top{display:flex;justify-content:space-between;align-items:center}
.dv .lang{display:flex;background:rgba(255,255,255,.15);border-radius:16px;padding:2px}
.dv .lang button{border:0;background:none;color:#fff;padding:4px 10px;border-radius:14px;font-size:13px;min-height:32px}
.dv .lang button.on{background:#fff;color:#0f3d8c;font-weight:600}
.dv h1{color:#fff;font-size:20px;margin:12px 0 2px}
.dv .st{font-size:16px;font-weight:600;color:#ffd36b}
.dv main{max-width:560px;margin:0 auto;padding:12px}
.dv .card{background:#fff;border-radius:12px;padding:14px;margin-bottom:10px}
.dv .card.done{background:#e8f7ee;color:#18884a;font-weight:600}
.dv .k{font-weight:700;margin-bottom:6px}
.dv .pre{white-space:pre-wrap}
.dv .map{display:inline-block;margin-top:8px;font-weight:600}
.dv .grid{display:grid;gap:8px}
.dv .grid label span{display:block;font-size:13px;color:#666;margin-bottom:2px}
.dv .flow{list-style:none;padding:0;margin:0 0 10px;display:flex;gap:6px;flex-wrap:wrap}
.dv .flow li{color:#999;font-size:14px}.dv .flow li.on{color:#18884a;font-weight:600}
.dv .big{height:56px;font-size:18px;font-weight:700}
.dv .warn{color:#c4302b;margin-top:6px;font-size:14px}
.dv .muted{color:#8a8f99;font-size:13px}
.dv .live{color:#18884a;font-weight:600}
.dv .photos{display:flex;flex-wrap:wrap;gap:8px}
`
