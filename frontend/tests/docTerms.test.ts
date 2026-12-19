import { test } from 'node:test'
import assert from 'node:assert/strict'
import { docTermPlaceDefault, DOC_TERM_PLACE_SWITCH_AT, PLACE_DELIVER, PLACE_PICKUP } from '../src/utils/docTerms.ts'
import { readFileSync } from 'node:fs'

test('交货地默认：送货到客户指定地址（没开票、改默认之后开的发票）', () => {
  assert.equal(docTermPlaceDefault(null).cn, '送货到客户指定地址')
  assert.equal(docTermPlaceDefault('').cn, '送货到客户指定地址')
  assert.equal(docTermPlaceDefault(undefined), PLACE_DELIVER)
  assert.equal(docTermPlaceDefault(DOC_TERM_PLACE_SWITCH_AT), PLACE_DELIVER)
  assert.equal(docTermPlaceDefault('2027-01-05 09:00:00'), PLACE_DELIVER)
})

test('改默认之前开出去的发票不跟着变：仍是工厂自提', () => {
  assert.equal(docTermPlaceDefault('2026-12-19 12:59:59'), PLACE_PICKUP)
  assert.equal(docTermPlaceDefault('2026-11-10 10:00:00').cn, '工厂自提')
})

test('三种语言都配好了，英文 / 印尼文里没有中文', () => {
  for (const t of [PLACE_DELIVER, PLACE_PICKUP]) {
    assert.ok(t.en.endsWith('.') && t.id.endsWith('.'))
    assert.ok(!/[\u4e00-\u9fff]/.test(t.en + t.id))
  }
})

test('前后端的时间点、默认写法、译法是同一套', () => {
  const php = readFileSync(new URL('../../backend/api/handlers/doc_terms.php', import.meta.url), 'utf8')
  assert.ok(php.includes(`const DOC_TERM_PLACE_SWITCH_AT = '${DOC_TERM_PLACE_SWITCH_AT}'`))
  assert.ok(php.includes(`'place' => '${PLACE_DELIVER.cn}'`))
  assert.ok(php.includes(`const DOC_TERM_PLACE_LEGACY_CN = '${PLACE_PICKUP.cn}'`))
  for (const t of [PLACE_DELIVER, PLACE_PICKUP]) {
    assert.ok(php.includes(`'en' => "${t.en}"`) || php.includes(`'en' => '${t.en}'`), t.en)
    assert.ok(php.includes(`'id' => '${t.id}'`), t.id)
  }
})
