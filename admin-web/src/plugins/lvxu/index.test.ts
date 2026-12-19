import { describe, expect, it } from 'vitest';

import { getPluginModule } from '../registry';

describe('lvxu plugin module', () => {
  it('注册律序插件首页并挂上对话权限', () => {
    const plugin = getPluginModule('lvxu');

    expect(plugin?.permission).toBe('ai:conversation:chat');
    expect(plugin?.routes).toHaveLength(1);
    expect(plugin?.routes[0].index).toBe(true);
  });
});
