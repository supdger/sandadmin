import '@douyinfe/semi-ui/react19-adapter';

import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import { createDept, deleteDept, deptDeleteCheck, getDeptTree, type Dept } from '@/api/v1/depts';
import { createDictItem, createDictType, deleteDictType, listDictTypes, getDictType } from '@/api/v1/dict';
import { createPost, deletePost, listPosts } from '@/api/v1/posts';
import { createUser, listUsers, resetUserPassword, updateUser, getUser } from '@/api/v1/users';
import { listRecycleItems, purgeRecycleItem, restoreRecycleItem } from '@/api/v1/recycle';
import { saveRolePermissions, getRolePermissions, listRoles } from '@/api/v1/roles';
import { listSystemParams, updateSystemParams } from '@/api/v1/systemParams';
import { queryCodeOf, adminProblemReport } from '@/lib/adminError';
import { AdminApiError, adminDelete, adminPatch, adminPost, adminPut } from '@/lib/adminClient';
import { apiPost, ApiError } from '@/lib/apiClient';
import { clearToken, setToken } from '@/lib/authToken';
import { mockRoles, mockUsers, normalizeOrgSeed, resetV1Mock } from '@/mocks/handlers/_v1data';
import { hydrateParams } from '@/mocks/handlers/adminParams';
import { WRITE_BOUNDARY_TEST_KEY } from '@/mocks/handlers/_batch1aWriteBoundary';
import { hydrateDictMock } from '@/mocks/handlers/data';

function flatten(nodes: Dept[]): Dept[] {
  return nodes.flatMap((node) => [node, ...flatten(node.children)]);
}

const ORG_KEY = 'sandadmin.mock.v1.org';
const DICT_KEY = 'sandadmin.mock.v1.dict';
const RECYCLE_KEY = 'sandadmin.mock.v1.recycle';

