import { describe, expect, it } from 'vitest';

import { getPluginModule } from '../registry';

describe('lvxu plugin module', () => {
  it('注册律序助手、案件管理和法规案卷库子路由', () => {
    const plugin = getPluginModule('lvxu');

    expect(plugin?.anyPermissions).toEqual(['lvxu:assistant:chat', 'lvxu:case:index', 'lvxu:knowledge:index']);
    expect(plugin?.routes).toHaveLength(4);
    expect(plugin?.routes[0].index).toBe(true);
    expect(plugin?.routes.slice(1).map((route) => route.path)).toEqual(['assistant', 'cases', 'knowledge']);
  });
});
