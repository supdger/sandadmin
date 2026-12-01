import type { Dept } from '@/api/v1/depts';
import type { Post } from '@/api/v1/posts';
import type { Role } from '@/api/v1/roles';
import type { Task } from '@/api/v1/tasks';
import type { User } from '@/api/v1/users';
import type { MenuTree } from '@/api/v1/menus';
import type { PermissionGroup } from '@/api/v1/permissions';

import { isRecord, nullableString, readStorageJson, removeStorage, replaceArray, writeStorageJson } from './_mockStorage';

/**
 * `/api/admin/v1` mock 的可变演示状态。组织域写入会同步到浏览器 localStorage，
 * 刷新后仍保留；测试通过 `resetV1Mock` 清除持久化并恢复出厂种子。
 */

// 涉及权限的数据每次变化都递增，让客户端的
// X-Authz-Version 监听能失效 `['me']`/菜单查询。
let authzVersionCounter = 1;
export function authzVersion(): number {
  return authzVersionCounter;
}
export function bumpAuthzVersion(): void {
  authzVersionCounter += 1;
}

const T0 = '2026-01-05T09:30:00+08:00';

export const mockDepts: Dept[] = [
  {
    id: 'dept-root',
    parent_id: null,
    name: '沙盒网络',
    leader_id: 'u-admin',
    leader_name: '管理员',
    leader_avatar: null,
    leader_status: 'enabled',
    phone: '0532-88880000',
    sort: 0,
    status: 'enabled',
    user_count: 26,
    update_time: T0,
    children: [
      {
        id: 'dept-tech',
        parent_id: 'dept-root',
        name: '技术部',
        leader_id: 'u-admin',
        leader_name: '管理员',
        leader_avatar: null,
        leader_status: 'enabled',
        phone: '0532-88880001',
        sort: 1,
        status: 'enabled',
        user_count: 11,
        update_time: T0,
        children: [
          {
            id: 'dept-backend',
            parent_id: 'dept-tech',
            name: '后端组',
            leader_id: 'u-zhangsan',
            leader_name: '张三',
            leader_avatar: null,
            leader_status: 'enabled',
            phone: null,
            sort: 1,
            status: 'enabled',
            user_count: 6,
            update_time: T0,
            children: [],
          },
          {
            id: 'dept-frontend',
            parent_id: 'dept-tech',
            name: '前端组',
            leader_id: 'u-lisi',
            leader_name: '李四',
            leader_avatar: null,
            leader_status: 'enabled',
            phone: null,
            sort: 2,
            status: 'enabled',
            user_count: 5,
            update_time: T0,
            children: [],
          },
        ],
      },
      {
        id: 'dept-product',
        parent_id: 'dept-root',
        name: '产品部',
        leader_id: 'u-wangwu',
        leader_name: '王五',
        leader_avatar: null,
        leader_status: 'enabled',
        phone: '0532-88880002',
        sort: 2,
        status: 'enabled',
        user_count: 8,
        update_time: T0,
        children: [],
      },
      {
        id: 'dept-ops',
        parent_id: 'dept-root',
        name: '运营部',
        leader_id: null,
        leader_name: null,
        leader_avatar: null,
        leader_status: null,
        phone: null,
        sort: 3,
        status: 'disabled',
        user_count: 1,
        update_time: T0,
        children: [],
      },
      {
        id: 'dept-service',
        parent_id: 'dept-root',
        name: '客服部',
        leader_id: 'u-012',
        leader_name: '李芳',
        leader_avatar: null,
        leader_status: 'disabled',
        phone: null,
        sort: 4,
        status: 'enabled',
        user_count: 2,
        update_time: T0,
        children: [],
      },
    ],
  },
];

