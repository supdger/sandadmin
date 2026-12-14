import { http, type HttpHandler } from 'msw';

import { failV1, okV1, queryParam, requirePermission, v1Base } from './_v1';
import { mockOnlineUsers } from './_securityLogSeed';

const ONLINE_USERS_PERMISSION = 'system:online-user:index';

export default [
  http.get(`${v1Base}/online-users`, ({ request }) => {
    const auth = requirePermission(request, ONLINE_USERS_PERMISSION);
    if ('response' in auth) return auth.response;
    const url = new URL(request.url);
    if (queryParam(url, 'mock_fault') === '1') {
      return failV1(500, 'INTERNAL_ERROR', '在线人员查询失败，请稍后再试');
    }

    const currentUserId = `user-${auth.user.username}`;
    const items = mockOnlineUsers
      .filter((item) => item.user_id !== currentUserId)
      .sort((a, b) => Date.parse(b.create_time) - Date.parse(a.create_time));
    return okV1({ items });
  }),
] satisfies HttpHandler[];
