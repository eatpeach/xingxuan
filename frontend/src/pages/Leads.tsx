import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { PageContainer } from '@ant-design/pro-components'
import { AutoComplete, Button, Checkbox, DatePicker, Dropdown, Input, Modal, Select, Space, Tabs, Tag, Tooltip, Upload, message } from 'antd'
import { DeleteOutlined, EllipsisOutlined, ImportOutlined, PlusOutlined, ReloadOutlined, SearchOutlined } from '@ant-design/icons'
import dayjs from 'dayjs'
import { api } from '../api'
import { tsvToImportRows } from '../utils/leadSheet'

/**
 * 进线表格（20261218）
 *
 * 这一页原来是九步流程 + 红色待办，实际没人用，团队一直在共享表格里记进线。
 * 现在改成和那张表格同一个格式：一个负责人一个标签页，固定列后面是 状态1、状态2…（一次跟进写一格）。
 * 点格子直接改，改完自动保存；一次只存一格，两个人同时改同一行的不同格子不会互相盖掉。
 * 每 20 秒自动刷新一次（正在改格子的时候不刷），所以大家看到的是同一份。
 */

interface Row {
  id: number
  sheet: string
  lead_date: string
  src_channel: string
  handler: string
  name: string
  contact: string
  lead_type: string
  demand: string
  source: string
  remark: string
  row_mark: string
  notes: string[]
  owner_id: number
  updated_at: string
}
type FieldKey = 'lead_date' | 'src_channel' | 'handler' | 'name' | 'contact' | 'lead_type' | 'demand' | 'source' | 'remark'
type Draft = Record<FieldKey, string> & { notes: string[] }

const COLS: { key: FieldKey; title: string; width: number; kind?: 'date' | 'pick'; optional?: boolean }[] = [
  { key: 'lead_date', title: '日期', width: 104, kind: 'date' },
  { key: 'src_channel', title: '进线来源', width: 96, kind: 'pick', optional: true },
  { key: 'handler', title: '对接人', width: 84, kind: 'pick', optional: true },
  { key: 'name', title: '名称', width: 180 },
  { key: 'contact', title: '联系方式', width: 160 },
  { key: 'lead_type', title: '需求标签', width: 92, kind: 'pick' },
  { key: 'demand', title: '需求描述', width: 230 },
  { key: 'source', title: '进线平台', width: 104, kind: 'pick' },
  { key: 'remark', title: '备注', width: 250 },
]
const NOTE_W = 210

// 老的九步流程留下来的几条进线，来源 / 类型存的是英文代号，显示时翻成中文（改过一次就按改的字存）
const LEGACY_LABEL: Record<string, string> = {
  shipinhao: '视频号', douyin: '抖音', xiaohongshu: '小红书', tiktok: 'TikTok', instagram: 'Instagram', other: '其他',
  direct: '直接采购客户', potential: '潜在客户', referral: '转介绍/资源客户', consult: '普通咨询',
}
const show = (key: FieldKey, v: string) => ((key === 'source' || key === 'lead_type') && LEGACY_LABEL[v]) || v
const DEFAULT_TYPES = ['客户', '厂家', '物流']

const todayStr = () => dayjs().format('YYYY-MM-DD')

