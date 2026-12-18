import { test } from 'node:test'
import assert from 'node:assert/strict'
import { parseLeadDate, parseTsv, tsvToImportRows } from '../src/utils/leadSheet.ts'

test('日期：各种写法都认成 YYYY-MM-DD', () => {
  assert.equal(parseLeadDate('2026-12-18'), '2026-12-18')
  assert.equal(parseLeadDate('2026/12/8'), '2026-12-08')
  assert.equal(parseLeadDate('2026年11月9日'), '2026-11-09')
  assert.equal(parseLeadDate('2026-12-11 00:00:00'), '2026-12-11')
  assert.equal(parseLeadDate('12.18', 2026), '2026-12-18')
  assert.equal(parseLeadDate('12.1', 2026), '2026-12-01')
  assert.equal(parseLeadDate('12.10', 2026), '2026-12-10')
  assert.equal(parseLeadDate('11月30日', 2026), '2026-11-30')
})

test('日期：认不出来的给空串，不瞎猜', () => {
  assert.equal(parseLeadDate(''), '')
  assert.equal(parseLeadDate('上周'), '')
  assert.equal(parseLeadDate('2026-02-30'), '')
  assert.equal(parseLeadDate('13.40', 2026), '')
})

test('粘贴内容：格子里的换行、引号、Tab 不会把行拆散', () => {
  const t = '日期\t名称\t备注\n12.18\t张总\t"第一行\n第二行"\n12.17\t"带""引号""的"\t\n\n'
  assert.deepEqual(parseTsv(t), [['日期', '名称', '备注'], ['12.18', '张总', '第一行\n第二行'], ['12.17', '带"引号"的', '']])
})

test('粘贴导入：按表头对列，状态1 往右全部算状态', () => {
  const t = [
    '日期\t进线来源\t对接人\t名称\t联系方式\t需求标签\t需求描述\t进线平台\t备注\t状态1\t状态2\t\t',
    '12.1\t小陈\t小赵\t甲公司\twx1\t客户\t\t视频号\t要电缆\t12.1 已报价\t12.2 没回复\t12.3 暂不要\t',
    '11.9\t小陈\t小赵\t乙公司\twx2\t客户\t\t\t\t\t\t\t',
  ].join('\n')
  const rows = tsvToImportRows(t, 2026)
  assert.equal(rows.length, 2)
  assert.deepEqual(rows[0], { notes: ['12.1 已报价', '12.2 没回复', '12.3 暂不要'], lead_date: '2026-12-01', src_channel: '小陈', handler: '小赵',
    name: '甲公司', contact: 'wx1', lead_type: '客户', demand: '', source: '视频号', remark: '要电缆' })
  assert.deepEqual(rows[1].notes, [])
  assert.equal(rows[1].lead_date, '2026-11-09')
})

test('粘贴导入：没有「进线来源」「对接人」的表（小李客户那种）也认', () => {
  const rows = tsvToImportRows('日期\t名称\t联系方式\t需求标签\t需求描述\t进线平台\t备注\t状态1\n2026/12/11\t丙公司\twx3\t客户\t模板\t微信号\t小号\t已报价', 2026)
  assert.equal(rows[0].lead_date, '2026-12-11')
  assert.equal(rows[0].src_channel, undefined)
  assert.deepEqual(rows[0].notes, ['已报价'])
})
