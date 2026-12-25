import { useCallback, useEffect, useState } from 'react'
import { Alert, Button, Checkbox, Empty, Form, Image, Input, Modal, Popconfirm, Radio, Space, Tag, Tooltip, Typography, message } from 'antd'
import { CopyOutlined, EditOutlined, EnvironmentOutlined, LinkOutlined, PlusOutlined, ReloadOutlined } from '@ant-design/icons'
import dayjs from 'dayjs'
import { api } from '../../api'
import { copyText } from '../../utils/copyText'
import { hasLalamoveLink } from '../../utils/driverMap'

/**
 * 商机里的「客户进度链接」和「发货跟踪」（20261218）。规则见 backend/api/handlers/track.php 文件头。
 *
 * - 客户进度链接：一个商机一条，发给客户自己看报价 / 付款 / 发货 / 司机位置。
 * - 发货跟踪：一车货一条司机链接，发给供应商或司机（货拉拉、供应商自己的车、我们的车都一样）。
 *   司机不点的话，这里「手动更新进度」补上。
 * - 叫的拉拉木（20261225）：把 App 里「分享」出来的链接贴进来，点一下「让客户直接看到司机位置」，
 *   客户的进度链接里就直接显示拉拉木的实时地图，不用再单独发拉拉木链接。
 * 话术只复制，由人自己发（不连企业微信）。
 */

export const SHIP_STATUS: Record<string, { text: string; color: string }> = {
  preparing: { text: '备货中', color: 'default' },
  loaded: { text: '已装车', color: 'cyan' },
  departed: { text: '运输中', color: 'blue' },
  arrived: { text: '已到达', color: 'orange' },
  signed: { text: '已签收', color: 'green' },
  cancelled: { text: '已取消', color: 'default' },
}
const ACTOR: Record<string, string> = { driver: '司机', staff: '跟单', customer: '客户' }
const origin = () => window.location.origin

/** 开之前要让人知道的事：按钮的确认框和编辑弹窗里用同一段 */
const LIVE_WARN = '地图上有取货点的图标（取货地址和发货人名字不显示）。不想让客户知道货从哪里发的，就不要开。'

const copy = (text: string, ok = '已复制') => copyText(text).then(() => message.success(ok)).catch(() => message.error('复制失败'))

/** 客户进度链接（概览右上角的弹窗、交付流程里都用这一块） */
export function TrackLinkBox({ inquiryId, customerName }: { inquiryId: number; customerName?: string }) {
  const [info, setInfo] = useState<any>(null)
  const [busy, setBusy] = useState(false)
  const load = useCallback(() => {
    api.get('getTrackInfo', { inquiry_id: inquiryId }).then((r: any) => setInfo(r.data)).catch(() => {})
  }, [inquiryId])
  useEffect(load, [load])
  const make = (reset = false) => {
    setBusy(true)
    api.post('createTrackLink', { inquiry_id: inquiryId, reset: reset ? 1 : 0 })
      .then(() => { load(); if (reset) message.success('已换成新链接，旧链接打不开了') })
      .catch(() => {}).finally(() => setBusy(false))
  }
  const link = info?.link
  const url = link ? `${origin()}/p/track/${link.token}` : ''
  const who = (customerName || '').trim()
  const zh = `${who ? who + '您好' : '您好'}，这是您这单的进度链接，报价、付款、发货、司机位置都能随时打开看：\n${url}`
  const id = `Halo ${who ? 'Bapak/Ibu ' + who : 'Bapak/Ibu'}, ini link untuk memantau pesanan Anda (harga, pembayaran, pengiriman, dan lokasi sopir). Bisa dibuka kapan saja:\n${url}`
  if (!info) return null
  return (
    <div className="track-box">
      {!link ? (
        <Space direction="vertical">
          <span className="muted">还没有客户进度链接。生成后发给客户，客户不用登录就能看报价进度、付款状态、发货和司机位置。</span>
          <Button type="primary" icon={<LinkOutlined />} loading={busy} onClick={() => make(false)}>生成客户进度链接</Button>
        </Space>
      ) : (
        <Space direction="vertical" style={{ width: '100%' }}>
          <Typography.Text copyable={{ text: url }} style={{ wordBreak: 'break-all' }}>{url}</Typography.Text>
          <Space wrap>
            <Button icon={<CopyOutlined />} onClick={() => copy(zh, '中文话术已复制，去微信里粘贴发给客户')}>复制中文话术</Button>
            <Button icon={<CopyOutlined />} onClick={() => copy(id, '印尼语话术已复制')}>复制印尼语话术</Button>
            <Button href={url} target="_blank">预览客户看到的样子</Button>
            <Popconfirm title="换一条新链接？" description="旧链接马上打不开，要把新链接重新发给客户。" onConfirm={() => make(true)}>
              <Button danger icon={<ReloadOutlined />} loading={busy}>换一条</Button>
            </Popconfirm>
          </Space>
          <span className="muted" style={{ fontSize: 12 }}>
            客户打开过 {link.view_count || 0} 次{link.last_viewed_at ? `，最近一次 ${dayjs(link.last_viewed_at).format('MM-DD HH:mm')}（北京时间）` : ''}。
            客户看不到成本、毛利、供应商和内部备注；报价单「已发送」后才显示价格。
          </span>
        </Space>
      )}
    </div>
  )
}