export default function LeadsPage() {
  const [rows, setRows] = useState<Row[]>([])
  const [sheetNames, setSheetNames] = useState<string[]>([])
  const [extraSheets, setExtraSheets] = useState<string[]>([])   // 刚新建、还没有行的标签页
  const [active, setActive] = useState<string>('')
  const [loading, setLoading] = useState(true)
  const [canImport, setCanImport] = useState(false)
  const [me, setMe] = useState('')
  const [kw, setKw] = useState('')
  const [typeFilter, setTypeFilter] = useState<string | undefined>()
  const [editing, setEditing] = useState<{ id: number; col: string } | null>(null)   // col：字段名，或 n0、n1…（状态格）
  const [draft, setDraft] = useState<Draft | null>(null)
  const [savingDraft, setSavingDraft] = useState(false)
  const [importOpen, setImportOpen] = useState(false)
  const [forceOptional, setForceOptional] = useState<Record<string, boolean>>(() => {
    try { return JSON.parse(localStorage.getItem('lead_sheet_optional') || '{}') } catch { return {} }
  })
  const busy = useRef(0)   // 还没存完的格子数；不为 0 时自动刷新先让一让

  const load = useCallback(async (silent = false) => {
    if (!silent) setLoading(true)
    try {
      const r = await api.get('listLeadSheet')
      setRows(r.items || [])
      setSheetNames((r.sheets || []).map((s: any) => s.name))
      setCanImport(!!r.can_import)
      setMe(r.me || '')
    } catch { /* 拦截器已经提示过 */ }
    if (!silent) setLoading(false)
  }, [])

  useEffect(() => { load() }, [load])

  // 自动刷新：别人改了什么，20 秒内能看到。自己正在改 / 正在填新行 / 页面没在看的时候不刷
  const idle = !editing && !draft && !importOpen
  useEffect(() => {
    if (!idle) return
    const t = window.setInterval(() => {
      if (document.visibilityState === 'visible' && busy.current === 0) load(true)
    }, 20000)
    return () => window.clearInterval(t)
  }, [idle, load])

  const allSheets = useMemo(() => {
    const names = [...sheetNames, ...extraSheets.filter((x) => !sheetNames.includes(x))]
    return names.length ? names : [`${me || '我的'}客户`]
  }, [sheetNames, extraSheets, me])

  useEffect(() => {
    if (!allSheets.includes(active)) setActive(allSheets[0])
  }, [allSheets, active])

  const tabRows = useMemo(() => rows.filter((r) => r.sheet === active), [rows, active])
  const shown = useMemo(() => {
    const k = kw.trim().toLowerCase()
    return tabRows.filter((r) => {
      if (typeFilter && (typeFilter === '__none' ? r.lead_type !== '' : show('lead_type', r.lead_type) !== typeFilter)) return false
      if (!k) return true
      return [r.name, r.contact, r.demand, r.remark, r.src_channel, r.handler, show('source', r.source), r.lead_date, ...r.notes]
        .some((x) => String(x || '').toLowerCase().includes(k))
    })
  }, [tabRows, kw, typeFilter])

  // 进线来源 / 对接人：这个标签页里有人填过才显示（小李客户那页原来就没有这两列），也可以手动打开
  const hasOptional = useMemo(() => tabRows.some((r) => r.src_channel || r.handler), [tabRows])
  const showOptional = forceOptional[active] ?? hasOptional
  const cols = useMemo(() => COLS.filter((c) => !c.optional || showOptional), [showOptional])
  const noteCount = useMemo(() => Math.max(2, ...tabRows.map((r) => r.notes.length + 1), (draft?.notes.length ?? 0) + 1), [tabRows, draft])

  const picks = useMemo(() => {
    const uniq = (k: FieldKey, base: string[] = []) => {
      const seen = new Set<string>(base)
      rows.forEach((r) => { const v = show(k, r[k]); if (v) seen.add(v) })
      return [...seen]
    }
    return { lead_type: uniq('lead_type', DEFAULT_TYPES), source: uniq('source'), src_channel: uniq('src_channel'), handler: uniq('handler') } as Record<string, string[]>
  }, [rows])

  const stats = useMemo(() => {
    const month = dayjs().format('YYYY-MM')
    const today = todayStr()
    return {
      total: tabRows.length,
      month: tabRows.filter((r) => r.lead_date.startsWith(month)).length,
      today: tabRows.filter((r) => r.lead_date === today).length,
    }
  }, [tabRows])

  /** 存一格。先把页面上的改掉（不等服务器），存失败再整表重新拉 */
  const saveCell = async (row: Row, col: string, value: string) => {
    const v = value.trim()
    const isNote = col[0] === 'n' && /^n\d+$/.test(col)
    const idx = isNote ? Number(col.slice(1)) : -1
    const old = isNote ? row.notes[idx] ?? '' : String((row as any)[col] ?? '')
    if (v === old.trim()) return
    if (col === 'name' && v === '') { message.warning('名称不能为空。不要这一行了请用右边的「删除」'); return }
    setRows((list) => list.map((r) => {
      if (r.id !== row.id) return r
      if (!isNote) return { ...r, [col]: v }
      const notes = [...r.notes]
      while (notes.length <= idx) notes.push('')
      notes[idx] = v
      while (notes.length && notes[notes.length - 1] === '') notes.pop()
      return { ...r, notes }
    }))
    busy.current++
    try {
      const r = await api.post('saveLeadCell', isNote ? { lead_id: row.id, note_index: idx, value: v } : { lead_id: row.id, field: col, value: v })
      if (r.row) setRows((list) => list.map((x) => (x.id === row.id ? r.row : x)))
    } catch {
      load(true)
    } finally {
      busy.current--
    }
  }

  const startDraft = () => {
    const last = tabRows[0]
    setEditing(null)
    setDraft({
      lead_date: todayStr(), name: '', contact: '', lead_type: '', demand: '', source: '', remark: '',
      // 进线来源、对接人一般每行都一样，照着上一行先填好
      src_channel: showOptional ? last?.src_channel || '' : '', handler: showOptional ? last?.handler || '' : '',
      notes: [],
    })
  }
  const saveDraft = async () => {
    if (!draft) return
    if (!draft.name.trim()) { message.warning('请先填名称'); return }
    setSavingDraft(true)
    try {
      const r = await api.post('addLeadRow', { sheet: active, ...draft })
      if (r.row) setRows((list) => [r.row, ...list])
      if (!sheetNames.includes(active)) setSheetNames((s) => [...s, active])
      setDraft(null)
      message.success('已添加')
    } catch { /* 已提示 */ }
    setSavingDraft(false)
  }

  const removeRow = (row: Row) => {
    Modal.confirm({
      title: `删除「${row.name}」这一行？`,
      content: '删掉以后这一行的所有状态记录都没了。',
      okText: '删除', okButtonProps: { danger: true }, cancelText: '不删',
      onOk: async () => {
        await api.post('deleteLeadRow', { lead_id: row.id })
        setRows((list) => list.filter((r) => r.id !== row.id))
        message.success('已删除')
      },
    })
  }

  const addSheet = () => {
    let name = ''
    Modal.confirm({
      title: '新建标签页',
      icon: null,
      content: (
        <div>
          <Input placeholder="比如：小王客户" maxLength={30} onChange={(e) => { name = e.target.value }} autoFocus />
          <div style={{ color: '#8c8c8c', fontSize: 12, marginTop: 8 }}>
            名字写成「某某客户」，这一页的进线在周报里就算到叫「某某」的同事名下。加了第一行以后，其他人才看得到这个标签页。
          </div>
        </div>
      ),
      okText: '新建', cancelText: '取消',
      onOk: () => {
        const n = name.trim().replace(/\s+/g, ' ')
        if (!n) { message.warning('请填名字'); return Promise.reject() }
        if (!allSheets.includes(n)) setExtraSheets((s) => [...s, n])
        setActive(n)
        return Promise.resolve()
      },
    })
  }

  /** 这一行里所有能改的格子，按从左到右的顺序（Tab 键跳格用） */
  const colOrder = useMemo(() => [...cols.map((c) => c.key as string), ...Array.from({ length: noteCount }, (_, i) => `n${i}`)], [cols, noteCount])
  const moveNext = (row: Row, col: string, back: boolean) => {
    const i = colOrder.indexOf(col) + (back ? -1 : 1)
    setEditing(i >= 0 && i < colOrder.length ? { id: row.id, col: colOrder[i] } : null)
  }

  const renderCell = (row: Row, col: string, kind: 'date' | 'pick' | undefined, value: string, display: string) => {
    const on = editing?.id === row.id && editing.col === col
    if (!on) {
      return (
        <div className="ls-view" title={display.length > 40 ? display : undefined} onClick={() => { setDraft(null); setEditing({ id: row.id, col }) }}>
          {display || '\u00a0'}
        </div>
      )
    }
    const done = (v: string) => { setEditing((e) => (e && e.id === row.id && e.col === col ? null : e)); saveCell(row, col, v) }
    return <CellEditor kind={kind} value={kind ? display : value} options={picks[col] || []}
      onDone={done} onCancel={() => setEditing(null)} onTab={(v, back) => { saveCell(row, col, v); moveNext(row, col, back) }} />
  }

  const renderDraftCell = (col: string, kind: 'date' | 'pick' | undefined) => {
    if (!draft) return null
    const isNote = /^n\d+$/.test(col)
    const idx = isNote ? Number(col.slice(1)) : -1
    const value = isNote ? draft.notes[idx] ?? '' : draft[col as FieldKey]
    const set = (v: string) => setDraft((d) => {
      if (!d) return d
      if (!isNote) return { ...d, [col]: v }
      const notes = [...d.notes]
      while (notes.length <= idx) notes.push('')
      notes[idx] = v
      return { ...d, notes }
    })
    if (kind === 'date') {
      return <DatePicker size="small" allowClear={false} style={{ width: '100%' }} value={value ? dayjs(value) : null} onChange={(d) => set(d ? d.format('YYYY-MM-DD') : todayStr())} />
    }
    if (kind === 'pick') {
      return <AutoComplete size="small" style={{ width: '100%' }} value={value} onChange={(v) => set(String(v ?? ''))}
        options={(picks[col] || []).map((x) => ({ value: x }))} filterOption={(i, o) => String(o?.value ?? '').includes(i)} />
    }
    return <Input.TextArea size="small" autoSize={{ minRows: 1, maxRows: 6 }} value={value} autoFocus={col === 'name'}
      placeholder={col === 'name' ? '名称（必填）' : undefined} onChange={(e) => set(e.target.value)} />
  }

  const typeOptions = useMemo(() => [...picks.lead_type.map((x) => ({ value: x, label: x })), { value: '__none', label: '没填标签的' }], [picks])
  const tableWidth = 44 + cols.reduce((s, c) => s + c.width, 0) + noteCount * NOTE_W + 54

  return (
    <PageContainer title="进线跟进">
      <div className="ls-wrap">
        <Tabs
          activeKey={active}
          onChange={(k) => { setActive(k); setEditing(null); setDraft(null); setKw(''); setTypeFilter(undefined) }}
          items={allSheets.map((s) => ({ key: s, label: `${s}（${rows.filter((r) => r.sheet === s).length}）` }))}
          tabBarExtraContent={<Button type="link" size="small" icon={<PlusOutlined />} onClick={addSheet}>新建标签页</Button>}
          style={{ marginBottom: 4 }}
        />
        <div className="ls-bar">
          <Space wrap size={8}>
            <Button type="primary" icon={<PlusOutlined />} onClick={startDraft} disabled={!!draft}>新增一行</Button>
            <Input allowClear prefix={<SearchOutlined />} placeholder="搜名称 / 联系方式 / 需求 / 状态" value={kw} onChange={(e) => setKw(e.target.value)} style={{ width: 260 }} />
            <Select allowClear placeholder="需求标签" value={typeFilter} onChange={setTypeFilter} options={typeOptions} style={{ width: 130 }} />
            <Checkbox checked={showOptional} onChange={(e) => {
              const next = { ...forceOptional, [active]: e.target.checked }
              setForceOptional(next)
              try { localStorage.setItem('lead_sheet_optional', JSON.stringify(next)) } catch { /* 存不了就只管这一次 */ }
            }}>显示「进线来源」「对接人」</Checkbox>
          </Space>
          <Space size={12}>
            <span className="ls-stat">共 <b>{stats.total}</b> 条 · 本月 <b>{stats.month}</b> · 今天 <b>{stats.today}</b>{shown.length !== tabRows.length ? <> · 筛出 <b>{shown.length}</b></> : null}</span>
            <Tooltip title="每 20 秒自动刷新一次；点这里马上刷新"><Button icon={<ReloadOutlined />} onClick={() => load()} loading={loading} /></Tooltip>
            {canImport && <Button icon={<ImportOutlined />} onClick={() => setImportOpen(true)}>导入</Button>}
          </Space>
        </div>
        <div className="ls-tip">点格子直接改，按回车或点别处就自动保存（格子里换行用 Shift + 回车，Tab 跳到下一格）。每次跟进在后面的「状态」里写一格，写满了会自动多出一列。</div>

        <div className="ls-scroll">
          <table className="ls-table" style={{ width: tableWidth }}>
            <colgroup>
              <col style={{ width: 44 }} />
              {cols.map((c) => <col key={c.key} style={{ width: c.width }} />)}
              {Array.from({ length: noteCount }, (_, i) => <col key={`n${i}`} style={{ width: NOTE_W }} />)}
              <col style={{ width: 54 }} />
            </colgroup>
            <thead>
              <tr>
                <th>#</th>
                {cols.map((c) => <th key={c.key} className={c.key === 'name' ? 'ls-name' : undefined}>{c.title}</th>)}
                {Array.from({ length: noteCount }, (_, i) => <th key={`n${i}`}>状态{i + 1}</th>)}
                <th className="ls-act" />
              </tr>
            </thead>
            <tbody>
              {draft && (
                <tr className="ls-draft">
                  <td className="ls-idx">新</td>
                  {cols.map((c) => <td key={c.key} className={c.key === 'name' ? 'ls-name' : undefined}>{renderDraftCell(c.key, c.kind)}</td>)}
                  {Array.from({ length: noteCount }, (_, i) => (
                    <td key={`n${i}`}>{i === 0 ? renderDraftCell('n0', undefined) : null}</td>
                  ))}
                  <td className="ls-act">
                    <Space direction="vertical" size={2}>
                      <Button type="primary" size="small" loading={savingDraft} onClick={saveDraft}>保存</Button>
                      <Button size="small" onClick={() => setDraft(null)}>取消</Button>
                    </Space>
                  </td>
                </tr>
              )}
              {shown.map((r, i) => (
                <tr key={r.id} className={r.row_mark ? `ls-${r.row_mark}` : undefined}>
                  <td className="ls-idx">{i + 1}</td>
                  {cols.map((c) => (
                    <td key={c.key} className={[c.key === 'name' ? 'ls-name' : '', editing?.id === r.id && editing.col === c.key ? 'ls-on' : ''].join(' ').trim() || undefined}>
                      {renderCell(r, c.key, c.kind, r[c.key], show(c.key, r[c.key]))}
                    </td>
                  ))}
                  {Array.from({ length: noteCount }, (_, k) => (
                    <td key={`n${k}`} className={editing?.id === r.id && editing.col === `n${k}` ? 'ls-on' : undefined}>
                      {renderCell(r, `n${k}`, undefined, r.notes[k] ?? '', r.notes[k] ?? '')}
                    </td>
                  ))}
                  <td className="ls-act">
                    <Dropdown trigger={['click']} menu={{
                      items: [
                        { key: 'gray', label: r.row_mark === 'gray' ? '取消标灰' : '整行标灰（不再跟进）' },
                        { key: 'red', label: r.row_mark === 'red' ? '取消标红' : '整行标红（重点）' },
                        { type: 'divider' },
                        { key: 'del', label: '删除这一行', danger: true, icon: <DeleteOutlined /> },
                      ],
                      onClick: ({ key }) => {
                        if (key === 'del') removeRow(r)
                        else saveCell(r, 'row_mark', r.row_mark === key ? '' : key)
                      },
                    }}>
                      <Button type="text" size="small" icon={<EllipsisOutlined />} />
                    </Dropdown>
                  </td>
                </tr>
              ))}
              {!loading && !draft && shown.length === 0 && (
                <tr><td colSpan={cols.length + noteCount + 2} className="ls-empty">
                  {tabRows.length ? '没有符合条件的行' : <>这个标签页还没有进线。点左上角「新增一行」开始记{canImport ? '，或者用右上角「导入」把原来表格里的数据搬进来' : ''}。</>}
                </td></tr>
              )}
            </tbody>
          </table>
        </div>
      </div>

      {importOpen && <ImportModal sheets={allSheets} current={active} onClose={() => setImportOpen(false)}
        onDone={(sheet) => { setImportOpen(false); setActive(sheet); load() }} />}

      <style>{STYLE}</style>
    </PageContainer>
  )
}

