import { existsSync, rmSync } from 'node:fs';
import { dirname, resolve } from 'node:path';

import { test as base, expect } from '@playwright/test';

const repoArtifactPaths = [
  resolve(process.cwd(), 'test-results'),
  resolve(process.cwd(), 'playwright-report'),
  resolve(process.cwd(), 'output'),
];
const absentAtStart = new Set(repoArtifactPaths.filter((path) => !existsSync(path)));
const outputRoots = new Set<string>();

export const test = base.extend({});

test.afterEach(async ({ page }, testInfo) => {
  void page;
  outputRoots.add(dirname(testInfo.outputDir));
  rmSync(testInfo.outputDir, { recursive: true, force: true });
});

test.afterAll(() => {
  for (const root of outputRoots) {
    rmSync(root, { recursive: true, force: true });
  }
  for (const path of repoArtifactPaths) {
    if (absentAtStart.has(path)) {
      rmSync(path, { recursive: true, force: true });
    }
  }
});

export { expect };
