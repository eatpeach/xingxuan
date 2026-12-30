// 图片交给 AI 之前的整理：放大多少、长图在哪切。cd frontend && npm test
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { cutPoints, readScale } from '../src/utils/aiImage.ts'

test('小图放大，正常的不动，相机原图缩小', () => {
  assert.ok(Math.abs(readScale(990, 575) - 2200 / 990) < 1e-9, '微信转来的小图：长边放到 2200')
  assert.ok(readScale(540, 1800) > 2, '压过的手机长截图：短边放到 1100')
  assert.equal(readScale(1080, 2400), 1, '手机截图原样')
  assert.equal(readScale(1920, 1080), 1, '电脑截图原样')
  assert.ok(Math.abs(readScale(3024, 4032) - 3000 / 4032) < 1e-9, '相机照片缩到长边 3000')
  assert.equal(readScale(1080, 9000), 1, '很长的截图不能缩，缩了字就糊')
  assert.equal(readScale(300, 60), 2.5, '一小条也不超过 2.5 倍')
  assert.equal(readScale(0, 10), 1)
})

test('不长的图不切', () => {
  assert.deepEqual(cutPoints(new Float64Array(2400), 1080), [])
  assert.deepEqual(cutPoints(new Float64Array(4000), 3000), [], '又宽又高的照片不是长截图')
})

test('长图切在没有字的地方', () => {
  // 每 60 像素一行字：字占 0–39，空白 40–59
  const ink = new Float64Array(7200).map((_, y) => (y % 60 < 40 ? 30 : 0))
  const cuts = cutPoints(ink, 1080)
  assert.equal(cuts.length, 2)
  for (const y of cuts) assert.ok(y % 60 >= 44 && y % 60 <= 55, `切在第 ${y} 行，落在字上了`)
  assert.ok(Math.abs(cuts[0] - 2400) < 60 && Math.abs(cuts[1] - 4800) < 60, '每段差不多高')
})

test('最多切 6 段', () => {
  assert.equal(cutPoints(new Float64Array(30000), 1080).length, 5)
})