/** 正在改的那一格 */
function CellEditor({ kind, value, options, onDone, onCancel, onTab }: {
  kind?: 'date' | 'pick'
  value: string
  options: string[]
  onDone: (v: string) => void
  onCancel: () => void
  onTab: (v: string, back: boolean) => void
}) {
  const [v, setV] = useState(value)
  const settled = useRef(false)   // 回车 / Tab / Esc 已经处理过了，随后那次失焦就不要再存一遍
  const finish = (fn: () => void) => { if (!settled.current) { settled.current = true; fn() } }
  if (kind === 'date') {
    return (
      <DatePicker size="small" autoFocus defaultOpen allowClear={false} style={{ width: '100%' }} value={v ? dayjs(v) : null}
        onChange={(d) => finish(() => onDone(d ? d.format('YYYY-MM-DD') : value))}
        onOpenChange={(open) => { if (!open) window.setTimeout(() => finish(onCancel), 0) }} />
    )
  }
  const onKey = (e: React.KeyboardEvent) => {
    if (e.key === 'Escape') { e.preventDefault(); finish(onCancel) }
    else if (e.key === 'Tab') { e.preventDefault(); finish(() => onTab(v, e.shiftKey)) }
    else if (e.key === 'Enter' && !e.shiftKey && !(e.nativeEvent as any).isComposing) { e.preventDefault(); finish(() => onDone(v)) }
  }
  if (kind === 'pick') {
    return (
      <AutoComplete size="small" autoFocus defaultOpen style={{ width: '100%' }} value={v} onChange={(x) => setV(String(x ?? ''))}
        options={options.map((x) => ({ value: x }))} filterOption={(i, o) => String(o?.value ?? '').includes(i)}
        onSelect={(x) => finish(() => onDone(String(x)))} onBlur={() => finish(() => onDone(v))} onKeyDown={onKey} />
    )
  }
  return (
    <Input.TextArea size="small" autoFocus autoSize={{ minRows: 1, maxRows: 10 }} value={v} onChange={(e) => setV(e.target.value)}
      onFocus={(e) => { const n = e.target.value.length; e.target.setSelectionRange(n, n) }}
      onBlur={() => finish(() => onDone(v))} onKeyDown={onKey} />
  )
}