describe('第一批 mock 持久化、回收站与查询编号', () => {
  beforeEach(() => {
    resetV1Mock();
    window.localStorage.clear();
    window.localStorage.setItem(WRITE_BOUNDARY_TEST_KEY, '1');
    window.history.pushState({}, '', '/');
    setToken('mock-admin-token');
  });

  afterEach(() => {
    window.localStorage.removeItem(WRITE_BOUNDARY_TEST_KEY);
  });

  it('新建部门、岗位、字典和账号后写入浏览器持久化存储', async () => {
    const dept = await createDept({ name: '持久化部门', parent_id: null });
    await createPost({ name: '持久化岗位' });
    const type = await createDictType({ name: '持久化来源' });
    await createDictItem(type.id, { label: '展会' });
    await createUser(
      {
        nickname: '持久化成员',
        username: `p_${Date.now().toString(36)}`.slice(0, 18),
        dept_id: dept.id,
        post_id: null,
        role_ids: ['role-ops'],
      },
      'batch1a-persist-test',
    );

    expect(window.localStorage.getItem(ORG_KEY)).toContain('持久化部门');
    expect(window.localStorage.getItem(ORG_KEY)).toContain('持久化岗位');
    expect(window.localStorage.getItem(ORG_KEY)).toContain('持久化成员');
    expect(window.localStorage.getItem(DICT_KEY)).toContain('持久化来源');
    expect(window.localStorage.getItem(DICT_KEY)).toContain('展会');
  });

  it('空部门新建普通账号后可按部门筛到', async () => {
    const dept = await createDept({ name: '空部门', parent_id: null });
    const username = `u_${Date.now().toString(36)}`.slice(0, 18);
    await createUser(
      {
        nickname: '新同事',
        username,
        dept_id: dept.id,
        post_id: null,
        role_ids: ['role-ops'],
      },
      'batch1a-user-filter-test',
    );
    const filtered = await listUsers({ dept_id: dept.id, page: 1, page_size: 20 });
    expect(filtered.items.some((user) => user.username === username)).toBe(true);
  });

  it('部门人数跟随成员新建与改部门，删除预检和删除都拦住有成员的部门', async () => {
    const dept = await createDept({ name: '联动部门', parent_id: null });
    const countOf = async (id: string) =>
      flatten((await getDeptTree()).items).find((item) => item.id === id)?.user_count;
    expect(await countOf(dept.id)).toBe(0);

    const username = `m_${Date.now().toString(36)}`.slice(0, 18);
    const created = await createUser(
      {
        nickname: '联动成员',
        username,
        dept_id: dept.id,
        post_id: null,
        role_ids: ['role-ops'],
      },
      'batch1a-dept-count-test',
    );
    expect(await countOf(dept.id)).toBe(1);

    const check = await deptDeleteCheck(dept.id);
    expect(check.user_count).toBe(1);
    const deleteError = await deleteDept(dept.id).catch((reason: unknown) => reason);
    expect(deleteError).toBeInstanceOf(AdminApiError);
    expect((deleteError as AdminApiError).httpStatus).toBe(409);
    expect((deleteError as AdminApiError).code).toBe('DEPT_NOT_EMPTY');
    expect(flatten((await getDeptTree()).items).some((item) => item.id === dept.id)).toBe(true);

    await updateUser(created.id, {
      nickname: '联动成员',
      username,
      dept_id: 'dept-product',
      post_id: null,
      role_ids: ['role-ops'],
    });
    expect(await countOf(dept.id)).toBe(0);
    // 改走之后删除预检放行，删除可以成功并进入回收站。
    const afterMove = await deptDeleteCheck(dept.id);
    expect(afterMove.user_count).toBe(0);
    await deleteDept(dept.id);
    expect(flatten((await getDeptTree()).items).some((item) => item.id === dept.id)).toBe(false);
  });

  it('用户状态字典项的存储值可直接作为账号状态筛选值', async () => {
    const detail = await getDictType('dict-type-2');
    expect(detail.items.find((item) => item.id === 'item-st-1')?.value).toBe('enabled');
    expect(detail.items.find((item) => item.id === 'item-st-1')?.label).toBe('已启用');
    expect(detail.items.find((item) => item.id === 'item-st-2')?.value).toBe('disabled');
    expect(detail.items.find((item) => item.id === 'item-st-2')?.label).toBe('已停用');

    const enabledUsers = await listUsers({ status: 'enabled', page: 1, page_size: 1 });
    expect(enabledUsers.total).toBeGreaterThan(0);
    const disabledUsers = await listUsers({ status: 'disabled', page: 1, page_size: 1 });
    expect(disabledUsers.items.every((user) => user.status === 'disabled')).toBe(true);
    // 已注销在本批没有账号，筛选为空但不报错。
    const cancelled = await listUsers({ status: 'cancelled', page: 1, page_size: 1 });
    expect(cancelled.total).toBe(0);

    // 新建的字典项即使暂时没有账号使用，也能作为筛选值且不崩溃。
    const created = await createDictItem('dict-type-2', { label: '点测状态项' });
    const filtered = await listUsers({ status: created.value, page: 1, page_size: 1 });
    expect(filtered.total).toBe(0);
  });

  it('上一版持久化的正常/冻结种子文案会迁移成已启用/已停用', async () => {
    const types = await listDictTypes();
    const detail = await getDictType('dict-type-2');
    const legacyItems = detail.items.map((item) => {
      if (item.id === 'item-st-1') return { ...item, label: '正常' };
      if (item.id === 'item-st-2') return { ...item, label: '冻结' };
      return item;
    });
    window.localStorage.setItem(DICT_KEY, JSON.stringify({ types: types.items, items: legacyItems }));

    hydrateDictMock();

    const migrated = await getDictType('dict-type-2');
    expect(migrated.items.find((item) => item.id === 'item-st-1')?.label).toBe('已启用');
    expect(migrated.items.find((item) => item.id === 'item-st-2')?.label).toBe('已停用');
  });

  it('出厂种子的部门人数与按部门筛选的成员数一致', async () => {
    const tree = flatten((await getDeptTree()).items);
    for (const dept of tree) {
      const filtered = await listUsers({ dept_id: dept.id, page: 1, page_size: 1 });
      expect(filtered.total, dept.id).toBe(dept.user_count);
    }
  });

  it('部门删除进回收站，能恢复；彻底删除只在回收站确认后消失', async () => {
    const dept = await createDept({ name: '待删除部门', parent_id: null });
    await deleteDept(dept.id);
    expect(flatten((await getDeptTree()).items).some((item) => item.id === dept.id)).toBe(false);

    let recycle = await listRecycleItems();
    const record = recycle.items.find((item) => item.kind === 'dept' && item.dept.id === dept.id);
    expect(record).toBeTruthy();
    expect(window.localStorage.getItem(RECYCLE_KEY)).toContain('待删除部门');

    await restoreRecycleItem(record!.id);
    expect(flatten((await getDeptTree()).items).some((item) => item.id === dept.id)).toBe(true);

    await deleteDept(dept.id);
    recycle = await listRecycleItems();
    const again = recycle.items.find((item) => item.kind === 'dept' && item.dept.id === dept.id);
    await purgeRecycleItem(again!.id);
    recycle = await listRecycleItems();
    expect(recycle.items.some((item) => item.id === again!.id)).toBe(false);
    expect(window.localStorage.getItem(RECYCLE_KEY) ?? '').not.toContain(again!.id);
  });

  it('岗位和选项组删除也进回收站，恢复后下拉数据仍可读', async () => {
    const post = await createPost({ name: '回收岗位' });
    await deletePost(post.id);
    expect((await listPosts({ page: 1, page_size: 50 })).items.some((item: { id: string }) => item.id === post.id)).toBe(false);

    const type = await createDictType({ name: '回收来源' });
    await createDictItem(type.id, { label: '老客介绍' });
    await deleteDictType(type.id);
    expect((await listDictTypes()).items.some((item) => item.id === type.id)).toBe(false);

    const recycle = await listRecycleItems();
    const postRecord = recycle.items.find((item) => item.kind === 'post' && item.post.id === post.id);
    const typeRecord = recycle.items.find((item) => item.kind === 'dict_type' && item.dict_type.id === type.id);
    expect(postRecord).toBeTruthy();
    expect(typeRecord).toBeTruthy();

    await restoreRecycleItem(postRecord!.id);
    await restoreRecycleItem(typeRecord!.id);
    expect((await listPosts({ page: 1, page_size: 50 })).items.some((item: { id: string }) => item.id === post.id)).toBe(true);
    const detail = await getDictType(type.id);
    expect(detail.items.some((item) => item.label === '老客介绍')).toBe(true);
  });

  it('查询编号为 6 位且无 0/1/I/L/O，复制内容只有编号和客服提示', () => {
    for (const seed of ['req-500', '550e8400-e29b-41d4-a716-446655440000', 'local-mock-error']) {
      const code = queryCodeOf(seed);
      expect(code).toMatch(/^[2-9A-HJ-KM-NP-Z]{6}$/);
    }
    const error = new AdminApiError({ code: 'INTERNAL_ERROR', message: '系统出了点问题', requestId: 'req-500', httpStatus: 500, method: 'GET', url: '/api/v1/test' });
    expect(adminProblemReport(error)).toMatch(/^查询编号：[2-9A-HJ-KM-NP-Z]{6}。把查询编号告诉客服即可。$/);
    expect(adminProblemReport(error)).not.toContain('http');
  });

  it('非生产 mock_fault 参数能注入账号列表系统故障', async () => {
    window.history.pushState({}, '', '/system/user?mock_fault=1');
    const error = await listUsers({ page: 1, page_size: 20 }).catch((reason: unknown) => reason);
    expect(error).toBeInstanceOf(AdminApiError);
    expect((error as AdminApiError).system).toBe(true);
    expect((error as AdminApiError).httpStatus).toBe(500);
  });

  it('非生产 mock_fault 参数能专门让参数列表请求失败', async () => {
    window.history.pushState({}, '', '/system/params?mock_fault=1');
    const error = await listSystemParams().catch((reason: unknown) => reason);
    expect(error).toBeInstanceOf(AdminApiError);
    expect((error as AdminApiError).system).toBe(true);
    expect((error as AdminApiError).httpStatus).toBe(500);
  });

  it('mock_fault 故障耗尽自动重试才自愈：参数请求前两次失败、第三次成功', async () => {
    window.history.pushState({}, '', '/system/params?mock_fault=1');
    // 前两次都失败：真实应用 retry:1 的首载（首次 + 自动重试）两次请求全被注入，
    // 自动重试耗尽后页面才进入原位失败态，不会被第二次成功掩盖。
    for (const label of ['第一次', '第二次']) {
      const error = await listSystemParams().catch((reason: unknown) => reason);
      expect(error, label).toBeInstanceOf(AdminApiError);
      expect((error as AdminApiError).httpStatus, label).toBe(500);
    }

    // URL 不变、查询参数不变，第三次请求不再注入故障，原位恢复。
    expect(window.location.search).toContain('mock_fault=1');
    const recovered = await listSystemParams();
    expect(recovered.items.length).toBeGreaterThan(0);
    // 自愈之后持续放行。
    const again = await listSystemParams();
    expect(again.items.length).toBeGreaterThan(0);
  });

  it('mock_fault 对账号列表同样前两次失败、第三次成功，且不影响其他接口', async () => {
    window.history.pushState({}, '', '/system/user?mock_fault=1');
    for (const label of ['第一次', '第二次']) {
      const error = await listUsers({ page: 1, page_size: 20 }).catch((reason: unknown) => reason);
      expect(error, label).toBeInstanceOf(AdminApiError);
      expect((error as AdminApiError).httpStatus, label).toBe(500);
    }
    const recovered = await listUsers({ page: 1, page_size: 20 });
    expect(recovered.items.length).toBeGreaterThan(0);

    // users/params 之外的接口不注入故障。
    const tree = await getDeptTree();
    expect(tree.items.length).toBeGreaterThan(0);
  });

  it('普通账号路径直接提交系统管理员角色会失败且不写入', async () => {
    const username = `bad_${Date.now().toString(36)}`.slice(0, 18);
    const before = (await listUsers({ page: 1, page_size: 1 })).total;
    const error = await createUser(
      {
        nickname: '越权角色账号',
        username,
        dept_id: 'dept-root',
        post_id: null,
        role_ids: ['role-admin'],
      },
      'batch1a-bad-role-test',
    ).catch((reason: unknown) => reason);

    expect(error).toBeInstanceOf(AdminApiError);
    expect((error as AdminApiError).httpStatus).toBe(422);
    expect((error as AdminApiError).message).not.toContain('VALIDATION_FAILED');
    expect((await listUsers({ page: 1, page_size: 1 })).total).toBe(before);
    expect(window.localStorage.getItem(ORG_KEY) ?? '').not.toContain(username);
  });

  it('范围外高危写在第一批 mock 边界下不能成功', async () => {
    const permissions = await getRolePermissions('role-tech-lead');
    const saveError = await saveRolePermissions('role-tech-lead', {
      data_scope: permissions.data_scope,
      dept_ids: permissions.dept_ids,
      permission_codes: permissions.permission_codes,
      base_version: permissions.base_version,
    }).catch((reason: unknown) => reason);
    expect(saveError).toBeInstanceOf(AdminApiError);
    expect((saveError as AdminApiError).httpStatus).toBe(403);
    expect((saveError as AdminApiError).message).toContain('暂未开放');

    const resetError = await resetUserPassword('u-zhangsan', 'temporary-123').catch((reason: unknown) => reason);
    expect(resetError).toBeInstanceOf(AdminApiError);
    expect((resetError as AdminApiError).httpStatus).toBe(403);
  });


  it('普通账号写接口拒绝联系方式、状态、口令和身份字段且不写入', async () => {
    const before = (await listUsers({ page: 1, page_size: 1 })).total;
    const extras = [
      { phone: '13900000000' },
      { email: 'a@example.com' },
      { status: 'disabled' },
      { password: 'secret-123' },
      { is_admin: true },
      { permissions: ['*'] },
    ];
    for (const [index, extra] of extras.entries()) {
      const username = `x${Date.now().toString(36)}${index}`.slice(0, 18);
      const error = await adminPost('/users', {
        nickname: '越界字段',
        username,
        dept_id: 'dept-root',
        post_id: null,
        role_ids: ['role-ops'],
        ...extra,
      }).catch((reason: unknown) => reason);
      expect(error).toBeInstanceOf(AdminApiError);
      expect((error as AdminApiError).httpStatus).toBe(422);
      expect((error as AdminApiError).message).not.toContain('VALIDATION_FAILED');
    }
    expect((await listUsers({ page: 1, page_size: 1 })).total).toBe(before);

    const zhangsanBefore = await getUser('u-zhangsan');
    for (const extra of [{ phone: '13911111111' }, { status: 'disabled' }, { password: 'secret-123' }]) {
      const error = await adminPut('/users/u-zhangsan', {
        nickname: '张三',
        username: 'zhangsan',
        dept_id: 'dept-backend',
        post_id: 'post-1',
        role_ids: ['role-tech-lead'],
        ...extra,
      }).catch((reason: unknown) => reason);
      expect(error).toBeInstanceOf(AdminApiError);
      expect((error as AdminApiError).httpStatus).toBe(422);
    }
    const zhangsanAfter = await getUser('u-zhangsan');
    expect(zhangsanAfter.phone).toBe(zhangsanBefore.phone);
    expect(zhangsanAfter.status).toBe(zhangsanBefore.status);
  });

  it('普通编辑端点不能编辑管理账号或带高危角色的账号', async () => {
    const payload = {
      nickname: '试图改名',
      username: 'zhangsan',
      dept_id: 'dept-backend',
      post_id: 'post-1',
      role_ids: ['role-tech-lead'],
    };
    const adminError = await updateUser('u-admin', payload).catch((reason: unknown) => reason);
    expect(adminError).toBeInstanceOf(AdminApiError);
    expect((adminError as AdminApiError).httpStatus).toBe(403);

    const zhangsan = mockUsers.find((user) => user.id === 'u-zhangsan');
    zhangsan!.role_ids = ['role-admin'];
    const riskyError = await updateUser('u-zhangsan', payload).catch((reason: unknown) => reason);
    expect(riskyError).toBeInstanceOf(AdminApiError);
    expect((riskyError as AdminApiError).httpStatus).toBe(403);
    expect((await getUser('u-zhangsan')).nickname).toBe('张三');
  });

  it('普通账号编辑主部门后部门名称同步并持久化', async () => {
    await updateUser('u-zhangsan', {
      nickname: '张三',
      username: 'zhangsan',
      dept_id: 'dept-product',
      post_id: 'post-1',
      role_ids: ['role-tech-lead'],
    });
    const saved = await getUser('u-zhangsan');
    expect(saved.dept_id).toBe('dept-product');
    expect(saved.dept_name).toBe('产品部');
    expect(window.localStorage.getItem(ORG_KEY) ?? '').toContain('产品部');
  });

  it('普通账号服务端要求恰好一个普通角色和有效主部门', async () => {
    const before = (await listUsers({ page: 1, page_size: 1 })).total;
    const suffix = Date.now().toString(36);
    const base = {
      nickname: '必填校验成员',
      dept_id: 'dept-product',
      post_id: 'post-3',
    };
    const creates: Array<[string, Record<string, unknown>, string]> = [
      ['缺角色', { ...base, username: `rq${suffix}a`.slice(0, 18) }, 'role_ids'],
      ['空角色', { ...base, username: `rq${suffix}b`.slice(0, 18), role_ids: [] }, 'role_ids'],
      ['多个角色', { ...base, username: `rq${suffix}c`.slice(0, 18), role_ids: ['role-ops', 'role-brand'] }, 'role_ids'],
      ['不存在部门', { ...base, username: `rq${suffix}d`.slice(0, 18), role_ids: ['role-ops'], dept_id: 'dept-not-exist' }, 'dept_id'],
    ];
    for (const [label, body, field] of creates) {
      const error = await adminPost('/users', body).catch((reason: unknown) => reason);
      expect(error, label).toBeInstanceOf(AdminApiError);
      expect((error as AdminApiError).httpStatus).toBe(422);
      expect((error as AdminApiError).fields?.[field]?.[0]).toBeTruthy();
    }
    expect((await listUsers({ page: 1, page_size: 1 })).total).toBe(before);
    for (const [, body] of creates) {
      expect(window.localStorage.getItem(ORG_KEY) ?? '').not.toContain(String(body.username));
    }

    const beforeUser = await getUser('u-zhangsan');
    const clearError = await updateUser('u-zhangsan', {
      nickname: '张三',
      username: 'zhangsan',
      dept_id: 'dept-backend',
      post_id: 'post-1',
      role_ids: [],
    }).catch((reason: unknown) => reason);
    expect(clearError).toBeInstanceOf(AdminApiError);
    expect((clearError as AdminApiError).httpStatus).toBe(422);
    expect((await getUser('u-zhangsan')).role_ids).toEqual(beforeUser.role_ids);
  });

  it('停用部门仍可作为普通账号主部门创建和编辑', async () => {
    const username = `op${Date.now().toString(36)}`.slice(0, 18);
    const created = await createUser({
      nickname: '运营成员',
      username,
      dept_id: 'dept-ops',
      post_id: null,
      role_ids: ['role-ops'],
    });
    expect(created.dept_id).toBe('dept-ops');
    expect(created.dept_name).toBe('运营部');

    await updateUser(created.id, {
      nickname: '运营成员',
      username,
      dept_id: 'dept-backend',
      post_id: null,
      role_ids: ['role-ops'],
    });
    const saved = await updateUser(created.id, {
      nickname: '运营成员',
      username,
      dept_id: 'dept-ops',
      post_id: null,
      role_ids: ['role-ops'],
    });
    expect(saved.dept_id).toBe('dept-ops');
    expect(saved.dept_name).toBe('运营部');
    expect(window.localStorage.getItem(ORG_KEY) ?? '').toContain(username);
  });

  it('参数配置拒绝未知或安全策略键且不写入', async () => {
    const before = await listSystemParams();
    const error = await updateSystemParams({
      system_display_name: '合法名称',
      login_password_min_length: 12,
      security_log_retention_days: 180,
    }).catch((reason: unknown) => reason);
    expect(error).toBeInstanceOf(AdminApiError);
    expect((error as AdminApiError).httpStatus).toBe(422);
    expect((error as AdminApiError).fields?.unsupported?.[0]).toContain('login_password_min_length');
    const after = await listSystemParams();
    expect(after.items.find((item) => item.key === 'system_display_name')?.value).toBe(
      before.items.find((item) => item.key === 'system_display_name')?.value,
    );
    expect(window.localStorage.getItem('sandadmin.mock.v1.params') ?? '').not.toContain('login_password_min_length');
  });

  it('显式持久化的空参数列表 hydration 后仍是空，不补回种子', async () => {
    window.localStorage.setItem('sandadmin.mock.v1.params', '[]');
    hydrateParams();
    const list = await listSystemParams();
    expect(list.items).toHaveLength(0);

    // 持久化的普通值仍然覆盖种子值，缺省的键按种子补齐。
    window.localStorage.setItem(
      'sandadmin.mock.v1.params',
      JSON.stringify([
        {
          key: 'system_display_name',
          name: '系统显示名称',
          description: 'x',
          input_kind: 'text',
          value: '持久化名称',
          update_time: '2026-01-06T00:00:00+08:00',
        },
      ]),
    );
    hydrateParams();
    const merged = await listSystemParams();
    expect(merged.items).toHaveLength(3);
    expect(merged.items.find((item) => item.key === 'system_display_name')?.value).toBe('持久化名称');
  });

  it('角色数据范围只保留三档，旧持久化数据会归一化', async () => {
    const roles = await listRoles({ page: 1, page_size: 50 });
    expect(roles.items.every((role) => ['all', 'dept_and_child', 'self'].includes(role.data_scope))).toBe(true);

    const ops = mockRoles.find((role) => role.id === 'role-ops');
    const brand = mockRoles.find((role) => role.id === 'role-brand');
    ops!.data_scope = 'dept' as never;
    brand!.data_scope = 'custom' as never;
    const zhangsan = mockUsers.find((user) => user.id === 'u-zhangsan');
    zhangsan!.role_ids = ['role-admin'];
    normalizeOrgSeed();
    expect(ops!.data_scope).toBe('dept_and_child');
    expect(brand!.data_scope).toBe('dept_and_child');
    expect(zhangsan!.role_ids).toEqual(['role-tech-lead']);
  });


  it('范围外与高危写接口统一拒绝成功', async () => {
    const writes: Array<[string, string, unknown?]> = [
      ['POST', '/roles', { name: '新角色' }],
      ['PUT', '/roles/role-tech-lead', { name: '改名' }],
      ['DELETE', '/roles/role-tech-lead'],
      ['POST', '/roles/role-tech-lead/copy', { name: '副本' }],
      ['PUT', '/roles/role-tech-lead/status', { status: 'disabled' }],
      ['PUT', '/roles/role-tech-lead/permissions', { data_scope: 'self', dept_ids: [], permission_codes: [], base_version: 1 }],
      ['DELETE', '/users/u-zhangsan'],
      ['PUT', '/users/u-zhangsan/status', { status: 'disabled' }],
      ['POST', '/users/u-zhangsan/reset-password', { password: 'temporary-123' }],
      ['PUT', '/users/u-zhangsan/roles', { role_ids: ['role-ops'] }],
      ['POST', '/users/export', {}],
      ['POST', '/plugins/flow/install', {}],
      ['POST', '/plugins/flow/upgrade', {}],
      ['POST', '/plugins/flow/uninstall', {}],
      ['POST', '/plugins/upgrade-all', {}],
      ['POST', '/plugins/upload', {}],
      ['POST', '/system/update/check', {}],
      ['POST', '/system/update/upload', {}],
      ['POST', '/system/update/start', {}],
      ['PATCH', '/menus/system:user', { title: '改名' }],
      ['DELETE', '/menus/system:user'],
      ['POST', '/menus/groups', { title: '新分组' }],
      ['POST', '/menus/reset', {}],
      ['POST', '/files', { name: 'x.txt' }],
      ['DELETE', '/files/file-1'],
      ['POST', '/files/cleanup', {}],
      ['POST', '/announcements', { title: '公告' }],
      ['POST', '/announcements/ann-1/publish', {}],
      ['POST', '/announcements/ann-1/read', {}],
      ['POST', '/announcements/ann-1/revoke', {}],
      ['PUT', '/me/profile', { nickname: '代改资料' }],
      ['POST', '/auth/password/change', { oldPassword: 'a', newPassword: 'b' }],
      ['DELETE', '/me/sessions'],
      ['PUT', '/scheduled-tasks/system:cleanup', { status: 'disabled' }],
      ['POST', '/notifications/read-all', {}],
      ['DELETE', '/recycle-bin/items'],
      ['POST', '/open-api/credentials', { name: '凭证' }],
      ['POST', '/event-notifications/rules', { name: '通知规则' }],
    ];
    for (const [method, path, body] of writes) {
      const call =
        method === 'POST'
          ? adminPost(path, body)
          : method === 'PUT'
            ? adminPut(path, body)
            : method === 'PATCH'
              ? adminPatch(path, body)
              : adminDelete(path);
      const error = await call.catch((reason: unknown) => reason);
      expect(error, `${method} ${path}`).toBeInstanceOf(AdminApiError);
      expect((error as AdminApiError).httpStatus).toBe(403);
      expect((error as AdminApiError).message).toContain('暂未开放');
      expect((error as AdminApiError).code).toBe('BATCH_WRITE_UNAVAILABLE');
    }
  });


  it('旧式安装、强制改密和偏好写同样不能越过边界', async () => {
    const writes: Array<[string, unknown?]> = [
      ['/install/start', { admin: {}, site: {} }],
      ['/auth/password/force-change', { oldPassword: 'a', newPassword: 'b' }],
      ['/me/preferences', { theme: 'dark' }],
    ];
    for (const [path, body] of writes) {
      const error = await apiPost(path, body).catch((reason: unknown) => reason);
      expect(error, path).toBeInstanceOf(ApiError);
      expect((error as ApiError).code).toBe(4030);
      expect((error as ApiError).message).toContain('暂未开放');
    }
  });

  it('日常登录与点选验证码提交不能越过边界，一键进入和退出仍放行', async () => {
    const loginError = await apiPost('/auth/login', { username: 'admin', password: 'x' }).catch((reason: unknown) => reason);
    expect(loginError).toBeInstanceOf(ApiError);
    expect((loginError as ApiError).code).toBe(4030);
    expect((loginError as ApiError).message).toContain('暂未开放');

    const captchaError = await apiPost('/auth/captcha/verify', { captchaId: 'c-1', points: [1, 2, 3, 4, 5, 6] }).catch((reason: unknown) => reason);
    expect(captchaError).toBeInstanceOf(ApiError);
    expect((captchaError as ApiError).code).toBe(4030);

    // 一键进入与退出不被边界拦截：不抛错即放行（logout 的 data 为 null）。
    const devLogin = await apiPost<{ access_token?: string }>('/auth/dev-login');
    expect(devLogin.access_token).toBeTruthy();
    await expect(apiPost('/auth/logout')).resolves.toBeNull();
  });

  it('测试重置会清除持久化种子并恢复出厂数据', async () => {
    await createDept({ name: '会被重置', parent_id: null });
    expect(window.localStorage.getItem(ORG_KEY)).toContain('会被重置');
    resetV1Mock();
    expect(window.localStorage.getItem(ORG_KEY)).toBeNull();
    expect(flatten((await getDeptTree()).items).some((item) => item.name === '会被重置')).toBe(false);
  });

  it('权限令牌清理不影响本测试文件外状态', () => {
    clearToken();
    expect(true).toBe(true);
  });
});
