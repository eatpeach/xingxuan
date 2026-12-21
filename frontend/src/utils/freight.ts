/**
 * 运费分摊（与后端 backend/includes/freight.php 是同一套算法，改一边必须改另一边）
 *
 * 每行分摊运费 = 总运费 × (该行金额 ÷ 所有货品总金额)
 * 含运费单价   = 原单价 + 该行分摊运费 ÷ 该行数量，取整（IDR 到 1，CNY 到 0.01）
 * 每行小计     = 含运费单价 × 数量（取整）
 * 取整后的尾差：
 *   算法 1（老单子）：加到行金额最大那一行的小计上，那一行 单价 × 数量 ≠ 小计
 *   算法 2（20261216）：微调个别行的单价凑平，每行 单价 × 数量 = 小计；实在凑不平才留尾差
 *   算法 3（20261221 起，现行）：含运费单价凑整百（不超过单价的 1%），不少收运费，多收得越少越好；
 *     每行 单价 × 数量 = 小计，总价 = 各行小计相加，比「货品 + 运费」多一点（rounding）。规则详见后端文件头。
 * 算法 1 / 2 总价 = 货品总额 + 运费。单子用哪一版存在 customer_quotes.freight_algo，核对已有单子必须按它自己的版本算。
 * 后端是权威结果，这里只为编辑页实时预览 + 出门前检查。
 */

export type FreightMode = 'collect' | 'in_price' | 'absorb'

export const FREIGHT_MODE_OPTIONS: { value: FreightMode; label: string }[] = [
  { value: 'collect', label: '到付' },
  { value: 'in_price', label: '加进单价' },
  { value: 'absorb', label: '我方承担' },
]

export const FREIGHT_MODE_HINT: Record<FreightMode, string> = {
  collect: '客户收货时自付，不计入订单金额，报价单 / 发票上注明「运费：到付」',
  in_price: '总运费按金额占比分摊进各行单价，单价凑到整百（不少收运费），客户看到的是含运费单价',
  absorb: '不加到客户单价，运费记入这单的成本（影响毛利），单据上写「运费：免运费」',
}

/** 报价单 / 发票上那一行运费说明；加进单价时运费已在单价里，不单列 */
export function freightNote(mode?: string): string {
  if (mode === 'in_price') return '单价已含运费'
  if (mode === 'absorb') return '运费：免运费'
  return '运费：到付'
}

export interface FreightLineIn {
  qty: number
  price: number
}

export interface FreightLineOut {
  goods: number
  share: number
  alloc: number
  price_with_freight: number
  subtotal: number
  tail: number
}

export interface FreightResult {
  lines: FreightLineOut[]
  goods_total: number
  freight: number
  total: number
  tail_index: number | null
  unallocated: boolean
  /** 总价比「货品 + 运费」多出来的（只有算法 3 会有：单价凑整多收的部分） */
  rounding: number
}

export const FREIGHT_ALGO_TAIL = 1
export const FREIGHT_ALGO_NUDGE = 2
export const FREIGHT_ALGO_ROUND = 3
export const FREIGHT_ALGO_CURRENT = FREIGHT_ALGO_ROUND
/** 凑平时搜索的工作量上限，必须和后端 FREIGHT_NUDGE_BUDGET 是同一个数 */
const FREIGHT_NUDGE_BUDGET = 600000

/** 报价单上存的算法版本；没存（老数据）按 1 */
export function freightAlgo(v: unknown): number {
  const n = Number(v)
  return n === FREIGHT_ALGO_NUDGE || n === FREIGHT_ALGO_ROUND ? n : FREIGHT_ALGO_TAIL
}

/**
 * 和后端 PHP 的 round($v, $places) 算出同一个数。
 * 不能直接用 Math.round：像 254.955、33643.425 这种「十进制正好一半、二进制存下来略小一点」的数，
 * Math.round 会舍掉、PHP 会进位，前端预览就和后端差 1 分 / 1 盾；新算法里这个差还会让两边微调到不同的行上。
 * 这里是把 PHP 8.3 及以前的 _php_math_round（先预舍入到 15 位有效数字，再四舍五入、负数远离 0）逐步照搬过来的，
 * 和本机 PHP 8.3 逐个数对拍过。线上是 PHP 8.2，同一套实现；PHP 8.4 重写了 round()，服务器升级时要重新对拍。
 */
const POW10 = [1e0, 1e1, 1e2, 1e3, 1e4, 1e5, 1e6, 1e7, 1e8, 1e9, 1e10, 1e11, 1e12, 1e13, 1e14, 1e15, 1e16, 1e17, 1e18, 1e19, 1e20, 1e21, 1e22]
const pow10 = (n: number) => (n >= 0 && n <= 22 ? POW10[n] : Math.pow(10, n))
const roundHalfAway = (v: number) => (v >= 0 ? Math.floor(v + 0.5) : Math.ceil(v - 0.5))