export const mockPosts: Post[] = [
  { id: 'post-1', name: '高级后端工程师', remark: '负责核心服务', sort: 1, status: 'enabled', user_count: 4, create_time: T0 },
  { id: 'post-2', name: '前端工程师', remark: null, sort: 2, status: 'enabled', user_count: 5, create_time: T0 },
  { id: 'post-3', name: '产品经理', remark: '需求与原型', sort: 3, status: 'enabled', user_count: 2, create_time: T0 },
  { id: 'post-4', name: '运营专员', remark: null, sort: 4, status: 'enabled', user_count: 3, create_time: T0 },
  { id: 'post-5', name: '测试工程师', remark: null, sort: 5, status: 'enabled', user_count: 2, create_time: T0 },
  { id: 'post-6', name: '实习生', remark: '校招通道', sort: 6, status: 'disabled', user_count: 0, create_time: T0 },
];

export const mockRoles: Role[] = [
  { id: 'role-super', name: '超级管理员', remark: '内置角色，不可修改', is_system: true, is_super: true, status: 'enabled', data_scope: 'all', user_count: 1, update_time: T0 },
  { id: 'role-admin', name: '系统管理员', remark: '日常运维权限', is_system: true, is_super: false, status: 'enabled', data_scope: 'all', user_count: 2, update_time: T0 },
  { id: 'role-tech-lead', name: '技术负责人', remark: null, is_system: false, is_super: false, status: 'enabled', data_scope: 'dept_and_child', user_count: 3, update_time: T0 },
  { id: 'role-ops', name: '运营专员', remark: null, is_system: false, is_super: false, status: 'enabled', data_scope: 'dept_and_child', user_count: 4, update_time: T0 },
  { id: 'role-viewer', name: '只读访客', remark: '仅查看', is_system: false, is_super: false, status: 'disabled', data_scope: 'self', user_count: 0, update_time: T0 },
  { id: 'role-brand', name: '品牌推广', remark: '只看指定部门的数据', is_system: false, is_super: false, status: 'enabled', data_scope: 'dept_and_child', user_count: 1, update_time: T0 },
];

function makeUser(i: number, overrides: Partial<User> = {}): User {
  const deptCycle = ['dept-tech', 'dept-product', 'dept-ops', 'dept-root'];
  const surnames = ['张', '李', '王', '赵', '陈', '刘', '杨', '黄', '周', '吴'];
  const given = ['伟', '芳', '娜', '敏', '静', '磊', '洋', '艳', '勇', '军'];
  const deptId = deptCycle[i % deptCycle.length];
  const disabled = i % 11 === 0;
  const postId =
    overrides.post_id !== undefined
      ? overrides.post_id
      : i % 3 === 0
        ? 'post-1'
        : i % 3 === 1
          ? 'post-2'
          : 'post-3';
  const roleIds =
    overrides.role_ids ?? (i % 3 === 0 ? ['role-tech-lead'] : i % 3 === 1 ? ['role-ops'] : ['role-brand']);
  return {
    id: `u-${String(i + 1).padStart(3, '0')}`,
    username: `user${String(i + 1).padStart(3, '0')}`,
    nickname: `${surnames[i % surnames.length]}${given[i % given.length]}`,
    avatar: null,
    avatar_file_id: null,
    phone: `138${String(10000000 + i * 137).slice(0, 8)}`,
    email: `user${i + 1}@example.com`,
    status: disabled ? 'disabled' : 'enabled',
    is_admin: i === 0,
    is_super: i === 0,
    must_change_password: i === 1,
    mfa_enabled: i === 0,
    permissions: i === 0 ? ['*'] : [],
    dept_id: deptId,
    dept_name: { 'dept-tech': '技术部', 'dept-product': '产品部', 'dept-ops': '运营部', 'dept-root': '沙盒网络' }[deptId] ?? null,
    post_id: postId,
    post_name: mockPosts.find((post) => post.id === postId)?.name ?? null,
    role_ids: roleIds,
    role_names: roleIds.map((roleId) => mockRoles.find((role) => role.id === roleId)?.name ?? roleId),
    last_login_time: i === 0 ? '2026-06-10T08:12:00+08:00' : `2026-06-${String(1 + (i % 9)).padStart(2, '0')}T1${i % 10}:0${i % 6}:00+08:00`,
    create_time: `2026-0${1 + (i % 5)}-${String(3 + (i % 25)).padStart(2, '0')}T10:00:00+08:00`,
    ...overrides,
  };
}


