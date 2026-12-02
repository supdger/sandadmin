import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { TasksPage } from './TasksPage';

if (typeof globalThis.ResizeObserver === 'undefined') {
  globalThis.ResizeObserver = class {
    observe() {}
    unobserve() {}
    disconnect() {}
  } as unknown as typeof ResizeObserver;
}
if (typeof Range !== 'undefined' && !Range.prototype.getBoundingClientRect) {
  Range.prototype.getBoundingClientRect = () =>
    ({ width: 0, height: 0, top: 0, left: 0, right: 0, bottom: 0, x: 0, y: 0 }) as DOMRect;
}

function renderPage(entry = '/system/tasks') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[entry]}>
        <TasksPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('TasksPage（定时任务只读查看页）', () => {
  afterEach(() => {
    clearToken();
    server.resetHandlers();
  });

  it('列表展示白话名称、执行周期、上次结果和当前状态', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('定时任务')).toBeInTheDocument();
    expect(await screen.findByText('备份数据库')).toBeInTheDocument();
    expect(screen.getByText('每天 01:00')).toBeInTheDocument();
    expect(screen.getByText('预建下月数据分区')).toBeInTheDocument();
    expect(screen.getByText('已停用')).toBeInTheDocument();
    expect(screen.getAllByText('启用中').length).toBeGreaterThanOrEqual(3);
  });

  it('失败行标红「上次执行失败」', async () => {
    setToken('mock-admin-token');
    renderPage();

    const failedTag = await screen.findByText('上次执行失败');
    expect(failedTag).toBeInTheDocument();
    // Semi 的颜色类名是 semi-tag-<颜色>-<类型>（如 semi-tag-red-light），按前缀匹配。
    const tagRoot = failedTag.closest('.semi-tag');
    expect(tagRoot?.className).toContain('semi-tag-red');
    expect(screen.getAllByText('成功').length).toBeGreaterThanOrEqual(3);
  });

  it('打开执行记录抽屉能看到白话的卡点说明和失败原因', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const backupRow = (await screen.findByText('备份数据库')).closest('tr');
    expect(backupRow).not.toBeNull();
    const runsButton = Array.from(backupRow!.querySelectorAll('button')).find((button) =>
      button.textContent?.includes('执行记录'),
    );
    expect(runsButton).toBeDefined();
    await user.click(runsButton!);

    expect(await screen.findByText(/备份数据库 · 执行记录/)).toBeInTheDocument();
    const stages = await screen.findAllByText(/卡在第三步：把打包好的备份写入备份存储/);
    expect(stages.length).toBeGreaterThanOrEqual(2);
    // 失败原因与卡点是同一个对象（备份存储），并带白话下一步。
    expect(screen.getAllByText(/连接备份存储时中断/).length).toBeGreaterThanOrEqual(1);
    expect(screen.getAllByText(/请把这条记录发给负责运维的同事处理/).length).toBeGreaterThanOrEqual(1);
    expect(screen.queryByText(/写入数据库时连接中断/)).not.toBeInTheDocument();
    expect(screen.getByText('全部步骤顺利完成')).toBeInTheDocument();
  });

  it('界面不出现英文 webhook，时间与执行周期不矛盾', async () => {
    setToken('mock-admin-token');
    renderPage();

    await screen.findByText('备份数据库');
    expect(document.body.textContent).not.toContain('webhook');
    // 「备份数据库」周期是每天 01:00，上次执行时间必须也是 01:00。
    expect(screen.getByText('每天 01:00')).toBeInTheDocument();
    expect(screen.getByText('2026-11-30 01:00')).toBeInTheDocument();
    // 「清理过期文件」周期是每天 03:30，上次执行时间必须也是 03:30。
    expect(screen.getByText('每天 03:30')).toBeInTheDocument();
    expect(screen.getByText('2026-11-30 03:30')).toBeInTheDocument();
  });

  it('执行记录抽屉能用 Escape 关闭，关闭图标有可读名称「关闭」', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const backupRow = (await screen.findByText('备份数据库')).closest('tr');
    const runsButton = Array.from(backupRow!.querySelectorAll('button')).find((button) =>
      button.textContent?.includes('执行记录'),
    );
    await user.click(runsButton!);
    expect(await screen.findByText(/备份数据库 · 执行记录/)).toBeInTheDocument();

    // 关闭图标按钮的可读名称是中文「关闭」，不再是英文 close。
    expect(screen.getByRole('button', { name: '关闭' })).toBeInTheDocument();

    // user-event v14 的 keyboard 不再带 keyCode，而 Semi 按 keyCode === 27 判断，
    // 这里用 fireEvent 显式带 keyCode 模拟真实浏览器的 Escape。
    fireEvent.keyDown(document.body, { key: 'Escape', keyCode: 27 });
    await waitFor(() => {
      expect(screen.queryByText(/备份数据库 · 执行记录/)).not.toBeInTheDocument();
    });
  });

  it('页面没有任何启停开关、立即执行或死信重放入口', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findByText('备份数据库');
    expect(screen.queryByRole('switch')).not.toBeInTheDocument();

    const buttons = screen.getAllByRole('button').map((button) => button.textContent ?? '');
    for (const text of buttons) {
      expect(text).not.toMatch(/立即执行|重新执行|重放|轮换/);
    }

    const runsButtons = screen.getAllByRole('button', { name: /执行记录/ });
    await user.click(runsButtons[0]);
    await screen.findByText(/· 执行记录/);
    await waitFor(() => {
      const drawerButtons = screen.getAllByRole('button').map((button) => button.textContent ?? '');
      for (const text of drawerButtons) {
        expect(text).not.toMatch(/立即执行|重新执行|重放|轮换/);
      }
    });
  });
});
