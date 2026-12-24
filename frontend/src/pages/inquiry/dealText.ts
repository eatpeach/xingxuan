/** 开单时约定的付款方式（customer_quotes.payment_channel）怎么显示 */
const CHANNEL_LABEL: Record<string, string> = {
  company: '对公',
  private: '对私',
  private_idr: '对私-印尼盾',
  private_cny: '对私-人民币',
  factory: '客户直付工厂',
}
export const channelLabel = (c?: string) => (c ? CHANNEL_LABEL[c] || c : '未选择')

export function fmtMoney(cur: string, n: number) {
  const v = Number(n || 0)
  return cur === 'CNY'
    ? '¥ ' + v.toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    : 'Rp ' + Math.round(v).toLocaleString('id-ID')
}
