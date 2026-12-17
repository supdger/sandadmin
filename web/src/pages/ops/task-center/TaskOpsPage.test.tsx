import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { TaskOpsPage } from './TaskOpsPage';

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <TaskOpsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('TaskOpsPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('展示任务状态、死信标记和执行日志入口', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('任务队列与定时调度')).toBeInTheDocument();
    expect(await screen.findByText('config.import')).toBeInTheDocument();
    expect(screen.getAllByText('死信').length).toBeGreaterThan(0);
    expect(screen.getAllByRole('button', { name: /执行日志/ }).length).toBeGreaterThan(0);
  });

  it('打开死信日志并能确认重新排队', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const logs = await screen.findAllByRole('button', { name: /执行日志/ });
    await user.click(logs[0]);
    expect(await screen.findByText('开始导入配置')).toBeInTheDocument();

    const retryButtons = await screen.findAllByRole('button', { name: /重新排队/ });
    await user.click(retryButtons[0]);
    expect(await screen.findByText('重新排队这条死信？')).toBeInTheDocument();
    const dialogs = await screen.findAllByRole('dialog');
    const confirmButton = within(dialogs[dialogs.length - 1]).getByRole('button', { name: 'confirm' });
    await user.click(confirmButton);

    expect(await screen.findByText('已重新排队')).toBeInTheDocument();
  });

  it('切到定时调度标签展示下次执行时间', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await user.click(await screen.findByRole('tab', { name: '定时调度' }));

    await waitFor(() => expect(screen.getByText('host.log-cleanup')).toBeInTheDocument());
    expect(screen.getByText('日志清理')).toBeInTheDocument();
  });
});