export function phpRound(value: number, places = 0): number {
  if (!Number.isFinite(value) || value === 0) return value
  const precisionPlaces = 14 - Math.floor(Math.log10(Math.abs(value)))
  const f1 = pow10(Math.abs(places))
  let tmp: number
  if (precisionPlaces > places && precisionPlaces - 15 < places) {
    // 先预舍入到 15 位有效数字
    tmp = roundHalfAway(precisionPlaces >= 0 ? value * pow10(precisionPlaces) : value / pow10(-precisionPlaces))
    tmp = tmp / pow10(Math.abs(places - precisionPlaces))
  } else {
    tmp = places >= 0 ? value * f1 : value / f1
    if (Math.abs(tmp) >= 1e15) return value
  }
  tmp = roundHalfAway(tmp)
  return places > 0 ? tmp / f1 : tmp * f1
}

const r2 = (v: number) => phpRound(v, 2)
const roundInt = (v: number) => phpRound(v, 0)

export function roundUnit(currency?: string) {
  return String(currency || '').toUpperCase() === 'CNY' ? 0.01 : 1
}

function roundTo(v: number, unit: number) {
  return r2(roundInt(v / unit) * unit)
}

function gcd(a: number, b: number): number {
  while (b !== 0) [a, b] = [b, a % b]
  return a
}

/**
 * 差额 R（最小单位的个数）靠「某行单价 ±1 个最小单位」凑出来：数量为 d 的行调一步，合计就变 d。
 * 广度优先找步数最少的调法，返回 数量 → 调几步（带正负号）；找不到 / 工作量超限返回 null。
 * D：可调的数量，去重、从大到小。走法顺序和后端 _freightNudgePlan 一模一样。
 * ban：不许走的方向，存的是「±数量」（+d = 数量为 d 的行不许往上调，−d = 不许往下调）。
 */
function nudgePlan(R: number, D: number[], ban: Set<number>): Map<number, number> | null {
  const lim = Math.abs(R) + D[0]
  const size = 2 * lim + 1
  if (size * D.length * 2 > FREIGHT_NUDGE_BUDGET) return null
  const seen = new Uint8Array(size)
  const move = new Float64Array(size)
  seen[R + lim] = 1
  const queue: number[] = [R]
  for (let h = 0; h < queue.length; h++) {
    const r = queue[h]
    const s = r > 0 ? 1 : -1
    for (const d of D) {
      for (const sg of [s, -s]) {
        if (ban.has(sg * d)) continue
        const nx = r - sg * d
        if (nx > lim || nx < -lim || seen[nx + lim]) continue
        seen[nx + lim] = 1
        move[nx + lim] = sg * d
        if (nx === 0) {
          const plan = new Map<number, number>()
          let c = 0
          while (c !== R) {
            const mv = move[c + lim]
            plan.set(Math.abs(mv), (plan.get(Math.abs(mv)) || 0) + (mv > 0 ? 1 : -1))
            c += mv
          }
          return plan
        }
        queue.push(nx)
      }
    }
  }
  return null
}

