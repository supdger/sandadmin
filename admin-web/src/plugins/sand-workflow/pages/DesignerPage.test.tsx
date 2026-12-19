import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MemoryRouter } from 'react-router';
import { beforeEach, describe, expect, it } from 'vitest';

import { env } from '@/config/env';
import i18n from '@/i18n/i18n';
import { server } from '@/mocks/server';

import zhCN from '../locales/zh-CN';
import DesignerPage from './DesignerPage';

const BASE = `${env.apiBaseUrl}/admin/v1/plugin/sand-workflow`;

function ok(data: unknown) {
  return HttpResponse.json({ code: 'OK', message: '操作成功', data, request_id: 'test-req' });
}

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  queryClient.setQueryData(['me'], {
    id: 'u-admin',
    username: 'admin',
    nickname: '管理员',
    permissions: ['*'],
  });
  render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/plugin/sand-workflow/designer']}>
        <DesignerPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('DesignerPage', () => {
  const captured: Array<{ body: unknown; idempotencyKey: string | null }> = [];

  beforeEach(() => {
    i18n.addResourceBundle('zh-CN', 'plugin-sand-workflow', zhCN, true, true);
    if (i18n.language !== 'zh-CN') {
      void i18n.changeLanguage('zh-CN');
    }
    captured.length = 0;
    server.use(
      http.post(`${BASE}/definitions`, async ({ request }) => {
        captured.push({
          body: await request.json(),
          idempotencyKey: request.headers.get('idempotency-key'),
        });
        return ok({ definition_id: '1001', version_id: '2001', revision: 1 });
      }),
    );
  });

  it('shows validation problems and does not publish an unreachable flow', async () => {
    renderPage();
    const user = userEvent.setup();

    expect(await screen.findByText(/从开始节点出发走不到任何结束节点/)).toBeInTheDocument();
    await user.type(screen.getByPlaceholderText('流程名称'), '请假流程');
    await user.type(screen.getByPlaceholderText('流程编码'), 'leave');
    await user.click(screen.getByRole('button', { name: '保存并发布' }));

    expect(captured).toHaveLength(0);
    expect(screen.getByText(/校验发现/)).toBeInTheDocument();
  });

  it('edits the start successor interactively and publishes the corrected flow', async () => {
    renderPage();
    const user = userEvent.setup();

    const startRow = await screen.findByTestId('flow-node-start');
    await user.click(within(startRow).getByRole('button', { name: '编辑节点' }));
    expect(await screen.findByText('节点名称')).toBeInTheDocument();

    const nextField = screen.getByText('后继节点').closest('div')?.parentElement;
    expect(nextField).toBeTruthy();
    const select = nextField?.querySelector('.semi-select') as HTMLElement | null;
    expect(select).toBeTruthy();
    await user.click(select as HTMLElement);
    const endOption = await screen.findByText('结束（结束）');
    await user.click(endOption);
    await user.click(screen.getByRole('button', { name: '保存' }));

    await waitFor(() => {
      expect(screen.queryByText(/从开始节点出发走不到任何结束节点/)).not.toBeInTheDocument();
    });

    await user.type(screen.getByPlaceholderText('流程名称'), '请假流程');
    await user.type(screen.getByPlaceholderText('流程编码'), 'leave');
    await user.click(screen.getByRole('button', { name: '保存并发布' }));

    await waitFor(() => {
      expect(captured).toHaveLength(1);
    });
    const body = captured[0].body as { flow: { nodes: Array<{ id: string; next?: string }> }; code: string };
    expect(body.code).toBe('leave');
    expect(body.flow.nodes.find((node) => node.id === 'start')?.next).toBe('end');
    expect(captured[0].idempotencyKey).toBeTruthy();
  });
});
