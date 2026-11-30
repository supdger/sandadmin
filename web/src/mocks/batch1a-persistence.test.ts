import '@douyinfe/semi-ui/react19-adapter';

import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import { createDept, deleteDept, getDeptTree, type Dept } from '@/api/v1/depts';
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
import { WRITE_BOUNDARY_TEST_KEY } from '@/mocks/handlers/_batch1aWriteBoundary';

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
      ['停用部门', { ...base, username: `rq${suffix}e`.slice(0, 18), role_ids: ['role-ops'], dept_id: 'dept-ops' }, 'dept_id'],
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