const HIGH_RISK_ROLE_PERMISSION = /(?:^|:)(?:role:permission:update|user:reset-password|user:delete|user:export|menu:(?:create|update|delete|reset)|update:(?:start|upload)|plugin:(?:install|upgrade|uninstall|upload)|credential|token|security|open-api|api-client)/;

/** 普通账号路径只接受非系统、非超管且不带高危权限码的角色。 */
export function isRiskyRole(role: Role): boolean {
  if (role.is_system || role.is_super) return true;
  const codes = mockRolePermissions.get(role.id)?.permission_codes ?? [];
  return codes.some((code) => HIGH_RISK_ROLE_PERMISSION.test(code));
}

/** 角色列表对外补充高危标记；普通账号表单据此收窄，不靠名称猜测。 */
export function roleListView(role: Role): Role {
  return { ...role, is_high_risk: isRiskyRole(role) };
}

/** 普通账号新建/编辑允许选择的角色。 */
export function isOrdinaryMockRole(role: Role): boolean {
  return role.status === 'enabled' && !isRiskyRole(role);
}

export const mockUsers: User[] = [
  makeUser(0, {
    id: 'u-admin',
    username: 'admin',
    nickname: '管理员',
    is_admin: true,
    is_super: true,
    status: 'enabled',
    dept_id: 'dept-root',
    dept_name: '沙盒网络',
    post_id: null,
    role_ids: ['role-super'],
    last_login_time: '2026-06-10T08:12:00+08:00',
  }),
  makeUser(1, {
    id: 'u-newbie',
    username: 'newbie',
    nickname: '新同事',
    must_change_password: true,
    dept_id: 'dept-frontend',
    dept_name: '前端组',
    post_id: 'post-2',
    role_ids: ['role-tech-lead'],
  }),
  makeUser(2, {
    id: 'u-zhangsan',
    username: 'zhangsan',
    nickname: '张三',
    dept_id: 'dept-backend',
    dept_name: '后端组',
    post_id: 'post-1',
    role_ids: ['role-tech-lead'],
  }),
  makeUser(3, {
    id: 'u-lisi',
    username: 'lisi',
    nickname: '李四',
    dept_id: 'dept-frontend',
    dept_name: '前端组',
    post_id: 'post-2',
    role_ids: ['role-tech-lead'],
  }),
  makeUser(4, {
    id: 'u-wangwu',
    username: 'wangwu',
    nickname: '王五',
    dept_id: 'dept-product',
    dept_name: '产品部',
    post_id: 'post-3',
    role_ids: ['role-ops'],
  }),
  // 没有登录账号的用户：只留手机号登录，列表不显示第二行灰字。
  makeUser(30, {
    id: 'u-phoneonly',
    username: null,
    nickname: '无账号',
    dept_id: 'dept-ops',
    dept_name: '运营部',
    post_id: null,
    role_ids: ['role-brand'],
  }),
  ...Array.from({ length: 22 }, (_, i) => makeUser(i + 5)),
];

