import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { IamRolePermissionPage } from './IamRolePermissionPage';

function renderPage() {
  setToken('mock-admin-token');
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/iam/roles/role-ops/permissions']}>
        <Routes>
          <Route path="/iam/roles/:roleId/permissions" element={<IamRolePermissionPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('IamRolePermissionPage', () => {
  afterEach(() => clearToken());

  it('展示五类数据范围；选自定义部门但未选部门时禁止保存', async () => {
    renderPage();
    const user = userEvent.setup();

    expect(await screen.findByText('全公司')).toBeInTheDocument();
    expect(screen.getByText('本部门及下级部门')).toBeInTheDocument();
    expect(screen.getByText('本部门')).toBeInTheDocument();
    expect(screen.getByText('只看自己的')).toBeInTheDocument();
    await user.click(screen.getByText('指定部门'));

    expect(await screen.findByText('请至少选一个部门')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '保存' })).toBeDisabled();
  });
});
