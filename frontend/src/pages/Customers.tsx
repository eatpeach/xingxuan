import { useEffect, useRef, useState } from 'react'
import {
  ActionType,
  ModalForm,
  PageContainer,
  ProColumns,
  ProFormDependency,
  ProFormText,
  ProFormTextArea,
  ProTable,
} from '@ant-design/pro-components'
import { AutoComplete, Button, Col, Descriptions, Form, Modal, Popconfirm, Radio, Select, Space, Tag, Tooltip, Typography, message } from 'antd'
import { CopyOutlined, PlusOutlined } from '@ant-design/icons'
import { useNavigate } from 'react-router-dom'
import { api } from '../api'
import { branchShort, canSwitchBranch, getBranchScope, getBranches, seesAllBranches } from '../utils/branch'
import AssignOwnerButton, { OwnerTag, useStaffOptions } from './AssignOwner'
import { copyText } from '../utils/copyText'
import CustomerCodeSearch from '../components/CustomerCodeSearch'



const DEFAULT_SOURCES = ['抖音-阿星在印尼', '抖音-星选建材', '视频号-阿星在印尼', '视频号-星选建材']
const DEFAULT_CATEGORIES = ['项目业主', '项目总包', '项目分包', '物资公司', '装修公司']
const CHANNEL_SOURCE = '渠道客户'

interface Customer {
  id: number
  owner_id?: number
  is_mine?: number
  code: string
  name: string
  short_name: string
  company: string
  phone: string
  email: string
  wechat: string
  address: string
  source: string
  remark: string
  material_needs: string
}