/** 交付流程里的「发货跟踪」 */
export default function DeliveryTracking({ inquiryId }: { inquiryId: number }) {
  const [info, setInfo] = useState<any>(null)
  const [edit, setEdit] = useState<any>(null)        // {} = 新建；有 id = 修改
  const [manual, setManual] = useState<any>(null)    // 手动更新进度
  const load = useCallback(() => {
    api.get('getTrackInfo', { inquiry_id: inquiryId }).then((r: any) => setInfo(r.data)).catch(() => {})
  }, [inquiryId])
  useEffect(load, [load])

  const driverUrl = (s: any) => `${origin()}/p/drive/${s.token}`
  const driverMsg = (s: any) => `Halo Pak, ini link untuk pengiriman ${s.title}${s.items_text ? ` (${s.items_text.split('\n')[0]})` : ''}.\n`
    + `Tolong buka link ini saat jalan: isi nomor plat, tekan tombol status (dimuat → berangkat → sampai), nyalakan "bagikan lokasi", dan foto saat bongkar. Tidak perlu install aplikasi.\n${driverUrl(s)}`
  const setLive = (s: any, on: boolean) => api.post('setShipmentLiveMap', { shipment_id: s.id, on: on ? 1 : 0 })
    .then(() => { message.success(on ? '好了，客户打开进度链接就能直接看到司机位置' : '已收回，客户看不到拉拉木的地图了'); load() }).catch(() => {})
  const resetToken = (s: any) => api.post('resetShipmentToken', { shipment_id: s.id }).then(() => { message.success('已换新司机链接，旧的打不开了'); load() }).catch(() => {})

  if (!info) return null
  const ships: any[] = info.shipments || []
  return (
    <div className="ship-wrap">
      <style>{css}</style>
      <div className="ship-head">
        <span className="muted">叫了拉拉木：点「新建一车」，把 App 里分享出来的链接贴进去，客户在进度链接里就能直接看到司机在哪。<br />
          不是拉拉木的车：把司机链接发给供应商或司机，手机打开填车牌、点进度、共享位置、拍照，不用装 App。司机不点就在这里手动更新。</span>
        <Button type="primary" icon={<PlusOutlined />} onClick={() => setEdit({ dest_text: info.inquiry?.delivery_receiver || '' })}>新建一车</Button>
      </div>
      {ships.length === 0 && <Empty description="还没有发货记录" image={Empty.PRESENTED_IMAGE_SIMPLE} />}
      {ships.map((s) => {
        const st = SHIP_STATUS[s.status] || { text: s.status, color: 'default' }
        const photos = (s.events || []).filter((e: any) => e.photo)
        return (
          <div className={'ship' + (s.status === 'cancelled' ? ' off' : '')} key={s.id}>
            <div className="row">
              <Space wrap>
                <b>{s.title}</b><Tag color={st.color}>{st.text}</Tag>
                {s.plate_no && <span className="plate">{s.plate_no}</span>}
                {s.driver_name && <span>{s.driver_name}</span>}
                {s.driver_phone && <span className="muted">{s.driver_phone}{s.show_driver_phone ? '（客户可见）' : '（客户看不到）'}</span>}
              </Space>
              <Space wrap>
                <Button size="small" icon={<CopyOutlined />} onClick={() => copy(driverMsg(s), '印尼语话术 + 司机链接已复制，发给供应商 / 司机')}>复制司机链接</Button>
                <Button size="small" href={driverUrl(s)} target="_blank">打开司机页</Button>
                <Button size="small" onClick={() => setManual(s)} disabled={s.status === 'cancelled'}>手动更新进度</Button>
                <Button size="small" icon={<EditOutlined />} onClick={() => setEdit(s)}>编辑</Button>
                <Popconfirm title="换一条司机链接？旧的马上失效" onConfirm={() => resetToken(s)}><Button size="small">换司机链接</Button></Popconfirm>
              </Space>
            </div>
            {s.items_text && <div className="pre">{s.items_text}</div>}
            {s.dest_text && <div className="muted pre">送到：{s.dest_text}</div>}
            <Space wrap size={12} style={{ marginTop: 6 }}>
              {s.customer_sees_live_map ? (
                <span>
                  <Tag color="green"><EnvironmentOutlined /> 客户能直接看到司机位置</Tag>
                  <Popconfirm title="不给客户看拉拉木的地图了？" onConfirm={() => setLive(s, false)}><a>收回</a></Popconfirm>
                </span>
              ) : s.can_live_map && (
                <Popconfirm title="司机取到货了吗？让客户直接看到司机位置" okText="开" cancelText="先不开" onConfirm={() => setLive(s, true)}
                  description={<div style={{ maxWidth: 340 }}>客户打开进度链接就能看到拉拉木的实时地图，进度同时改成「运输中」。<br />{LIVE_WARN}</div>}>
                  <Button type="primary" size="small" icon={<EnvironmentOutlined />}>让客户直接看到司机位置</Button>
                </Popconfirm>
              )}
              {s.last_lat !== null ? (
                <a href={`https://www.google.com/maps?q=${s.last_lat},${s.last_lng}`} target="_blank" rel="noreferrer">
                  <EnvironmentOutlined /> 司机位置（{dayjs(s.last_loc_at).format('MM-DD HH:mm')}）
                </a>
              ) : !s.lalamove_url && <span className="muted"><EnvironmentOutlined /> 司机还没共享位置</span>}
              {s.status === 'departed' && !s.customer_sees_live_map && (
                <Tooltip title="司机离第一次定位的地方 3 公里以后，客户才看得到位置，防止客户顺着找到供应商仓库">
                  <Tag color={s.customer_sees_location ? 'blue' : 'default'}>
                    {s.customer_sees_location ? '客户看得到位置' : s.last_lat === null ? '客户现在看不到位置' : '客户暂时看不到位置（离发车点不到 3 公里）'}
                  </Tag>
                </Tooltip>
              )}
              {s.lalamove_url && <a href={s.lalamove_url} target="_blank" rel="noreferrer">拉拉木原链接（内部）</a>}
              {s.eta_text && <span>预计到达：{s.eta_text}</span>}
            </Space>
            {s.status === 'signed' && (
              <Alert style={{ marginTop: 8 }} type={Number(s.sign_issue) ? 'error' : 'success'} showIcon
                message={`${s.signed_name} 签收 · ${dayjs(s.signed_at).format('MM-DD HH:mm')}${Number(s.sign_issue) ? ' · 客户反馈少货 / 破损' : ''}`}
                description={s.sign_note || undefined} />
            )}
            <ul className="ev">
              {[...(s.events || [])].reverse().map((e: any) => (
                <li key={e.id}>
                  <span className="at">{dayjs(e.at).format('MM-DD HH:mm')}</span>
                  <span>
                    {e.status && <b>{SHIP_STATUS[e.status]?.text || e.status}</b>}{e.kind === 'photo' && <b>照片</b>}
                    {e.note && <span> {e.note}</span>}
                    <span className="muted"> · {ACTOR[e.actor] || e.actor}</span>
                    {!e.visible && <Tag style={{ marginLeft: 6 }}>客户看不到</Tag>}
                  </span>
                </li>
              ))}
            </ul>
            {photos.length > 0 && (
              <Image.PreviewGroup>
                <Space wrap>{photos.map((e: any) => <Image key={e.id} src={e.photo} width={72} height={72} style={{ objectFit: 'cover', borderRadius: 4 }} />)}</Space>
              </Image.PreviewGroup>
            )}
          </div>
        )
      })}
      <ShipmentEdit value={edit} inquiryId={inquiryId} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); load() }} />
      <ManualStatus ship={manual} onClose={() => setManual(null)} onSaved={() => { setManual(null); load() }} />
    </div>
  )
}

