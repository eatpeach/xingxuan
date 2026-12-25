/**
 * 客户进度页上的司机位置地图（20261225）。链接、坐标都是编的。
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { LALAMOVE_CROP, distanceKm, googleMapSrc, hasLalamoveLink, lalamoveSrc } from '../src/utils/driverMap.ts'

const LINK = 'https://share.lalamove.com/?ID000000000000000&lang=id_ID&sign=abc123&source=android'

test('认得出拉拉木的分享链接，整段话贴进来也行', () => {
  assert.equal(hasLalamoveLink(LINK), true)
  assert.equal(hasLalamoveLink(`Lacak pesanan saya di sini: ${LINK} terima kasih`), true)
  assert.equal(hasLalamoveLink('https://share.lalamove.com?ID000&sign=abc'), true)
})

test('别的网址不认：客户页不会嵌进别的网站', () => {
  for (const bad of ['', null, undefined, 'https://lalamove.com/', 'https://share.lalamove.com.evil.example/?ID1&sign=a',
    'https://evil.example/?x=share.lalamove.com', 'javascript:alert(1)', 'https://share.lalamove.com/']) {
    assert.equal(hasLalamoveLink(bad), false, String(bad))
  }
})

test('地图语言跟着客户页切换，别的参数原样不动', () => {
  assert.equal(lalamoveSrc(LINK, 'id'), LINK)
  assert.equal(lalamoveSrc(LINK, 'zh'), LINK.replace('id_ID', 'en_ID'))
  assert.equal(lalamoveSrc('https://share.lalamove.com/?ID000&sign=abc', 'zh'), 'https://share.lalamove.com/?ID000&sign=abc&lang=en_ID')
})

test('谷歌地图地址', () => {
  assert.equal(googleMapSrc(-6.2, 106.8, 'zh'), 'https://www.google.com/maps?q=-6.2,106.8&z=14&hl=zh-CN&output=embed')
  assert.match(googleMapSrc(-6.2, 106.8, 'id'), /hl=id&/)
})

test('两点距离（公里），用来判断要不要换地图', () => {
  assert.equal(distanceKm({ lat: -6.2, lng: 106.8 }, { lat: -6.2, lng: 106.8 }), 0)
  const d = distanceKm({ lat: -6.2, lng: 106.8 }, { lat: -6.21, lng: 106.8 })
  assert.ok(d > 1.1 && d < 1.12, String(d))
})

test('拉拉木那一块的宽度不能到 600：到了 600 它会换版式，把发货人名字露出来', () => {
  assert.ok(LALAMOVE_CROP.maxWidth < 600)
})
