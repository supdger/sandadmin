import type { HttpHandler } from 'msw';
import { http } from 'msw';

import type { AiProvider, AiProviderWrite } from '@/api/v1/aiProviders';
import { failV1, okV1, requirePermission, v1Base } from './_v1';

const PROVIDER_PERMS = {
  index: 'ai:provider:index',
  create: 'ai:provider:create',
  update: 'ai:provider:update',
  remove: 'ai:provider:delete',
  test: 'ai:provider:test',
} as const;

function buildSeedProviders(): AiProvider[] {
  return [
    {
      id: '910000000000000001',
      org_id: '1',
      name: 'DeepSeek',
      driver: 'openai',
      endpoint: 'https://api.deepseek.com',
      model: 'deepseek-chat',
      has_key: true,
      key_last4: '1234',
      status: 1,
      version: 1,
      is_default: true,
      max_tokens: 4096,
      timeout_ms: 30000,
    },
    {
      id: '910000000000000002',
      org_id: '1',
      name: 'Claude',
      driver: 'anthropic',
      endpoint: 'https://api.anthropic.com',
      model: 'claude-sonnet-4-5',
      has_key: true,
      key_last4: 'abcd',
      status: 2,
      version: 1,
      is_default: false,
      max_tokens: 8192,
      timeout_ms: 45000,
    },
  ];
}

let providers = buildSeedProviders();
let providerSeq = 2;

export function resetAiProvidersMock(): void {
  providers = buildSeedProviders();
  providerSeq = 2;
}

function createValidationError(fields: Record<string, string[]>): Response {
  return failV1(422, 'VALIDATION_FAILED', '提交的内容有误，请检查后重试', fields);
}

function findProvider(id: string): AiProvider | undefined {
  return providers.find((provider) => provider.id === id);
}

export default [
  http.get(`${v1Base}/ai/providers`, ({ request }) => {
    const auth = requirePermission(request, PROVIDER_PERMS.index);
    if ('response' in auth) return auth.response;
    return okV1(providers);
  }),

  http.post(`${v1Base}/ai/providers`, async ({ request }) => {
    const auth = requirePermission(request, PROVIDER_PERMS.create);
    if ('response' in auth) return auth.response;
    const body = (await request.json()) as AiProviderWrite;
    if (!body.name?.trim() || !body.endpoint?.trim() || !body.model?.trim() || !body.driver) {
      return createValidationError({ name: ['请把名称、类型、服务地址和模型填完整'] });
    }
    if (!body.api_key?.trim()) {
      return createValidationError({ api_key: ['请填写 API Key'] });
    }
    if (providers.some((provider) => provider.name === body.name.trim())) {
      return createValidationError({ name: ['这个名字已经用过，请换一个'] });
    }
    providerSeq += 1;
    const provider: AiProvider = {
      id: `9100000000000000${String(providerSeq).padStart(2, '0')}`,
      org_id: '1',
      name: body.name.trim(),
      driver: body.driver,
      endpoint: body.endpoint.trim(),
      model: body.model.trim(),
      has_key: true,
      key_last4: body.api_key.trim().slice(-4),
      status: body.status ?? 1,
      version: 1,
      is_default: body.is_default === true,
      max_tokens: body.max_tokens ?? null,
      timeout_ms: body.timeout_ms ?? null,
    };
    if (provider.is_default) {
      providers = providers.map((item) => ({ ...item, is_default: false }));
    }
    providers = [provider, ...providers];
    return okV1(provider, { status: 201 });
  }),

  http.put(`${v1Base}/ai/providers/:providerId`, async ({ request, params }) => {
    const auth = requirePermission(request, PROVIDER_PERMS.update);
    if ('response' in auth) return auth.response;
    const current = findProvider(String(params.providerId));
    if (!current) {
      return failV1(404, 'NOT_FOUND', '要编辑的服务商不存在或已被删除');
    }
    const body = (await request.json()) as AiProviderWrite;
    if (body.version !== current.version) {
      return failV1(409, 'STALE_VERSION', '这条刚被别人改过，刷新后再改');
    }
    if (!body.name?.trim() || !body.endpoint?.trim() || !body.model?.trim() || !body.driver) {
      return createValidationError({ name: ['请把名称、类型、服务地址和模型填完整'] });
    }
    if (providers.some((provider) => provider.id !== current.id && provider.name === body.name.trim())) {
      return createValidationError({ name: ['这个名字已经用过，请换一个'] });
    }
    const keyChanged = typeof body.api_key === 'string' && body.api_key.trim() !== '';
    const next: AiProvider = {
      ...current,
      name: body.name.trim(),
      driver: body.driver,
      endpoint: body.endpoint.trim(),
      model: body.model.trim(),
      status: body.status ?? current.status,
      version: current.version + 1,
      is_default: body.is_default === true,
      max_tokens: body.max_tokens ?? null,
      timeout_ms: body.timeout_ms ?? null,
      has_key: current.has_key || keyChanged,
      key_last4: keyChanged ? body.api_key?.trim().slice(-4) ?? current.key_last4 : current.key_last4,
    };
    providers = providers.map((provider) => {
      if (provider.id === current.id) {
        return next;
      }
      return next.is_default ? { ...provider, is_default: false } : provider;
    });
    return okV1(next);
  }),

  http.delete(`${v1Base}/ai/providers/:providerId`, ({ request, params }) => {
    const auth = requirePermission(request, PROVIDER_PERMS.remove);
    if ('response' in auth) return auth.response;
    const current = findProvider(String(params.providerId));
    if (!current) {
      return failV1(404, 'NOT_FOUND', '要删除的服务商不存在或已被删除');
    }
    providers = providers.filter((provider) => provider.id !== current.id);
    return okV1({});
  }),

  http.post(`${v1Base}/ai/providers/:providerId/test`, ({ request, params }) => {
    const auth = requirePermission(request, PROVIDER_PERMS.test);
    if ('response' in auth) return auth.response;
    const current = findProvider(String(params.providerId));
    if (!current) {
      return failV1(404, 'NOT_FOUND', '要测试的服务商不存在或已被删除');
    }
    if (!current.has_key) {
      return okV1({ ok: false, latency_ms: 20, message: '还没有配置 API Key', status: 0 });
    }
    if (current.endpoint.includes('bad.example')) {
      return okV1({ ok: false, latency_ms: 801, message: '对方服务拒绝连接，请检查地址和 Key', status: 401 });
    }
    return okV1({ ok: true, latency_ms: 128, message: '连接成功', status: 200 });
  }),
] satisfies HttpHandler[];
