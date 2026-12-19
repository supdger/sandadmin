import { describe, expect, it } from 'vitest';

import { PATH_LVXU_WORKBENCH } from '@/routes/paths';
import routes from './lvxu';

describe('lvxu routes', () => {
  it('注册律序案件助手入口并挂上助手权限', () => {
    expect(routes).toHaveLength(1);
    expect(routes[0].path).toBe(PATH_LVXU_WORKBENCH);
    expect(routes[0].handle).toMatchObject({
      title: 'lvxu:title',
      permission: 'lvxu:assistant:chat',
    });
  });
});
