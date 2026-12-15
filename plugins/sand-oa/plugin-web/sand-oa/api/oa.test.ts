import { afterEach, describe, expect, it, vi } from 'vitest';

import { getRoomLeaseStatus, listOaAssets } from './oa';

function ok(data: unknown) {
  return new Response(JSON.stringify({ code: 'OK', message: 'ok', data, request_id: 'r1' }), {
    status: 200,
    headers: { 'Content-Type': 'application/json' },
  });
}

describe('sand-oa api', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('queries assets with snake_case query parameters', async () => {
    const fetchMock = vi.fn().mockResolvedValue(ok({ items: [], total: 0, page: 1, page_size: 20 }));
    vi.stubGlobal('fetch', fetchMock);
    await listOaAssets({ keyword: '101', page: 2, page_size: 20 });
    expect(String(fetchMock.mock.calls[0]?.[0])).toContain('/api/plugins/sand-oa/v1/assets?');
    expect(String(fetchMock.mock.calls[0]?.[0])).toContain('page_size=20');
  });

  it('posts spatial node ids as strings for the batch lease status API', async () => {
    const fetchMock = vi.fn().mockResolvedValue(ok({ items: [] }));
    vi.stubGlobal('fetch', fetchMock);
    await getRoomLeaseStatus(['123', '456']);
    expect(String(fetchMock.mock.calls[0]?.[0])).toContain('/api/plugins/sand-oa/v1/room-lease-status');
    expect(fetchMock.mock.calls[0]?.[1]?.body).toBe(JSON.stringify({ spatial_node_ids: ['123', '456'] }));
  });
});