export default function CustomersPage() {
  const ref = useRef<ActionType>()
  const staff = useStaffOptions()
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  // 我的客户 / 全部客户：销售能看全部（要服务老客户），但默认先看自己的
  const [scope, setScope] = useState<'mine' | 'all'>('mine')
  const [counts, setCounts] = useState<{ mine: number; all: number }>({ mine: 0, all: 0 })
  const role = localStorage.getItem('role') || ''
  const nav = useNavigate()
  const [companyName, setCompanyName] = useState('星选建材')

  const [sources, setSources] = useState<string[]>(DEFAULT_SOURCES)
  const [categories, setCategories] = useState<string[]>(DEFAULT_CATEGORIES)
  const [channels, setChannels] = useState<{ label: string; value: number }[]>([])

  useEffect(() => {
    api.get('listSettings').then((r) => {
      const sm: Record<string, string> = Object.fromEntries(
        (r.items || []).map((s: any) => [s.key, s.value]),
      )
      if (sm.company_name) setCompanyName(sm.company_name)
      const parse = (v: string) => (v || '').split(/\r?\n/).map((x) => x.trim()).filter(Boolean)
      const list = parse(sm.customer_sources)
      if (list.length) setSources(list)
      const cats = parse(sm.customer_categories)
      if (cats.length) setCategories(cats)
    })
    api.get('listChannels', { active_only: 1 })
      .then((r) => setChannels((r.items || []).map((ch: any) => ({ label: ch.name, value: ch.id }))))
      .catch(() => {})
  }, [])

  const groupName = (c: Customer) =>
    `[${companyName}${c.code || c.id}] ${c.short_name || c.name}`

  const cols: ProColumns<Customer>[] = [
    {
      title: '群编号',
      dataIndex: 'code',
      key: 'code_search',
      hideInTable: true,
      renderFormItem: () => <CustomerCodeSearch />,
    },
    {
      title: '编号',
      dataIndex: 'code',
      width: 70,
      search: false,
      render: (v) => <Typography.Text strong>{v || '-'}</Typography.Text>,
    },
    {
      title: '客户名',
      dataIndex: 'name',
      width: 120,
      ellipsis: true,
      render: (_, r) => r.short_name || r.name,
    },
    // 20261203：管理员 / 财务才看得到这一列（其他人只看得到自己分公司的客户，没必要标）
    // 20261217：可登记税票的账号也能看到全公司的客户，同样要标出是哪个分公司的
    ...(seesAllBranches() && getBranches().length > 1 ? [{
      title: '分公司',
      dataIndex: 'branch_id',
      width: 84,
      search: false,
      render: (_: any, r: any) => <Tag color={Number(r.branch_id) > 1 ? 'purple' : 'default'}>{branchShort(r.branch_id || 1)}</Tag>,
    } as ProColumns<Customer>] : []),
    { title: '公司名称', dataIndex: 'company', width: 160, ellipsis: true, search: false },
    {
      // 销售只看得到自己名下的客户，所以这一列对管理员是分配依据，对销售是确认自己的
      title: '归属销售',
      dataIndex: 'owner_id',
      width: 110,
      search: false,
      render: (v, r: any) =>
        r.is_mine ? (
          <Tag color="green">我的客户</Tag>
        ) : (
          <OwnerTag ownerId={Number(v || 0)} users={staff} name={r.owner_name} />
        ),
    },
    {
      title: '客户分类',
      dataIndex: 'category',
      width: 110,
      renderFormItem: () => (
        <Select
          allowClear
          placeholder="请选择"
          options={categories.map((s) => ({ value: s, label: s }))}
        />
      ),
      render: (v: any) => (v ? <Tag color="geekblue">{v}</Tag> : <span style={{ color: '#bfbfbf' }}>-</span>),
    },
    {
      title: '群名（点击复制）',
      width: 230,
      search: false,
      render: (_, r) => (
        <Tag
          color="blue"
          style={{ cursor: 'pointer' }}
          onClick={() => {
            const t = groupName(r)
            copyText(t)
              .then(() => message.success(`已复制：${t}`))
              .catch(() => message.error('复制失败，请手动选中文本复制'))
          }}
          icon={<CopyOutlined />}
        >
          {groupName(r)}
        </Tag>
      ),
    },
    { title: '微信', dataIndex: 'wechat', width: 110, ellipsis: true, search: false },
    {
      title: '建材需求',
      dataIndex: 'material_needs',
      width: 220,
      search: false,
      render: (v: any) => {
        if (!v) return <span style={{ color: '#bfbfbf' }}>-</span>
        const tags = String(v).split(/[\s、,，\/]+/).filter(Boolean).slice(0, 4)
        return (
          <Space size={[2, 2]} wrap>
            {tags.map((t, i) => (
              <Tag key={i} color="cyan" style={{ marginRight: 0 }}>{t}</Tag>
            ))}
            {String(v).split(/[\s、,，\/]+/).filter(Boolean).length > 4 && (
              <Tag style={{ marginRight: 0 }}>...</Tag>
            )}
          </Space>
        )
      },
    },
    {
      title: '来源',
      dataIndex: 'source',
      width: 130,
      search: false,
      render: (_, r: any) =>
        r.source === CHANNEL_SOURCE ? (
          <Tag color="purple">渠道 · {r.channel_name || '-'}</Tag>
        ) : (
          r.source || <span style={{ color: '#bfbfbf' }}>-</span>
        ),
    },
    {
      title: '报价情况',
      width: 180,
      search: false,
      render: (_, r: any) => {
        const cnt = Number(r.quote_count || 0)
        if (cnt === 0) {
          return <Tag>未报价</Tag>
        }
        const sym = (r.latest_quote_currency || 'IDR') === 'IDR' ? 'Rp' : '¥'
        const latest = Number(r.latest_quote_total || 0)
        const total = Number(r.total_quoted || 0)
        const wonCnt = Number(r.won_count || 0)
        return (
          <div style={{ lineHeight: 1.4 }}>
            <Space size={4} wrap>
              <Tag color="blue">已报价 {cnt}</Tag>
              {wonCnt > 0 && <Tag color="success">成交 {wonCnt}</Tag>}
            </Space>
            <div style={{ fontSize: 11, color: '#8c8c8c', marginTop: 2 }}>
              最新 {sym} {latest.toLocaleString()}
              {cnt > 1 && (
                <span style={{ marginLeft: 6 }}>· 累计 {sym} {total.toLocaleString()}</span>
              )}
            </div>
          </div>
        )
      },
    },
    {
      title: '添加时间',
      dataIndex: 'created_at',
      width: 110,
      search: false,
      sorter: (a: any, b: any) => String(a.created_at || '').localeCompare(String(b.created_at || '')),
      render: (_, r: any) =>
        r.created_at ? (
          <span title={r.created_at}>{String(r.created_at).slice(0, 10)}</span>
        ) : (
          <span style={{ color: '#bbb' }}>-</span>
        ),
    },
    {
      title: '操作',
      valueType: 'option',
      width: 200,
      fixed: 'right',
      render: (_, row) => [
        <a
          key="new-inquiry"
          onClick={() =>
            nav('/admin/inquiries', { state: { newInquiryCustomerId: row.id } })
          }
        >
          新建商机
        </a>,
        // 别人名下的客户只能看不能改。后端也会拦，所以这里不给「编辑」，给「查看」：
        // 20261218 以前这里是一个灰掉的「编辑」，税号、税卡地址只在编辑框里才有，财务开税票时看不到
        role === 'sales' && !row.is_mine ? (
          <ViewCustomer key="view" record={row} groupName={groupName(row)} staff={staff} />
        ) : (
          <EditCustomer key="edit" record={row} sources={sources} categories={categories} channels={channels} onOk={() => ref.current?.reloadAndRest?.()} />
        ),
        <Popconfirm
          key="del"
          title="确认删除这个客户？" description="删除后不能恢复。名下有商机 / 报价 / 订单的客户系统不让删。"
          onConfirm={async () => {
            await api.post('deleteCustomer', { id: row.id })
            message.success('已删除')
            ref.current?.reload()
          }}
        >
          <a>删除</a>
        </Popconfirm>,
      ],
    },
  ]

  return (
    <PageContainer title="客户管理">
      <ProTable<Customer>
        actionRef={ref}
        rowKey="id"
        columns={cols}
        scroll={{ x: 1480 }}
        request={async (params) => {
          const data = await api.get('listCustomers', {
            keyword: params.code_search || params.code || params.name || '',
            category: params.category || '',
            mine: scope === 'mine' ? 1 : '',
            page: params.current,
            page_size: params.pageSize,
          })
          setCounts({ mine: Number(data.mine_count || 0), all: Number(data.all_count || 0) })
          return { data: data.items, total: data.total, success: true }
        }}
        rowSelection={{
          selectedRowKeys: selectedIds,
          onChange: (keys) => setSelectedIds(keys as number[]),
          preserveSelectedRowKeys: true,
        }}
        headerTitle={
          <Radio.Group
            value={scope}
            onChange={(e) => {
              setScope(e.target.value)
              setSelectedIds([])
              setTimeout(() => ref.current?.reloadAndRest?.(), 0)
            }}
            optionType="button"
            buttonStyle="solid"
            size="small"
          >
            <Radio.Button value="mine">我的客户 ({counts.mine})</Radio.Button>
            <Radio.Button value="all">全部客户 ({counts.all})</Radio.Button>
          </Radio.Group>
        }
        rowClassName={(r: any) => (r.is_mine ? 'cus-mine' : '')}
        toolBarRender={() => [
          <AssignOwnerButton
            key="assign"
            selectedIds={selectedIds}
            onDone={() => {
              setSelectedIds([])
              ref.current?.reload()
            }}
          />,
          <EditCustomer
            key="add"
            sources={sources}
            categories={categories}
            channels={channels}
            onOk={() => ref.current?.reloadAndRest?.()}
            trigger={
              <Button type="primary" icon={<PlusOutlined />}>
                新建客户
              </Button>
            }
          />,
        ]}
      />
      <style>{`.cus-mine > td { background: #f6ffed !important; }`}</style>
    </PageContainer>
  )
}

