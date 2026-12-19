import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { HttpResponse, http } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { ME_QUERY_KEY } from '@/hooks/useMe';
import { server } from '@/mocks/server';
import { KnowledgePage } from '../KnowledgePage';

function ok(data: unknown) {
  return HttpResponse.json({ code: 'OK', message: '操作成功', data, request_id: 'test-lvxu-knowledge' });
}

function documentItem(overrides: Record<string, unknown> = {}) {
  return {
    id: 'doc-1',
    scope: 'lvxu:statute',
    source_key: 'civil-188',
    title: '民法典 第一百八十八条',
    source_uri: '/lvxu/statute/civil-188',
    chunk_state: 'succeeded',
    chunk_count: 3,
    error_message: null,
    create_time: '2026-12-01T09:00:00+08:00',
    update_time: '2026-12-19T09:00:00+08:00',
    ...overrides,
  };
}

function useDocumentHandlers(items: unknown[] = [documentItem()]) {
  const requests: URL[] = [];
  server.use(
    http.get('/api/admin/v1/lvxu/knowledge/documents', ({ request }) => {
      requests.push(new URL(request.url));
      return ok({ items, total: items.length, page: 1, page_size: 10 });
    }),
  );
  return requests;
}

function seedAdminMe(queryClient: QueryClient) {
  queryClient.setQueryData(ME_QUERY_KEY, {
    id: '1',
    username: 'admin',
    nickname: '管理员',
    avatar: null,
    avatar_file_id: null,
    phone: '',
    email: null,
    status: 'enabled',
    is_admin: true,
    is_super: true,
    must_change_password: false,
    permissions: ['*'],
    dept_id: '1',
    dept_name: null,
    post_id: null,
    post_name: null,
    role_ids: [],
    role_names: [],
    last_login_time: null,
    create_time: '2026-12-01T00:00:00+08:00',
  });
}

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  seedAdminMe(queryClient);
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/lvxu/knowledge']}>
        <KnowledgePage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('lvxu KnowledgePage', () => {
  afterEach(() => {
    clearToken();
    server.resetHandlers();
  });

  it('展示法规文档、切片数量和完成状态', async () => {
    setToken('mock-admin-token');
    useDocumentHandlers();
    renderPage();

    expect(await screen.findByText('法规与案卷库')).toBeInTheDocument();
    expect(await screen.findByText('民法典 第一百八十八条')).toBeInTheDocument();
    expect(screen.getByText('civil-188')).toBeInTheDocument();
    expect(screen.getByText('已完成')).toBeInTheDocument();
    expect(screen.getByText('3 片')).toBeInTheDocument();
    expect(screen.getByText('/lvxu/statute/civil-188')).toBeInTheDocument();
  });

  it('切换案卷材料后按 lvxu:case 查询文档', async () => {
    setToken('mock-admin-token');
    const requests = useDocumentHandlers();
    const user = userEvent.setup();
    renderPage();

    await screen.findByText('民法典 第一百八十八条');
    await user.click(screen.getByRole('radio', { name: '案卷材料' }));

    await waitFor(() => {
      expect(requests.some((url) => url.searchParams.get('scope') === 'lvxu:case')).toBe(true);
    });
  });

  it('粘贴文本录入时调用真实文档创建接口', async () => {
    setToken('mock-admin-token');
    useDocumentHandlers([]);
    let createBody: unknown;
    server.use(
      http.post('/api/admin/v1/lvxu/knowledge/documents', async ({ request }) => {
        createBody = await request.json();
        return ok(documentItem({ id: 'doc-new' }));
      }),
    );
    const user = userEvent.setup();
    renderPage();

    await user.click(await screen.findByRole('button', { name: /录入文本/ }, { timeout: 5000 }));
    await user.type(screen.getByPlaceholderText('例如：民法典 第一百八十八条'), '民法典 第五百零九条');
    await user.type(screen.getByPlaceholderText('可填法规链接或案卷内部路径'), '/lvxu/statute/civil-509');
    await user.type(screen.getByPlaceholderText('把法规条文或案卷材料粘贴到这里'), '当事人应当按照约定全面履行自己的义务。');
    await user.click(screen.getByRole('button', { name: '保存并切片' }));

    await waitFor(() => {
      expect(createBody).toMatchObject({
        scope: 'lvxu:statute',
        title: '民法典 第五百零九条',
        source_uri: '/lvxu/statute/civil-509',
        content: '当事人应当按照约定全面履行自己的义务。',
      });
    });
    expect((createBody as { source_key: string }).source_key).toMatch(/^manual-/);
  });

  it('上传文本文件后自动填入标题和正文', async () => {
    setToken('mock-admin-token');
    useDocumentHandlers([]);
    const user = userEvent.setup();
    renderPage();

    await user.click(await screen.findByRole('button', { name: /录入文本/ }, { timeout: 5000 }));
    const input = screen.getByLabelText('上传文本文件') as HTMLInputElement;
    const file = new File(['第二百二十四条 发生法律效力的民事判决、裁定，由第一审人民法院执行。'], '执行依据摘录.txt', {
      type: 'text/plain',
    });
    fireEvent.change(input, { target: { files: [file] } });

    await waitFor(() => {
      expect(screen.getByDisplayValue('执行依据摘录')).toBeInTheDocument();
    });
    expect(screen.getByDisplayValue(/发生法律效力的民事判决/)).toBeInTheDocument();
  });

  it('非 UTF-8 文件不填入损坏文字并提示重存', async () => {
    setToken('mock-admin-token');
    useDocumentHandlers([]);
    const user = userEvent.setup();
    renderPage();

    await user.click(await screen.findByRole('button', { name: /录入文本/ }, { timeout: 5000 }));
    const input = screen.getByLabelText('上传文本文件') as HTMLInputElement;
    const gbkBytes = new Uint8Array([203, 223, 203, 207, 202, 177, 208, 167]);
    fireEvent.change(input, { target: { files: [new File([gbkBytes], '诉讼时效.txt', { type: 'text/plain' })] } });

    expect(await screen.findByText('这个文件读不出来，请换 UTF-8 文本文件')).toBeInTheDocument();
    expect(screen.queryByDisplayValue(/诉讼/)).not.toBeInTheDocument();
  });

  it('侧边检索固定当前分类并把命中片段高亮带来源', async () => {
    setToken('mock-admin-token');
    useDocumentHandlers();
    let searchBody: unknown;
    server.use(
      http.post('/api/admin/v1/ai/knowledge/search', async ({ request }) => {
        searchBody = await request.json();
        return ok({
          hits: [
            {
              index: 1,
              title: '民法典 第一百八十八条',
              source_uri: '/lvxu/statute/civil-188',
              snippet: '向人民法院请求保护民事权利的诉讼时效期间为三年。',
              score: 0.9362,
              collection_id: 'col-statute',
              document_id: 'doc-1',
              chunk_id: 'chunk-1',
              engine: 'database',
            },
          ],
        });
      }),
    );
    const user = userEvent.setup();
    renderPage();

    await screen.findByText('民法典 第一百八十八条');
    await user.type(screen.getByPlaceholderText('输入要检索的关键词'), '诉讼时效');
    await user.click(screen.getByRole('button', { name: '测试检索' }));

    await waitFor(() => {
      expect(searchBody).toMatchObject({ scope: 'lvxu:statute', query: '诉讼时效', limit: 5 });
    });
    expect((await screen.findAllByText('诉讼时效')).length).toBeGreaterThan(0);
    expect(screen.getByText(/来源: \/lvxu\/statute\/civil-188/)).toBeInTheDocument();
    expect(document.querySelector('mark')?.textContent).toBe('诉讼时效');
  });
});