export const mockPermissionTree: PermissionGroup[] = [
  {
    group_key: 'system',
    group_title: '系统管理',
    menus: [
      {
        menu_key: 'system:user',
        title: '用户管理',
        actions: [
          { code: 'system:user:index', action: 'index', label: '查看' },
          { code: 'system:user:create', action: 'create', label: '新增' },
          { code: 'system:user:update', action: 'update', label: '编辑' },
          { code: 'system:user:delete', action: 'delete', label: '删除' },
          { code: 'system:user:reset-password', action: 'reset-password', label: '重置密码' },
          { code: 'system:user:assign-role', action: 'assign-role', label: '分配角色' },
          { code: 'system:user:export', action: 'export', label: '导出' },
        ],
      },
      {
        menu_key: 'system:dept',
        title: '部门管理',
        actions: [
          { code: 'system:dept:index', action: 'index', label: '查看' },
          { code: 'system:dept:create', action: 'create', label: '新增' },
          { code: 'system:dept:update', action: 'update', label: '编辑' },
          { code: 'system:dept:delete', action: 'delete', label: '删除' },
        ],
      },
      {
        menu_key: 'system:post',
        title: '岗位管理',
        actions: [
          { code: 'system:post:index', action: 'index', label: '查看' },
          { code: 'system:post:create', action: 'create', label: '新增' },
          { code: 'system:post:update', action: 'update', label: '编辑' },
          { code: 'system:post:delete', action: 'delete', label: '删除' },
        ],
      },
      {
        menu_key: 'system:role',
        title: '角色权限',
        actions: [
          { code: 'system:role:index', action: 'index', label: '查看' },
          { code: 'system:role:create', action: 'create', label: '新增' },
          { code: 'system:role:update', action: 'update', label: '编辑' },
          { code: 'system:role:delete', action: 'delete', label: '删除' },
          { code: 'system:role:permission:index', action: 'permission-index', label: '查看权限' },
          { code: 'system:role:permission:update', action: 'permission-update', label: '保存权限' },
        ],
      },
      {
        menu_key: 'system:menu',
        title: '菜单管理',
        actions: [
          { code: 'system:menu:index', action: 'index', label: '查看' },
          { code: 'system:menu:create', action: 'create', label: '新增' },
          { code: 'system:menu:update', action: 'update', label: '编辑' },
          { code: 'system:menu:delete', action: 'delete', label: '删除' },
          { code: 'system:menu:reset', action: 'reset', label: '恢复默认' },
        ],
      },
      {
        menu_key: 'system:task',
        title: '任务中心',
        actions: [{ code: 'system:task:index', action: 'index', label: '查看' }],
      },
      {
        menu_key: 'system:param',
        title: '参数配置',
        actions: [
          { code: 'system:param:index', action: 'index', label: '查看' },
          { code: 'system:param:update', action: 'update', label: '保存' },
        ],
      },
      {
        menu_key: 'system:recycle',
        title: '回收站',
        actions: [
          { code: 'system:recycle:index', action: 'index', label: '查看' },
          { code: 'system:recycle:update', action: 'update', label: '恢复和彻底删除' },
        ],
      },
      {
        menu_key: 'system:plugin',
        title: '插件管理',
        actions: [
          { code: 'system:plugin:index', action: 'index', label: '查看' },
          { code: 'system:plugin:install', action: 'install', label: '安装' },
          { code: 'system:plugin:upgrade', action: 'upgrade', label: '升级' },
          { code: 'system:plugin:uninstall', action: 'uninstall', label: '卸载' },
          { code: 'system:plugin:upload', action: 'upload', label: '上传' },
        ],
      },
      {
        menu_key: 'system:update',
        title: '系统更新',
        actions: [
          { code: 'system:update:index', action: 'index', label: '查看' },
          { code: 'system:update:check', action: 'check', label: '检查更新' },
          { code: 'system:update:start', action: 'start', label: '开始升级' },
          { code: 'system:update:upload', action: 'upload', label: '上传升级包' },
        ],
      },
    ],
  },
];

