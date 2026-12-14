import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MemoryRouter } from 'react-router';
import { beforeEach, describe, expect, it } from 'vitest';

import { env } from '@/config/env';
import i18n from '@/i18n/i18n';
import { server } from '@/mocks/server';

import zhCN from '../locales/zh-CN';
import TaskCenterPage from './TaskCenterPage';

const BASE = `${env.apiBaseUrl}/admin/v1/plugin/sand-workflow`;

function ok(data: unknown) {
  return HttpResponse.json({ code: 'OK', message: '操作成功', data, request_id: 'test-req' });
}

function makeTask(id: string, overrides?: Record<string, unknown>) {
  return {
    id,
    instance_id: `inst-${id}`,
    node_key: 'approve_1',
    node_name: '主管审批',
    epoch: 1,
    sign_mode: 'any',
    assignee_id: '100',
    state: 'running',
    acted_by: null,
    comment: null,
    instance_title: '请假流程-李四',
    instance_state: 'running',
    business_type: 'leave',
    business_id: '88',
    create_time: '2026-12-01 10:00:00',
    ...overrides,
  };
}

function makeTimelineItems() {
  return [
    {
      id: 'tl-1',
      node_key: 'start',
      node_name: '发起',
      action: 'start',
      actor_id: '200',
      comment: null,
      create_time: '2026-12-01 09:00:00',
    },
    {
      id: 'tl-2',
      node_key: 'approve_0',
      node_name: '组长审批',
      action: 'approve',
      actor_id: '300',
      comment: '同意',
      create_time: '2026-12-01 09:30:00',
    },
  ];
}

function makeInstanceDetail(instanceId: string) {
  return {
    instance: {
      id: instanceId,
      version_id: 'ver-1',
      title: '请假流程-李四',
      state: 'running',
      business_type: 'leave',
      business_id: '88',
      started_by: '200',
      variables_json: {},
      create_time: '2026-12-01 09:00:00',
      ended_time: null,
    },
    tasks: [],
    records: [],
    copies: [],
    events: [],
  };
}

interface CapturedRequest {
  url: string;
  method: string;
  body: unknown;
  idempotencyKey: string | null;
}

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  // 直接喂权限，绕过登录；插件操作显隐依赖 useCan 读取 ['me']。
  queryClient.setQueryData(['me'], {
    id: 'u-admin',
    username: 'admin',
    nickname: '管理员',
    permissions: ['*'],
  });
  render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <TaskCenterPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
  return queryClient;
}