function ShipmentEdit({ value, inquiryId, onClose, onSaved }: { value: any; inquiryId: number; onClose: () => void; onSaved: () => void }) {
  const [form] = Form.useForm()
  const [busy, setBusy] = useState(false)
  const [live, setLive] = useState(false)   // 保存后客户马上能看到拉拉木的地图
  const link = Form.useWatch('lalamove_url', form)
  const canLive = hasLalamoveLink(link) && (!value?.id || ['preparing', 'loaded', 'departed'].includes(value.status))
  useEffect(() => {
    if (!value) return
    setLive(!!value.customer_sees_live_map)
    form.setFieldsValue({ title: '', items_text: '', dest_text: '', driver_name: '', driver_phone: '', plate_no: '', vehicle: '',
      lalamove_url: '', eta_text: '', ...value, show_driver_phone: Number(value.show_driver_phone) === 1 })
  }, [value])
  const save = async () => {
    const v = await form.validateFields().catch(() => null)
    if (!v) return
    setBusy(true)
    try {
      const r: any = await api.post('saveShipment', { ...v, show_driver_phone: v.show_driver_phone ? 1 : 0, ...(value.id ? { shipment_id: value.id } : { inquiry_id: inquiryId }) })
      if (canLive && live !== !!value.customer_sees_live_map) await api.post('setShipmentLiveMap', { shipment_id: value.id || r.id, on: live ? 1 : 0 })
      message.success(canLive && live ? '已保存，客户打开进度链接就能直接看到司机位置' : '已保存')
      onSaved()
    } catch { /* 拦截器已提示 */ } finally { setBusy(false) }
  }
  return (
    <Modal open={!!value} title={value?.id ? `编辑：${value.title}` : '新建一车'} onCancel={onClose} confirmLoading={busy} zIndex={9999} width={560} onOk={save}>
      <Form form={form} layout="vertical">
        <Form.Item name="lalamove_url" label="拉拉木分享链接（叫了拉拉木就贴这里，下面的都可以不填）" extra="在拉拉木 App 的订单里点「分享」，复制出来的整段贴进来就行">
          <Input placeholder="https://share.lalamove.com/…" maxLength={2000} allowClear />
        </Form.Item>
        {link && !hasLalamoveLink(link) && (
          <Alert type="warning" showIcon style={{ margin: '-8px 0 18px' }}
            message="这不是拉拉木的分享链接（要 https://share.lalamove.com/ 开头的）。能存，但客户页显示不了地图，只有自己人能点开。" />
        )}
        {canLive && (
          <div className="live-pick">
            <Checkbox checked={live} onChange={(e) => setLive(e.target.checked)}><b>司机取到货了，让客户直接看到司机位置</b></Checkbox>
            <div className="muted">保存后进度改成「运输中」，客户打开进度链接就能看到拉拉木的实时地图。{LIVE_WARN}</div>
          </div>
        )}
        <Form.Item name="title" label="叫什么（客户看得到）" extra="不填自动叫「第 N 车」"><Input placeholder="如：第 1 车 · 电缆" maxLength={60} /></Form.Item>
        <Form.Item name="items_text" label="这车装了什么（客户看得到）"><Input.TextArea rows={2} placeholder="如：YJV 电缆 4×95 200 米" maxLength={1000} /></Form.Item>
        <Form.Item name="dest_text" label="送货地址（司机看得到）" extra="默认带的是交付流程里的收货信息；不想让供应商看到客户电话就删掉电话"><Input.TextArea rows={2} maxLength={500} /></Form.Item>
        <Space style={{ display: 'flex' }} wrap>
          <Form.Item name="plate_no" label="车牌"><Input placeholder="司机也可以自己填" maxLength={20} /></Form.Item>
          <Form.Item name="driver_name" label="司机"><Input maxLength={60} /></Form.Item>
          <Form.Item name="driver_phone" label="司机电话"><Input maxLength={40} /></Form.Item>
        </Space>
        <Form.Item name="show_driver_phone" valuePropName="checked"><Checkbox>让客户看到司机电话（供应商自己的车慎用：客户可能顺着司机找到供应商）</Checkbox></Form.Item>
        <Space style={{ display: 'flex' }} wrap>
          <Form.Item name="vehicle" label="车型"><Input placeholder="CDD / 皮卡 / 货拉拉" maxLength={60} /></Form.Item>
          <Form.Item name="eta_text" label="预计到达（客户看得到）"><Input placeholder="如：今天下午 3 点前" maxLength={60} /></Form.Item>
        </Space>
      </Form>
    </Modal>
  )
}

