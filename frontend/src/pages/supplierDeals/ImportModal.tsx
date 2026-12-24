import { useMemo, useState } from 'react'
import { Alert, AutoComplete, Button, Modal, Select, Space, Table, Upload, message } from 'antd'
import { InboxOutlined } from '@ant-design/icons'
import { api } from '../../api'
import { PayeeGroup, decodeStatement, groupPayees, missingDays, parseStatement } from '../../utils/bankStatement'
import { CATEGORY_HINTS, md, rp, tiao } from './shared'

interface Known { id: number; kind: string; name: string; category: string }
interface Loaded {
  from: string
  to: string
  totalsOk: boolean | null
  groups: PayeeGroup[]
  known: Record<string, Known>
  kinds: Record<string, string>
  gap: [string, string] | null
}

/**
 * 导入银行流水。文件只在这台电脑的浏览器里读，发上去的只有供应商的「户名、时间、金额」；
 * 工资、税、余额、账号不发。没见过的收款公司要选一下它是谁，选过一次以后就记住了；没选的这次不导，下次再问。
 */
export default function ImportModal({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const [data, setData] = useState<Loaded | null>(null)
  const [pick, setPick] = useState<Record<string, { kind?: string; category?: string; main_goods?: string }>>({})
  const [prepared, setPrepared] = useState<any>(null)
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState<any>(null)

  const read = async (file: File) => {
    setBusy(true)
    try {
      if (/\.json$/i.test(file.name)) {
        // 整理好的对照表：收款公司是谁、每笔对哪张单、买过的货
        const j = JSON.parse(await file.text())
        if (!Array.isArray(j.rows) && !Array.isArray(j.payees) && !Array.isArray(j.lines)) throw new Error('这个 JSON 里没有收款公司、付款或者买过的货')
        setPrepared(j)
        return
      }
      const s = parseStatement(decodeStatement(await file.arrayBuffer()))
      const groups = groupPayees(s.rows)
      const m: any = await api.post('matchSupplierPayees', { names: groups.map((g) => g.name) })
      setData({ from: s.from, to: s.to, totalsOk: s.totalsOk, groups, known: m.matched || {}, kinds: m.kinds, gap: missingDays(m.ranges || [], s.from, s.to) })
    } catch (e: any) {
      if (!e?.isAxiosError) message.error(e?.message || '文件读不了')
    } finally { setBusy(false) }
  }

  const fresh = useMemo(() => (data ? data.groups.filter((g) => !data.known[g.name]) : []), [data])
  const old = useMemo(() => (data ? data.groups.filter((g) => data.known[g.name]?.kind === 'supplier') : []), [data])
  const rows = useMemo(() => {
    if (!data) return []
    return data.groups.filter((g) => (data.known[g.name]?.kind ?? pick[g.name]?.kind) === 'supplier').flatMap((g) => [...g.out, ...g.back])
  }, [data, pick])
  const net = rows.reduce((s, r) => s + r.amount, 0)
  const backs = rows.filter((r) => r.amount < 0)
  const unpicked = fresh.filter((g) => !pick[g.name]?.kind)

  const send = async () => {
    setBusy(true)
    try {
      const body = prepared || {
        file_from: data!.from,
        file_to: data!.to,
        payees: fresh.filter((g) => pick[g.name]?.kind).map((g) => ({ name: g.name, ...pick[g.name] })),
        rows: rows.map((r) => ({ name: r.name, at: r.at, amount: r.amount })),
      }
      setDone(await api.post('importSupplierPayments', body))
      onDone()
    } catch { /* 出错提示由 api 统一弹 */ } finally { setBusy(false) }
  }
  const set = (name: string, v: object) => setPick((p) => ({ ...p, [name]: { ...p[name], ...v } }))

  const footer = done
    ? <Button type="primary" onClick={onClose}>完成</Button>
    : (
      <Space>
        <Button onClick={onClose}>取消</Button>
        <Button type="primary" loading={busy} disabled={!prepared && !rows.length && !fresh.some((g) => pick[g.name]?.kind)} onClick={send}>
          {prepared ? '导入' : `导入 ${rows.length} 笔`}
        </Button>
      </Space>
    )

  return (
    <Modal open title="导入银行流水" width={920} onCancel={onClose} maskClosable={false} footer={footer}>
      {done ? (
        <Alert type="success" showIcon message={`导进来 ${done.inserted} 笔${done.refunds ? `（其中 ${done.refunds} 笔是供应商退回来的）` : ''}`}
          description={(
            <div>
              {done.duplicated > 0 && <div>{done.duplicated} 笔以前导过，跳过{done.updated ? `（其中 ${done.updated} 笔补上了对应的单）` : ''}。</div>}
              {done.auto_linked > 0 && <div>{done.auto_linked} 笔自动对上了订单。</div>}
              {done.payees_new > 0 && <div>新认 {done.payees_new} 家收款公司，下次自动认。</div>}
              {done.lines > 0 && <div>买过的货 {done.lines} 行，可以在「查历史价」里查。</div>}
              {done.skipped + done.bad > 0 && <div>{done.skipped + done.bad} 笔没导（不算供应商，或者时间、金额读不出来）。</div>}
            </div>
          )} />
      ) : prepared ? (
        <Alert type="info" showIcon message="整理好的对照表"
          description={`收款公司 ${(prepared.payees || []).length} 家，付款 ${(prepared.rows || []).length} 笔，买过的货 ${(prepared.lines || []).length} 行。以前导过的不会重复。`} />
      ) : !data ? (
        <>
          <Upload.Dragger accept=".csv,.txt,.json" showUploadList={false} disabled={busy} beforeUpload={(f) => { read(f as unknown as File); return false }}>
            <p className="ant-upload-drag-icon"><InboxOutlined /></p>
            <p>把工行网银下载的账户明细（CSV）拖进来，或者点这里选</p>
          </Upload.Dragger>
          <div style={{ color: '#8c8c8c', marginTop: 12 }}>
            文件只在你的电脑上读。存进系统的只有供应商的户名、时间、金额；工资、税、余额、账号都不会发出去。导过的再导一次不会重复。
          </div>
        </>
      ) : (
        <>
          {data.totalsOk === false && <Alert type="error" showIcon style={{ marginBottom: 12 }} message="逐笔加起来和流水里的合计对不上，文件可能不完整。先重新下载一份再导。" />}
          {data.gap && <Alert type="warning" showIcon style={{ marginBottom: 12 }} message={`${md(data.gap[0])} 到 ${md(data.gap[1])} 的流水还没导过，中间缺了一段。`} />}
          <div style={{ marginBottom: 12 }}>
            流水 {data.from} 到 {data.to}{data.totalsOk && '，和银行合计对得上'}。
            供应商 <b>{rows.length}</b> 笔，净付 <b>{tiao(net)}</b>{backs.length > 0 && `（已扣掉退回来的 ${backs.length} 笔 ${tiao(-backs.reduce((s, r) => s + r.amount, 0))}）`}。
            {old.length > 0 && ` 以前认过的 ${old.length} 家直接导。`}
          </div>
          {fresh.length > 0 && (
            <>
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', margin: '8px 0', gap: 12, flexWrap: 'wrap' }}>
                <b>没见过的收款公司（{fresh.length} 家），选一下是谁</b>
                {unpicked.length > 0 && (
                  <Button size="small" onClick={() => setPick((p) => ({ ...p, ...Object.fromEntries(unpicked.map((g) => [g.name, { ...p[g.name], kind: 'supplier' }])) }))}>
                    剩下的 {unpicked.length} 家都是供应商
                  </Button>
                )}
              </div>
              <Table<PayeeGroup> size="small" rowKey="name" dataSource={fresh} pagination={false} scroll={{ x: 760, y: 380 }}
                columns={[
                  { title: '银行户名', render: (_, g) => g.name },
                  { title: '付了多少', width: 150, align: 'right', render: (_, g) => <div title={rp(g.outTotal)}>{tiao(g.outTotal)}<div style={{ color: '#8c8c8c', fontSize: 12 }}>{g.out.length} 笔{g.back.length > 0 && `，退回 ${tiao(g.backTotal)}`}</div></div> },
                  { title: '是谁', width: 180, render: (_, g) => <Select size="small" style={{ width: '100%' }} placeholder="请选择" allowClear value={pick[g.name]?.kind} onChange={(v) => set(g.name, { kind: v })} options={Object.entries(data.kinds).map(([value, label]) => ({ value, label }))} /> },
                  { title: '品类', width: 170, render: (_, g) => (pick[g.name]?.kind === 'supplier'
                    ? <AutoComplete size="small" style={{ width: '100%' }} placeholder="例：五金工具" value={pick[g.name]?.category} onChange={(v) => set(g.name, { category: v })} options={CATEGORY_HINTS.map((value) => ({ value }))} filterOption={(i, o) => (o?.value || '').includes(i)} />
                    : null) },
                ]}
              />
              {unpicked.length > 0 && <div style={{ color: '#8c8c8c', marginTop: 8 }}>没选的 {unpicked.length} 家这次不导，下次再问你。员工、税选一次就行，以后自动跳过，金额不会存。</div>}
            </>
          )}
        </>
      )}
    </Modal>
  )
}
