import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { clearToken, setToken } from '@/lib/authToken';
import { __securityMock } from '@/mocks/handlers/security';
import { MfaCodeModal } from './MfaCodeModal';

function renderModal(action: 'regenerate' | 'disable') {
  const onClose = vi.fn();
  const onDone = vi.fn();
  render(<MfaCodeModal visible action={action} onClose={onClose} onDone={onDone} />);
  return { onClose, onDone };
}

describe('MfaCodeModal', () => {
  afterEach(() => {
    clearToken();
  });

  it('regenerates recovery codes through the sudo-protected endpoint and shows them once', async () => {
    setToken('mock-admin-token');
    __securityMock.enable();
    renderModal('regenerate');

    await userEvent.click(screen.getByRole('button', { name: '继续' }));

    expect(await screen.findByText('保存恢复码')).toBeInTheDocument();
    expect(screen.getAllByText(/^[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/)).toHaveLength(10);
  });

  it('closes mfa through the sudo-protected endpoint without asking for a second code', async () => {
    setToken('mock-viewer-token');
    __securityMock.enable();
    const { onClose, onDone } = renderModal('disable');

    await userEvent.click(screen.getByRole('button', { name: '继续' }));

    await waitFor(() => {
      expect(onDone).toHaveBeenCalled();
      expect(onClose).toHaveBeenCalled();
    });
  });
});