/** 算法 2 的凑平：把差额变成个别行单价的微调，直接改 out；凑不平的部分不动，留作尾差 */
function nudge(out: FreightLineOut[], lines: FreightLineIn[], goods: number[], diff: number, unit: number) {
  let R = roundInt(diff / unit)
  if (R === 0) return
  // 只有数量是正整数的行才调得动
  const byQty = new Map<number, number[]>()
  lines.forEach((l, i) => {
    const qty = Number(l.qty) || 0
    const q = roundInt(qty)
    if (q < 1 || Math.abs(qty - q) > 1e-9) return
    const arr = byQty.get(q)
    if (arr) arr.push(i)
    else byQty.set(q, [i])
  })
  if (!byQty.size) return
  const R0 = R
  const ban = new Set<number>() // 试过不行的方向：「±数量」
  // 一轮没成（有的行要调得太多 / 会低于原单价）就禁掉那个数量的那个方向再找一遍；最多找「数量种类 × 2」轮
  for (;;) {
    const D = [...byQty.keys()].filter((d) => !ban.has(d) || !ban.has(-d)).sort((a, b) => b - a)
    if (!D.length) return
    // 能凑出来的差额一定是各数量最大公约数的倍数；除不尽就凑到最近的倍数
    let g = 0
    for (const d of D) g = gcd(g, d)
    R = R0
    const m = ((R % g) + g) % g
    if (m !== 0) R = m * 2 <= g ? R - m : R + (g - m)
    if (R === 0) return
    const plan = nudgePlan(R, D, ban)
    if (!plan) return

    const delta = new Map<number, number>()
    for (const [d, cnt] of plan) {
      if (cnt === 0) continue
      // 同一个数量有好几行：按金额占比分（最大余数法），金额大的先拿
      const rows = [...(byQty.get(d) || [])].sort((a, b) => (goods[b] > goods[a] ? 1 : goods[b] < goods[a] ? -1 : a - b))
      const c = Math.abs(cnt)
      let W = 0
      for (const i of rows) W += goods[i]
      const base: number[] = []
      const frac: number[] = []
      let left = c
      rows.forEach((i, k) => {
        const x = W > 0 ? (c * goods[i]) / W : k === 0 ? c : 0
        base[k] = Math.floor(x)
        frac[k] = x - base[k]
        left -= base[k]
      })
      const order = rows.map((_, k) => k).sort((a, b) => (frac[b] > frac[a] ? 1 : frac[b] < frac[a] ? -1 : a - b))
      for (let k = 0; left > 0; k++, left--) base[order[k % order.length]]++
      for (let k = rows.length - 1; left < 0 && k >= 0; k--) {
        const t = Math.min(base[k], -left)
        base[k] -= t
        left += t
      }
      rows.forEach((i, k) => {
        if (base[k] > 0) delta.set(i, (cnt > 0 ? 1 : -1) * base[k])
      })
    }
    // 两条底线：① 一行最多调「1 个最小单位」或「单价的 1%」（取大的）；② 往下调不能低于原单价
    const newU = new Map<number, number>()
    const bad: number[] = []
    for (const [i, dl] of delta) {
      const u0 = roundInt(out[i].price_with_freight / unit)
      const u = u0 + dl
      if (Math.abs(dl) > Math.max(1, Math.floor(u0 / 100)) || (dl < 0 && u * unit < (Number(lines[i].price) || 0) - 1e-9)) {
        bad.push((dl > 0 ? 1 : -1) * roundInt(Number(lines[i].qty) || 0))
      }
      newU.set(i, u)
    }
    if (!bad.length) {
      for (const [i, u] of newU) {
        const q = roundInt(Number(lines[i].qty) || 0)
        out[i].price_with_freight = r2(u * unit)
        out[i].subtotal = r2(u * q * unit)
      }
      return
    }
    for (const b of bad) ban.add(b)
  }
}

/**
 * algo：分摊算法版本。新算 / 预览用现行版；核对已有单子必须传单子自己的 freight_algo。
 * alloc：算法 1 是按占比算的理论值；算法 2 是这一行实际带的运费（小计 − 货品金额），各行相加正好等于总运费。
 */
export function freightAllocate(
  lines: FreightLineIn[],
  freight: number,
  currency = 'IDR',
  algo: number = FREIGHT_ALGO_CURRENT,
): FreightResult {
  const unit = roundUnit(currency)
  const goods = lines.map((l) => (Number(l.qty) || 0) * (Number(l.price) || 0))
  const G = r2(goods.reduce((s, g) => s + g, 0))
  const F = Math.max(0, r2(Number(freight) || 0))

  if (F <= 0 || G <= 0) {
    return {
      lines: lines.map((l, i) => ({
        goods: goods[i],
        share: G > 0 ? goods[i] / G : 0,
        alloc: 0,
        price_with_freight: Number(l.price) || 0,
        subtotal: goods[i],
        tail: 0,
      })),
      goods_total: G,
      freight: G > 0 ? 0 : F,
      total: G,
      tail_index: null,
      unallocated: G <= 0 && F > 0,
      rounding: 0,
    }
  }
  if (algo >= FREIGHT_ALGO_ROUND) return allocateRound(lines, goods, G, F, unit)

  let sum = 0
  let maxIdx: number | null = null
  const out: FreightLineOut[] = lines.map((l, i) => {
    const qty = Number(l.qty) || 0
    const price = Number(l.price) || 0
    const share = goods[i] / G
    const alloc = F * share
    const pwf = qty > 0 ? roundTo(price + alloc / qty, unit) : price
    const sub = roundTo(pwf * qty, unit)
    sum += sub
    if (maxIdx === null || goods[i] > goods[maxIdx]) maxIdx = i
    return { goods: goods[i], share, alloc: r2(alloc), price_with_freight: pwf, subtotal: sub, tail: 0 }
  })
  const target = r2(G + F)
  let diff = r2(target - sum)
  if (algo >= FREIGHT_ALGO_NUDGE && Math.abs(diff) > 0.0001) {
    nudge(out, lines, goods, diff, unit)
    sum = out.reduce((s, o) => s + o.subtotal, 0)
    diff = r2(target - sum)
  }
  if (maxIdx !== null && Math.abs(diff) > 0.0001) {
    out[maxIdx].subtotal = r2(out[maxIdx].subtotal + diff)
    out[maxIdx].tail = diff
  }
  if (algo >= FREIGHT_ALGO_NUDGE) {
    out.forEach((o, i) => (o.alloc = r2(o.subtotal - goods[i])))
  }
  return {
    lines: out,
    goods_total: G,
    freight: F,
    total: target,
    tail_index: Math.abs(diff) > 0.0001 ? maxIdx : null,
    unallocated: false,
    rounding: 0,
  }
}