describe('TaskCenterPage', () => {
  const captured: CapturedRequest[] = [];

  beforeEach(() => {
    // 宿主注册插件词条在 registry 收集时发生；单测直引页面，这里补注册。
    i18n.addResourceBundle('zh-CN', 'plugin-sand-workflow', zhCN, true, true);
    if (i18n.language !== 'zh-CN') {
      void i18n.changeLanguage('zh-CN');
    }
    captured.length = 0;
    server.use(
      http.get(`${BASE}/tasks`, ({ request }) => {
        const url = new URL(request.url);
        captured.push({ url: url.toString(), method: 'GET', body: null, idempotencyKey: null });
        const view = url.searchParams.get('view') ?? 'todo';
        return ok({
          items: [makeTask(`task-${view}-1`)],
          next_cursor: null,
        });
      }),
      http.get(`${BASE}/instances/:id/timeline`, ({ request }) => {
        captured.push({ url: request.url, method: 'GET', body: null, idempotencyKey: null });
        return ok({ items: makeTimelineItems() });
      }),
      http.get(`${BASE}/instances/:id`, ({ request, params }) => {
        captured.push({ url: request.url, method: 'GET', body: null, idempotencyKey: null });
        return ok(makeInstanceDetail(String(params.id)));
      }),
    );
    for (const action of ['approvals', 'rejections', 'returns', 'transfers', 'add-signs']) {
      server.use(
        http.post(`${BASE}/tasks/:taskId/${action}`, async ({ request }) => {
          captured.push({
            url: request.url,
            method: 'POST',
            body: await request.json(),
            idempotencyKey: request.headers.get('idempotency-key'),
          });
          return ok(null);
        }),
      );
    }
  });

  it('switches between the four views and reloads with the right view param', async () => {
    renderPage();
    const user = userEvent.setup();

    expect(await screen.findByText('请假流程-李四')).toBeInTheDocument();
    await waitFor(() => {
      expect(captured.some((r) => r.url.includes('view=todo'))).toBe(true);
    });

    await user.click(screen.getByRole('tab', { name: '我发起的' }));
    await waitFor(() => {
      expect(captured.some((r) => r.url.includes('view=mine'))).toBe(true);
    });

    await user.click(screen.getByRole('tab', { name: '抄送我的' }));
    await waitFor(() => {
      expect(captured.some((r) => r.url.includes('view=cc'))).toBe(true);
    });
  });

  it('approves a task from the quick approval drawer with an Idempotency-Key', async () => {
    renderPage();
    const user = userEvent.setup();

    await user.click(await screen.findByRole('button', { name: '快捷审批' }));
    expect(await screen.findByPlaceholderText('可填写审批意见')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: '确认' }));

    await waitFor(() => {
      const approval = captured.find((r) => r.url.includes('/approvals'));
      expect(approval).toBeDefined();
      expect(approval?.idempotencyKey).toBeTruthy();
    });
  });

  it('shows an error state with retry when the list request fails', async () => {
    server.use(
      http.get(`${BASE}/tasks`, () =>
        HttpResponse.json({ code: 'INTERNAL_ERROR', message: '系统繁忙', request_id: 'x' }, { status: 500 }),
      ),
    );
    renderPage();

    expect((await screen.findAllByText('加载失败，请稍后重试')).length).toBeGreaterThan(0);
    expect(screen.getByRole('button', { name: '重试' })).toBeInTheDocument();
  });

  it('returns a task to a previous node with target_node', async () => {
    renderPage();
    const user = userEvent.setup();

    await user.click(await screen.findByRole('button', { name: '快捷审批' }));
    await screen.findByPlaceholderText('可填写审批意见');

    // 等流转时间线加载出退回候选节点。
    await waitFor(() => {
      expect(captured.some((r) => r.url.includes('/timeline'))).toBe(true);
    });

    // 切到「退回」动作。
    await user.click(await screen.findByText('退回'));

    // 选择退回目标节点（来自时间线的前置节点）。
    const targetSelect = await waitFor(() => {
      const el = document.querySelector('.sw-return-select') as HTMLElement | null;
      expect(el).toBeTruthy();
      return el as HTMLElement;
    });
    await user.click(targetSelect);
    await user.click(await screen.findByText('组长审批'));

    await user.click(screen.getByRole('button', { name: '确认' }));

    await waitFor(() => {
      const returned = captured.find((r) => r.url.includes('/returns'));
      expect(returned).toBeDefined();
      expect((returned?.body as { target_node?: string }).target_node).toBe('approve_0');
    });
  });

  it('adds sign assignees through the add-sign action with target_user_ids', async () => {
    renderPage();
    const user = userEvent.setup();

    await user.click(await screen.findByRole('button', { name: '快捷审批' }));
    await screen.findByPlaceholderText('可填写审批意见');

    await user.click(await screen.findByText('加签'));

    const input = await screen.findByPlaceholderText('加签审批人');
    await user.type(input, '301,302');

    await user.click(screen.getByRole('button', { name: '确认' }));

    await waitFor(() => {
      const addSign = captured.find((r) => r.url.includes('/add-signs'));
      expect(addSign).toBeDefined();
      expect((addSign?.body as { target_user_ids?: number[] }).target_user_ids).toEqual([301, 302]);
      expect(addSign?.idempotencyKey).toBeTruthy();
    });
  });
});
