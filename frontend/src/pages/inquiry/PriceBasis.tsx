import { useState } from 'react'
import { Alert, Button, Modal, Radio, Tag } from 'antd'
import { phpRound } from '../../utils/freight'
import { grossOf, grossSnap, looksDividedByTax } from '../../utils/priceBasis'

/**
 * 「这张单的价格填的是含税价还是不含税价」（20261230）
 *
 * 跟单报给客户的常常是含税价（39,000 已经含 11%）。以前系统只认不含税价，要自己 ÷ 1.11 填 35,135.14，
 * 合计就会差几盾到几十盾。选「含税价」以后，填多少单据上就印多少，合计 = 各行相加，不再另外加税。
 * 报价页、修改报价单、新建商机共用；换算规则在 utils/priceBasis.ts。
 */

export type BasisHow = 'keep' | 'convert'

const money = (cur: string | undefined, n: number, digits?: number) =>
  (cur === 'CNY' ? '¥ ' : 'Rp ') + Number(n || 0).toLocaleString(undefined, { maximumFractionDigits: digits ?? (cur === 'CNY' ? 2 : 0), minimumFractionDigits: cur === 'CNY' ? 2 : 0 })

/** 表里已经填的一个价，换一种口径后是多少 */
export const convertPrice = (n: number, toIncl: boolean, rate: number) => (toIncl ? grossSnap(n, 1 + rate) : phpRound(n / (1 + rate), 2))

/** 看已经填的数，猜他多半是哪种情况：带小数的多半是 ÷ 1.11 来的（要换算），整数多半本来就是另一种口径（数字不变） */
function guess(prices: number[], toIncl: boolean, rate: number): BasisHow {
  if (!toIncl) return prices.every((p) => Math.abs(p / (1 + rate) - Math.round(p / (1 + rate))) < 0.01) ? 'convert' : 'keep'
  return looksDividedByTax(prices, rate) || prices.some((p) => Math.abs(p - Math.round(p)) > 1e-6) ? 'convert' : 'keep'
}

export function PriceBasisSwitch({ incl, rate, prices, currency, onChange, disabled }: {
  incl: boolean
  /** 税率（0.11）；0 = 不加 PPN，谈不上含税价，不显示 */
  rate: number
  /** 表里已经填的单价 / 成本价（用来举例子、猜是哪种情况） */
  prices: number[]
  currency?: string
  onChange: (incl: boolean, how: BasisHow) => void
  disabled?: boolean
}) {
  const [asking, setAsking] = useState<boolean | null>(null)
  if (!(rate > 0)) return null
  const pct = `${+(rate * 100).toFixed(2)}%`
  const filled = prices.filter((p) => p > 0)
  const pick = (to: boolean) => {
    if (to === incl) return
    if (!filled.length) onChange(to, 'convert')
    else setAsking(to)
  }
  const to = asking === true
  const best = asking === null ? 'keep' : guess(filled, to, rate)
  const fmt = (n: number) => money(currency, n, 2)
  // 举例子用表里最贵的那个，最好认
  const ex = filled.length ? Math.max(...filled) : 0
  const answer = (how: BasisHow) => {
    const t = asking
    setAsking(null)
    if (t !== null) onChange(t, how)
  }
  const choices: { how: BasisHow; title: string; ex: string; note: string }[] = [
    to
      ? { how: 'convert', title: `换算成含税价（× ${1 + rate}）`, ex: `${fmt(ex)} → ${fmt(convertPrice(ex, true, rate))}`, note: '之前是拿含税价自己除以 1.11 填进来的，选这个' }
      : { how: 'convert', title: `换算成不含税价（÷ ${1 + rate}）`, ex: `${fmt(ex)} → ${fmt(convertPrice(ex, false, rate))}`, note: '价格没变，只是想改成按不含税价填' },
    { how: 'keep', title: `数字不变，它们本来就是${to ? '含税' : '不含税'}价`, ex: `${fmt(ex)} 还是 ${fmt(ex)}`, note: `当初填的就是${to ? '含税' : '不含税'}价，只是没选对` },
  ]
  if (best === 'keep') choices.reverse()

  return (
    <>
      <Radio.Group
        optionType="button"
        buttonStyle="solid"
        disabled={disabled}
        value={incl ? 1 : 0}
        onChange={(e) => pick(e.target.value === 1)}
        options={[
          { value: 0, label: `不含税价，另加 ${pct}` },
          { value: 1, label: `含税价，${pct} 已在里面` },
        ]}
      />
      <Modal open={asking !== null} onCancel={() => setAsking(null)} footer={null} title="表里已经填的价格怎么处理？" width={520} zIndex={10000}>
        <div style={{ display: 'grid', gap: 10, marginTop: 12 }}>
          {choices.map((c, i) => (
            <Button key={c.how} onClick={() => answer(c.how)} type={i === 0 ? 'primary' : 'default'} ghost={i === 0} style={{ height: 'auto', padding: '10px 14px', textAlign: 'left', whiteSpace: 'normal' }}>
              <div style={{ width: '100%' }}>
                <div style={{ fontWeight: 600 }}>{c.title} {i === 0 && <Tag color="blue" style={{ marginInlineStart: 6 }}>多半是这个</Tag>}</div>
                <div style={{ fontVariantNumeric: 'tabular-nums', marginTop: 2 }}>{c.ex}</div>
                <div style={{ fontSize: 12, color: '#8c8c8c', marginTop: 2 }}>{c.note}</div>
              </div>
            </Button>
          ))}
        </div>
      </Modal>
    </>
  )
}