/** 导入：从表格里复制粘贴，或者选一个整理好的 .json 文件 */
function ImportModal({ sheets, current, onClose, onDone }: { sheets: string[]; current: string; onClose: () => void; onDone: (sheet: string) => void }) {
  const [sheet, setSheet] = useState(current)
  const [text, setText] = useState('')
  const [fileRows, setFileRows] = useState<any[] | null>(null)
  const [fileName, setFileName] = useState('')
  const [saving, setSaving] = useState(false)
  const rows = useMemo(() => fileRows ?? tsvToImportRows(text), [fileRows, text])
  const bad = rows.filter((r) => !String(r.name || '').trim() || !r.lead_date).length

  const readFile = (f: File) => {
    const fr = new FileReader()
    fr.onload = () => {
      try {
        const j = JSON.parse(String(fr.result || ''))
        const list = Array.isArray(j) ? j : j.rows
        if (!Array.isArray(list)) throw new Error('文件里没有 rows')
        if (!Array.isArray(j) && j.sheet) setSheet(String(j.sheet))
        setFileRows(list)
        setFileName(f.name)
        setText('')
      } catch (e: any) {
        message.error(`这个文件读不了：${e?.message || e}`)
      }
    }
    fr.readAsText(f)
    return false
  }

  const submit = async () => {
    const s = sheet.trim()
    if (!s) { message.warning('请选要导到哪个标签页'); return }
    if (!rows.length) { message.warning('还没有要导入的内容'); return }
    setSaving(true)
    try {
      const r = await api.post('importLeadRows', { sheet: s, rows })
      Modal.success({
        title: `导入完成：${s}`,
        content: `新增 ${r.inserted} 行；和已有数据重复、跳过 ${r.skipped} 行；缺名称或日期认不出、没导 ${r.bad} 行。`,
        onOk: () => onDone(s),
      })
    } catch { /* 已提示 */ }
    setSaving(false)
  }

  return (
    <Modal open title="导入进线" width={760} onCancel={onClose} onOk={submit} okText={rows.length ? `导入 ${rows.length - bad} 行` : '导入'} confirmLoading={saving} destroyOnClose>
      <Space direction="vertical" size={12} style={{ width: '100%' }}>
        <div>
          <span style={{ marginRight: 8 }}>导到哪个标签页：</span>
          <AutoComplete style={{ width: 240 }} value={sheet} onChange={(v) => setSheet(String(v ?? ''))} options={sheets.map((s) => ({ value: s }))} placeholder="选一个，或直接写新名字" />
        </div>
        <div>
          <div style={{ marginBottom: 6 }}>方法一：在原来的表格里连表头一起全选、复制，粘贴到下面</div>
          <Input.TextArea rows={7} value={text} disabled={!!fileRows} onChange={(e) => setText(e.target.value)}
            placeholder={'第一行要是表头：日期  名称  联系方式  需求标签  需求描述  进线平台  备注  状态1  状态2 …\n（有「进线来源」「对接人」两列也认得）\n日期写 2026-12-18、2026/12/18、12.18、12月18日 都行，只写月日的按今年算'} />
        </div>
        <div>
          <span style={{ marginRight: 8 }}>方法二：选整理好的 .json 文件</span>
          <Upload accept=".json,application/json" showUploadList={false} beforeUpload={readFile}><Button size="small">选择文件</Button></Upload>
          {fileRows && <Tag closable onClose={() => { setFileRows(null); setFileName('') }} style={{ marginLeft: 8 }}>{fileName}</Tag>}
        </div>
        {rows.length > 0 && (
          <div style={{ background: '#f6ffed', border: '1px solid #b7eb8f', borderRadius: 6, padding: '8px 12px' }}>
            认出 <b>{rows.length}</b> 行{bad ? <>，其中 <b style={{ color: '#cf1322' }}>{bad}</b> 行缺名称或日期认不出，不会导入</> : null}。
            例如第一行：{rows[0].lead_date || '（日期认不出）'} · {rows[0].name || '（没有名称）'}{rows[0].notes?.length ? ` · 状态 ${rows[0].notes.length} 格` : ''}
            <div style={{ color: '#8c8c8c', fontSize: 12, marginTop: 4 }}>同一个标签页里「日期 + 名称 + 联系方式」完全一样的行，已经有的不会重复导入。</div>
          </div>
        )}
      </Space>
    </Modal>
  )
}

