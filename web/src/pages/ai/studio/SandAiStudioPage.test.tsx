import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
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
});
