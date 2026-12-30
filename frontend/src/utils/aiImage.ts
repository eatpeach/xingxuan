/**
 * 图片交给 AI 识别之前先整理一下（20261230）：
 *  - 小图放大：微信里转来转去的截图、拍的单子，字只有八九个像素高，「个」和「米」分不清，放大以后认得准得多；
 *  - 长截图切成几段：一次读太长又慢又容易漏。切口找没有字的空白处，不会把一行字切成两半；
 *  - 相机原图缩到够用：四千像素的照片传得慢，字并不会更清楚。
 * 处理不了的（浏览器打不开的格式）原样传，由后端去报错。
 */

/** 放大 / 缩小多少倍。1 = 不动 */
export function readScale(w: number, h: number): number {
  if (!(w > 0 && h > 0)) return 1
  const long = Math.max(w, h)
  const short = Math.min(w, h)
  if (long > 3600 && long / short < 2.2) return 3000 / long // 相机原图
  // 长边不到 1600、或者短边不到 900 的都算小图
  const up = Math.max(long < 1600 ? 2200 / long : 1, short < 900 ? 1100 / short : 1)
  // 细长条（一行字的截图）放大也别超过 2.5 倍，再大只是更糊
  return Math.min(up, 2.5)
}

/** 每段大约多高、多高才值得切 */
const PART_H = 2400
const SPLIT_FROM = 3200

/**
 * 长图在哪几行切。ink[y] = 第 y 行有多少「字」（越小越空白）。
 * 目标高度上下 15% 里找最空、而且上下都空着的那一行
 */
export function cutPoints(ink: ArrayLike<number>, width: number, maxParts = 6): number[] {
  const h = ink.length
  if (h < SPLIT_FROM || h < width * 2.2) return []
  const parts = Math.min(maxParts, Math.max(2, Math.round(h / PART_H)))
  const step = h / parts
  const cuts: number[] = []
  for (let k = 1; k < parts; k++) {
    const mid = Math.round(step * k)
    const range = Math.round(step * 0.15)
    let best = mid
    let bestScore = Infinity
    for (let y = Math.max(4, mid - range); y <= Math.min(h - 5, mid + range); y++) {
      let s = 0
      for (let d = -4; d <= 4; d++) s += ink[y + d]
      // 一样空的挑离目标近的
      const score = s * 1000 + Math.abs(y - mid)
      if (score < bestScore) {
        bestScore = score
        best = y
      }
    }
    cuts.push(best)
  }
  return cuts
}

const isImage = (f: File) => f.type.startsWith('image/') || /\.(png|jpe?g|webp|gif|bmp)$/i.test(f.name)

function toFile(c: HTMLCanvasElement, name: string): Promise<File> {
  return new Promise((resolve, reject) => {
    c.toBlob((b) => (b ? resolve(new File([b], name, { type: 'image/jpeg' })) : reject(new Error('图片处理失败'))), 'image/jpeg', 0.93)
  })
}

/** 一张图 → 一张或几张整理好的图。不是图片的原样返回 */
export async function prepareForReading(file: File): Promise<File[]> {
  if (!isImage(file)) return [file]
  let bmp: ImageBitmap
  try {
    bmp = await createImageBitmap(file, { imageOrientation: 'from-image' })
  } catch {
    return [file]
  }
  try {
    const s = readScale(bmp.width, bmp.height)
    const W = Math.max(1, Math.round(bmp.width * s))
    const H = Math.max(1, Math.round(bmp.height * s))
    if (W > 16000 || H > 30000 || W * H > 120e6) return [file] // 画布放不下
    const c = document.createElement('canvas')
    c.width = W
    c.height = H
    const g = c.getContext('2d', { willReadFrequently: true })!
    g.fillStyle = '#fff'
    g.fillRect(0, 0, W, H)
    g.imageSmoothingEnabled = true
    g.imageSmoothingQuality = 'high'
    g.drawImage(bmp, 0, 0, W, H)
    const base = file.name.replace(/\.[^.]+$/, '') || '图片'

    let cuts: number[] = []
    if (H >= SPLIT_FROM && H >= W * 2.2) {
      // 每行和左边那个点比，变化多就是有字；竖的表格线每行都一样，不影响比较
      const ink = new Float64Array(H)
      const band = 500
      const step = Math.max(1, Math.floor(W / 400))
      for (let y0 = 0; y0 < H; y0 += band) {
        const hh = Math.min(band, H - y0)
        const d = g.getImageData(0, y0, W, hh).data
        for (let y = 0; y < hh; y++) {
          let n = 0
          let prev = -1
          for (let x = 0; x < W; x += step) {
            const i = (y * W + x) * 4
            const v = d[i] * 0.3 + d[i + 1] * 0.6 + d[i + 2] * 0.1
            if (prev >= 0 && Math.abs(v - prev) > 40) n++
            prev = v
          }
          ink[y0 + y] = n
        }
      }
      cuts = cutPoints(ink, W)
    }
    if (!cuts.length) return [await toFile(c, `${base}.jpg`)]
    const edges = [0, ...cuts, H]
    const out: File[] = []
    for (let k = 0; k + 1 < edges.length; k++) {
      const p = document.createElement('canvas')
      p.width = W
      p.height = edges[k + 1] - edges[k]
      p.getContext('2d')!.drawImage(c, 0, -edges[k])
      out.push(await toFile(p, `${base}_${k + 1}.jpg`))
    }
    return out
  } finally {
    bmp.close()
  }
}
