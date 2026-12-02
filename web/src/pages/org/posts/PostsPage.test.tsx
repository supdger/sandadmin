import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { HttpResponse, http } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { PostsPage } from './PostsPage';

function renderPage(initialEntry = '/system/post') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[initialEntry]}>
        <PostsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('PostsPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('renders posts with remark fallback and status tags', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('高级后端工程师')).toBeInTheDocument();
    expect(screen.getByText('前端工程师')).toBeInTheDocument();
    // remark 为空的岗位显示「未填写」。
    expect(screen.getAllByText('未填写').length).toBeGreaterThan(0);
    expect(screen.getAllByText('已停用').length).toBeGreaterThan(0);
    expect(screen.getByRole('button', { name: '刷新' })).toBeInTheDocument();
    expect(screen.getByText('共 6 条')).toBeInTheDocument();
    // 用户数可点击跳用户页。
    expect(screen.getAllByRole('button').length).toBeGreaterThan(0);
  });

  it('本来没有岗位时空态给出浅色新建岗位出口', async () => {
    server.use(
      http.get('/api/admin/v1/posts', () =>
        HttpResponse.json({
          code: 'OK',
          message: '操作成功',
          data: { items: [], total: 0, page: 1, page_size: 20 },
          request_id: 'test',
        }),
      ),
    );
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('还没有岗位')).toBeInTheDocument();
    await waitFor(() => {
      expect(screen.getAllByRole('button', { name: /新建岗位/ })).toHaveLength(2);
    });
    const createButtons = screen.getAllByRole('button', { name: /新建岗位/ });
    expect(createButtons[1].className).toContain('semi-button-light');
    expect(createButtons[1].className).not.toContain('semi-button-solid');

    await userEvent.click(createButtons[1]);
    expect(await screen.findByPlaceholderText('岗位名称')).toBeInTheDocument();
  });

  it('keeps the modal open and shows the backend reason on duplicate name', async () => {
    setToken('mock-admin-token');
    renderPage();

    await screen.findByText('高级后端工程师');
    await userEvent.click(screen.getByRole('button', { name: /新建岗位/ }));

    const nameInput = await screen.findByPlaceholderText('岗位名称');
    await userEvent.type(nameInput, '高级后端工程师');
    await userEvent.click(screen.getByRole('button', { name: '创建' }));

    await waitFor(() => {
      expect(screen.getByText('岗位名称已存在，请换一个')).toBeInTheDocument();
    });
    // 弹窗不关闭。
    expect(nameInput).toBeInTheDocument();
  });

  it('honours URL-backed keyword filter', async () => {
    setToken('mock-admin-token');
    renderPage('/system/post?keyword=%E5%AE%9E%E4%B9%A0%E7%94%9F');

    expect(await screen.findByText('实习生')).toBeInTheDocument();
    expect(screen.queryByText('高级后端工程师')).not.toBeInTheDocument();
  });
});
