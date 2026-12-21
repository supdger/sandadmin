import { rmSync } from 'node:fs';
import { fileURLToPath, URL } from 'node:url';

import { loadEnv } from 'vite';
import { configDefaults, defineConfig } from 'vitest/config';
import type { Plugin } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import semiTheming from '@douyinfe/semi-vite-plugin';

// 生产构建即使误开 VITE_ENABLE_MOCKS 也不带 MSW worker；mock 只属于开发服务器。
function stripMockWorker(): Plugin {
  let outDir = 'dist';
  return {
    name: 'sandadmin:strip-mock-worker',
    apply: 'build',
    configResolved(config) {
      outDir = config.build.outDir;
    },
    closeBundle() {
      rmSync(fileURLToPath(new URL(`./${outDir}/mockServiceWorker.js`, import.meta.url)), { force: true });
    },
  };
}

export default defineConfig(({ mode }) => {
  // 默认把 /api 转到 8791 后端；VITE_API_PROXY 可覆盖目标。
  // 去掉转发头，开发登录才能按回环地址放行。
  const proxyTarget = loadEnv(mode, process.cwd(), '').VITE_API_PROXY?.trim() || 'http://127.0.0.1:8791';
  return {
  plugins: [
    stripMockWorker(),
    react(),
    // Semi theming: emit Semi styles inside a CSS cascade layer so utility
    // styles (Tailwind, layout-only) can override them predictably.
    semiTheming({ cssLayer: true }),
    tailwindcss(),
  ],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  server: {
    proxy: {
      '/api': {
        target: proxyTarget,
        changeOrigin: false,
        configure(proxy) {
          proxy.on('proxyReq', (proxyReq) => {
            proxyReq.removeHeader('x-forwarded-for');
            proxyReq.removeHeader('x-real-ip');
            proxyReq.removeHeader('forwarded');
          });
        },
      },
    },
  },
  test: {
    environment: 'jsdom',
    setupFiles: ['./src/test/setup.ts'],
    css: false,
    // e2e/ 是 Playwright 冒烟，不进 vitest。
    exclude: [...configDefaults.exclude, 'e2e/**'],
  },
};
});
