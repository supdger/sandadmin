import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import { listAuditLogs } from '@/api/v1/auditLogs';
import { listLoginLogs } from '@/api/v1/loginLogs';
import { AdminApiError, adminDelete, adminPost } from '@/lib/adminClient';
import { clearToken, setToken } from '@/lib/authToken';

describe('第一批 b3 安全日志 mock', () => {
  beforeEach(() => {
    window.localStorage.clear();
    window.history.pushState({}, '', '/');
  });

  afterEach(() => {
    clearToken();
  });

  it('登录日志按模拟身份区分全部与本人范围', async () => {
    setToken('mock-admin-token');
    const all = await listLoginLogs({ page: 1, page_size: 20 });
    expect(all.scope).toBe('all');
    expect(JSON.stringify(all.items)).not.toContain('owner_username');
    expect(all.items.some((item) => item.nickname === '张三')).toBe(true);

    setToken('mock-viewer-token');
    const own = await listLoginLogs({ page: 1, page_size: 20 });
    expect(own.scope).toBe('self');
    expect(own.items.length).toBeGreaterThan(0);
    expect(own.items.every((item) => item.nickname === '只读用户')).toBe(true);
  });

  it('操作审计按操作人和类型过滤，敏感内容只返回打码形态', async () => {
    setToken('mock-admin-token');
    const page = await listAuditLogs({ actor: '李四', module: 'user', page: 1, page_size: 20 });
    expect(page.total).toBe(1);
    const text = JSON.stringify(page.items[0].changes);
    expect(text).toContain('138****0002');
    expect(text).toContain('li***@example.com');
    expect(text).not.toContain('13800000002');
    expect(text).not.toContain('li@example.com');
  });

  it('三类安全日志资源的高危写不能越过本批边界', async () => {
    setToken('mock-admin-token');
    const writes = [
      adminPost('/online-users/session-zhangsan/force-offline', {}),
      adminDelete('/login-logs/login-001'),
      adminDelete('/audit-logs/audit-001'),
    ];
    for (const write of writes) {
      const error = await write.catch((reason: unknown) => reason);
      expect(error).toBeInstanceOf(AdminApiError);
      expect((error as AdminApiError).httpStatus).toBe(403);
      expect((error as AdminApiError).code).toBe('BATCH_WRITE_UNAVAILABLE');
    }
  });
});
