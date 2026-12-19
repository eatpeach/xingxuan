/**
 * 发票下方「交货地」的默认写法（20261219）。
 *
 * 默认从「工厂自提」改成了「送货到客户指定地址」。发票是对外的正式单据：改默认之前开出去、
 * 没单独改过交货地的发票，当时印的是「工厂自提」，不能跟着变——所以按开票时间分。
 * 后端同一条规则在 backend/api/handlers/doc_terms.php（docTermDefaults），两边的时间点必须一样。
 */

/** 库里的开票时间是北京时间；这个点（= 雅加达 12:00）之前开的发票，默认交货地仍是「工厂自提」 */
export const DOC_TERM_PLACE_SWITCH_AT = '2026-12-19 13:00:00'

export interface DocTermText { cn: string; en: string; id: string }

export const PLACE_DELIVER: DocTermText = {
  cn: '送货到客户指定地址',
  en: "delivered to the customer's designated address.",
  id: 'dikirim ke alamat yang ditentukan pelanggan.',
}
export const PLACE_PICKUP: DocTermText = {
  cn: '工厂自提',
  en: 'pick-up at the factory.',
  id: 'diambil sendiri di pabrik.',
}

/** issuedAt = 这张单的 invoice_issued_at（'YYYY-MM-DD HH:mm:ss'），还没开票传空 */
export function docTermPlaceDefault(issuedAt?: string | null): DocTermText {
  const t = String(issuedAt ?? '').trim()
  return t !== '' && t < DOC_TERM_PLACE_SWITCH_AT ? PLACE_PICKUP : PLACE_DELIVER
}
