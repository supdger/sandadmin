import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { KnowledgePage } from './KnowledgePage';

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
if (typeof Element !== 'undefined' && !Element.prototype.scrollIntoView) {
  Element.prototype.scrollIntoView = () => {};
}

function renderPage() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/ai/knowledge']}>
        <KnowledgePage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('KnowledgePage', () => {
  afterEach(() => {
    clearToken();
    server.resetHandlers();
  });

  it('展示知识库集合、作用域、引擎、状态与统计', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('AI 知识库')).toBeInTheDocument();
    expect(await screen.findByText('律序国家法规库')).toBeInTheDocument();
    expect(screen.getByText('律序案卷库')).toBeInTheDocument();
    expect(screen.getAllByText('lvxu:statute').length).toBeGreaterThan(0);
    expect(screen.getByText('lvxu:case')).toBeInTheDocument();
    expect(screen.getAllByText('database').length).toBeGreaterThan(0);
    expect(screen.getByText('vector_pg')).toBeInTheDocument();
    expect(screen.getByText('128')).toBeInTheDocument();
    expect(screen.getByText('2316')).toBeInTheDocument();
    expect(screen.getAllByText('启用').length).toBeGreaterThan(0);
    expect(screen.getByText('停用')).toBeInTheDocument();
  });

  it('按关键词筛选集合并显示清晰空态', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findByText('律序国家法规库');
    await user.type(screen.getByPlaceholderText('搜索名称、作用域或引擎'), '案卷');
    expect(screen.queryByText('律序国家法规库')).not.toBeInTheDocument();
    expect(screen.getByText('律序案卷库')).toBeInTheDocument();

    await user.clear(screen.getByPlaceholderText('搜索名称、作用域或引擎'));
    await user.type(screen.getByPlaceholderText('搜索名称、作用域或引擎'), '不存在');
    expect(await screen.findByText('没有找到匹配的集合')).toBeInTheDocument();
    expect(screen.getByText('请换一个作用域或关键词再试。')).toBeInTheDocument();
  });

  it('从集合进入检索调试并展示命中切片', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findByText('律序国家法规库');
    const debugButtons = screen.getAllByRole('button', { name: '检索调试' });
    await user.click(debugButtons[0]);
    await user.type(screen.getByPlaceholderText('例如：劳动合同解除'), '劳动合同解除');
    await user.click(screen.getByRole('button', { name: /开始检索/ }));

    expect(await screen.findByText('劳动合同法 第三十九条')).toBeInTheDocument();
    expect(screen.getByText('lvxu://statute/labor-contract-law/39')).toBeInTheDocument();
    expect(screen.getByText('0.9362')).toBeInTheDocument();
    expect(screen.getByText(/用人单位可以解除劳动合同/)).toBeInTheDocument();
  });

  it('元数据过滤 JSON 非法时先给中文提示', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findByText('律序国家法规库');
    await user.click(screen.getAllByRole('button', { name: '检索调试' })[0]);
    await user.type(screen.getByPlaceholderText('例如：劳动合同解除'), '劳动合同');
    fireEvent.change(
      screen.getByPlaceholderText('{"law_level":"national","effective":true}'),
      { target: { value: '{bad json' } },
    );
    await user.click(screen.getByRole('button', { name: /开始检索/ }));

    expect(
      await screen.findByText('元数据过滤不是有效的 JSON 对象，或含有不支持的键和值'),
    ).toBeInTheDocument();
  });
});