/**
 * 只读的客户资料（20261218）。不是自己名下的客户改不了，但资料要能看全：
 * 开税票要用公司名称（税卡名称）、税号 NPWP、税卡地址，这几项都能一键复制。
 */
function ViewCustomer({ record, groupName, staff }: { record: Customer; groupName: string; staff: any[] }) {
  const [open, setOpen] = useState(false)
  const r = record as any
  const dash = <span style={{ color: '#bfbfbf' }}>-</span>
  const copyable = (v: any) => (v ? <Typography.Text copyable={{ tooltips: ['复制', '已复制'] }}>{String(v)}</Typography.Text> : dash)
  const plain = (v: any) => (v ? <span style={{ whiteSpace: 'pre-wrap' }}>{String(v)}</span> : dash)
  return (
    <>
      <Tooltip title="这个客户不是你名下的，只能查看，不能修改。需要接手请让管理员转交。">
        <a onClick={() => setOpen(true)}>查看</a>
      </Tooltip>
      <Modal
        title={<span>客户资料 <Tag color="blue">编号 {record.code || '未分配'}</Tag></span>}
        open={open}
        onCancel={() => setOpen(false)}
        footer={<Button onClick={() => setOpen(false)}>关闭</Button>}
        width={720}
        destroyOnClose
      >
        <Descriptions column={2} bordered size="small" labelStyle={{ width: 150 }}>
          <Descriptions.Item label="客户名 / 简称">{plain(record.short_name || record.name)}</Descriptions.Item>
          <Descriptions.Item label="群名">{copyable(groupName)}</Descriptions.Item>
          <Descriptions.Item label="公司名称（税卡名称）" span={2}>{copyable(record.company)}</Descriptions.Item>
          <Descriptions.Item label="税号 NPWP" span={2}>{copyable(r.tax_no)}</Descriptions.Item>
          <Descriptions.Item label="税卡地址" span={2}>{copyable(r.tax_address)}</Descriptions.Item>
          <Descriptions.Item label="项目地址" span={2}>{copyable(record.address)}</Descriptions.Item>
          {getBranches().length > 1 && (
            <Descriptions.Item label="所属分公司">{branchShort(r.branch_id || 1)}</Descriptions.Item>
          )}
          <Descriptions.Item label="归属销售">
            <OwnerTag ownerId={Number(record.owner_id || 0)} users={staff} name={r.owner_name} />
          </Descriptions.Item>
          <Descriptions.Item label="微信">{plain(record.wechat)}</Descriptions.Item>
          <Descriptions.Item label="客户分类">{plain(r.category)}</Descriptions.Item>
          <Descriptions.Item label="客户来源" span={2}>
            {record.source === CHANNEL_SOURCE ? `渠道 · ${r.channel_name || '-'}` : plain(record.source)}
          </Descriptions.Item>
          <Descriptions.Item label="建材需求" span={2}>{plain(record.material_needs)}</Descriptions.Item>
          <Descriptions.Item label="备注" span={2}>{plain(record.remark)}</Descriptions.Item>
        </Descriptions>
      </Modal>
    </>
  )
}

