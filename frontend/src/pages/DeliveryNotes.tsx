import { useEffect, useState } from 'react'
import { AutoComplete, Button, DatePicker, Empty, Form, Input, InputNumber, Modal, Popconfirm, Space, Table, Tag, message } from 'antd'
import { DeleteOutlined, PlusOutlined } from '@ant-design/icons'
import dayjs from 'dayjs'
import { api } from '../api'

/**
 * 订单里的「送货单」页签（20261201）
 * 点「生成送货单」→ 弹窗带出订单货品和客户税卡信息 → 改好点生成 → 存一条记录并打开打印页。
 * 只有手动点才生成；一张订单可以开多张（分批送货）。单子上不带任何价格。
 * 字段、单号规则见 backend/api/handlers/delivery_note.php
 */

type Item = { key: string; name: string; qty: number | null; unit: string; order_item_id?: number | null }
let seq = 0
const withKey = (it: any): Item => ({ ...it, key: `r${++seq}` })
const openPrint = (id: number) => window.open(`/delivery-notes/${id}/print`, '_blank')

export default function DeliveryNotesTab({ orderId }: { orderId: number }) {
  const [list, setList] = useState<any[]>([])
  const [loading, setLoading] = useState(false)
  /** null 关着；{ } 新建；{ id } 编辑 */
  const [editing, setEditing] = useState<any | null>(null)

  const load = async () => {
    setLoading(true)
    try {
      const r = await api.get('listDeliveryNotes', { order_id: orderId })
      setList(r.items || [])
    } finally {
      setLoading(false)
    }
  }
  useEffect(() => { load() }, [orderId])

  return (
    <div>
      <Space style={{ marginBottom: 12 }} wrap>
        <Button type="primary" icon={<PlusOutlined />} onClick={() => setEditing({})}>生成送货单</Button>
        <span style={{ fontSize: 12, color: '#8c8c8c' }}>
          按订单里的货品生成 SURAT JALAN，可改数量分批送货。送货单上不显示价格。
        </span>
      </Space>
      <Table
        size="small"
        rowKey="id"
        loading={loading}
        dataSource={list}
        pagination={false}
        locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="这张订单还没有送货单" /> }}
        columns={[
          {
            title: '单号',
            dataIndex: 'no',
            width: 150,
            render: (v: string, r: any) => (
              <Space size={6}>
                <span style={{ fontWeight: 600, textDecoration: r.status === 'void' ? 'line-through' : undefined }}>{v}</span>
                {r.status === 'void' && <Tag color="red">已作废</Tag>}
              </Space>
            ),
          },
          { title: '日期', dataIndex: 'date', width: 110 },
          { title: '货品', width: 80, render: (_: any, r: any) => `${r.item_count} 样` },
          { title: '客户名称', dataIndex: 'customer_name', ellipsis: true },
          { title: '收货人', width: 120, ellipsis: true, render: (_: any, r: any) => r.receiver_name || '-' },
          {
            title: '生成人 / 时间',
            width: 150,
            render: (_: any, r: any) => (
              <span style={{ fontSize: 12, color: '#888' }}>{r.created_by_name || '-'} {String(r.created_at || '').slice(5, 16)}</span>
            ),
          },
          {
            title: '操作',
            width: 200,
            render: (_: any, r: any) => (
              <Space size={10}>
                <a style={{ fontWeight: 600 }} onClick={() => openPrint(r.id)}>打印 / 下载 PDF</a>
                {r.status !== 'void' && <a onClick={() => setEditing({ id: r.id })}>编辑</a>}
                {r.status !== 'void' && (
                  <Popconfirm
                    title={`作废送货单 ${r.no}？`}
                    description="作废后单号不会再给别的单用，记录保留"
                    onConfirm={async () => {
                      await api.post('voidDeliveryNote', { id: r.id })
                      message.success('已作废')
                      load()
                    }}
                  >
                    <a style={{ color: '#ff4d4f' }}>作废</a>
                  </Popconfirm>
                )}
              </Space>
            ),
          },
        ]}
      />
      {editing && (
        <DeliveryNoteModal
          orderId={orderId}
          noteId={editing.id}
          onClose={() => setEditing(null)}
          onSaved={(id) => { setEditing(null); load(); openPrint(id) }}
        />
      )}
    </div>
  )
}

