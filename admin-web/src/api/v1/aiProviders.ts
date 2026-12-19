import { adminDelete, adminGet, adminPost, adminPut } from '@/lib/adminClient';

export type AiProviderDriver = 'openai' | 'anthropic';
export type AiProviderStatus = 1 | 2;

/** `/ai/providers` 的安全视图；后端只给 has_key/key_last4，不返回密钥明文。 */
export interface AiProvider {
  id: string;
  org_id: string;
  name: string;
  driver: AiProviderDriver;
  endpoint: string;
  model: string;
  has_key: boolean;
  key_last4: string;
  status: AiProviderStatus;
  version: number;
}

export interface AiProviderWrite {
  name: string;
  driver: AiProviderDriver;
  endpoint: string;
  model: string;
  /** 编辑时留空就不提交，后端保留原密钥。 */
  api_key?: string;
  status?: AiProviderStatus;
  version?: number;
}

export interface AiProbeResult {
  ok: boolean;
  latency_ms: number;
  message: string;
  status: number;
}

export function listAiProviders(): Promise<AiProvider[]> {
  return adminGet<AiProvider[]>('/ai/providers');
}

export function createAiProvider(body: AiProviderWrite): Promise<AiProvider> {
  return adminPost<AiProvider>('/ai/providers', body);
}

export function updateAiProvider(providerId: string, body: AiProviderWrite): Promise<AiProvider> {
  return adminPut<AiProvider>(`/ai/providers/${encodeURIComponent(providerId)}`, body);
}

export function deleteAiProvider(providerId: string): Promise<Record<string, never>> {
  return adminDelete<Record<string, never>>(`/ai/providers/${encodeURIComponent(providerId)}`);
}

export function testAiProvider(providerId: string): Promise<AiProbeResult> {
  return adminPost<AiProbeResult>(`/ai/providers/${encodeURIComponent(providerId)}/test`);
}

/** 行内启停走同一份完整更新，避免局部 PATCH 和契约漂移。 */
export function writeAiProviderStatus(provider: AiProvider, status: AiProviderStatus): Promise<AiProvider> {
  return updateAiProvider(provider.id, {
    name: provider.name,
    driver: provider.driver,
    endpoint: provider.endpoint,
    model: provider.model,
    status,
    version: provider.version,
  });
}