/**
 * 算法 3：含运费单价凑整的档位（和后端 _freightRoundStep 一样）。IDR 整百，超了上限就退到整十、再退到 1 盾：
 *   ① 不超过单价的 1%；② 这一行进一档多出来的钱（档位 × 数量）不超过总运费的 5%。CNY 到分。
 */
export function freightRoundStep(exact: number, unit: number, qty: number, F: number): number {
  if (unit < 1) return unit
  let step = 100
  while (step > 1 && (step * 100 > exact + 1e-9 || step * qty > F * 0.05 + 1e-9)) step /= 10
  return step
}

/** 算法 3 的主体，和后端 _freightAllocateRound 一步一步对应（见后端文件头）。调用方已保证 F > 0 且 G > 0 */
function allocateRound(lines: FreightLineIn[], goods: number[], G: number, F: number, unit: number): FreightResult {
  const target = r2(G + F)
  const qty = lines.map((l) => Number(l.qty) || 0)
  const price = lines.map((l) => Number(l.price) || 0)
  const exact: number[] = []
  const step: number[] = []
  const u: number[] = []
  const subs: number[] = []
  lines.forEach((_, i) => {
    if (qty[i] > 0) {
      const share = goods[i] / G
      const alloc = F * share
      exact[i] = price[i] + alloc / qty[i]
      step[i] = freightRoundStep(exact[i], unit, qty[i], F)
      let r = roundTo(exact[i], step[i])
      if (r < price[i] - 1e-9) r = r2(r + step[i]) // 凑完不能低于原单价
      u[i] = r
    } else {
      exact[i] = price[i]
      step[i] = 0
      u[i] = price[i]
    }
    subs[i] = roundTo(u[i] * qty[i], unit)
  })
  const sum = () => r2(subs.reduce((s, v) => s + v, 0))

  // ② 少收了：挑往下凑的行进一档；能一档补齐的挑最贴近的，补不齐的先挑一档最多的
  for (let guard = 0; guard < 10000; guard++) {
    const deficit = r2(target - sum())
    if (deficit <= 0) break
    const anyDown = subs.some((_, i) => step[i] > 0 && u[i] < exact[i] - 1e-9)
    let pick: number | null = null
    let pickCost = 0
    let pickCovers = false
    subs.forEach((_, i) => {
      if (step[i] <= 0) return
      if (anyDown && !(u[i] < exact[i] - 1e-9)) return
      const cost = r2(roundTo((u[i] + step[i]) * qty[i], unit) - subs[i])
      if (cost <= 0) return
      const covers = cost >= deficit - 1e-9
      if (
        pick === null ||
        (covers && !pickCovers) ||
        (covers && pickCovers && cost < pickCost - 1e-9) ||
        (!covers && !pickCovers && cost > pickCost + 1e-9)
      ) {
        pick = i
        pickCost = cost
        pickCovers = covers
      }
    })
    if (pick === null) break
    const k: number = pick
    u[k] = r2(u[k] + step[k])
    subs[k] = roundTo(u[k] * qty[k], unit)
  }

  // ③ 多收了：往上凑的行里，能退一档又不会少收的，挑退得最多的先退
  for (let guard = 0; guard < 10000; guard++) {
    const over = r2(sum() - target)
    if (over <= 0) break
    let pick: number | null = null
    let pickCost = 0
    subs.forEach((_, i) => {
      if (step[i] <= 0 || !(u[i] > exact[i] + 1e-9)) return
      const nu = r2(u[i] - step[i])
      if (nu < price[i] - 1e-9) return
      const cost = r2(subs[i] - roundTo(nu * qty[i], unit))
      if (cost <= 0 || cost > over + 1e-9) return
      if (pick === null || cost > pickCost + 1e-9) {
        pick = i
        pickCost = cost
      }
    })
    if (pick === null) break
    const k: number = pick
    u[k] = r2(u[k] - step[k])
    subs[k] = roundTo(u[k] * qty[k], unit)
  }

  const total = sum()
  return {
    lines: lines.map((_, i) => ({
      goods: goods[i],
      share: goods[i] / G,
      alloc: r2(subs[i] - goods[i]),
      price_with_freight: u[i],
      subtotal: subs[i],
      tail: 0,
    })),
    goods_total: G,
    freight: F,
    total,
    tail_index: null,
    unallocated: false,
    rounding: r2(total - target),
  }
}
