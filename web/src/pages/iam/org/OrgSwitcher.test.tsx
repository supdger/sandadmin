import type { ReactNode } from 'react';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { env } from '@/config/env';
import { server } from '@/mocks/server';
import { resetCurrentOrgId } from '@/lib/orgContext';
import { OrgSwitcher } from './OrgSwitcher';

const base = `${env.apiBaseUrl}/admin/v1`;

function mePayload() {
  return {
    id: 'u-1',
    username: 'admin',
    nickname: '管理员',
    avatar: null,
    avatar_file_id: null,
    phone: '',
    email: null,
    status: 'enabled',
    is_admin: true,
    is_super: false,
    must_change_password: false,
    permissions: ['*'],
    dept_id: 'dept-root',
    dept_name: '总部',
    post_id: null,
    post_name: null,
    role_ids: [],
    role_names: [],
    last_login_time: null,
    create_time: '2026-01-01T00:00:00Z',
    current_org_id: '1',
    organizations: [
      { org_id: '1', org_name: '北区分公司', is_default: true },
      { org_id: '2', org_name: '南区分公司' },
    ],
  };
}

describe('OrgSwitcher', () => {
  afterEach(() => {
    window.sessionStorage.clear();
    resetCurrentOrgId();
  });

  it('切换组织后清空查询缓存，并用新组织头重新拉取', async () => {
    const orgHeaders: Array<string | null> = [];
    server.use(
      http.get(`${base}/me`, ({ request }) => {
        orgHeaders.push(request.headers.get('x-org-id'));
        return HttpResponse.json({ code: 'OK', message: '操作成功', data: mePayload(), request_id: 'me-1' });
      }),
    );
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const resetSpy = vi.spyOn(queryClient, 'resetQueries');
    function wrap({ children }: { children: ReactNode }) {
      return <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>;
    }

    const { container } = render(<OrgSwitcher />, { wrapper: wrap });
    await screen.findByText('北区分公司');
    await waitFor(() => expect(container.querySelector('.semi-select .semi-spin')).toBeNull());
    await userEvent.click(container.querySelector('.semi-select') as HTMLElement);
    await userEvent.click(await screen.findByText('南区分公司'));

    await waitFor(() => expect(resetSpy).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(orgHeaders).toContain('2'));
    expect(window.sessionStorage.getItem('sandadmin.current_org_id')).toBe('2');
  });
});
