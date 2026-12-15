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
import { NotificationsPage } from '@/pages/personal/NotificationsPage';

const base = `${env.apiBaseUrl}/admin/v1`;

function renderNotifications() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/notifications']}>
        <NotificationsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('CursorPagination', () => {
  afterEach(() => {
    clearToken();
  });

  it('keepsCurrentPageOnRetry', async () => {
    setToken('mock-admin-token');
    let cursorPageCalls = 0;
    const seen: string[] = [];
    server.use(
      http.get(`${base}/notifications`, ({ request }) => {
        const url = new URL(request.url);
        seen.push(url.search);
        if (url.searchParams.get('cursor') === 'cursor-2') {
          cursorPageCalls += 1;
          if (cursorPageCalls === 1) {
            return HttpResponse.json(
              { code: 'INTERNAL_ERROR', message: '系统出了点问题，请稍后再试', fields: {}, request_id: 't' },
              { status: 500 },
            );
          }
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
    renderNotifications();

    expect(await screen.findByText('第一页消息')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: '下一页' }));
    expect(await screen.findByText('系统出了点问题，请稍后再试')).toBeInTheDocument();
    expect(screen.queryByText('第二页消息')).not.toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: '重试' }));

    expect(await screen.findByText('第二页消息')).toBeInTheDocument();
    await waitFor(() => expect(cursorPageCalls).toBe(2));
    const cursorQueries = seen.filter((query) => query.includes('cursor=cursor-2'));
    expect(cursorQueries.length).toBe(2);
  });
});
