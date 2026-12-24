import { defineConfig } from '@playwright/test';

// 成品包真浏览器验收：不启动 Vite/mock，直接访问解压后的生产服务。
export default defineConfig({
  testDir: './',
  testMatch: 'install-release.e2e.ts',
  timeout: 420_000,
  retries: 0,
  workers: 1,
  reporter: [['list']],
  use: {
    baseURL: process.env.SAND_E2E_BASE_URL ?? 'http://127.0.0.1:8791',
    viewport: { width: 1440, height: 900 },
    screenshot: 'off',
    video: 'off',
    trace: 'off',
  },
});
