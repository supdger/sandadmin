import { http } from 'msw';
import type { HttpHandler } from 'msw';

import { failV1, queryParam, v1Base } from './_v1';
import { registerV1Resetter } from './_v1data';

/**
 * 非生产验收专用故障开关：页面 URL 带 `mock_fault=1` 时，账号列表与参数列表
 * 各自模拟一段"持续足够久、耗尽自动重试"的瞬时故障，然后自愈——同一页面
 * 生命周期内无需改 URL 即可原位恢复；整页刷新后模块重载，故障重新生效，
 * 便于点测复验。普通界面没有这个入口，生产 mock 剔除后该文件不会参与运行。
 */

// 同一端点连续注入故障的次数。真实应用全局 QueryClient 是 retry: 1
// （首载失败后自动重试 1 次，共 2 次请求）；该值必须大于自动重试次数，
// 否则首次 500 会被自动重试的成功请求掩盖，页面永远进不了原位失败态。
// 取 2 时首载两次请求都失败、自动重试耗尽后进入原位失败态，
// 用户点"重试"发起的第 3 次请求放行，原位恢复。
const MOCK_FAULT_FAILURE_COUNT = 2;

// 每个端点已注入故障的次数；模块级状态即"页面生命周期"，整页刷新后自然清空。
const failureCounts = new Map<string, number>();

function shouldInjectFault(endpoint: string, url: URL): boolean {
  if (queryParam(url, 'mock_fault') !== '1') {
    return false;
  }
  const count = failureCounts.get(endpoint) ?? 0;
  if (count >= MOCK_FAULT_FAILURE_COUNT) {
    return false;
  }
  failureCounts.set(endpoint, count + 1);
  return true;
}

// Vitest 同模块状态下用例间互不影响：resetV1Mock 会重新武装故障计数。
registerV1Resetter(() => failureCounts.clear());

export default [
  http.get(`${v1Base}/users`, ({ request }) => {
    if (shouldInjectFault('users', new URL(request.url))) {
      return failV1(500, 'INTERNAL_ERROR', '账号列表查询失败，请稍后再试');
    }
    return undefined;
  }),
  http.get(`${v1Base}/params`, ({ request }) => {
    if (shouldInjectFault('params', new URL(request.url))) {
      return failV1(500, 'INTERNAL_ERROR', '参数没能加载出来，请稍后再试');
    }
    return undefined;
  }),
] satisfies HttpHandler[];
