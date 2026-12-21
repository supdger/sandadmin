import assert from 'node:assert/strict';
import test from 'node:test';

import { insertText, replace, scan } from '../../node/ts-lexical.mjs';

const source = `import { PostsPage } from '@/pages/org/posts/PostsPage';

const method = 'POST';
const path = '/data/notice';
const permission = 'system:post:index';
const routes = [
  { path: '/system/post', element: <PostsPage />, handle: { permission: 'system:post:index' } },
  { path: '/system/post-category', element: <PostCategoriesPage /> },
];
`;

test('identifier replacement does not touch HTTP POST, permission text or overlapping names', () => {
  const result = replace(source, 'PostsPage', 'JobsPage', 1);
  assert.equal(result.replaced, 1);
  assert.equal(result.remaining, 1);
  assert.match(result.content, /import \{ JobsPage \}/);
  assert.match(result.content, /element: <PostsPage \/>/);
  assert.match(result.content, /'POST'/);
  assert.match(result.content, /system:post:index/);
});

test('lowercase post never blindly hits post-category or longer strings', () => {
  assert.equal(scan(source, 'post').length, 0);
  assert.equal(scan(source, 'notice').length, 0);
  assert.throws(() => replace(source, 'post', 'article'), /未找到/);
});

test('repeated identifier requires an explicit occurrence', () => {
  const repeated = 'const alpha = 1; alpha(); alpha();';
  assert.throws(() => replace(repeated, 'alpha', 'beta'), /必须显式指定/);
  const result = replace(repeated, 'alpha', 'beta', 2);
  assert.equal(result.content, 'const alpha = 1; beta(); alpha();');
});

test('string content can be replaced only when the whole literal matches', () => {
  const input = "const method = 'POST'; const verb = 'POSTING';";
  const result = replace(input, 'POST', 'PUT');
  assert.equal(result.content, "const method = 'PUT'; const verb = 'POSTING';");
});

test('array insertion uses the routes syntax node and keeps manual entries untouched', () => {
  const input = `import type { RouteObject } from 'react-router';
import { PostsPage } from '@/pages/org/posts/PostsPage';

const routes: RouteObject[] = [
  { path: '/system/post', element: <PostsPage /> },
];
`;
  const item = "  { path: '/system/post-category', element: <PostCategoriesPage /> },\n";
  const result = insertText(input, { kind: 'array_end', target: 'routes' }, item, '/system/post-category');
  assert.match(result.content, /\/system\/post', element: <PostsPage/);
  assert.match(result.content, /\/system\/post-category/);
  assert.equal(scan(result.content, 'post').length, 0);
});

test('guard text inside comments does not suppress lexical insertion', () => {
  const input = `import type { RouteObject } from 'react-router';
// path: '/system/mcp-servers' 只是注释
const routes: RouteObject[] = [
  { path: '/system/post', element: <PostsPage /> },
];
`;
  const item = "  { path: '/system/mcp-servers', element: <McpServersPage /> },\n";
  const result = insertText(input, { kind: 'array_end', target: 'routes' }, item, "path: '/system/mcp-servers'");
  assert.equal(result.kind, 'array_end');
  assert.equal((result.content.match(/McpServersPage/g) || []).length, 1);
});

test('locale object insertion uses the top object and ignores comment guards', () => {
  const input = `// mcpServers: 只是注释
export default {
  posts: { title: '岗位管理' },
};
`;
  const block = "\n  mcpServers: { title: \"MCP 服务\" },\n";
  const result = insertText(input, { kind: 'object_end', target: '' }, block, '  mcpServers:');
  assert.match(result.content, /mcpServers: \{ title/);
  assert.match(result.content, /posts: \{ title/);
});

test('locale insertion prefers the export default object over earlier objects', () => {
  const input = `const meta = { untouched: true };
export default {
  posts: { title: '岗位管理' },
};
`;
  const result = insertText(input, { kind: 'object_end', target: '' }, "\n  mcpServers: {},\n", '  mcpServers:');
  assert.match(result.content, /const meta = \{ untouched: true \};/);
  assert.ok(result.content.indexOf('mcpServers') > result.content.indexOf('export default'));
});

test('inline export default route arrays can receive lexical entries', () => {
  const input = `import type { RouteObject } from 'react-router';
export default [
  { path: '/login', element: <LoginPage /> },
] satisfies RouteObject[];
`;
  const item = "  { path: '/auth/mcp-servers', element: <McpServersPage /> },\n";
  const result = insertText(input, { kind: 'array_end', target: 'routes' }, item, "path: '/auth/mcp-servers'");
  assert.match(result.content, /\/auth\/mcp-servers/);
  assert.match(result.content, /satisfies RouteObject\[\]/);
});

test('inline arrays and objects without trailing commas receive separators', () => {
  const routes = `export default [
  { path: '/login', element: <LoginPage /> }
] satisfies RouteObject[];
`;
  const item = "  { path: '/auth/mcp-servers', element: <McpServersPage /> },\n";
  const routeResult = insertText(routes, { kind: 'array_end', target: 'routes' }, item, "path: '/auth/mcp-servers'");
  assert.match(routeResult.content, /<LoginPage \/> \},\n  \{ path: '\/auth\/mcp-servers'/);

  const locale = `export default {
  posts: { title: '岗位管理' }
};
`;
  const localeResult = insertText(locale, { kind: 'object_end', target: '' }, "  mcpServers: {},\n", '  mcpServers:');
  assert.match(localeResult.content, /posts: \{ title: '岗位管理' \}\s*,\n\s*mcpServers:/);
});
