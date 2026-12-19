import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { HttpResponse, http } from 'msw';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { ME_QUERY_KEY } from '@/hooks/useMe';
import { server } from '@/mocks/server';
import { CasesPage } from '../CasesPage';

const DAY = 24 * 60 * 60 * 1000;

function ok(data: unknown) {
  return HttpResponse.json({ code: 'OK', message: '操作成功', data, request_id: 'test-lvxu-cases' });
}

function caseItem(overrides: Record<string, unknown> = {}) {
  return {
    id: 'case-1',
    case_no: '（2026）鲁0202民初1001号',
    title: '张三与李四民间借贷纠纷',
    party_name: '张三、李四',
    cause: '民间借贷纠纷',
    stage: 'trial',
    stage_label: '审理',
    next_deadline_time: new Date(Date.now() + 3 * DAY + 60 * 60 * 1000).toISOString(),
    next_deadline_name: '举证期限',
    summary: '双方对利息约定存在争议',
    create_time: '2026-12-01T09:00:00+08:00',
    update_time: '2026-12-19T09:00:00+08:00',
    ...overrides,
  };
}

function useCasesHandlers(items: unknown[] = [caseItem()]) {
  const requests: URL[] = [];
  server.use(
    http.get('/api/admin/v1/lvxu/cases', ({ request }) => {
      requests.push(new URL(request.url));
      return ok({ items, total: items.length, page: 1, page_size: 20 });
    }),
  );
  return requests;
}

function LocationProbe() {
  const location = useLocation();
  return <div data-testid="location">{location.pathname}{location.search}</div>;
}

function seedAdminMe(queryClient: QueryClient, permissions: string[] = ['*']) {
  queryClient.setQueryData(ME_QUERY_KEY, {
    id: '1',
    username: 'admin',
    nickname: '管理员',
    avatar: null,
    avatar_file_id: null,
    phone: '',
    email: null,
    status: 'enabled',
    is_admin: true,
    is_super: true,
    must_change_password: false,
    permissions,
    dept_id: '1',
    dept_name: null,
    post_id: null,
    post_name: null,
    role_ids: [],
    role_names: [],
    last_login_time: null,
    create_time: '2026-12-01T00:00:00+08:00',
  });
}

