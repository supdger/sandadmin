import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { MfaEnrollmentModal } from './MfaEnrollmentModal';

vi.mock('qrcode', () => ({
  toCanvas: vi.fn().mockResolvedValue(undefined),
}));

function renderModal(onEnabled = vi.fn()) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={queryClient}>
      <MfaEnrollmentModal visible onClose={() => undefined} onEnabled={onEnabled} />
    </QueryClientProvider>,
  );
  return onEnabled;
}

describe('MfaEnrollmentModal', () => {
  afterEach(() => {
    clearToken();
  });

  it('shows the manual secret and reveals recovery codes once after confirmation', async () => {
    setToken('mock-admin-token');
    const onEnabled = renderModal();

    expect(await screen.findByText('手动输入密钥')).toBeInTheDocument();
    expect(screen.getByText('JBSW Y3DP EHPK 3PXP')).toBeInTheDocument();

    await userEvent.type(screen.getByPlaceholderText('输入验证器里的 6 位验证码'), '123456');
    await userEvent.click(screen.getByRole('button', { name: '确认绑定' }));

    expect(await screen.findByText('保存恢复码')).toBeInTheDocument();
    expect(screen.getAllByText(/^[B0-9A-Z-]{10,}$/).length).toBeGreaterThan(0);
    expect(onEnabled).toHaveBeenCalled();
  });

  it('shows the server error for a wrong confirmation code', async () => {
    setToken('mock-admin-token');
    renderModal();

    await screen.findByText('手动输入密钥');
    await userEvent.type(screen.getByPlaceholderText('输入验证器里的 6 位验证码'), '000000');
    await userEvent.click(screen.getByRole('button', { name: '确认绑定' }));

    expect(await screen.findByText('验证码不正确或已经过期')).toBeInTheDocument();
  });
});
