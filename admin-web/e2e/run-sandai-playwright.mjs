import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const e2eRoot = fileURLToPath(new URL('.', import.meta.url));
const webRoot = resolve(e2eRoot, '..');
const outputDir = mkdtempSync(join(tmpdir(), 'sandai-playwright-'));
const repoArtifactPaths = [
  resolve(webRoot, 'test-results'),
  resolve(webRoot, 'playwright-report'),
  resolve(webRoot, 'output'),
];
const absentAtStart = new Set(repoArtifactPaths.filter((path) => !existsSync(path)));

function cleanupArtifacts() {
  rmSync(outputDir, { recursive: true, force: true });
  for (const path of repoArtifactPaths) {
    if (absentAtStart.has(path)) {
      rmSync(path, { recursive: true, force: true });
    }
  }
}

try {
  const cli = resolve(webRoot, 'node_modules/@playwright/test/cli.js');
  const args = process.argv.slice(2);
  const result = spawnSync(
    process.execPath,
    [cli, 'test', `--output=${outputDir}`, ...args],
    { cwd: webRoot, stdio: 'inherit', env: process.env },
  );
  if (result.error) {
    throw result.error;
  }
  process.exitCode = result.status ?? 1;
} finally {
  cleanupArtifacts();
}
