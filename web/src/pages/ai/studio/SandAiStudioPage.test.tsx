import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { http } from 'msw';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { okV1, v1Base } from '@/mocks/handlers/_v1';
import { server } from '@/mocks/server';
import { SandAiStudioPage } from './SandAiStudioPage';

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <SandAiStudioPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('SandAiStudioPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('加载会话，流式展示回复里的白名单交互卡片并回传操作', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    expect((await screen.findAllByText('SandAI 工作台')).length).toBeGreaterThan(0);
    expect(await screen.findByText('运维排查')).toBeInTheDocument();
    expect(await screen.findByText('你好，我可以帮你查看任务、配置和插件状态。')).toBeInTheDocument();

    await user.type(screen.getByPlaceholderText('输入消息，Enter 发送，Shift+Enter 换行'), '看看死信任务');
    await user.click(screen.getByRole('button', { name: /发送/ }));

    expect(await screen.findByText('要重新排队这条死信吗？')).toBeInTheDocument();
    await user.click(await screen.findByText('工具调用（1）'));
    expect(await screen.findByText('读取任务详情')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: '重新排队' }));
    expect(await screen.findByText('操作已发给 SandAI')).toBeInTheDocument();

    await user.click(screen.getAllByRole('button', { name: /新会话/ })[0]);
    await waitFor(() => expect(screen.getAllByRole('button', { name: /新会话/ }).length).toBeGreaterThan(1));
    expect(screen.queryByText('要重新排队这条死信吗？')).not.toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /运维排查/ }));
    expect(await screen.findByText('要重新排队这条死信吗？')).toBeInTheDocument();
  });

  it('翻页后未明确选择会话时不把草稿发给新页第一个会话', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${v1Base}/ai/conversations`, ({ request }) => {
        const url = new URL(request.url);
        const page = Math.max(1, Number(url.searchParams.get('page')) || 1);
        const pageSize = Math.max(1, Number(url.searchParams.get('page_size')) || 20);
        const all = Array.from({ length: 21 }, (_, index) => ({
          id: `conv-page-${index + 1}`,
          title: `分页会话 ${index + 1}`,
          state: 'active' as const,
          message_count: 0,
          update_time: '2026-12-08T10:00:00Z',
          create_time: '2026-12-08T10:00:00Z',
        }));
        const start = (page - 1) * pageSize;
        return okV1({ items: all.slice(start, start + pageSize), total: all.length, page, page_size: pageSize });
      }),
    );
    const user = userEvent.setup();
    renderPage();

    const input = await screen.findByPlaceholderText('输入消息，Enter 发送，Shift+Enter 换行');
    await user.type(input, '还没写完的草稿');
    await user.click(await screen.findByText('2'));

    await waitFor(() => expect(input).toBeDisabled());
    expect(screen.getByRole('button', { name: /发送/ })).toBeDisabled();
  });
});
