import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { http } from 'msw';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { restorePhoneConsultItem } from '@/mocks/handlers/data';
import { v1Base } from '@/mocks/handlers/_v1';
import { resetV1Mock } from '@/mocks/handlers/_v1data';
import { server } from '@/mocks/server';
import { DictPage } from './DictPage';

function renderPage() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <DictPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

/** 找到包含指定文本的表格行。 */
function rowOf(text: string): HTMLElement {
  const cell = screen.getByText(text);
  const row = cell.closest('tr');
  expect(row).not.toBeNull();
  return row as HTMLElement;
}

/**
 * Semi 弹窗内置确定/取消按钮的可访问名是 confirm/cancel，
 * 按按钮内的可见文字点击。
 */
async function clickDialogButton(text: string) {
  // 页面可能同时开着抽屉（也是 role=dialog），只认 Modal 的内容节点。
  const dialogs = await screen.findAllByRole('dialog');
  // Modal.confirm 的弹层挂在 React 根之外，上一条用例可能留下未卸载的旧弹层；
  // 最新打开的弹层在 DOM 里最后，取最后一个。
  const modals = dialogs.filter((el) => el.className.includes('semi-modal-content'));
  const modal = modals[modals.length - 1];
  expect(modal, 'modal dialog').toBeTruthy();
  const button = within(modal as HTMLElement)
    .getAllByRole('button')
    .find((el) => el.textContent?.includes(text));
  expect(button, `dialog button "${text}"`).toBeTruthy();
  await userEvent.click(button as HTMLElement);
}


async function openTypeMore(groupName: string): Promise<HTMLElement> {
  await userEvent.click(await screen.findByText(groupName));
  await screen.findByRole('button', { name: '编辑选项组' });
  const moreButtons = screen.getAllByRole('button', { name: '更多' });
  await userEvent.click(moreButtons[0]);
  return screen.findByText('删除选项组');
}

async function expectLockedDeleteReason(groupName: string, reason: string) {
  const deleteEntry = await openTypeMore(groupName);
  expect(deleteEntry.closest('[aria-disabled="true"]')).not.toBeNull();
  await userEvent.hover(deleteEntry);

  expect(await screen.findByText(reason)).toBeInTheDocument();
  expect(screen.queryByText(`删除「${groupName}」？`)).not.toBeInTheDocument();
}

