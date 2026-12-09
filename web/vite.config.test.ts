import { existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, relative, resolve } from 'node:path';

import { build } from 'vite';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { stripMockWorker } from './vite.config';

const temporaryRoots: string[] = [];

function createFixture(): string {
  const root = mkdtempSync(join(tmpdir(), 'sandadmin-vite-build-'));
  temporaryRoots.push(root);
  mkdirSync(join(root, 'src'), { recursive: true });
  mkdirSync(join(root, 'public'), { recursive: true });
  writeFileSync(join(root, 'index.html'), '<!doctype html><html><body><script type="module" src="/src/main.ts"></script></body></html>');
  writeFileSync(join(root, 'src', 'main.ts'), 'export const buildProbe = "ok";\n');
  writeFileSync(join(root, 'public', 'mockServiceWorker.js'), '// mock worker\n');
  return root;
}

function scanFiles(root: string, base = root): string[] {
  return readdirSync(root, { withFileTypes: true }).flatMap((entry) => {
    const path = join(root, entry.name);
    if (entry.isDirectory()) {
      return scanFiles(path, base);
    }
    return [relative(base, path)];
  });
}

function scanMockResidue(root: string): string[] {
  return scanFiles(root).filter((file) => {
    if (file === 'mockServiceWorker.js') {
      return true;
    }
    return readFileSync(join(root, file), 'utf8').includes('mockServiceWorker.js');
  });
}

async function buildFixture(root: string, outDir: string): Promise<string> {
  vi.stubEnv('VITE_ENABLE_MOCKS', 'true');
  const resolvedOutDir = resolve(root, outDir);
  await build({
    configFile: false,
    root,
    logLevel: 'silent',
    plugins: [stripMockWorker()],
    build: { outDir, emptyOutDir: true },
  });
  return resolvedOutDir;
}

afterEach(() => {
  vi.unstubAllEnvs();
  while (temporaryRoots.length > 0) {
    const root = temporaryRoots.pop();
    if (root) {
      rmSync(root, { recursive: true, force: true });
    }
  }
});

describe('stripMockWorker', () => {
  it('VITE_ENABLE_MOCKS=true 的相对 outDir 生产构建产物没有 mockServiceWorker.js', async () => {
    const root = createFixture();
    const outDir = await buildFixture(root, 'nested/dist');

    expect(existsSync(join(outDir, 'index.html'))).toBe(true);
    expect(scanMockResidue(outDir)).toEqual([]);
  });

  it('VITE_ENABLE_MOCKS=true 的绝对 outDir 生产构建产物没有 mockServiceWorker.js', async () => {
    const root = createFixture();
    const outDir = mkdtempSync(join(tmpdir(), 'sandadmin-vite-out-'));
    temporaryRoots.push(outDir);

    const writtenOutDir = await buildFixture(root, outDir);

    expect(existsSync(join(writtenOutDir, 'index.html'))).toBe(true);
    expect(scanMockResidue(writtenOutDir)).toEqual([]);
  });
});