function DeliveryNoteModal({ orderId, noteId, onClose, onSaved }: {
  orderId: number
  noteId?: number
  onClose: () => void
  onSaved: (id: number) => void
}) {
  const [form] = Form.useForm()
  const [ready, setReady] = useState(false)
  const [saving, setSaving] = useState(false)
  const [items, setItems] = useState<Item[]>([])
  const [orderItems, setOrderItems] = useState<any[]>([])
  const [opts, setOpts] = useState<{ taxAddress: string; addresses: string[]; receivers: { name: string; phone: string }[] }>({ taxAddress: '', addresses: [], receivers: [] })
  /** 用户自己改过单号就不再跟着日期自动换 */
  const [noTouched, setNoTouched] = useState(false)

  useEffect(() => {
    let alive = true
    ;(async () => {
      try {
        const def = await api.get('getDeliveryNoteDefaults', { order_id: orderId })
        if (!alive) return
        setOrderItems(def.items || [])
        setOpts({ taxAddress: def.tax_address || '', addresses: def.history_addresses || [], receivers: def.history_receivers || [] })
        if (noteId) {
          const r = await api.get('getDeliveryNote', { id: noteId })
          if (!alive) return
          const d = r.data
          form.setFieldsValue({
            customer_name: d.customer_name, address: d.address, receiver_name: d.receiver_name,
            receiver_phone: d.receiver_phone, note: d.note, no: d.no, date: dayjs(d.date),
          })
          setItems((d.items || []).map(withKey))
          setNoTouched(true)   // 已有单号：改日期不自动换号，要换自己改
        } else {
          form.setFieldsValue({ customer_name: def.customer_name || '', address: '', no: def.no, date: dayjs(def.date) })
          setItems((def.items || []).map(withKey))
        }
        setReady(true)
      } catch {
        onClose()
      }
    })()
    return () => { alive = false }
  }, [])

  const onDateChange = async (d: any) => {
    if (!d || noTouched) return
    try {
      const r = await api.get('nextDeliveryNoteNo', { date: d.format('YYYY-MM-DD') })
      form.setFieldValue('no', r.no)
    } catch { /* 单号留着原来的，保存时后端还会查重 */ }
  }

  const patch = (key: string, p: Partial<Item>) => setItems((list) => list.map((it) => (it.key === key ? { ...it, ...p } : it)))

  const submit = async () => {
    const v = await form.validateFields()
    const rows = items.filter((it) => it.name.trim() !== '')
    if (!rows.length) return message.error('至少要有一行货品')
    const bad = rows.find((it) => !(Number(it.qty) > 0))
    if (bad) return message.error(`「${bad.name}」的数量要大于 0`)
    setSaving(true)
    try {
      const r = await api.post('saveDeliveryNote', {
        id: noteId, order_id: orderId,
        customer_name: v.customer_name, address: v.address || '', receiver_name: v.receiver_name || '',
        receiver_phone: v.receiver_phone || '', note: v.note || '', no: v.no || '', date: v.date.format('YYYY-MM-DD'),
        items: rows.map((it) => ({ name: it.name.trim(), qty: Number(it.qty), unit: it.unit || '', order_item_id: it.order_item_id || null })),
      })
      message.success(`送货单 ${r.no} 已${noteId ? '更新' : '生成'}`)
      onSaved(r.id)
    } finally {
      setSaving(false)
    }
  }

  const addressOptions = [
    ...(opts.taxAddress ? [{ value: opts.taxAddress, label: `税卡地址：${opts.taxAddress}` }] : []),
    ...opts.addresses.filter((a) => a !== opts.taxAddress).map((a) => ({ value: a, label: `用过的地址：${a}` })),
  ]

  return (
    <Modal
      open
      title={noteId ? '编辑送货单' : '生成送货单 SURAT JALAN'}
      width={860}
      okText={noteId ? '保存并打开' : '生成'}
      confirmLoading={saving}
      okButtonProps={{ disabled: !ready }}
      onOk={submit}
      onCancel={onClose}
      maskClosable={false}
      destroyOnClose
    >
      <Form form={form} layout="vertical" disabled={!ready} style={{ marginTop: 8 }}>
        <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', columnGap: 16 }}>
          <Form.Item
            name="customer_name"
            label="客户名称"
            style={{ gridColumn: '1 / -1' }}
            rules={[{ required: true, whitespace: true, message: '请填写客户名称' }]}
            extra="默认取客户资料里的公司名称（税卡名称）；没填过就在这里手填"
          >
            <Input placeholder="税卡（NPWP）上的公司名称" />
          </Form.Item>
          <Form.Item
            name="address"
            label="送货地址"
            style={{ gridColumn: '1 / -1' }}
            extra={opts.taxAddress ? '点一下可选税卡地址，也可以直接输入新地址；自提就留空' : '直接输入地址；自提就留空。客户资料里填了「税卡地址」后，这里可以直接选'}
          >
            <AutoComplete options={addressOptions} allowClear>
              <Input.TextArea autoSize={{ minRows: 1, maxRows: 3 }} placeholder="留空 = 自提" />
            </AutoComplete>
          </Form.Item>
          <Form.Item name="receiver_name" label="收货人">
            <AutoComplete
              allowClear
              placeholder="可不填"
              options={opts.receivers.map((r) => ({ value: r.name, label: r.phone ? `${r.name}（${r.phone}）` : r.name }))}
              onSelect={(name: string) => {
                const hit = opts.receivers.find((r) => r.name === name)
                if (hit?.phone) form.setFieldValue('receiver_phone', hit.phone)
              }}
            />
          </Form.Item>
          <Form.Item name="receiver_phone" label="收货人电话">
            <Input placeholder="可不填" />
          </Form.Item>
          <Form.Item name="date" label="日期" rules={[{ required: true, message: '请选择日期' }]}>
            <DatePicker style={{ width: '100%' }} allowClear={false} onChange={onDateChange} />
          </Form.Item>
          <Form.Item name="no" label="单号" extra="自动按「HH-年-月-当月第几张」编，可以手改，不能和别的单重复">
            <Input onChange={() => setNoTouched(true)} />
          </Form.Item>
          <Form.Item name="note" label="备注" style={{ gridColumn: '1 / -1' }}>
            <Input.TextArea autoSize={{ minRows: 1, maxRows: 3 }} placeholder="可不填，填了才会显示在送货单上" />
          </Form.Item>
        </div>
      </Form>

      <div style={{ fontWeight: 600, marginBottom: 6 }}>
        货品明细 <span style={{ fontWeight: 400, fontSize: 12, color: '#8c8c8c' }}>（分批送货就改数量、删掉这次不送的行；送货单上不显示价格）</span>
      </div>
      <Table
        size="small"
        rowKey="key"
        dataSource={items}
        pagination={false}
        scroll={{ y: 300 }}
        locale={{ emptyText: '没有货品，点下面「加一行」' }}
        columns={[
          { title: 'No', width: 44, align: 'center' as const, render: (_: any, _r: Item, i: number) => i + 1 },
          {
            title: '品名规格',
            render: (_: any, r: Item) => (
              <Input.TextArea autoSize={{ minRows: 1, maxRows: 4 }} value={r.name} onChange={(e) => patch(r.key, { name: e.target.value })} placeholder="品名 规格" />
            ),
          },
          {
            title: '数量',
            width: 130,
            render: (_: any, r: Item) => (
              <InputNumber style={{ width: '100%' }} min={0} value={r.qty} onChange={(v) => patch(r.key, { qty: v as number | null })} />
            ),
          },
          {
            title: '单位',
            width: 100,
            render: (_: any, r: Item) => <Input value={r.unit} onChange={(e) => patch(r.key, { unit: e.target.value })} />,
          },
          {
            title: '',
            width: 44,
            render: (_: any, r: Item) => (
              <a style={{ color: '#ff4d4f' }} title="删掉这一行" onClick={() => setItems((list) => list.filter((it) => it.key !== r.key))}><DeleteOutlined /></a>
            ),
          },
        ]}
      />
      <Space style={{ marginTop: 8 }}>
        <Button size="small" icon={<PlusOutlined />} onClick={() => setItems((list) => [...list, withKey({ name: '', qty: 1, unit: '' })])}>加一行</Button>
        <Button size="small" onClick={() => setItems(orderItems.map(withKey))}>恢复成订单全部货品</Button>
      </Space>
    </Modal>
  )
}