const STYLE = `
.ls-wrap{background:#fff;border-radius:8px;padding:8px 16px 16px}
.ls-bar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:6px}
.ls-stat{color:#595959;font-size:13px}
.ls-tip{color:#8c8c8c;font-size:12px;margin-bottom:8px}
.ls-scroll{overflow:auto;max-height:calc(100vh - 300px);min-height:320px;border:1px solid #e5e6eb;border-radius:6px}
.ls-table{border-collapse:separate;border-spacing:0;table-layout:fixed;font-size:13px}
.ls-table th{position:sticky;top:0;z-index:3;background:#f2f3f5;font-weight:600;text-align:left;padding:7px 8px;border-right:1px solid #e5e6eb;border-bottom:1px solid #d9d9d9;white-space:nowrap}
.ls-table td{border-right:1px solid #eeeeee;border-bottom:1px solid #eeeeee;padding:0;vertical-align:top;background:#fff}
.ls-table tbody tr:hover td{background:#f7faff}
.ls-view{padding:6px 8px;min-height:30px;cursor:text;white-space:pre-wrap;word-break:break-word;display:-webkit-box;-webkit-line-clamp:4;-webkit-box-orient:vertical;overflow:hidden;line-height:1.45}
.ls-view:hover{box-shadow:inset 0 0 0 1px #91caff}
.ls-on{box-shadow:inset 0 0 0 2px #1677ff;background:#fff !important;padding:2px !important}
.ls-idx{color:#bfbfbf;text-align:center;padding:6px 0 !important;font-size:12px}
.ls-act{text-align:center;padding:3px 0 !important}
.ls-gray td{background:#ebebeb;color:#8c8c8c}
.ls-gray:hover td{background:#e3e3e3 !important}
.ls-red td{color:#cf1322}
.ls-draft td{background:#fffbe6 !important;padding:4px !important}
/* 往右拖着看状态的时候，名称和右边的操作一直留在两边，不会不知道这一行是谁 */
.ls-table td.ls-name{position:sticky;left:0;z-index:2;box-shadow:1px 0 0 #d9d9d9}
.ls-table th.ls-name{left:0;z-index:4;box-shadow:1px 0 0 #d9d9d9}
.ls-table td.ls-act{position:sticky;right:0;z-index:2;box-shadow:-1px 0 0 #d9d9d9}
.ls-table th.ls-act{right:0;z-index:4}
.ls-empty{text-align:center;color:#8c8c8c;padding:48px 0 !important}
`
