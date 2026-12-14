import '@douyinfe/semi-ui/react19-adapter';

import { File as NodeFile } from 'node:buffer';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { http } from 'msw';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { resolveMeQueryKey } from '@/hooks/useMe';
import { clearToken, setToken } from '@/lib/authToken';
import { okV1, v1Base } from '@/mocks/handlers/_v1';
import { server } from '@/mocks/server';
import { ConfigTransferPage } from './ConfigTransferPage';

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  queryClient.setQueryData(resolveMeQueryKey(), {
    id: 'u-admin',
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
    permissions: ['*'],
    dept_id: 'dept-root',
    dept_name: '沙盒网络',
    post_id: null,
    post_name: null,
    role_ids: [],
    role_names: [],
    last_login_time: null,
    create_time: '2026-01-01T00:00:00Z',
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <ConfigTransferPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('ConfigTransferPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('展示导出任务列表和筛选表单', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('配置与字典导入导出')).toBeInTheDocument();
    expect(await screen.findByText('config-dictionary-20261208.json')).toBeInTheDocument();
    expect(screen.getByText('生成导出文件')).toBeInTheDocument();
    expect(screen.getByPlaceholderText('配置键（每行一个，可留空）')).toBeInTheDocument();
  });

  it('导入预检展示差异，确认后提交导入', async () => {
    setToken('mock-admin-token');
    let precheckHits = 0;
    server.use(
      http.post(`${v1Base}/ops/config-transfers/imports/precheck`, () => {
        precheckHits += 1;
        return okV1({
          batch_id: 'batch-1',
          file_name: 'import.json',
          row_count: 2,
          change_count: 2,
          issue_count: 0,
          expires_time: '2026-12-08T12:00:00Z',
          items: [
            { id: 'diff-1', target_type: 'config', target_key: 'site.title', change_type: 'update', before: '旧后台', after: '新后台', issues: [] },
          ],
        });
      }),
    );
    const user = userEvent.setup();
    const { container } = renderPage();

    await screen.findByText('配置与字典导入导出');
    const input = container.querySelector('input[type="file"]');
    expect(input).not.toBeNull();
    fireEvent.change(input as HTMLInputElement, {
      target: { files: [new NodeFile(['{"site.title":"新后台"}'], 'import.json', { type: 'application/json' }) as unknown as File] },
    });
    await waitFor(() => expect(screen.getByPlaceholderText('选择文件')).toHaveValue('import.json'));
    await waitFor(() => expect(screen.getByRole('button', { name: /预检/ })).toHaveAttribute('aria-disabled', 'false'));
    fireEvent.click(screen.getByRole('button', { name: /预检/ }));
    await waitFor(() => expect(precheckHits).toBe(1));

    expect(await screen.findByText('site.title')).toBeInTheDocument();
    expect(screen.getByText('旧后台')).toBeInTheDocument();
    expect(screen.getByText('新后台')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /确认导入/ }));
    expect(await screen.findByText('导入任务已开始')).toBeInTheDocument();
  });
});
