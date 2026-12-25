import { useEffect, useMemo, useState } from 'react'
import { LALAMOVE_CROP as C, distanceKm, googleMapSrc, lalamoveSrc } from '../utils/driverMap'

/**
 * 客户进度页上直接看司机在哪（20261225），两种来源：
 *   - LalamoveMap：叫的拉拉木。嵌它自己的分享页，位置是实时的，不用客户再点别的链接。只露出地图那一块（为什么见 utils/driverMap.ts）。
 *   - GpsMap：司机打开了我们的司机页（/p/drive）共享位置。嵌谷歌地图。
 */

type Lang = 'zh' | 'id'

const css = `
.dmap{position:relative;overflow:hidden;border-radius:10px;background:#e9edf2;border:1px solid #dfe4ea;margin:0 auto}
.dmap .ld{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;color:#8a8f99;font-size:13px}
.dmap iframe{position:absolute;left:0;top:0;width:100%;height:100%;border:0}
`

export function LalamoveMap({ url, lang, loading, title }: { url: string; lang: Lang; loading: string; title: string }) {
  const src = useMemo(() => lalamoveSrc(url, lang), [url, lang])
  return (
    <div className="dmap" style={{ height: C.height, maxWidth: C.maxWidth }}>
      <style>{css}</style>
      <div className="ld">{loading}</div>
      {/* sandbox 不放弹窗和跳转：里面的「注册」「打电话」点了没反应，客户不会被带走 */}
      <iframe title={title} src={src} scrolling="no" sandbox="allow-scripts allow-same-origin" referrerPolicy="no-referrer"
        style={{ top: -C.top, height: C.top + C.height + C.bottom }} />
    </div>
  )
}

export function GpsMap({ lat, lng, lang, loading, title }: { lat: number; lng: number; lang: Lang; loading: string; title: string }) {
  // 换地址会整张地图重新加载，所以挪了 150 米以上才换，免得每次刷新都闪一下
  const [c, setC] = useState({ lat, lng })
  useEffect(() => { if (distanceKm(c, { lat, lng }) > 0.15) setC({ lat, lng }) }, [lat, lng])
  return (
    <div className="dmap" style={{ height: 300 }}>
      <style>{css}</style>
      <div className="ld">{loading}</div>
      <iframe title={title} src={googleMapSrc(c.lat, c.lng, lang)} referrerPolicy="strict-origin-when-cross-origin" />
    </div>
  )
}