function ManualStatus({ ship, onClose, onSaved }: { ship: any; onClose: () => void; onSaved: () => void }) {
  const [status, setStatus] = useState('')
  const [note, setNote] = useState('')
  const [visible, setVisible] = useState(true)
  const [signedName, setSignedName] = useState('')
  const [busy, setBusy] = useState(false)
  useEffect(() => { if (ship) { setStatus(''); setNote(''); setVisible(true); setSignedName('') } }, [ship])
  return (
    <Modal open={!!ship} title={`手动更新：${ship?.title || ''}`} onCancel={onClose} confirmLoading={busy} zIndex={9999}
      okButtonProps={{ disabled: !status && !note.trim() }}
      onOk={() => {
        setBusy(true)
        api.post('updateShipmentStatus', { shipment_id: ship.id, status, note, visible: visible ? 1 : 0, signed_name: signedName })
          .then(() => { message.success('已更新'); onSaved() }).catch(() => {}).finally(() => setBusy(false))
      }}>
      <div style={{ display: 'grid', gap: 12 }}>
        <div>
          <div style={{ marginBottom: 6 }}>改成哪一步（不改就不选，只加一句说明）</div>
          <Radio.Group value={status} onChange={(e) => setStatus(e.target.value)} optionType="button"
            options={[{ value: '', label: '不改' }, ...['preparing', 'loaded', 'departed', 'arrived', 'signed', 'cancelled'].map((k) => ({ value: k, label: SHIP_STATUS[k].text }))]} />
        </div>
        {status === 'signed' && <Input placeholder="签收人（不填写「跟单代签」）" value={signedName} onChange={(e) => setSignedName(e.target.value)} maxLength={60} />}
        <Input.TextArea rows={3} placeholder="说明，如：司机说堵车，预计晚 1 小时到" value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} />
        <Checkbox checked={visible} onChange={(e) => setVisible(e.target.checked)}>客户看得到这条（不勾 = 只有自己人看得到）</Checkbox>
      </div>
    </Modal>
  )
}

const css = `
.ship-wrap .muted{color:#999}
.ship-wrap .pre{white-space:pre-wrap;margin-top:4px}
.ship-head{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:12px}
.live-pick{background:#f0f6ff;border-radius:8px;padding:10px 12px;margin:-8px 0 18px}
.live-pick .muted{color:#666;font-size:12px;margin:4px 0 0 24px}
.ship{border:1px solid #eef0f3;border-radius:8px;padding:12px;margin-bottom:10px;background:#fff}
.ship.off{opacity:.55}
.ship .row{display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap}
.ship .plate{background:#1f2329;color:#fff;font-weight:700;padding:0 6px;border-radius:3px;letter-spacing:1px}
.ship .ev{list-style:none;padding:0;margin:8px 0 6px;font-size:13px}
.ship .ev li{display:flex;gap:10px;padding:2px 0}
.ship .ev .at{color:#999;white-space:nowrap;font-variant-numeric:tabular-nums}
`
