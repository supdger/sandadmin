import { defineConfig } from '@playwright/test';

const chromeExecutable = process.env.PLAYWRIGHT_CHROME_EXECUTABLE;

// 生产冒烟只打已经跑起来的 8791 后端；不启动 Vite，也不注入 MSW。
export default defineConfig({
  testDir: './e2e',
  testMatch: /prod-smoke\.spec\.ts/,
  timeout: 420_000,
  workers: 1,
  retries: 0,
  reporter: 'line',
  use: {
    baseURL: process.env.PROD_SMOKE_BASE_URL ?? 'http://127.0.0.1:8791',
    launchOptions: chromeExecutable ? { executablePath: chromeExecutable } : {},
    viewport: { width: 1440, height: 900 },
    screenshot: 'off',
    video: 'off',
    trace: 'off',
  },
});
