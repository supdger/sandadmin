import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { env } from '@/config/env';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { AuditLogsPage } from './AuditLogsPage';

const base = `${env.apiBaseUrl}/admin/v1`;

function renderPage(entry = '/system/audit-log') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[entry]}>
        <AuditLogsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('AuditLogsPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('默认能看到一条模拟改动且没有删除或查看明文入口', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('操作审计')).toBeInTheDocument();
    expect(await screen.findByText('停用了账号「张三」')).toBeInTheDocument();
    expect((await screen.findAllByText('用户管理')).length).toBeGreaterThan(0);
    expect(screen.queryByRole('button', { name: '删除' })).not.toBeInTheDocument();
    expect(screen.queryByText('查看明文')).not.toBeInTheDocument();
  });

  it('按操作人和操作类型筛得出对应记录', async () => {
    setToken('mock-admin-token');
    renderPage('/system/audit-log?actor=%E7%AE%A1%E7%90%86%E5%91%98&module=dict');

    expect(await screen.findByText('修改了选项组「客户来源」')).toBeInTheDocument();
    expect(screen.queryByText('停用了账号「张三」')).not.toBeInTheDocument();
  });

  it('改动详情用白话展示修改前和修改后', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const buttons = await screen.findAllByRole('button', { name: /查看改动详情/ });
    await user.click(buttons[0]);

    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText('改动详情')).toBeInTheDocument();
    expect(within(dialog).getByText('做了什么')).toBeInTheDocument();
    expect(within(dialog).getByText('停用了账号「张三」')).toBeInTheDocument();
    expect(screen.getByText('修改项名称')).toBeInTheDocument();
    expect(screen.getByText('修改前内容')).toBeInTheDocument();
    expect(screen.getByText('修改后内容')).toBeInTheDocument();
    expect(screen.getByText('使用状态')).toBeInTheDocument();
    expect(screen.getByText('启用')).toBeInTheDocument();
    expect(screen.getByText('停用')).toBeInTheDocument();
    expect(screen.queryByText('status')).not.toBeInTheDocument();
  });

  it('手机号、邮箱和凭证在详情里保持打码', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage('/system/audit-log?actor=%E6%9D%8E%E5%9B%9B');

    const button = await screen.findByRole('button', { name: /查看改动详情/ });
    await user.click(button);

    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText('做了什么')).toBeInTheDocument();
    expect(within(dialog).getByText('修改了账号「李四」的联系方式')).toBeInTheDocument();
    expect(await screen.findByText('138****0002')).toBeInTheDocument();
    expect(screen.getByText('li***@example.com')).toBeInTheDocument();
    expect(screen.queryByText('13800000002')).not.toBeInTheDocument();
    expect(screen.queryByText('li@example.com')).not.toBeInTheDocument();
  });

  it('系统备份详情说明做了什么，无字段改动空态只保留一句白话', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage('/system/audit-log?actor=%E7%B3%BB%E7%BB%9F');

    const button = await screen.findByRole('button', { name: /查看改动详情/ });
    await user.click(button);

    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText('做了什么')).toBeInTheDocument();
    expect(within(dialog).getByText('完成了每晚数据备份')).toBeInTheDocument();
    expect(within(dialog).getByText('这条记录没有字段改动')).toBeInTheDocument();
    expect(within(dialog).queryByText('这里还没有内容')).not.toBeInTheDocument();
  });

  it('抽屉打开后焦点进入抽屉，Tab 留在抽屉内，Escape 后焦点回到行按钮', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const buttons = await screen.findAllByRole('button', { name: /查看改动详情/ });
    const opener = buttons[0];
    await user.click(opener);
    const dialog = await screen.findByRole('dialog');

    await waitFor(() => expect(document.activeElement).toBe(dialog));
    for (let count = 0; count < 4; count += 1) {
      await user.keyboard('{Tab}');
      expect(dialog.contains(document.activeElement)).toBe(true);
      expect(document.activeElement).not.toBe(opener);
    }

    fireEvent.keyDown(window, { key: 'Escape', keyCode: 27 });
    await waitFor(() => expect(document.activeElement).toBe(opener));
  });

  it('远过去时间筛不到记录时空态给出下一步', async () => {
    setToken('mock-admin-token');
    renderPage('/system/audit-log?create_time_from=2000-01-01&create_time_to=2000-01-02');

    expect(await screen.findByText('没有查到改动记录')).toBeInTheDocument();
    expect(screen.getByText('换一个时间、操作人或类型再查')).toBeInTheDocument();
  });

  it('分页到第二页并显示对应审计记录', async () => {
    setToken('mock-admin-token');
    const logOf = (index: number) => ({
      id: `audit-page-${index}`,
      actor_name: `操作员${index}`,
      module: 'schedule',
      action_text: `分页审计${index}`,
      target_label: `对象${index}`,
      succeeded: true,
      changes: [],
      ip: null,
      location: '内网地址',
      device_label: '后台服务',
      create_time: '2026-12-01T10:00:00',
    });
    server.use(
      http.get(`${base}/audit-logs`, ({ request }) => {
        const url = new URL(request.url);
        const page = Number(url.searchParams.get('page') ?? '1');
        const all = Array.from({ length: 11 }, (_, index) => logOf(index + 1));
        return HttpResponse.json({
          code: 'OK',
          message: '操作成功',
          data: {
            items: all.slice((page - 1) * 10, page * 10),
            total: all.length,
            page,
            page_size: 10,
          },
          request_id: 'audit-page-test',
        });
      }),
    );
    const user = userEvent.setup();
    renderPage();

    expect(await screen.findByText('分页审计1')).toBeInTheDocument();
    await user.click(screen.getByLabelText('Page 2'));
    expect(await screen.findByText('分页审计11')).toBeInTheDocument();
  });

  it('接口失败时显示错误态和重试', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/audit-logs`, () =>
        HttpResponse.json(
          { code: 'INTERNAL_ERROR', message: '查询失败', request_id: 'audit-error' },
          { status: 500 },
        ),
      ),
    );
    renderPage();

    expect(await screen.findByText('系统出了点问题，请稍后再试')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '重试' })).toBeInTheDocument();
  });

  it('没有权限时显示 403 态', async () => {
    setToken('mock-viewer-token');
    renderPage();

    expect(await screen.findByText('没有权限')).toBeInTheDocument();
    expect(screen.getByText(/联系管理员开通/)).toBeInTheDocument();
  });
});
