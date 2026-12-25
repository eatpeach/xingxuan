/**
 * 客户进度页上的司机位置地图（20261225）：地址怎么拼、什么时候换。组件在 components/DriverMap.tsx。
 * 后端同一条识别规则在 backend/api/handlers/track.php 的 _trackLalamoveUrl()。
 */

/** 贴进来的文字里有没有拉拉木（Lalamove）的分享链接。只认 share.lalamove.com，后端也只认这个 */
export function hasLalamoveLink(text: string | null | undefined): boolean {
  return /https?:\/\/share\.lalamove\.com\/?\?[A-Za-z0-9._~%=&+,:@!*-]+/i.test(text || '')
}

/** 客户页切中文 / 印尼语时，拉拉木那张地图也跟着换。它在印尼只有英文和印尼语，中文客户给英文 */
export function lalamoveSrc(url: string, lang: 'zh' | 'id'): string {
  const l = lang === 'id' ? 'id_ID' : 'en_ID'
  return /[?&]lang=/.test(url) ? url.replace(/([?&]lang=)[^&]*/, `$1${l}`) : `${url}&lang=${l}`
}

/** 谷歌地图的内嵌地址（不用申请 key 的那种） */
export function googleMapSrc(lat: number, lng: number, lang: 'zh' | 'id'): string {
  return `https://www.google.com/maps?q=${lat},${lng}&z=14&hl=${lang === 'id' ? 'id' : 'zh-CN'}&output=embed`
}

export function distanceKm(a: { lat: number; lng: number }, b: { lat: number; lng: number }): number {
  const rad = (d: number) => (d * Math.PI) / 180
  const dLat = rad(b.lat - a.lat)
  const dLng = rad(b.lng - a.lng)
  const h = Math.sin(dLat / 2) ** 2 + Math.cos(rad(a.lat)) * Math.cos(rad(b.lat)) * Math.sin(dLng / 2) ** 2
  return 6371 * 2 * Math.atan2(Math.sqrt(h), Math.sqrt(1 - h))
}

/**
 * 拉拉木页面里露出哪一块（像素，20261225 按它当时的手机版式量的）：
 *   上面 215 是广告条 + 页头 + 状态卡（司机取货前，状态卡会写取货点的名字）；下面是司机卡和「From 发货人」那张卡。
 *   只露中间 320 高的地图。宽度到 600 它会换成左右两栏，发货人那张卡就跑到地图旁边了，所以最宽只给 540。
 */
export const LALAMOVE_CROP = { top: 215, height: 320, bottom: 190, maxWidth: 540 }