describe('DictPage', () => {
  beforeEach(() => {
    resetV1Mock();
    restorePhoneConsultItem();
  });

  afterEach(() => {
    clearToken();
    resetV1Mock();
    restorePhoneConsultItem();
  });

  it('loads option groups and shows items after selecting a group', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('数据字典')).toBeInTheDocument();
    const group = await screen.findByText('客户来源');
    await userEvent.click(group);

    expect(await screen.findByText('电话咨询')).toBeInTheDocument();
    expect(screen.getByText('朋友介绍')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /新建选项组/ })).toBeInTheDocument();
    const primaryButtons = screen
      .getAllByRole('button')
      .filter((el) => el.textContent === '新建选项' && el.className.includes('solid'));
    expect(primaryButtons).toHaveLength(1);
    // 系统组带「系统自带」标记。
    expect(screen.getAllByText('系统自带').length).toBeGreaterThan(0);
  });

  it('DICT-T1 右侧未选择空态内有新建按钮，点击只打开新建弹窗', async () => {
    let postCount = 0;
    server.use(
      http.post(`${v1Base}/dicts`, () => {
        postCount += 1;
        return undefined;
      }),
    );
    setToken('mock-admin-token');
    renderPage();

    const emptyTitle = await screen.findByText('在左边选一个选项组');
    const empty = emptyTitle.closest('.semi-empty');
    expect(empty).not.toBeNull();
    const addButton = within(empty as HTMLElement).getByRole('button', { name: '新建选项组' });
    await userEvent.click(addButton);

    expect(await screen.findByPlaceholderText('例如：客户来源')).toBeInTheDocument();
    expect(postCount).toBe(0);
    expect(screen.queryByText('这个组还没有选项')).not.toBeInTheDocument();
  });

  it('DICT-T2 无新建权限时右侧未选择空态不显示新建按钮', async () => {
    setToken('mock-viewer-token');
    renderPage();

    const emptyTitle = await screen.findByText('在左边选一个选项组');
    const empty = emptyTitle.closest('.semi-empty');
    expect(empty).not.toBeNull();
    expect(within(empty as HTMLElement).queryByRole('button', { name: '新建选项组' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '新建选项组' })).not.toBeInTheDocument();
  });

  it('DICT-T3 用户状态系统组的删除禁用原因说明系统占用', async () => {
    setToken('mock-admin-token');
    renderPage();

    await expectLockedDeleteReason('用户状态', '系统自带字典正被系统功能使用，不能删除');
  });

  it('DICT-T4 客户来源系统组也显示同一条系统占用原因', async () => {
    setToken('mock-admin-token');
    renderPage();

    await expectLockedDeleteReason('客户来源', '系统自带字典正被系统功能使用，不能删除');
  });

  it('DICT-T5 插件组删除禁用时不误用系统专属原因', async () => {
    setToken('mock-admin-token');
    renderPage();

    await expectLockedDeleteReason('审批状态', '系统或插件在用，不能删除');
    expect(screen.queryByText('系统自带字典正被系统功能使用，不能删除')).not.toBeInTheDocument();
  });

  it('DICT-T6 自建组删除入口保持可用且未确认前不出现删除确认框', async () => {
    setToken('mock-admin-token');
    renderPage();

    const deleteEntry = await openTypeMore('请假类型');
    expect(deleteEntry.closest('[aria-disabled="true"]')).toBeNull();
    expect(screen.queryByText('删除「请假类型」？')).not.toBeInTheDocument();
    expect(screen.getAllByText('请假类型').length).toBeGreaterThan(0);
  });

  it('creates a new option group', async () => {
    setToken('mock-admin-token');
    renderPage();

    await screen.findByText('客户来源');
    // 页头和左栏都保留入口时，页头的主按钮排在 DOM 前面。
    await userEvent.click(screen.getAllByRole('button', { name: /新建选项组/ })[0]);

    // 弹窗打开后出现组名输入框。
    await screen.findByPlaceholderText('例如：客户来源');
    await userEvent.type(
      screen.getByPlaceholderText('例如：客户来源'),
      '回访渠道',
    );
    await clickDialogButton('保存');

    expect(await screen.findByText('已添加「回访渠道」')).toBeInTheDocument();
    // 新建后自动选中该组，右侧先出现空态（说明详情已加载、右侧标题已渲染）。
    expect(await screen.findByText('这个组还没有选项')).toBeInTheDocument();
    // 左栏与右侧标题都会出现组名。
    expect((await screen.findAllByText('回访渠道')).length).toBeGreaterThanOrEqual(2);
  });

  it('warns before deleting an option that may be in use', async () => {
    setToken('mock-admin-token');
    renderPage();

    await userEvent.click(await screen.findByText('客户来源'));
    await screen.findByText('电话咨询');

    // 「电话咨询」used=true：删除入口走「可能已经有数据在用」自定义弹窗。
    await userEvent.click(within(rowOf('电话咨询')).getByRole('button', { name: '更多' }));
    await userEvent.click(await screen.findByText('删除'));

    expect(await screen.findByText('“电话咨询”可能已经有数据在用')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '改为停用' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '仍然删除' })).toBeInTheDocument();

    // 主按钮「改为停用」直接把选项停用。
    await userEvent.click(screen.getByRole('button', { name: '改为停用' }));
    await waitFor(() =>
      expect(screen.queryByText('“电话咨询”可能已经有数据在用')).not.toBeInTheDocument(),
    );
    // 停用后状态列变为「已停用」。
    await waitFor(() =>
      expect(within(rowOf('电话咨询')).getByText('已停用')).toBeInTheDocument(),
    );
  });

  it('keeps a disabled option disabled when only the name changes', async () => {
    setToken('mock-admin-token');
    renderPage();

    await userEvent.click(await screen.findByText('客户来源'));
    await screen.findByText('电话咨询');
    await userEvent.click(within(rowOf('电话咨询')).getByRole('button', { name: '更多' }));
    await userEvent.click(await screen.findByText('删除'));
    await userEvent.click(await screen.findByRole('button', { name: '改为停用' }));
    await waitFor(() =>
      expect(within(rowOf('电话咨询')).getByText('已停用')).toBeInTheDocument(),
    );

    await userEvent.click(within(rowOf('电话咨询')).getByRole('button', { name: '编辑' }));
    const name = await screen.findByPlaceholderText('例如：展会');
    expect(screen.getByRole('switch', { name: '启用' })).not.toBeChecked();
    await userEvent.clear(name);
    await userEvent.type(name, '来电咨询');
    await clickDialogButton('保存');

    expect(await screen.findByText('已保存「来电咨询」')).toBeInTheDocument();
    await waitFor(() =>
      expect(within(rowOf('来电咨询')).getByText('已停用')).toBeInTheDocument(),
    );
  });

  it('deletes an unused option after plain confirmation', async () => {
    setToken('mock-admin-token');
    renderPage();

    await userEvent.click(await screen.findByText('客户来源'));
    await screen.findByText('网上搜索');

    // 「网上搜索」used=false：普通确认弹窗。
    await userEvent.click(within(rowOf('网上搜索')).getByRole('button', { name: '更多' }));
    await userEvent.click(await screen.findByText('删除'));

    expect(await screen.findByText('删除「网上搜索」？')).toBeInTheDocument();
    await clickDialogButton('删除');

    await waitFor(() =>
      expect(screen.queryByText('网上搜索')).not.toBeInTheDocument(),
    );
  });

  it('选项可按名称搜索并显示分页底栏', async () => {
    setToken('mock-admin-token');
    renderPage();

    await userEvent.click(await screen.findByText('客户来源'));
    expect(await screen.findByText('电话咨询')).toBeInTheDocument();
    expect(await screen.findByText('共 6 条')).toBeInTheDocument();

    await userEvent.type(screen.getByPlaceholderText('搜索选项名称'), '网上');
    await waitFor(() => {
      expect(screen.getByText('网上搜索')).toBeInTheDocument();
      expect(screen.queryByText('电话咨询')).not.toBeInTheDocument();
    });
    expect(screen.getByText('共 1 条')).toBeInTheDocument();

    await userEvent.click(screen.getAllByRole('button', { name: '清空搜索' })[0]);
    expect(await screen.findByText('电话咨询')).toBeInTheDocument();
  });

  it('hides write controls and drag handles for read-only accounts', async () => {
    setToken('mock-viewer-token');
    renderPage();

    await userEvent.click(await screen.findByText('客户来源'));
    await screen.findByText('电话咨询');

    expect(screen.queryByRole('button', { name: /新建选项组/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '新建选项' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '编辑选项组' })).not.toBeInTheDocument();
    expect(screen.queryAllByLabelText('拖动调整顺序')).toHaveLength(0);
    // 行内不出现「编辑」按钮与「更多」下拉。
    expect(within(rowOf('电话咨询')).queryByText('编辑')).not.toBeInTheDocument();
    expect(within(rowOf('电话咨询')).queryByRole('button', { name: '更多' })).not.toBeInTheDocument();
  });
});
