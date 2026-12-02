import '@douyinfe/semi-ui/react19-adapter';

import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { eventBus } from '@/lib/eventBus';
import { adminProblemReport, queryCodeOf } from '@/lib/adminError';
import { AdminApiError } from '@/lib/adminClient';
import { SystemErrorHost } from './SystemErrorHost';

describe('SystemErrorHost', () => {
  it('系统故障事件后弹出统一弹窗，只展示查询编号和大白话', async () => {
    render(<SystemErrorHost />);

    eventBus.emit('system:error', { requestId: 'req-modal-test' });

    expect(await screen.findByText('系统出了点问题')).toBeInTheDocument();
    expect(screen.getByText('系统出了点问题，请稍后再试。')).toBeInTheDocument();
    expect(screen.getByText('查询编号')).toBeInTheDocument();
    expect(screen.getByText(queryCodeOf('req-modal-test'))).toBeInTheDocument();
    expect(screen.getByText(`查询编号：${queryCodeOf('req-modal-test')}。把查询编号告诉客服即可。`)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '复制查询编号' })).toBeInTheDocument();
    expect(screen.queryByText(/HTTP|请求编号|堆栈|INTERNAL_ERROR|\/api\//)).not.toBeInTheDocument();
  });

  it('复制内容精确只有查询编号和客服提示', async () => {
    const user = userEvent.setup();
    render(<SystemErrorHost />);
    eventBus.emit('system:error', { requestId: 'req-copy-modal' });

    await user.click(await screen.findByRole('button', { name: '复制查询编号' }));

    await waitFor(async () => {
      const text = await navigator.clipboard.readText();
      expect(text).toMatch(/^查询编号：[2-9A-HJ-KM-NP-Z]{6}。把查询编号告诉客服即可。$/);
      expect(text).not.toContain('req-copy-modal');
      expect(text).not.toContain('HTTP');
    });
  });

  it('同一编号短时间重复故障只保留一个弹窗', async () => {
    render(<SystemErrorHost />);
    eventBus.emit('system:error', { requestId: 'same-fault' });
    eventBus.emit('system:error', { requestId: 'same-fault' });

    expect((await screen.findAllByText('查询编号')).length).toBe(1);
  });

  it('adminProblemReport 不泄露路径、状态码、英文错误码或原始请求号', () => {
    const error = new AdminApiError({
      code: 'INTERNAL_ERROR',
      message: '系统出了点问题，请稍后再试。',
      httpStatus: 500,
      requestId: 'req-secret-shape',
      method: 'POST',
      url: '/api/admin/v1/users',
    });
    const text = adminProblemReport(error);
    expect(text).toMatch(/^查询编号：[2-9A-HJ-KM-NP-Z]{6}。把查询编号告诉客服即可。$/);
    expect(text).not.toContain('req-secret-shape');
    expect(text).not.toContain('500');
    expect(text).not.toContain('INTERNAL_ERROR');
    expect(text).not.toContain('/api/');
  });
});