export function buildMenuTree(): MenuTree {
  return {
    menu_version: 7,
    items: [
      {
        key: 'home',
        type: 'page',
        title: '工作台',
        icon: 'home',
        source: { kind: 'system' },
        visible: true,
        locked: { move: true, hide: true },
        url: '/',
      },
      {
        key: 'org',
        type: 'group',
        title: '组织与用户',
        icon: 'users',
        source: { kind: 'system' },
        visible: true,
        locked: { move: false, hide: false },
        children: [
          { key: 'system:user', type: 'page', title: '账号管理', icon: 'user', source: { kind: 'system' }, visible: true, locked: { move: false, hide: false }, url: '/system/user' },
          { key: 'system:dept', type: 'page', title: '部门管理', icon: 'building', source: { kind: 'system' }, visible: true, locked: { move: false, hide: false }, url: '/system/dept' },
          { key: 'system:post', type: 'page', title: '岗位管理', icon: 'idcard', source: { kind: 'system' }, visible: true, locked: { move: false, hide: false }, url: '/system/post' },
          { key: 'system:role', type: 'page', title: '角色权限', icon: 'safe', source: { kind: 'system' }, visible: false, locked: { move: false, hide: false }, url: '/system/role' },
          { key: 'system:menu', type: 'page', title: '菜单管理', icon: 'menu', source: { kind: 'system' }, visible: false, locked: { move: false, hide: false }, url: '/system/menu' },
        ],
      },
      {
        key: 'data',
        type: 'group',
        title: '数据管理',
        icon: 'list',
        source: { kind: 'system' },
        visible: true,
        locked: { move: false, hide: false },
        children: [
          { key: 'system:dict', type: 'page', title: '数据字典', icon: 'list', source: { kind: 'system' }, visible: true, locked: { move: false, hide: false }, url: '/data/dict' },
          { key: 'system:file', type: 'page', title: '文件管理', icon: 'folder', source: { kind: 'system' }, visible: false, locked: { move: false, hide: false }, url: '/data/file' },
          { key: 'system:announcement', type: 'page', title: '公告管理', icon: 'bell', source: { kind: 'system' }, visible: false, locked: { move: false, hide: false }, url: '/data/notice' },
        ],
      },
      {
        key: 'system-settings',
        type: 'group',
        title: '系统设置',
        icon: 'setting',
        source: { kind: 'system' },
        visible: true,
        locked: { move: false, hide: false },
        children: [
          { key: 'system:param', type: 'page', title: '参数配置', icon: 'setting', source: { kind: 'system' }, visible: true, locked: { move: false, hide: false }, url: '/system/params' },
          { key: 'system:recycle', type: 'page', title: '回收站', icon: 'delete', source: { kind: 'system' }, visible: true, locked: { move: false, hide: false }, url: '/system/recycle' },
          { key: 'preferences', type: 'page', title: '偏好设置', icon: 'setting', source: { kind: 'system' }, visible: false, locked: { move: false, hide: false }, url: '/preferences' },
          { key: 'custom:docs', type: 'link', title: '帮助文档', icon: null, source: { kind: 'custom' }, visible: false, locked: { move: false, hide: false }, url: 'https://docs.example.com' },
          { key: 'system:plugin', type: 'page', title: '插件管理', icon: 'layers', source: { kind: 'system' }, visible: false, locked: { move: false, hide: false }, url: '/system/plugins' },
          { key: 'system:update', type: 'page', title: '系统更新', icon: 'refresh', source: { kind: 'system' }, visible: false, locked: { move: false, hide: false }, url: '/system/update' },
          { key: 'system:task', type: 'page', title: '任务中心', icon: 'clock', source: { kind: 'system' }, visible: false, locked: { move: false, hide: false }, url: '/system/tasks' },
        ],
      },
      {
        key: 'plugin:analytics',
        type: 'page',
        title: '数据看板',
        icon: 'chart',
        source: { kind: 'plugin', plugin_label: '统计插件' },
        visible: false,
        locked: { move: false, hide: false },
        url: '/plugin/analytics',
      },
      // 示例插件 sand-hello 的「已安装」菜单形态：分组 + 一个子页，
      // 子页标题由插件前端词条（title_key + plugin）翻译。
      {
        key: 'plugin:sand-hello',
        type: 'group',
        title: '你好插件',
        icon: 'star',
        source: { kind: 'plugin', plugin_label: '你好插件' },
        visible: false,
        locked: { move: false, hide: false },
        children: [
          {
            key: 'plugin:sand-hello:home',
            type: 'page',
            title: '插件首页',
            title_key: 'menu.home',
            plugin: 'sand-hello',
            icon: null,
            source: { kind: 'plugin', plugin_label: '你好插件' },
            visible: true,
            locked: { move: false, hide: false },
            url: '/plugin/sand-hello',
          },
        ],
      },
    ],
  };
}

export let mockMenuTree: MenuTree = buildMenuTree();

/** `/menus/reset` 语义：丢弃自定义节点与覆盖层，回到内置树。 */
export function restoreMenuTree(): void {
  mockMenuTree = buildMenuTree();
}

export interface RolePermissionsState {
  data_scope: string;
  dept_ids: string[];
  permission_codes: string[];
  base_version: number;
}

