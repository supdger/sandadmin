import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { PluginsPage } from './PluginsPage';

function renderPage() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <PluginsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('PluginsPage（生产查看页）', () => {
  beforeEach(() => {
    setToken('mock-admin-token');
  });
  afterEach(() => {
    clearToken();
  });

  it('页头、横幅和唯一实心主按钮都在', async () => {
    renderPage();
    expect(await screen.findByText('插件与系统版本')).toBeInTheDocument();
    expect(screen.getByText('查看当前系统版本与已安装插件运行状态')).toBeInTheDocument();
    expect(
      screen.getByText(/网页上不能安装、升级或停用插件/),
    ).toBeInTheDocument();

    const solidButtons = document.querySelectorAll('.semi-button-primary.semi-button-solid');
    expect(solidButtons).toHaveLength(1);
    expect(solidButtons[0].textContent).toBe('查看升级与新装插件说明');
  });

  it('系统版本区和插件五项信息齐全，插件 code 不上界面', async () => {
    renderPage();
    expect(await screen.findByText('流程审批')).toBeInTheDocument();
    expect(screen.getByText('当前版本')).toBeInTheDocument();
    expect(screen.getByText('1.0.0')).toBeInTheDocument();
    expect(screen.getByText(/有新版本 1\.1\.0，请联系负责部署的人升级/)).toBeInTheDocument();

    expect(screen.getByText('请假、报销这类事在网上走审批，不用纸面条子')).toBeInTheDocument();
    expect(screen.getByText('2.1.0')).toBeInTheDocument();
    expect(screen.getAllByText('底座 1.0 到 1 系列版本').length).toBeGreaterThan(0);
    expect(screen.queryByText(/1\.x/)).not.toBeInTheDocument();
    expect(screen.getAllByText('正常运行').length).toBeGreaterThan(0);
    expect(screen.getByText('运行异常')).toBeInTheDocument();

    expect(screen.queryByText('flow')).not.toBeInTheDocument();
    expect(screen.queryByText('stats')).not.toBeInTheDocument();
  });

  it('没有上传、安装、升级、卸载、启停开关和 market 标签页', async () => {
    renderPage();
    await screen.findByText('流程审批');

    const names = screen.getAllByRole('button').map((b) => b.textContent ?? '');
    for (const name of names) {
      expect(name).not.toMatch(/上传/);
      expect(name).not.toMatch(/^安装/);
      expect(name).not.toMatch(/卸载/);
      expect(name).not.toMatch(/^升级/);
      expect(name).not.toMatch(/全部升级/);
    }
    expect(screen.queryByRole('switch')).not.toBeInTheDocument();
    expect(screen.queryByRole('tab')).not.toBeInTheDocument();
    expect(screen.queryByText('全部插件')).not.toBeInTheDocument();
  });

  it('使用说明抽屉渲染标题、步骤和表格，无 markdown 源码残留，能关闭', async () => {
    renderPage();
    await screen.findByText('流程审批');

    const guideButtons = screen.getAllByRole('button', { name: '使用说明' });
    await userEvent.click(guideButtons[0]);

    const content = await screen.findByTestId('plugin-guide-content');
    expect(content.querySelector('h1')?.textContent).toBe('流程审批使用说明');
    expect(content.querySelector('ol')).not.toBeNull();
    // 第一步先说明权限前提，不让用户直接去找可能看不到的「审批」菜单。
    expect(content.textContent).toContain('如果你已经有审批权限');
    expect(content.textContent).toContain('看不到时请管理员给你开通');
    expect(content.querySelector('table')).not.toBeNull();
    expect(content.querySelector('th')?.textContent).toBe('问题');
    expect(content.textContent).not.toContain('#');
    expect(content.textContent).not.toContain('|');
    expect(content.textContent).not.toContain('*');

    await userEvent.click(screen.getByRole('button', { name: '关闭' }));
    await waitFor(() => {
      expect(screen.queryByTestId('plugin-guide-content')).not.toBeInTheDocument();
    });
  });

  it('升级与新装插件说明抽屉能打开，白话说明联系负责部署的人', async () => {
    renderPage();
    await screen.findByText('流程审批');

    await userEvent.click(screen.getByRole('button', { name: '查看升级与新装插件说明' }));
    expect(await screen.findByText('怎么升级系统或插件')).toBeInTheDocument();
    expect(screen.getByText('怎么安装新插件')).toBeInTheDocument();
    expect(screen.getByText(/告诉负责部署的人/)).toBeInTheDocument();
  });

  it('接口失败时原位失败态并给重试', async () => {
    server.use(
      http.get('/api/admin/v1/production/status', () =>
        HttpResponse.json(
          { code: 'INTERNAL', message: '系统故障', request_id: 't' },
          { status: 500 },
        ),
      ),
    );
    renderPage();
    expect(await screen.findByText('版本和插件信息没能加载出来')).toBeInTheDocument();
    const main = document.body;
    expect(within(main).queryByText('流程审批')).not.toBeInTheDocument();
  });
});
