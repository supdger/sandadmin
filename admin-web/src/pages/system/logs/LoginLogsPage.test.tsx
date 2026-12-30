import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { LoginLogsPage } from './LoginLogsPage';

if (typeof globalThis.ResizeObserver === 'undefined') {
  globalThis.ResizeObserver = class {
    observe() {}
    unobserve() {}
    disconnect() {}
  } as unknown as typeof ResizeObserver;
}

function renderPage(initialEntry = '/system/logs/login') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[initialEntry]}>
        <LoginLogsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('LoginLogsPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('展示脱敏后的登录日志与只读提示', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('登录日志')).toBeInTheDocument();
    expect(await screen.findByText('138****0003')).toBeInTheDocument();
    expect(screen.getByText('v***@example.com')).toBeInTheDocument();
    expect(screen.queryByText('13800000003')).not.toBeInTheDocument();
    expect(screen.getByText(/203\.0\.\*\.\*/)).toBeInTheDocument();
    expect(screen.getByText('日志只能查看，不能修改、删除或导出')).toBeInTheDocument();
  });

  it('按结果筛选失败日志', async () => {
    setToken('mock-admin-token');
    renderPage('/system/logs/login?result=failed');

    expect(await screen.findByText('138****0003')).toBeInTheDocument();
    expect(screen.queryByText('admin')).not.toBeInTheDocument();
  });

  it('按时间范围只展示范围内日志', async () => {
    setToken('mock-admin-token');
    renderPage('/system/logs/login?start_time=2026-06-01&end_time=2026-06-01');

    expect(await screen.findByText('v***@example.com')).toBeInTheDocument();
    expect(screen.queryByText('138****0003')).not.toBeInTheDocument();
  });

  it('接口失败时展示可重试错误态', async () => {
    setToken('mock-admin-token');
    renderPage('/system/logs/login?keyword=__error__');

    expect(await screen.findByText(/系统出了点问题/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /重试/ })).toBeInTheDocument();
  });
});
