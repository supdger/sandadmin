import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { addRecycleRecord } from '@/mocks/handlers/_recycleData';
import { mockDepts, mockPosts, resetV1Mock } from '@/mocks/handlers/_v1data';
import { RecycleBinPage } from './RecycleBinPage';

function renderPage(initialEntry = '/system/recycle') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[initialEntry]}>
        <RecycleBinPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

function seedPostAndDept(): void {
  const post = structuredClone(mockPosts[0]);
  post.id = 'deleted-post-1';
  post.name = '旧岗位';
  const dept = structuredClone(mockDepts[0]);
  dept.id = 'deleted-dept-1';
  dept.name = '旧部门';
  addRecycleRecord({
    id: 'recycle-post-1',
    kind: 'post',
    title: '旧岗位',
    delete_time: '2026-06-01T10:00:00+08:00',
    post,
    user_ids: [],
  });
  addRecycleRecord({
    id: 'recycle-dept-1',
    kind: 'dept',
    title: '旧部门',
    delete_time: '2026-06-02T10:00:00+08:00',
    dept,
  });
}

function seedDicts(): void {
  const dictType = {
    id: 'deleted-dict-type-1',
    name: '旧选项组',
    code: 'old_dict',
    remark: null,
    is_system: false,
    item_count: 1,
  };
  const dictItem = {
    id: 'deleted-dict-item-1',
    type_id: dictType.id,
    label: '旧选项',
    value: 'old',
    color: null,
    is_default: false,
    is_system: false,
    sort: 1,
    status: 'enabled' as const,
    used: false,
    create_time: '2026-05-01T10:00:00+08:00',
  };
  addRecycleRecord({
    id: 'recycle-dict-type-1',
    kind: 'dict_type',
    title: '旧选项组',
    delete_time: '2026-06-03T10:00:00+08:00',
    dict_type: dictType,
    items: [dictItem],
  });
  addRecycleRecord({
    id: 'recycle-dict-item-1',
    kind: 'dict_item',
    title: '旧选项',
    delete_time: '2026-06-04T10:00:00+08:00',
    dict_item: dictItem,
  });
}

describe('RecycleBinPage', () => {
  beforeEach(() => {
    resetV1Mock();
    setToken('mock-admin-token');
  });

  afterEach(() => {
    clearToken();
    resetV1Mock();
  });

  it('空态说明固定并给出回部门、岗位、字典的出口', async () => {
    renderPage();

    expect(await screen.findByText('回收站是空的，平时误删的内容会先存放在这里方便找回')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '返回部门管理' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '返回岗位管理' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '返回数据字典' })).toBeInTheDocument();
  });

  it('按类型筛选并显示总数底栏', async () => {
    seedPostAndDept();
    renderPage('/system/recycle?kind=post');

    expect(await screen.findByText('旧岗位')).toBeInTheDocument();
    expect(screen.queryByText('旧部门')).not.toBeInTheDocument();
    expect(screen.getByText('共 1 条')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '刷新' })).toBeInTheDocument();
  });

  it('字典筛选同时命中选项组和选项，表格仍显示细分类型', async () => {
    seedPostAndDept();
    seedDicts();
    renderPage('/system/recycle?kind=dict');

    expect(await screen.findByText('旧选项组')).toBeInTheDocument();
    expect(screen.getByText('旧选项')).toBeInTheDocument();
    expect(screen.queryByText('旧岗位')).not.toBeInTheDocument();
    expect(screen.queryByText('旧部门')).not.toBeInTheDocument();
    expect(screen.getByText('选项组')).toBeInTheDocument();
    expect(screen.getByText('选项')).toBeInTheDocument();
    expect(screen.getByText('共 2 条')).toBeInTheDocument();
  });

  it('按名称搜索无结果时提供清空筛选', async () => {
    seedPostAndDept();
    renderPage('/system/recycle?keyword=%E4%B8%8D%E5%AD%98%E5%9C%A8');

    expect(await screen.findByText('没有找到符合条件的回收内容')).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: '清空筛选条件' }).length).toBeGreaterThan(0);
  });
});