// 「品牌推广」的指定部门只有前端组：删前端组时 delete-check 会把它列进 affected_roles。
const seededRolePermissions: [string, RolePermissionsState][] = [
  [
    'role-brand',
    {
      data_scope: 'dept_and_child',
      dept_ids: ['dept-frontend'],
      permission_codes: ['system:user:index'],
      base_version: 1,
    },
  ],
];

export const mockRolePermissions = new Map<string, RolePermissionsState>(seededRolePermissions);

export interface MockTask extends Task {
  /** 内部字段：任务到达最终状态前还要被 GET 轮询的次数。 */
  pollsUntilDone: number;
}

export const mockTasks: MockTask[] = [
  {
    id: 'task-001',
    type: 'user.export',
    state: 'succeeded',
    progress: 100,
    stage: 'done',
    result: { file_id: 'file-users-001' },
    error: null,
    create_time: '2026-06-09T15:00:00+08:00',
    start_time: '2026-06-09T15:00:05+08:00',
    finish_time: '2026-06-09T15:00:42+08:00',
    pollsUntilDone: 0,
  },
  {
    id: 'task-002',
    type: 'user.export',
    state: 'failed',
    progress: 40,
    stage: 'error',
    result: null,
    error: { code: 'INTERNAL_ERROR', message: '导出数据量超出限制' },
    create_time: '2026-06-08T11:20:00+08:00',
    start_time: '2026-06-08T11:20:03+08:00',
    finish_time: '2026-06-08T11:20:30+08:00',
    pollsUntilDone: 0,
  },
  {
    id: 'task-003',
    type: 'user.export',
    state: 'running',
    progress: 55,
    stage: 'exporting',
    result: null,
    error: null,
    create_time: '2026-06-10T09:30:00+08:00',
    start_time: '2026-06-10T09:30:02+08:00',
    finish_time: null,
    pollsUntilDone: 3,
  },
  {
    id: 'task-004',
    type: 'file.cleanup',
    state: 'queued',
    progress: 0,
    stage: 'queued',
    result: null,
    error: null,
    create_time: '2026-06-10T09:35:00+08:00',
    start_time: null,
    finish_time: null,
    pollsUntilDone: 4,
  },
  {
    id: 'task-005',
    type: 'file.cleanup',
    state: 'cancelled',
    progress: 12,
    stage: 'cancelled',
    result: null,
    error: null,
    create_time: '2026-06-07T16:00:00+08:00',
    start_time: '2026-06-07T16:00:04+08:00',
    finish_time: '2026-06-07T16:01:10+08:00',
    pollsUntilDone: 0,
  },
];


const ORG_STORAGE_KEY = 'sandadmin.mock.v1.org';

function enabledStatus(value: unknown): boolean {
  return value === 'enabled' || value === 'disabled';
}

function isDeptRecord(value: unknown): value is Dept {
  if (!isRecord(value)) return false;
  return (
    typeof value.id === 'string' &&
    nullableString(value.parent_id) &&
    typeof value.name === 'string' &&
    nullableString(value.leader_id) &&
    nullableString(value.leader_name) &&
    nullableString(value.leader_avatar) &&
    (value.leader_status === null || enabledStatus(value.leader_status)) &&
    nullableString(value.phone) &&
    typeof value.sort === 'number' &&
    enabledStatus(value.status) &&
    typeof value.user_count === 'number' &&
    typeof value.update_time === 'string' &&
    Array.isArray(value.children) &&
    value.children.every(isDeptRecord)
  );
}

function isPostRecord(value: unknown): value is Post {
  if (!isRecord(value)) return false;
  return (
    typeof value.id === 'string' &&
    typeof value.name === 'string' &&
    nullableString(value.remark) &&
    typeof value.sort === 'number' &&
    enabledStatus(value.status) &&
    typeof value.user_count === 'number' &&
    typeof value.create_time === 'string'
  );
}

