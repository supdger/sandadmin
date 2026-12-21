import { mkdtempSync, mkdirSync, readFileSync, rmSync, writeFileSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

import { afterEach, describe, expect, it } from 'vitest';

import { publishDist } from './publish-dist.mjs';

const roots = [];

function fixture() {
  const root = mkdtempSync(join(tmpdir(), 'sandadmin-publish-dist-'));
  roots.push(root);
  const distDir = join(root, 'dist');
  const publicDir = join(root, 'server', 'public');
  mkdirSync(join(distDir, 'assets'), { recursive: true });
  mkdirSync(publicDir, { recursive: true });
  writeFileSync(join(distDir, 'index.html'), '<html>new</html>');
  writeFileSync(join(distDir, 'assets', 'app.js'), 'console.log(1)');
  writeFileSync(join(distDir, 'mockServiceWorker.js'), 'mock');
  writeFileSync(join(publicDir, 'favicon.ico'), 'keep');
  return { root, distDir, publicDir };
}

afterEach(() => {
  for (const root of roots.splice(0)) {
    rmSync(root, { recursive: true, force: true });
  }
});

describe('publishDist', () => {
  it('把构建产物并入 server/public，并保留已有部署文件', () => {
    const { distDir, publicDir } = fixture();

    expect(publishDist(distDir, publicDir)).toBe(2);

    expect(readFileSync(join(publicDir, 'index.html'), 'utf8')).toBe('<html>new</html>');
    expect(readFileSync(join(publicDir, 'assets', 'app.js'), 'utf8')).toBe('console.log(1)');
    expect(readFileSync(join(publicDir, 'favicon.ico'), 'utf8')).toBe('keep');
    expect(existsSync(join(publicDir, 'mockServiceWorker.js'))).toBe(false);
  });

  it('缺少 index.html 时明确失败', () => {
    const root = mkdtempSync(join(tmpdir(), 'sandadmin-publish-dist-'));
    roots.push(root);
    const distDir = join(root, 'dist');
    mkdirSync(distDir, { recursive: true });

    expect(() => publishDist(distDir, join(root, 'public'))).toThrow('index.html');
  });
});
