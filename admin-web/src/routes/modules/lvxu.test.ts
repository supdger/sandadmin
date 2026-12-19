import { describe, expect, it } from 'vitest';

import { PATH_LVXU_CASES, PATH_LVXU_KNOWLEDGE, PATH_LVXU_WORKBENCH } from '@/routes/paths';
import routes from './lvxu';

describe('lvxu routes', () => {
  it('注册案件管理、法规案卷库和案件助手入口并挂上各自权限', () => {
    expect(routes).toHaveLength(3);
    expect(routes.map((route) => route.path)).toEqual([
      PATH_LVXU_WORKBENCH,
      PATH_LVXU_CASES,
      PATH_LVXU_KNOWLEDGE,
    ]);
    expect(routes[0].handle).toMatchObject({
      title: 'lvxu:title',
      permission: 'lvxu:assistant:chat',
    });
    expect(routes[1].handle).toMatchObject({
      title: 'lvxu:cases.title',
      permission: 'lvxu:case:index',
    });
    expect(routes[2].handle).toMatchObject({
      title: 'lvxu:knowledgeAdmin.title',
      permission: 'lvxu:knowledge:index',
    });
  });
});