function isRoleRecord(value: unknown): value is Role {
  if (!isRecord(value)) return false;
  return (
    typeof value.id === 'string' &&
    typeof value.name === 'string' &&
    nullableString(value.remark) &&
    typeof value.is_system === 'boolean' &&
    typeof value.is_super === 'boolean' &&
    enabledStatus(value.status) &&
    typeof value.data_scope === 'string' &&
    typeof value.user_count === 'number' &&
    typeof value.update_time === 'string'
  );
}

function isUserRecord(value: unknown): value is User {
  if (!isRecord(value)) return false;
  return (
    typeof value.id === 'string' &&
    nullableString(value.username) &&
    typeof value.nickname === 'string' &&
    nullableString(value.avatar) &&
    nullableString(value.avatar_file_id) &&
    typeof value.phone === 'string' &&
    nullableString(value.email) &&
    typeof value.status === 'string' &&
    typeof value.is_admin === 'boolean' &&
    typeof value.is_super === 'boolean' &&
    typeof value.must_change_password === 'boolean' &&
    (value.mfa_enabled === undefined || typeof value.mfa_enabled === 'boolean') &&
    Array.isArray(value.permissions) &&
    value.permissions.every((item) => typeof item === 'string') &&
    typeof value.dept_id === 'string' &&
    nullableString(value.dept_name) &&
    nullableString(value.post_id) &&
    nullableString(value.post_name) &&
    Array.isArray(value.role_ids) &&
    value.role_ids.every((item) => typeof item === 'string') &&
    Array.isArray(value.role_names) &&
    value.role_names.every((item) => typeof item === 'string') &&
    nullableString(value.last_login_time) &&
    typeof value.create_time === 'string'
  );
}


function normalizeScope(scope: string): Role['data_scope'] {
  if (scope === 'all' || scope === 'dept_and_child' || scope === 'self') return scope;
  // 第一批只保留三档；旧的 dept/custom 种子统一归到“本部门及下级”。
  return 'dept_and_child';
}

export function normalizeOrgSeed(): void {
  for (const role of mockRoles) {
    role.data_scope = normalizeScope(role.data_scope);
  }
  for (const state of mockRolePermissions.values()) {
    state.data_scope = normalizeScope(state.data_scope);
  }
  for (const user of mockUsers) {
    if (user.is_admin || user.is_super) continue;
    const normalized = user.role_ids.map((roleId) => {
      const role = mockRoles.find((item) => item.id === roleId);
      return role && isOrdinaryMockRole(role) ? roleId : 'role-tech-lead';
    });
    user.role_ids = Array.from(new Set(normalized));
    user.role_names = user.role_ids.map((roleId) => mockRoles.find((role) => role.id === roleId)?.name ?? roleId);
  }
}

/**
 * 部门人数口径：直接归属该部门（dept_id 等于该部门 id）的在册成员数，
 * 与人数列点击后按部门精确筛选的结果一致。每次组织域落盘前重算，
 * 顺带纠偏旧种子和旧持久化里对不上的 user_count。
 */
export function syncDeptUserCounts(): void {
  const counts = new Map<string, number>();
  for (const user of mockUsers) {
    counts.set(user.dept_id, (counts.get(user.dept_id) ?? 0) + 1);
  }
  const walk = (nodes: Dept[]): void => {
    for (const node of nodes) {
      node.user_count = counts.get(node.id) ?? 0;
      walk(node.children);
    }
  };
  walk(mockDepts);
}

function hydrateOrgMock(): void {
  const stored = readStorageJson(ORG_STORAGE_KEY);
  if (!isRecord(stored)) {
    return;
  }
  if (Array.isArray(stored.depts) && stored.depts.every(isDeptRecord)) {
    replaceArray(mockDepts, stored.depts);
  }
  if (Array.isArray(stored.posts) && stored.posts.every(isPostRecord)) {
    replaceArray(mockPosts, stored.posts);
  }
  if (Array.isArray(stored.roles) && stored.roles.every(isRoleRecord)) {
    replaceArray(mockRoles, stored.roles);
  }
  if (Array.isArray(stored.users) && stored.users.every(isUserRecord)) {
    replaceArray(mockUsers, stored.users);
  }
  normalizeOrgSeed();
  syncDeptUserCounts();
}

