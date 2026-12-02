import { beforeEach, describe, expect, it } from 'vitest';

import { clearToken, setToken } from '@/lib/authToken';
import { getProductionStatus } from './productionStatus';

beforeEach(() => {
  clearToken();
  setToken('mock-admin-token');
});

describe('v1 productionStatus API against MSW', () => {
  it('返回系统版本区和插件列表', async () => {
    const status = await getProductionStatus();
    expect(status.current_version).toBe('1.0.0');
    expect(typeof status.update_available).toBe('boolean');
    expect(status.plugins.length).toBeGreaterThanOrEqual(3);
  });

  it('插件项带中文名、用途、版本、底座范围和运行状态', async () => {
    const status = await getProductionStatus();
    for (const plugin of status.plugins) {
      expect(plugin.name.length).toBeGreaterThan(0);
      expect(plugin.purpose.length).toBeGreaterThan(0);
      expect(plugin.version.length).toBeGreaterThan(0);
      expect(plugin.requires_base.length).toBeGreaterThan(0);
      // 底座范围用白话写，不出现未解释的技术通配写法 1.x。
      expect(plugin.requires_base).not.toContain('x');
      expect(['running', 'abnormal']).toContain(plugin.run_state);
      expect(plugin.guide_markdown.length).toBeGreaterThan(0);
    }
  });

  it('至少一个插件的使用说明含标题、有序步骤和表格', async () => {
    const status = await getProductionStatus();
    const rich = status.plugins.find(
      (plugin) =>
        plugin.guide_markdown.includes('#') &&
        plugin.guide_markdown.includes('1.') &&
        plugin.guide_markdown.includes('|'),
    );
    expect(rich).toBeDefined();
  });
});
