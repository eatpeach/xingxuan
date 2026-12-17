/**
 * 分公司（20261203）
 * 供应商、商品库全公司共享；客户及其商机 / 订单按分公司隔开，后端负责拦（backend/includes/branch.php）。
 * 这里只管两件事：
 *   1) 记住登录后后端告诉我们的分公司列表、当前账号能不能切换（管理员 / 财务才能）；
 *   2) 管理员在页面顶部选的分公司，随每个请求放进 X-Branch 头，后端据此只返回那一家的数据。
 */
export type Branch = { id: number; code: string; name: string }

const read = (k: string) => { try { return localStorage.getItem(k) } catch { return null } }
const write = (k: string, v: string) => { try { localStorage.setItem(k, v) } catch { /* 写不进就算了 */ } }

export const getBranches = (): Branch[] => {
  try { return JSON.parse(read('branches') || '[]') || [] } catch { return [] }
}
export const canSwitchBranch = () => read('can_switch_branch') === '1'
/**
 * 列表里会不会出现别的分公司的数据：管理员 / 财务（能切换），
 * 或者开了「可登记税票」的账号（20261217：商机、客户只读看全公司，不能切换、不能改）
 */
export const seesAllBranches = () => canSwitchBranch() || read('can_read_all_branches') === '1'
/** 管理员当前选的分公司；0 = 全部 */
export const getBranchScope = () => (canSwitchBranch() ? Number(read('branch_scope') || 0) || 0 : 0)
export const setBranchScope = (id: number) => write('branch_scope', String(id || 0))
export const branchName = (id: any) => getBranches().find((b) => b.id === Number(id))?.name || ''
/** 短名：雅加达总部 → 雅加达 */
export const branchShort = (id: any) => branchName(id).replace(/总部|分公司/g, '')

export const saveBranchInfo = (r: any) => {
  write('branches', JSON.stringify(r?.branches || []))
  write('can_switch_branch', r?.can_switch_branch ? '1' : '0')
  write('can_read_all_branches', r?.can_read_all_branches ? '1' : '0')
  write('my_branch_id', String(r?.user?.branch_id || 1))
  write('my_branch_name', String(r?.user?.branch_name || ''))
}
export const myBranchName = () => read('my_branch_name') || ''