/** 组织域演示数据写后落盘：刷新浏览器仍保留新建、编辑、删除结果。 */
export function persistOrgMock(): void {
  syncDeptUserCounts();
  writeStorageJson(ORG_STORAGE_KEY, {
    depts: mockDepts,
    posts: mockPosts,
    roles: mockRoles,
    users: mockUsers,
  });
}

export function findDept(depts: Dept[], id: string): Dept | undefined {
  for (const dept of depts) {
    if (dept.id === id) return dept;
    const hit = findDept(dept.children, id);
    if (hit) return hit;
  }
  return undefined;
}

export function flattenDepts(depts: Dept[]): Dept[] {
  return depts.flatMap((d) => [d, ...flattenDepts(d.children)]);
}

let taskSeq = 6;
export function createExportTask(): MockTask {
  const id = `task-${String(taskSeq).padStart(3, '0')}`;
  taskSeq += 1;
  const task: MockTask = {
    id,
    type: 'user.export',
    state: 'queued',
    progress: 0,
    stage: 'queued',
    result: null,
    error: null,
    create_time: new Date().toISOString(),
    start_time: null,
    finish_time: null,
    pollsUntilDone: 2,
  };
  mockTasks.unshift(task);
  return task;
}

/** 任务每被轮询一次前进一格（queued → running → succeeded）；返回该任务。 */
export function pollTask(task: MockTask): MockTask {
  if (task.state === 'queued' || task.state === 'running') {
    task.pollsUntilDone -= 1;
    if (task.pollsUntilDone <= 0) {
      task.state = 'succeeded';
      task.progress = 100;
      task.stage = 'done';
      task.result = { file_id: `file-${task.id}` };
      task.start_time = task.start_time ?? new Date().toISOString();
      task.finish_time = new Date().toISOString();
    } else {
      task.state = 'running';
      task.progress = 55;
      task.stage = 'exporting';
      task.start_time = task.start_time ?? new Date().toISOString();
    }
  }
  return task;
}

// 先固定出厂种子，再读取浏览器持久化数据；测试重置始终回到出厂种子。
// 出厂种子的 user_count 是展示用估值，初始化先按真实成员重算一遍，
// 让首次打开（还没有持久化数据）人数列就与筛选结果一致。
syncDeptUserCounts();
const seedUsers = structuredClone(mockUsers);
const seedTasks = structuredClone(mockTasks);
const seedPosts = structuredClone(mockPosts);
const seedRoles = structuredClone(mockRoles);
const seedDepts = structuredClone(mockDepts);
hydrateOrgMock();
const initialUsers = seedUsers;
const initialTasks = seedTasks;
const initialPosts = seedPosts;
const initialRoles = seedRoles;
const initialDepts = seedDepts;

/** 其他 mock 数据模块（如 lifecycle.ts）注册的清理函数；避免反向 import 成环。 */
const extraResetters: Array<() => void> = [];
export function registerV1Resetter(fn: () => void): void {
  extraResetters.push(fn);
}

export function resetV1Mock(): void {
  removeStorage(ORG_STORAGE_KEY);
  authzVersionCounter = 1;
  mockMenuTree = buildMenuTree();
  for (const fn of extraResetters) fn();
  mockRolePermissions.clear();
  for (const [roleId, state] of seededRolePermissions) {
    mockRolePermissions.set(roleId, structuredClone(state));
  }
  mockUsers.splice(0, mockUsers.length, ...structuredClone(initialUsers));
  mockPosts.splice(0, mockPosts.length, ...structuredClone(initialPosts));
  mockRoles.splice(0, mockRoles.length, ...structuredClone(initialRoles));
  mockDepts.splice(0, mockDepts.length, ...structuredClone(initialDepts));
  mockTasks.splice(0, mockTasks.length, ...structuredClone(initialTasks));
  syncDeptUserCounts();
  taskSeq = 6;
}

// 聚合器会拍平每个兄弟文件的 default export——数据模块不贡献 handler。
export default [] satisfies import('msw').HttpHandler[];
