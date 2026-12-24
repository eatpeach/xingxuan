import { useCallback, useEffect, useMemo, useState } from 'react'
import { Button, Card, Input, Popconfirm, Segmented, Space, Table, Tag, message } from 'antd'
import dayjs from 'dayjs'
import { api } from '../../api'
import PayeeForm from './PayeeForm'
import { Payee, md, tiao } from './shared'

const isUnknown = (p: Payee) => p.kind === 'supplier' && !p.supplier_id && !p.category && !p.main_goods

/** 收款公司对照：银行户名 → 是哪家供应商、什么品类；导入记录也在这里 */
export default function PayeeList({ agentLabel, onChanged, onOpen }: { agentLabel: string; onChanged: () => void; onOpen: (key: string) => void }) {
  const [data, setData] = useState<{ items: Payee[]; kinds: Record<string, string>; batches: any[] } | null>(null)
  const [show, setShow] = useState<'unknown' | 'supplier' | 'other'>('unknown')
  const [q, setQ] = useState('')
  const [edit, setEdit] = useState<Payee | null>(null)
  const load = useCallback(() => { api.get('listSupplierPayees').then((r: any) => setData(r)).catch(() => {}) }, [])
  useEffect(load, [load])

  const all = data?.items || []
  const n = { unknown: all.filter(isUnknown).length, supplier: all.filter((p) => p.kind === 'supplier' && !isUnknown(p)).length, other: all.filter((p) => p.kind !== 'supplier').length }
  const list = useMemo(() => all
    .filter((p) => (show === 'other' ? p.kind !== 'supplier' : p.kind === 'supplier' && isUnknown(p) === (show === 'unknown')))
    .filter((p) => !q || `${p.name} ${p.title} ${p.supplier_name || ''} ${p.category} ${p.main_goods}`.toLowerCase().includes(q.toLowerCase()))
    .sort((a, b) => (b.amount || 0) - (a.amount || 0)), [all, show, q])

  return (
    <Card>
      <Space wrap size={12} style={{ marginBottom: 12 }}>
        <Segmented value={show} onChange={(v) => setShow(v as any)} options={[
          { value: 'unknown', label: `认不出的 ${n.unknown}` }, { value: 'supplier', label: `认出来的 ${n.supplier}` }, { value: 'other', label: `不算供应商 ${n.other}` },
        ]} />
        <Input.Search allowClear placeholder="搜户名、供应商、货" onSearch={setQ} onChange={(e) => !e.target.value && setQ('')} style={{ width: 240 }} />
      </Space>
      <Table<Payee> size="small" rowKey="id" loading={!data} dataSource={list} scroll={{ x: 760 }} pagination={list.length > 50 ? { pageSize: 50, showSizeChanger: false } : false}
        locale={{ emptyText: show === 'unknown' ? '都认出来了' : '没有' }}
        columns={[
          { title: '银行户名', render: (_, p) => (p.kind === 'supplier' ? <a onClick={() => onOpen(p.supplier_id ? `s${p.supplier_id}` : `p${p.id}`)}>{p.name}</a> : p.name) },
          ...(show === 'other'
            ? [{ title: '是谁', width: 180, render: (_: unknown, p: Payee) => data?.kinds[p.kind] || p.kind }]
            : [
              ...(show === 'unknown'
                ? [{ title: '线索', width: 420, render: (_: unknown, p: Payee) => (p.remark ? <span className="small">{p.remark}</span> : <span className="muted small">点户名看每一笔付款</span>) }]
                : [
                  { title: '供应商', width: 200, render: (_: unknown, p: Payee) => p.title || p.supplier_name || <span className="muted">-</span> },
                  { title: '品类、货', width: 220, render: (_: unknown, p: Payee) => <div>{p.category && <Tag>{p.category}</Tag>}<span className="muted small">{p.main_goods}</span></div> },
                ]),
              { title: '付了多少', width: 130, align: 'right' as const, render: (_: unknown, p: Payee) => <div>{tiao(p.amount)}<div className="muted small">{p.pay_count} 笔 · {md(p.last_date || '')}</div></div> },
            ]),
          { title: '', width: 70, render: (_, p) => <Button type="link" size="small" onClick={() => setEdit(p)}>{isUnknown(p) ? '认一下' : '改'}</Button> },
        ]}
      />
      {(data?.batches || []).length > 0 && (
        <>
          <div style={{ margin: '20px 0 8px', fontWeight: 600 }}>导入记录</div>
          <Table size="small" rowKey="batch_no" dataSource={data!.batches} pagination={false} scroll={{ x: 640 }}
            columns={[
              { title: '导入时间', width: 150, render: (_: any, b: any) => dayjs(b.created_at).subtract(1, 'hour').format('M-D HH:mm') },
              { title: '流水日期', render: (_: any, b: any) => (b.date_from ? `${b.date_from} 到 ${b.date_to}` : <span className="muted">-</span>) },
              { title: '新增', width: 90, align: 'right' as const, render: (_: any, b: any) => `${b.inserted} 笔` },
              { title: '谁导的', width: 100, dataIndex: 'by_name' },
              { title: '', width: 80, render: (_: any, b: any) => (Number(b.left_rows) > 0 ? (
                <Popconfirm title={`撤销这次导入？会去掉这次写进来的 ${b.left_rows} 笔`} okText="撤销" cancelText="不撤" onConfirm={() => api.post('undoSupplierImport', { batch_no: b.batch_no }).then((r: any) => { message.success(`已去掉 ${r.removed} 笔`); load(); onChanged() }).catch(() => {})}>
                  <Button type="link" size="small" danger>撤销</Button>
                </Popconfirm>
              ) : null) },
            ]}
          />
        </>
      )}
      {edit && data && <PayeeForm payee={edit} kinds={data.kinds} agentLabel={agentLabel} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); load(); onChanged() }} />}
    </Card>
  )
}
