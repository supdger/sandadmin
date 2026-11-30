import { http } from 'msw';
import type { HttpHandler } from 'msw';

import { failV1, queryParam, v1Base } from './_v1';

/**
 * 非生产验收专用故障开关：页面 URL 带 `mock_fault=1` 时，账号列表注入一次
 * mock 5xx。普通界面没有这个入口，生产 mock 剔除后该文件不会参与运行。
 */
export default [
  http.get(`${v1Base}/users`, ({ request }) => {
    const url = new URL(request.url);
    if (queryParam(url, 'mock_fault') === '1') {
      return failV1(500, 'INTERNAL_ERROR', '账号列表查询失败，请稍后再试');
    }
    return undefined;
  }),
] satisfies HttpHandler[];
