import { useEffect, useState } from 'react'
import { AutoComplete, Checkbox, Form, Input, Modal, Select, message } from 'antd'
import { api } from '../../api'
import { CATEGORY_HINTS, Payee } from './shared'

/** 改一家收款公司的资料：叫什么、什么品类、对到系统里哪家、谈下来的条件 */
export default function PayeeForm({ payee, kinds, agentLabel, onClose, onSaved }: {
  payee: Payee
  kinds: Record<string, string>
  agentLabel: string
  onClose: () => void
  onSaved: () => void
}) {
  const [form] = Form.useForm()
  const [suppliers, setSuppliers] = useState<any[]>([])
  const [saving, setSaving] = useState(false)
  const kind = Form.useWatch('kind', form) ?? payee.kind
  useEffect(() => { api.get('listSuppliers', { page: 1, page_size: 5000 }).then((r) => setSuppliers(r.items || [])).catch(() => {}) }, [])

  const save = async () => {
    const v = await form.validateFields()
    setSaving(true)
    try {
      const r: any = await api.post('saveSupplierPayee', {
        id: payee.id, ...v, supplier_id: v.supplier_id || 0, via_agent: v.via_agent ? 1 : 0, settle: v.settle ? 'monthly' : '',
      })
      message.success(r.removed ? `已改成「${kinds[v.kind]}」，${r.removed} 笔付款不再算成交` : '已保存')
      onSaved()
    } catch { /* 出错提示由 api 统一弹 */ } finally { setSaving(false) }
  }

  return (
    <Modal open title="改供应商资料" onCancel={onClose} onOk={save} confirmLoading={saving} okText="保存" width={560} zIndex={9999} destroyOnClose>
      <div style={{ color: '#8c8c8c', marginBottom: 12 }}>银行户名：{payee.name}</div>
      <Form form={form} layout="vertical" initialValues={{ ...payee, supplier_id: payee.supplier_id || undefined, via_agent: Number(payee.via_agent) === 1, settle: payee.settle === 'monthly' }}>
        <Form.Item name="kind" label="这家是" extra={kind !== 'supplier' ? '保存后，付给它的钱不算供应商成交，以后导流水也会自动跳过。' : undefined}>
          <Select options={Object.entries(kinds).map(([value, label]) => ({ value, label }))} />
        </Form.Item>
        {kind === 'supplier' && (
          <>
            <Form.Item name="supplier_id" label="系统里的供应商" extra="几个户名选同一家，会合成一行。">
              <Select allowClear showSearch optionFilterProp="label" placeholder="系统里没有就留空"
                options={suppliers.map((s) => ({ value: Number(s.id), label: `${s.name}（${s.code || s.id}）` }))} />
            </Form.Item>
            <Form.Item name="title" label="页面上显示的名字"><Input placeholder="留空就用系统里的名字，没有就用银行户名" maxLength={60} /></Form.Item>
            <Form.Item name="category" label="品类">
              <AutoComplete options={CATEGORY_HINTS.map((value) => ({ value }))} filterOption={(i, o) => (o?.value || '').includes(i)} placeholder="例：电缆电气" maxLength={20} />
            </Form.Item>
            <Form.Item name="main_goods" label="主要买什么"><Input placeholder="例：安全帽、马甲、鞋套" maxLength={120} /></Form.Item>
            <Form.Item name="rebate" label="返点"><Input placeholder="例：满 100 条返 3%" maxLength={120} /></Form.Item>
            <Form.Item name="terms" label="谈下来的条件"><Input.TextArea autoSize={{ minRows: 2 }} placeholder="例：账期 30 天，明年价格不涨" maxLength={200} /></Form.Item>
            <Form.Item name="remark" label="备注"><Input.TextArea autoSize={{ minRows: 1 }} maxLength={300} /></Form.Item>
            <Form.Item name="settle" valuePropName="checked" noStyle><Checkbox>月结（一笔付款含很多张单）</Checkbox></Form.Item>
            {agentLabel && <Form.Item name="via_agent" valuePropName="checked" noStyle><Checkbox>{agentLabel}找来的供应商</Checkbox></Form.Item>}
          </>
        )}
      </Form>
    </Modal>
  )
}
