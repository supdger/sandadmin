import { spawnSync } from 'node:child_process';
import { rmSync } from 'node:fs';
import { resolve } from 'node:path';

const artifactPaths = [
  '/tmp/sandadmin-admin-web-playwright-output',
  resolve(process.cwd(), 'test-results'),
  resolve(process.cwd(), 'playwright-report'),
  resolve(process.cwd(), 'output'),
];

function cleanupArtifacts() {
  for (const path of artifactPaths) {
    rmSync(path, { recursive: true, force: true });
  }
}

cleanupArtifacts();
try {
  const result = spawnSync(
    'playwright',
    ['test', '--output=/tmp/sandadmin-admin-web-playwright-output', ...process.argv.slice(2)],
    { stdio: 'inherit', env: process.env },
  );
  if (result.error) {
    throw result.error;
  }
  process.exitCode = result.status ?? 1;
} finally {
  cleanupArtifacts();
}