/** 价格像是 ÷ 1.11 填进来的 → 提示直接按含税价填 */
export function DividedByTaxHint({ incl, rate, prices, currency, onFix, style }: {
  incl: boolean; rate: number; prices: number[]; currency?: string; onFix: () => void; style?: React.CSSProperties
}) {
  if (incl || !looksDividedByTax(prices, rate)) return null
  const odd = prices.filter((p) => p > 0 && Math.abs(p - Math.round(p)) > 1e-6)
  const p = odd[0]
  return (
    <Alert
      type="info"
      showIcon
      style={style}
      message={`这些价格像是含税价除以 ${1 + rate} 填的（${money(currency, p, 2)} = ${money(currency, convertPrice(p, true, rate), 2)} ÷ ${1 + rate}）`}
      description="这样填，合计乘回来会差几盾到几十盾，客户自己一算就对不上。换成直接按含税价，合计就和报给客户的一样。"
      action={<Button size="small" type="primary" onClick={onFix}>换成含税价</Button>}
    />
  )
}

/** 一句话说清客户一共付多少：含税单说「其中多少是税」，不含税单说「加了多少税」 */
export function PayLine({ net, rate, incl, currency, size = 16, compact = false }: {
  net: number; rate: number; incl: boolean; currency?: string; size?: number
  /** 只写「Rp X 含税」，拆分放在鼠标提示里（报价单卡片那一行放不下整句） */
  compact?: boolean
}) {
  const grand = grossOf(net, rate, 0, currency)
  const n = currency === 'CNY' ? phpRound(net, 2) : phpRound(net, 0)
  const tax = phpRound(grand - n, 2)
  const small = { fontSize: 12, color: '#8c8c8c' }
  if (compact) {
    return (
      <span
        style={{ whiteSpace: 'nowrap', fontVariantNumeric: 'tabular-nums' }}
        title={rate > 0 ? `客户一共要付的（含税）= 不含税 ${money(currency, n)} + PPN ${money(currency, tax)}` : '客户一共要付的（不涉税）'}
      >
        <b style={{ fontSize: size }}>{money(currency, grand)}</b>
        {rate > 0 && <span style={small}> 含税</span>}
      </span>
    )
  }
  return (
    <span style={{ whiteSpace: 'nowrap', fontVariantNumeric: 'tabular-nums' }}>
      {rate > 0 && !incl && <span style={small}>不含税 {money(currency, n)} + PPN {money(currency, tax)} = </span>}
      客户一共付 <b style={{ fontSize: size, color: '#1d57e0' }}>{money(currency, grand)}</b>
      {rate > 0 && incl && <span style={small}>（含税，其中 PPN {money(currency, tax)}）</span>}
    </span>
  )
}