function EditCustomer({
  record,
  onOk,
  trigger,
  sources = DEFAULT_SOURCES,
  categories = DEFAULT_CATEGORIES,
  channels = [],
}: {
  record?: Customer
  onOk: () => void
  trigger?: JSX.Element
  sources?: string[]
  categories?: string[]
  channels?: { label: string; value: number }[]
}) {
  const isEdit = !!record
  return (
    <ModalForm
      title={
        isEdit ? (
          <span>
            编辑客户 <Tag color="blue">编号 {record!.code || '未分配'}</Tag>
          </span>
        ) : (
          '新建客户'
        )
      }
      trigger={trigger ?? <a>编辑</a>}
      initialValues={record ? { ...record, short_name: record.short_name || record.name } : undefined}
      modalProps={{ destroyOnClose: true }}
      width={720}
      grid
      rowProps={{ gutter: [16, 0] }}
      onFinish={async (v) => {
        const payload = { ...v, name: v.short_name, channel_id: v.source === CHANNEL_SOURCE ? v.channel_id : 0 }
        if (isEdit) {
          await api.post('updateCustomer', { id: record!.id, ...payload })
        } else {
          await api.post('createCustomer', payload)
        }
        message.success('已保存')
        onOk()
        return true
      }}
    >
      <ProFormText
        name="short_name"
        label="客户名 / 简称"
        tooltip="用于客户列表展示和群名拼接。群名格式：[公司抬头 编号] 客户名"
        rules={[{ required: true }]}
        colProps={{ span: 12 }}
      />
      <ProFormText name="company" label="公司名称（税卡名称）" colProps={{ span: 12 }} />
      {/* 开发票买方抬头要用；这里存了，开票弹窗就自动带出来 */}
      <ProFormText name="tax_no" label="税号 NPWP" colProps={{ span: 12 }} />
      <ProFormText name="wechat" label="微信" colProps={{ span: 12 }} />
      <ProFormText name="address" label="项目地址" colProps={{ span: 12 }} />
      {/* 20261201：送货单的「送货地址」可以直接选它 */}
      <ProFormText name="tax_address" label="税卡地址" placeholder="NPWP 上的地址，送货单可直接选" colProps={{ span: 24 }} />
      {/* 20261203：只有管理员 / 财务能指定或改客户的分公司；其他人录的客户自动归自己的分公司 */}
      {canSwitchBranch() && getBranches().length > 1 && (
        <Col span={12}>
          <Form.Item
            name="branch_id"
            label="所属分公司"
            initialValue={(record as any)?.branch_id || getBranchScope() || 1}
            tooltip="客户的商机、报价、订单都跟着客户走。改了分公司，这些也会一起划过去"
          >
            <Select options={getBranches().map((b) => ({ value: b.id, label: b.name }))} />
          </Form.Item>
        </Col>
      )}
      <Col span={12}>
        <Form.Item name="category" label="客户分类">
          <AutoComplete
            allowClear
            style={{ width: '100%' }}
            options={categories.map((s) => ({ value: s }))}
            placeholder="选择预设或直接输入自定义"
            filterOption={(input, opt) => String(opt?.value ?? '').toLowerCase().includes(input.toLowerCase())}
          />
        </Form.Item>
      </Col>
      <Col span={12}>
        <Form.Item name="source" label="客户来源">
          <AutoComplete
            allowClear
            style={{ width: '100%' }}
            options={[...sources, CHANNEL_SOURCE].map((s) => ({ value: s }))}
            placeholder="选媒体来源 / 渠道客户，或输入自定义"
            filterOption={(input, opt) => String(opt?.value ?? '').toLowerCase().includes(input.toLowerCase())}
          />
        </Form.Item>
      </Col>
      <ProFormDependency name={['source']}>
        {({ source }) =>
          source === CHANNEL_SOURCE ? (
            <Col span={12}>
              <Form.Item name="channel_id" label="介绍渠道" rules={[{ required: true, message: '请选择渠道' }]}>
                <Select
                  allowClear
                  showSearch
                  optionFilterProp="label"
                  placeholder="选择介绍客户的渠道"
                  options={channels}
                />
              </Form.Item>
            </Col>
          ) : null
        }
      </ProFormDependency>
      <ProFormTextArea
        name="material_needs"
        label="建材需求"
        tooltip="客户主要采购什么建材，用顿号或空格分开，如：电缆 / 管材 / 五金"
        placeholder="电缆 PVC 管材 五金 灯具 ..."
        colProps={{ span: 24 }}
        fieldProps={{ rows: 2 }}
      />
      <ProFormTextArea name="remark" label="备注" colProps={{ span: 24 }} fieldProps={{ rows: 2 }} />

    </ModalForm>
  )
}
