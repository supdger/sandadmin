import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { env } from '@/config/env';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { TasksPage } from './TasksPage';

if (typeof globalThis.ResizeObserver === 'undefined') {
  globalThis.ResizeObserver = class {
    observe() {}
    unobserve() {}
    disconnect() {}
  } as unknown as typeof ResizeObserver;
}
if (typeof Range !== 'undefined' && !Range.prototype.getBoundingClientRect) {
  Range.prototype.getBoundingClientRect = () =>
    ({ width: 0, height: 0, top: 0, left: 0, right: 0, bottom: 0, x: 0, y: 0 }) as DOMRect;
}
const base = `${env.apiBaseUrl}/admin/v1`;

// jsdom 的 URL.createObjectURL 对 Blob 抛错；补上桩让下载路径走完成功分支。
if (typeof URL !== 'undefined') {
  URL.createObjectURL = () => 'blob:mock';
  URL.revokeObjectURL = () => {};
}

function renderPage(entry = '/system/tasks') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[entry]}>
        <TasksPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('TasksPage', () => {
  afterEach(() => {
    clearToken();
    server.resetHandlers();
  });

  it('按列表展示任务类型、状态与进度', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('任务中心')).toBeInTheDocument();
    expect(await screen.findAllByText('user.export')).not.toHaveLength(0);
    expect(screen.getByText('已完成')).toBeInTheDocument();
    expect(screen.getByText('失败')).toBeInTheDocument();
  });

  it('按状态筛选后只剩对应任务', async () => {
    setToken('mock-admin-token');
    renderPage('/system/tasks?state=failed');

    await waitFor(() => expect(screen.getAllByText('失败')).not.toHaveLength(0));
    expect(screen.queryByText('已完成')).not.toBeInTheDocument();
  });

  it('打开详情抽屉展示任务字段', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const detailButtons = await screen.findAllByRole('button', { name: /详情/ });
    await user.click(detailButtons[0]);

    expect(await screen.findByText('任务详情')).toBeInTheDocument();
    expect(await screen.findByText('task-001')).toBeInTheDocument();
    expect(screen.getByText('file-users-001')).toBeInTheDocument();
  });

  it('成功任务点下载结果触发文件下载', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage('/system/tasks?state=succeeded');

    const download = await screen.findByRole('button', { name: /下载结果/ });
    await user.click(download);

    expect(await screen.findByText('已开始下载')).toBeInTheDocument();
  });

  it('分页到第二页并显示对应后台任务', async () => {
    setToken('mock-admin-token');
    const taskOf = (index: number) => ({
      id: `task-page-${index}`,
      type: index === 21 ? 'cleanup.files' : 'user.export',
      state: 'succeeded',
      progress: 100,
      stage: 'done',
      result: null,
      error: null,
      create_time: '2026-12-01T10:00:00',
      start_time: '2026-12-01T10:00:01',
      finish_time: '2026-12-01T10:00:02',
    });
    server.use(
      http.get(`${base}/tasks`, ({ request }) => {
        const url = new URL(request.url);
        const page = Number(url.searchParams.get('page') ?? '1');
        const all = Array.from({ length: 21 }, (_, index) => taskOf(index + 1));
        return HttpResponse.json({
          code: 'OK',
          message: '操作成功',
          data: {
            items: all.slice((page - 1) * 20, page * 20),
            total: all.length,
            page,
            page_size: 20,
          },
          request_id: 'tasks-page-test',
        });
      }),
    );
    const user = userEvent.setup();
    renderPage();

    expect(await screen.findAllByText('user.export')).not.toHaveLength(0);
    await user.click(screen.getByLabelText('Page 2'));
    expect(await screen.findByText('cleanup.files')).toBeInTheDocument();
  });

  it('切到定时任务页签后可以打开执行记录', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage('/system/tasks?section=schedules');

    expect(await screen.findByText('清理过期文件')).toBeInTheDocument();
    expect(screen.getByText('备份数据库')).toBeInTheDocument();
    expect(screen.queryByPlaceholderText('任务类型，如 user.export')).not.toBeInTheDocument();

    const buttons = screen.getAllByRole('button', { name: /执行记录/ });
    await user.click(buttons[0]);
    expect(await screen.findByText('清理过期文件 · 执行记录')).toBeInTheDocument();
    expect(await screen.findByText(/清理出 12 个过期文件/)).toBeInTheDocument();
  });

  it('后台任务接口失败时显示错误态', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/tasks`, () =>
        HttpResponse.json(
          { code: 'INTERNAL_ERROR', message: '查询失败', request_id: 'tasks-error' },
          { status: 500 },
        ),
      ),
    );
    renderPage();

    expect(await screen.findByText('系统出了点问题，请稍后再试')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '重试' })).toBeInTheDocument();
  });

  it('定时任务接口 403 时显示无权限态', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/schedules`, () =>
        HttpResponse.json(
          { code: 'PERMISSION_DENIED', message: '没有权限', request_id: 'schedules-forbidden' },
          { status: 403 },
        ),
      ),
    );
    renderPage('/system/tasks?section=schedules');

    expect(await screen.findByText('没有权限')).toBeInTheDocument();
    expect(screen.getByText(/联系管理员开通/)).toBeInTheDocument();
  });
});
