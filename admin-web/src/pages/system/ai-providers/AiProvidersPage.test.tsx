import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { createAiProvider } from '@/api/v1/aiProviders';
import { clearToken, setToken } from '@/lib/authToken';
import { resetAiProvidersMock } from '@/mocks/handlers/aiProviders';
import { server } from '@/mocks/server';
import { AiProvidersPage } from './AiProvidersPage';

function renderPage() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/system/ai/providers']}>
        <AiProvidersPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('AiProvidersPage', () => {
  afterEach(() => {
    clearToken();
    resetAiProvidersMock();
  });

  it('展示默认模型、供应商状态和脱敏后的 API Key', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect((await screen.findAllByText('DeepSeek')).length).toBeGreaterThan(0);
    expect(screen.getAllByText('AI 服务商').length).toBeGreaterThan(0);
    expect(screen.getAllByText('deepseek-chat').length).toBeGreaterThan(0);
    expect(screen.getByText('•••• 1234')).toBeInTheDocument();
    expect(screen.getByText('claude-sonnet-4-5')).toBeInTheDocument();
    expect(screen.getByText('已停用')).toBeInTheDocument();
    expect(screen.queryByText(/sk-/i)).not.toBeInTheDocument();
  });

  it('新增 OpenAI 兼容服务商后只展示密钥末四位', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findAllByText('DeepSeek');
    await user.click(screen.getByRole('button', { name: /添加服务商/ }));
    await user.type(await screen.findByPlaceholderText('例如：DeepSeek、OpenRouter、Claude'), 'OpenRouter');
    await user.type(screen.getByPlaceholderText('https://api.deepseek.com 或 https://api.anthropic.com'), 'https://openrouter.ai');
    await user.type(screen.getByPlaceholderText('例如：deepseek-chat、gpt-4o-mini、claude-sonnet'), 'openai/gpt-4o-mini');
    await user.type(screen.getByPlaceholderText('只保存在服务器加密存储里'), 'sk-test-9999');
    await user.click(screen.getByRole('button', { name: '添加' }));

    expect(await screen.findByText('已添加「OpenRouter」')).toBeInTheDocument();
    expect(await screen.findByText('•••• 9999')).toBeInTheDocument();
    expect(screen.queryByText('sk-test-9999')).not.toBeInTheDocument();
  });

  it('编辑时密钥框为空，留空保存后仍显示原来的末四位', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findAllByText('DeepSeek');
    const editButtons = await screen.findAllByRole('button', { name: '编辑' });
    await user.click(editButtons[0]);
    const keyInput = await screen.findByPlaceholderText('留空就不改原来的 Key');
    expect(keyInput).toHaveValue('');
    await user.click(screen.getByRole('button', { name: '保存' }));

    expect(await screen.findByText('已保存「DeepSeek」')).toBeInTheDocument();
    expect(await screen.findByText('•••• 1234')).toBeInTheDocument();
  });

  it('测试连接后显示中文成功结果和延迟', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findAllByText('DeepSeek');
    const testButtons = await screen.findAllByRole('button', { name: '测试连接' });
    await user.click(testButtons[0]);

    expect(await screen.findByText('连接成功，延迟 128 毫秒')).toBeInTheDocument();
    expect((await screen.findAllByText('连接成功')).length).toBeGreaterThan(0);
    expect(screen.getAllByText(/128 毫秒/).length).toBeGreaterThan(0);
  });

  it('设为默认有确认框，确认后给出明确结果', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findAllByText('Claude');
    await user.click(screen.getByRole('button', { name: '设为默认' }));
    expect(await screen.findByText('把「Claude」设为默认？')).toBeInTheDocument();
    const title = await screen.findByText('把「Claude」设为默认？');
    const modal = title.closest('.semi-modal');
    expect(modal).not.toBeNull();
    await user.click(within(modal as HTMLElement).getByRole('button', { name: 'confirm' }));

    expect(await screen.findByText('已把「Claude」设为默认')).toBeInTheDocument();
    await waitFor(() => expect(screen.getAllByText('默认').length).toBeGreaterThan(0));
  });
  it('停用有确认框，确认后状态变成已停用', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const deepSeek = (await screen.findAllByText('DeepSeek')).find((item) => item.closest('tr'));
    const row = deepSeek?.closest('tr');
    expect(row).not.toBeNull();
    await user.click(within(row as HTMLElement).getByRole('button', { name: '停用' }));
    const title = await screen.findByText('停用「DeepSeek」？');
    const modal = title.closest('.semi-modal');
    expect(modal).not.toBeNull();
    await user.click(within(modal as HTMLElement).getByRole('button', { name: 'confirm' }));

    expect(await screen.findByText('已停用「DeepSeek」')).toBeInTheDocument();
    await waitFor(() => expect(screen.getAllByText('已停用').length).toBe(2));
  });

  it('删除有危险确认框，确认后从列表消失', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const claude = (await screen.findAllByText('Claude')).find((item) => item.closest('tr'));
    const row = claude?.closest('tr');
    expect(row).not.toBeNull();
    await user.click(within(row as HTMLElement).getByRole('button', { name: '删除' }));
    const title = await screen.findByText('删除「Claude」？');
    const modal = title.closest('.semi-modal');
    expect(modal).not.toBeNull();
    await user.click(within(modal as HTMLElement).getByRole('button', { name: 'confirm' }));

    expect(await screen.findByText('已删除「Claude」')).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByText('claude-sonnet-4-5')).not.toBeInTheDocument());
  });

  it('没有可用服务商时给出清楚提醒，并能一键打开添加弹窗', async () => {
    server.use(
      http.get('/api/admin/v1/ai/providers', () =>
        HttpResponse.json({ code: 'OK', data: [], request_id: 'empty-providers' }),
      ),
    );
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    expect(await screen.findByText('现在没有能用的 AI 服务商，SandAI 暂时不能用')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: '马上去添加' }));
    expect(await screen.findByText('添加 AI 服务商')).toBeInTheDocument();
  });

  it('连续新增的服务商不会有同一个 ID，删除一个不影响另一个', async () => {
    setToken('mock-admin-token');
    await createAiProvider({
      name: '第一家',
      driver: 'openai',
      endpoint: 'https://one.example.com',
      model: 'one-model',
      api_key: 'sk-test-0001',
    });
    await createAiProvider({
      name: '第二家',
      driver: 'openai',
      endpoint: 'https://two.example.com',
      model: 'two-model',
      api_key: 'sk-test-0002',
    });
    const user = userEvent.setup();
    renderPage();

    const first = (await screen.findAllByText('第一家')).find((item) => item.closest('tr'));
    const row = first?.closest('tr');
    expect(row).not.toBeNull();
    await user.click(within(row as HTMLElement).getByRole('button', { name: '删除' }));
    const title = await screen.findByText('删除「第一家」？');
    const modal = title.closest('.semi-modal');
    expect(modal).not.toBeNull();
    await user.click(within(modal as HTMLElement).getByRole('button', { name: 'confirm' }));

    expect(await screen.findByText('已删除「第一家」')).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByText('第一家')).not.toBeInTheDocument());
    expect(await screen.findByText('第二家')).toBeInTheDocument();
  });

  it('编辑弹窗里停用也会先弹出确认框', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findAllByText('DeepSeek');
    const editButtons = await screen.findAllByRole('button', { name: '编辑' });
    await user.click(editButtons[0]);
    const enabledSwitch = await screen.findByRole('switch', { name: '启用' });
    expect(enabledSwitch).toBeChecked();
    await user.click(enabledSwitch);
    await user.click(screen.getByRole('button', { name: '保存' }));

    const titles = await screen.findAllByText('停用「DeepSeek」？');
    const title = titles[titles.length - 1];
    const modal = title.closest('.semi-modal');
    expect(modal).not.toBeNull();
    await user.click(within(modal as HTMLElement).getByRole('button', { name: 'confirm' }));

    expect(await screen.findByText('已保存「DeepSeek」')).toBeInTheDocument();
    await waitFor(() => expect(screen.getAllByText('已停用').length).toBe(2));
  });

});