function renderPage(entry = '/lvxu/cases', permissions: string[] = ['*']) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  seedAdminMe(queryClient, permissions);
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[entry]}>
        <LocationProbe />
        <Routes>
          <Route path="/lvxu/cases" element={<CasesPage />} />
          <Route path="/lvxu" element={<div>已进入案件助手</div>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('CasesPage', () => {
  afterEach(() => {
    clearToken();
    server.resetHandlers();
  });

  it('展示案件、当事人、阶段和临期倒计时', async () => {
    setToken('mock-admin-token');
    useCasesHandlers([
      caseItem(),
      caseItem({
        id: 'case-2',
        case_no: '（2026）鲁0202民初1002号',
        title: '王五劳动争议',
        party_name: '王五',
        cause: '劳动争议',
        stage: 'judgment',
        stage_label: '判决',
        next_deadline_name: '上诉期限',
        next_deadline_time: new Date(Date.now() - 2 * DAY + 60 * 60 * 1000).toISOString(),
      }),
    ]);

    renderPage();

    expect(await screen.findByText('案件管理')).toBeInTheDocument();
    expect(await screen.findByText('（2026）鲁0202民初1001号')).toBeInTheDocument();
    expect(screen.getByText('张三与李四民间借贷纠纷')).toBeInTheDocument();
    expect(screen.getByText('张三、李四')).toBeInTheDocument();
    expect(screen.getAllByText('审理').length).toBeGreaterThan(0);
    expect(screen.getByText('剩 3 天')).toBeInTheDocument();
    expect(screen.getByText(/举证期限/)).toBeInTheDocument();
    expect(screen.getByText('已逾期 2 天')).toBeInTheDocument();
    expect(screen.getByText('判决')).toBeInTheDocument();
  });

  it('搜索条件按真实接口查询参数发送', async () => {
    setToken('mock-admin-token');
    const requests = useCasesHandlers();
    const user = userEvent.setup();
    renderPage();

    await screen.findByText('（2026）鲁0202民初1001号');
    await user.type(screen.getByPlaceholderText('搜索案号、当事人或案由'), '张三');

    await waitFor(() => {
      expect(requests.some((url) => url.searchParams.get('keyword') === '张三')).toBe(true);
    });
    expect(requests[0].pathname).toBe('/api/admin/v1/lvxu/cases');
  });

  it('选择审理阶段后按 stage 查询', async () => {
    setToken('mock-admin-token');
    const requests = useCasesHandlers([]);
    const user = userEvent.setup();
    renderPage();

    await screen.findByText('案件管理');
    const select = document.querySelector('.semi-select');
    expect(select).not.toBeNull();
    await user.click(select as HTMLElement);
    await user.click(await screen.findByText('审理'));

    await waitFor(() => {
      expect(requests.some((url) => url.searchParams.get('stage') === 'trial')).toBe(true);
    });
  });

  it('新建案件时从抽屉提交真实创建接口', async () => {
    setToken('mock-admin-token');
    useCasesHandlers([]);
    let createBody: unknown;
    server.use(
      http.post('/api/admin/v1/lvxu/cases', async ({ request }) => {
        createBody = await request.json();
        return ok(caseItem({ id: 'case-new' }));
      }),
    );
    const user = userEvent.setup();
    renderPage();

    await user.click(await screen.findByRole('button', { name: /新建案件/ }, { timeout: 5000 }));
    await user.type(screen.getByPlaceholderText('例如：（2026）鲁0202民初1001号'), '（2026）鲁0202民初1003号');
    await user.type(screen.getByPlaceholderText('例如：张三与李四民间借贷纠纷'), '赵六合同纠纷');
    await user.type(screen.getByPlaceholderText('多个当事人可用顿号隔开'), '赵六、某公司');
    await user.type(screen.getByPlaceholderText('例如：民间借贷纠纷'), '合同纠纷');
    await user.click(screen.getByRole('button', { name: '保存' }));

    await waitFor(() => {
      expect(createBody).toMatchObject({
        case_no: '（2026）鲁0202民初1003号',
        title: '赵六合同纠纷',
        party_name: '赵六、某公司',
        cause: '合同纠纷',
        stage: 'intake',
      });
    });
  });

  it('编辑案件时调用对应案件的更新接口并保留期限秒数', async () => {
    setToken('mock-admin-token');
    const originalDeadline = '2026-12-22T15:44:45.000Z';
    useCasesHandlers([caseItem({ next_deadline_time: originalDeadline })]);
    let updateBody: unknown;
    let updatePath = '';
    server.use(
      http.put('/api/admin/v1/lvxu/cases/case-1', async ({ request }) => {
        updatePath = new URL(request.url).pathname;
        updateBody = await request.json();
        return ok(caseItem({ title: '张三与李四借款纠纷' }));
      }),
    );
    const user = userEvent.setup();
    renderPage();

    await user.click(await screen.findByRole('button', { name: '编辑' }));
    const titleInput = screen.getByPlaceholderText('例如：张三与李四民间借贷纠纷');
    await user.clear(titleInput);
    await user.type(titleInput, '张三与李四借款纠纷');
    await user.click(screen.getByRole('button', { name: '保存' }));

    await waitFor(() => {
      expect(updatePath).toBe('/api/admin/v1/lvxu/cases/case-1');
      expect(updateBody).toMatchObject({
        title: '张三与李四借款纠纷',
        case_no: '（2026）鲁0202民初1001号',
        next_deadline_time: originalDeadline,
      });
    });
  });

  it('没有 AI 助手权限时不提供会进 403 的入口', async () => {
    setToken('mock-admin-token');
    useCasesHandlers();
    renderPage('/lvxu/cases', ['lvxu:case:index']);

    expect(await screen.findByText('（2026）鲁0202民初1001号')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'AI 助手' })).not.toBeInTheDocument();
  });

  it('AI 助手按钮带案号跳到律序工作台', async () => {
    setToken('mock-admin-token');
    useCasesHandlers();
    const user = userEvent.setup();
    renderPage();

    await user.click(await screen.findByRole('button', { name: 'AI 助手' }));

    expect(await screen.findByText('已进入案件助手')).toBeInTheDocument();
    expect(screen.getByTestId('location').textContent).toContain(`/lvxu?case_no=${encodeURIComponent('（2026）鲁0202民初1001号')}`);
  });
});
