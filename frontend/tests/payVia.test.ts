import { test } from 'node:test'
import assert from 'node:assert/strict'
import { corpTodoText, initialPay, isPrepaid, payNoteRequired, payTag, sumText, waitedText } from '../src/utils/payVia.ts'

test('打开确认到账：说好对公的不预选，免得先付私账的顺手点成对公', () => {
  assert.deepEqual(initialPay('company'), { via: '', corp: 'wait' })
  assert.deepEqual(initialPay(''), { via: '', corp: 'wait' })
  assert.deepEqual(initialPay(undefined), { via: '', corp: 'wait' })
})

test('开单时说好走私账的：直接选好，默认不用补对公', () => {
  assert.deepEqual(initialPay('private_idr'), { via: 'private_idr', corp: 'none' })
  assert.deepEqual(initialPay('private_cny'), { via: 'private_cny', corp: 'none' })
})

test('说好对公、加了 PPN 的单选不用补：要写原因；没加 PPN 的、说好私账的不用', () => {
  assert.equal(payNoteRequired('company', 0.11, 'none'), true)
  assert.equal(payNoteRequired('', 0.11, 'none'), true)
  assert.equal(payNoteRequired('company', 0, 'none'), false)
  assert.equal(payNoteRequired('private_idr', 0.11, 'none'), false)
  assert.equal(payNoteRequired('company', 0.11, 'wait'), false)
})

test('列表小标：等对公标橙色，到了标绿色，老单没记过就不显示', () => {
  assert.deepEqual(payTag('private_cny', 'wait'), { text: '人民币·等对公', color: 'orange' })
  assert.deepEqual(payTag('private_idr', 'wait'), { text: '对私·等对公', color: 'orange' })
  assert.deepEqual(payTag('private_idr', 'done'), { text: '对公已到', color: 'green' })
  assert.deepEqual(payTag('private_idr', 'none'), { text: '对私' })
  assert.deepEqual(payTag('company', ''), { text: '对公' })
  assert.equal(payTag('', ''), null)
  assert.equal(payTag('factory', ''), null)
  assert.equal(isPrepaid('company'), false)
})

test('合计：印尼盾按条，人民币单独写，不混在一起加', () => {
  assert.equal(sumText([{ currency: 'IDR', amount: 45600000 }, { currency: 'IDR', amount: 400000 }]), '46 条')
  assert.equal(sumText([{ currency: 'IDR', amount: 1250000 }]), '1.25 条')
  assert.equal(sumText([{ currency: 'IDR', amount: 12000000 }, { currency: 'CNY', amount: 23000 }]), '12 条 + ¥ 23,000')
  assert.equal(sumText([]), '')
})

test('提醒里的话', () => {
  const x: any = { step: 'corp', days: 5, pay_via: 'private_cny' }
  assert.equal(corpTodoText(x), '5 天前先付了人民币，对公还没转')
  assert.equal(corpTodoText({ ...x, days: 0, pay_via: 'private_idr' }), '今天先付了私账，对公还没转')
  assert.equal(corpTodoText({ ...x, step: 'tax' }), '对公到了，税票还没开')
  assert.equal(waitedText(0), '今天')
  assert.equal(waitedText(3), '3 天')
})
