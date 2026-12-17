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
import { NotificationsPage } from './NotificationsPage';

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

function renderPage(entry = '/notifications') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[entry]}>
        <NotificationsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('NotificationsPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('lists inbox items with announcement tags and relative times', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('消息')).toBeInTheDocument();
    expect(await screen.findByText('系统将于本周日凌晨 2:00 至 4:00 进行维护')).toBeInTheDocument();
    // Announcements carry the 公告 tag.
    expect(screen.getAllByText('公告').length).toBeGreaterThan(0);
    expect(screen.getByText('新版选项管理上线')).toBeInTheDocument();
  });

  it('filters to unread via the URL-backed tab', async () => {
    setToken('mock-admin-token');
    renderPage('/notifications?tab=unread');

    await screen.findByText('系统将于本周日凌晨 2:00 至 4:00 进行维护');
    // Every seeded item starts unread, so the unread tab still has rows.
    expect(screen.getByText('全部')).toBeInTheDocument();
    expect(screen.getByText('未读')).toBeInTheDocument();
  });

  it('marks a single item read when opened', async () => {
    setToken('mock-admin-token');
    let readCalls = 0;
    server.use(
      http.post(`${base}/notifications/ntf-001/read`, () => {
        readCalls += 1;
        return HttpResponse.json({ code: 'OK', data: { read: true }, request_id: 't' });
      }),
    );
    renderPage();

    const item = await screen.findByText('你的密码已在另一台设备上修改，其余登录已退出');
    await userEvent.click(item);
    await waitFor(() => expect(readCalls).toBe(1));
  });

  it('uses cursor pagination without page parameters when opening the next page', async () => {
    setToken('mock-admin-token');
    const seen: string[] = [];
    server.use(
      http.get(`${base}/notifications`, ({ request }) => {
        const url = new URL(request.url);
        seen.push(url.search);
        if (url.searchParams.get('cursor') === 'cursor-2') {
          return HttpResponse.json({
            code: 'OK',
            data: {
              items: [{
                id: 'ntf-next', kind: 'notification', source_code: 'test', text: '第二页消息',
                title: null, announcement_id: null, link: null, read_time: null,
                create_time: '2026-01-01T00:00:00Z', pinned: false,
              }],
              next_cursor: null,
              has_more: false,
            },
            request_id: 't',
          });
        }
        return HttpResponse.json({
          code: 'OK',
          data: {
            items: [{
              id: 'ntf-first', kind: 'notification', source_code: 'test', text: '第一页消息',
              title: null, announcement_id: null, link: null, read_time: null,
              create_time: '2026-01-02T00:00:00Z', pinned: false,
            }],
            next_cursor: 'cursor-2',
            has_more: true,
          },
          request_id: 't',
        });
      }),
    );
    renderPage();

    expect(await screen.findByText('第一页消息')).toBeInTheDocument();
    expect(seen[0]).toContain('pagination=cursor');
    expect(seen[0]).not.toContain('page=');
    await userEvent.click(screen.getByRole('button', { name: '下一页' }));

    expect(await screen.findByText('第二页消息')).toBeInTheDocument();
    expect(seen.some((query) => query.includes('cursor=cursor-2'))).toBe(true);
  });

  it('restartsWhenFilterChanges', async () => {
    setToken('mock-admin-token');
    const seen: string[] = [];
    server.use(
      http.get(`${base}/notifications`, ({ request }) => {
        const url = new URL(request.url);
        seen.push(url.search);
        return HttpResponse.json({
          code: 'OK',
          data: {
            items: [{
              id: 'ntf-first', kind: 'notification', source_code: 'test', text: '第一页消息',
              title: null, announcement_id: null, link: null, read_time: null,
              create_time: '2026-01-02T00:00:00Z', pinned: false,
            }],
            next_cursor: 'cursor-2',
            has_more: true,
          },
          request_id: 't',
        });
      }),
    );
    renderPage();

    expect(await screen.findByText('第一页消息')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: '下一页' }));
    await waitFor(() => expect(seen.some((query) => query.includes('cursor=cursor-2'))).toBe(true));
    await userEvent.click(screen.getByRole('tab', { name: '未读' }));

    await waitFor(() => {
      const unreadQuery = seen.find((query) => query.includes('unread_only=true'));
      expect(unreadQuery).toBeTruthy();
      expect(unreadQuery).not.toContain('cursor=');
    });
  });

  it('shows the unread empty state on the unread tab after read-all', async () => {
    setToken('mock-admin-token');
    renderPage('/notifications?tab=unread');
    await screen.findByText('系统将于本周日凌晨 2:00 至 4:00 进行维护');

    await userEvent.click(screen.getByRole('button', { name: '全部标为已读' }));
    expect(await screen.findByText('消息都看过了')).toBeInTheDocument();
  });

  it('shows the error state when the list request fails', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/notifications`, () =>
        HttpResponse.json(
          { code: 'INTERNAL', message: 'x', request_id: 'r' },
          { status: 500 },
        ),
      ),
    );
    renderPage();

    expect(await screen.findByText('系统出了点问题，请稍后再试')).toBeInTheDocument();
  });

  it('分页到第二页并显示对应消息', async () => {
    setToken('mock-admin-token');
    const itemOf = (index: number) => ({
      id: `ntf-page-${index}`,
      kind: 'notification',
      source_code: 'system',
      text: `分页消息 ${index}`,
      title: `分页消息 ${index}`,
      announcement_id: null,
      link: null,
      read_time: null,
      create_time: '2026-12-01T10:00:00',
    });
    server.use(
      http.get(`${base}/notifications`, ({ request }) => {
        const url = new URL(request.url);
        const cursor = url.searchParams.get('cursor');
        const all = Array.from({ length: 21 }, (_, index) => itemOf(index + 1));
        return HttpResponse.json({
          code: 'OK',
          message: '操作成功',
          data: {
            items: cursor === 'cursor-2' ? all.slice(20) : all.slice(0, 20),
            next_cursor: cursor === 'cursor-2' ? null : 'cursor-2',
            has_more: cursor !== 'cursor-2',
          },
          request_id: 'notifications-page-test',
        });
      }),
    );
    renderPage();

    expect(await screen.findByText('分页消息 1')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: '下一页' }));
    expect(await screen.findByText('分页消息 21')).toBeInTheDocument();
  });

  it('接口返回 403 时显示无权限态', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/notifications`, () =>
        HttpResponse.json(
          { code: 'PERMISSION_DENIED', message: '没有权限', request_id: 'notifications-forbidden' },
          { status: 403 },
        ),
      ),
    );
    renderPage();

    expect(await screen.findByText('没有权限')).toBeInTheDocument();
    expect(screen.getByText(/联系管理员开通/)).toBeInTheDocument();
  });
});
