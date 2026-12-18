import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const outputDir = mkdtempSync(join(tmpdir(), 'sandadmin-admin-web-playwright-'));
const repoArtifactPaths = [
  resolve(process.cwd(), 'test-results'),
  resolve(process.cwd(), 'playwright-report'),
  resolve(process.cwd(), 'output'),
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
  const result = spawnSync(
    'playwright',
    ['test', `--output=${outputDir}`, ...process.argv.slice(2)],
    { stdio: 'inherit', env: process.env },
  );
  if (result.error) {
    throw result.error;
  }
  process.exitCode = result.status ?? 1;
} finally {
  cleanupArtifacts();
}
