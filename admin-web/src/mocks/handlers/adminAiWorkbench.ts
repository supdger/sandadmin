import { http, type HttpHandler } from 'msw';

import { okV1 } from './_v1';

const provider = {
  id: '11',
  name: 'OpenAI 主模型',
  driver: 'openai',
  model: 'swe-2.1',
  status: 1,
};

const agent = {
  key: 'sandadmin.assistant',
  owner: 'sandadmin',
  title: '内置助手',
  description: '宿主默认助手',
  tools: ['knowledge_search'],
  max_tier: 'read',
  model: null,
  knowledge_scopes: ['system'],
};

const conversation = {
  id: '21',
  org_id: '1',
  actor_id: '2',
  provider_id: provider.id,
  agent_key: agent.key,
  title: '产品问题',
  version: 1,
  last_message_time: '2026-12-18 10:00:00',
  create_time: '2026-12-18 09:00:00',
  update_time: '2026-12-18 10:00:00',
};

const message = {
  id: '31',
  conversation_id: conversation.id,
  org_id: '1',
  actor_id: '2',
  role: 'assistant',
  content: '你好，我是内置助手。',
  prompt_tokens: 3,
  completion_tokens: 5,
  cost_micros: 0,
  currency: 'USD',
  provider: 'openai',
  model: provider.model,
  request_id: 'mock-ai-message',
  create_time: '2026-12-18 10:00:00',
};

export default [
  http.get('/api/admin/v1/ai/providers/enabled', () => okV1({ items: [provider] })),
  http.get('/api/admin/v1/ai/agents', () => okV1({ items: [agent] })),
  http.get('/api/admin/v1/ai/conversations', () => okV1({ items: [conversation], next_cursor: null })),
  http.get('/api/admin/v1/ai/conversations/21/messages', () => okV1({ items: [message], next_cursor: null })),
] satisfies HttpHandler[];
