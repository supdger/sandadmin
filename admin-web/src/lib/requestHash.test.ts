import { describe, expect, it } from 'vitest';

import { canonicalJson, hashRequestBody, sha256Hex } from './requestHash';

describe('requestHash', () => {
  it('canonicalJson 与对象键序无关', () => {
    const a = canonicalJson({ purge_data: false, extra: { z: 1, a: 2 } });
    const b = canonicalJson({ extra: { a: 2, z: 1 }, purge_data: false });
    expect(a).toBe(b);
    expect(a).toBe('{"extra":{"a":2,"z":1},"purge_data":false}');
  });

  it('canonicalJson 保留数组顺序且不转义斜杠与 Unicode', () => {
    expect(canonicalJson(['b', 'a'])).toBe('["b","a"]');
    expect(canonicalJson({ path: '/a/b', name: '张三' })).toBe('{"name":"张三","path":"/a/b"}');
  });

  it('canonicalJson 对 undefined 请求体给出空串', () => {
    expect(canonicalJson(undefined)).toBe('');
  });

  it('hashRequestBody 对卸载体给出稳定摘要', async () => {
    const hash = await hashRequestBody({ purge_data: false });
    expect(hash).toBe('605168c22a082251adb8b496f5af9b2bfb6916d5ace68f8663be98884978e9f2');
    expect(hash).toBe(await hashRequestBody({ purge_data: false }));
  });

  it('sha256Hex 输出小写 hex', async () => {
    expect(await sha256Hex('')).toBe('e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855');
  });
});
