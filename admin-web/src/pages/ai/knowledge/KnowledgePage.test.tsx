import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { HttpResponse, http } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { resetKnowledgeDocumentsMock } from '@/mocks/handlers/adminKnowledge';
import { server } from '@/mocks/server';
import { KnowledgePage } from './KnowledgePage';

function ok(data: unknown) {
  return HttpResponse.json({ code: 'OK', message: '操作成功', data, request_id: 'test-knowledge' });
}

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
    resetKnowledgeDocumentsMock();
  });

  it('展示知识库集合、作用域、引擎、状态与统计', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('AI 知识库')).toBeInTheDocument();
    expect((await screen.findAllByText('示例产品手册库')).length).toBeGreaterThan(0);
    expect(screen.getByText('示例会议纪要库')).toBeInTheDocument();
    expect(screen.getAllByText('demo:docs').length).toBeGreaterThan(0);
    expect(screen.getByText('demo:notes')).toBeInTheDocument();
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

    await screen.findAllByText('示例产品手册库');
    await user.type(screen.getByPlaceholderText('搜索名称、作用域或引擎'), '纪要');
    expect(screen.queryAllByText('示例产品手册库')).toHaveLength(1);
    expect(screen.getByText('示例会议纪要库')).toBeInTheDocument();

    await user.clear(screen.getByPlaceholderText('搜索名称、作用域或引擎'));
    await user.type(screen.getByPlaceholderText('搜索名称、作用域或引擎'), '不存在');
    expect(await screen.findByText('没有找到匹配的集合')).toBeInTheDocument();
    expect(screen.getByText('请换一个作用域或关键词再试。')).toBeInTheDocument();
  });

  it('从集合进入检索调试并展示命中切片', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findAllByText('示例产品手册库');
    const debugButtons = screen.getAllByRole('button', { name: '检索调试' });
    await user.click(debugButtons[0]);
    await user.type(screen.getByPlaceholderText('例如：入职流程说明'), '入职流程');
    await user.click(screen.getByRole('button', { name: /开始检索/ }));

    expect(await screen.findByText('入职流程指南 第三章')).toBeInTheDocument();
    expect(screen.getByText('demo://docs/onboarding-guide/3')).toBeInTheDocument();
    expect(screen.getByText('0.9362')).toBeInTheDocument();
    expect(screen.getByText(/新成员完成账号开通后/)).toBeInTheDocument();
  });

  it('元数据过滤 JSON 非法时先给中文提示', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findAllByText('示例产品手册库');
    await user.click(screen.getAllByRole('button', { name: '检索调试' })[0]);
    await user.type(screen.getByPlaceholderText('例如：入职流程说明'), '入职流程');
    fireEvent.change(
      screen.getByPlaceholderText('{"category":"guide","published":true}'),
      { target: { value: '{bad json' } },
    );
    await user.click(screen.getByRole('button', { name: /开始检索/ }));

    expect(
      await screen.findByText('元数据过滤不是有效的 JSON 对象，或含有不支持的键和值'),
    ).toBeInTheDocument();
  });

  it('没有启用模型供应商时展示一步引导', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get('/api/admin/v1/ai/providers/enabled', () => ok({ items: [] })),
    );
    renderPage();

    expect(await screen.findByText('先配置一个模型供应商')).toBeInTheDocument();
    expect(screen.getByText(/只需填：名称、供应商类型/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /去配置模型供应商/ })).toBeInTheDocument();
  });

  it('展示文档切片数和更新时间，粘贴文本入库后即时刷新', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    expect(await screen.findByText('入职流程指南')).toBeInTheDocument();
    expect(screen.getByText('8 个切片')).toBeInTheDocument();
    expect(screen.getByText(/2026-12-20/)).toBeInTheDocument();

    await user.type(screen.getByPlaceholderText('给这段内容起个容易认的名字'), '仓库使用须知');
    await user.type(screen.getByPlaceholderText('把要入库的纯文本或 Markdown 粘贴到这里'), '合并代码前先跑测试，失败要看完整错误。');
    await user.click(screen.getByRole('button', { name: '入库并切片' }));

    expect(await screen.findByText('仓库使用须知')).toBeInTheDocument();
    expect(screen.getAllByText('1 个切片').length).toBeGreaterThan(0);
  });

  it('上传 Markdown 文件后直接入库切片且不清掉粘贴草稿', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findByText('入职流程指南');
    await user.type(screen.getByPlaceholderText('给这段内容起个容易认的名字'), '还没写完的草稿');
    await user.type(screen.getByPlaceholderText('把要入库的纯文本或 Markdown 粘贴到这里'), '这里先写了一半。');
    const file = new File(['# 发布手册\n发布前要确认回滚方案。'], '发布手册.md', { type: 'text/markdown' });
    fireEvent.change(screen.getByTestId('knowledge-file-input'), { target: { files: [file] } });

    expect(await screen.findByText('发布手册')).toBeInTheDocument();
    expect(screen.getAllByText('1 个切片').length).toBeGreaterThan(0);
    expect(screen.getByPlaceholderText('给这段内容起个容易认的名字')).toHaveValue('还没写完的草稿');
    expect(screen.getByPlaceholderText('把要入库的纯文本或 Markdown 粘贴到这里')).toHaveValue('这里先写了一半。');
  });

  it('同名内容变化时先确认，确认后才替换旧切片', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    expect(await screen.findByText('入职流程指南')).toBeInTheDocument();
    expect(screen.getByText('v2')).toBeInTheDocument();
    await user.type(screen.getByPlaceholderText('给这段内容起个容易认的名字'), '入职流程指南');
    await user.type(screen.getByPlaceholderText('把要入库的纯文本或 Markdown 粘贴到这里'), '入职流程已经更新：第一天必须完成权限复核。');
    await user.click(screen.getByRole('button', { name: '入库并切片' }));

    expect(await screen.findByText('替换已有同名文档？')).toBeInTheDocument();
    expect(screen.getByText(/旧切片和聊天里的旧引用会失效/)).toBeInTheDocument();
    await user.click(screen.getByText('确认替换'));

    expect(await screen.findByText('v3')).toBeInTheDocument();
  });

  it('切换知识库后再确认替换，请求仍送回原知识库', async () => {
    setToken('mock-admin-token');
    const requestedCollections: string[] = [];
    server.use(
      http.post('/api/admin/v1/ai/knowledge/collections/:collection_id/documents', async ({ request, params }) => {
        requestedCollections.push(String(params.collection_id));
        const body = (await request.json()) as { replace?: unknown };
        if (body.replace === true) {
          return ok({ document_id: '1001', chunk_count: 1, changed: true });
        }
        return HttpResponse.json({
          code: 'VALIDATION_FAILED',
          message: '文档内容不符合入库要求，请检查标题、正文和来源地址',
          fields: { replace: ['已有同来源文档，确认后再替换旧切片'] },
          request_id: 'test-knowledge',
        }, { status: 422 });
      }),
    );
    const user = userEvent.setup();
    renderPage();

    await screen.findByText('入职流程指南');
    await user.type(screen.getByPlaceholderText('给这段内容起个容易认的名字'), '入职流程指南');
    await user.type(screen.getByPlaceholderText('把要入库的纯文本或 Markdown 粘贴到这里'), '入职流程已经更新。');
    await user.click(screen.getByRole('button', { name: '入库并切片' }));
    await screen.findByText('替换已有同名文档？');

    const selects = document.querySelectorAll('.semi-select');
    expect(selects.length).toBeGreaterThan(1);
    await user.click(selects[1] as HTMLElement);
    let option: Element | undefined;
    await waitFor(() => {
      option = Array.from(document.querySelectorAll('.semi-select-option'))
        .find((node) => node.textContent?.includes('示例会议纪要库'));
      expect(option).toBeDefined();
    });
    await user.click(option as HTMLElement);
    await screen.findByText('这个知识库还没有文档');

    await user.click(screen.getByText('确认替换'));
    await waitFor(() => expect(requestedCollections).toEqual(['101', '101']));
  });

  it('检索结果高亮命中关键词并保留四位相似度分值', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    await screen.findAllByText('示例产品手册库');
    await user.click(screen.getAllByRole('button', { name: '检索调试' })[0]);
    await user.type(screen.getByPlaceholderText('例如：入职流程说明'), '安全培训');
    await user.click(screen.getByRole('button', { name: /开始检索/ }));

    expect(await screen.findByText('0.9362')).toBeInTheDocument();
    const mark = document.querySelector('mark');
    expect(mark).toHaveTextContent('安全培训');
  });

});
