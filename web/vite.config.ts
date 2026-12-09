import { rmSync } from 'node:fs';
import { fileURLToPath, URL } from 'node:url';

import { loadEnv } from 'vite';
import { configDefaults, defineConfig } from 'vitest/config';
import type { Plugin } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import semiTheming from '@douyinfe/semi-vite-plugin';

// Production builds physically remove SAND-DEV blocks before bundling. Keeping
// this as a source transform (not only dead-code elimination) prevents the
// dev-login and MSW chains from leaving callable code or strings in artifacts.
function stripDevBlocks(): Plugin {
  let enabled = false;
  return {
    name: 'sandadmin:strip-dev-blocks',
    enforce: 'pre',
    configResolved(config) {
      enabled = config.command === 'build';
    },
    transform(code, id) {
      if (!enabled || !id.includes('/src/') || !code.includes('SAND-DEV-BEGIN')) {
        return null;
      }
      const kept: string[] = [];
      let skipping = false;
      for (const line of code.split('\n')) {
        if (line.includes('SAND-DEV-BEGIN')) {
          if (skipping) {
            throw new Error(`nested SAND-DEV block in ${id}`);
          }
          skipping = true;
          continue;
        }
        if (line.includes('SAND-DEV-END')) {
          if (!skipping) {
            throw new Error(`unmatched SAND-DEV end in ${id}`);
          }
          skipping = false;
          continue;
        }
        if (!skipping) {
          kept.push(line);
        }
      }
      if (skipping) {
        throw new Error(`unclosed SAND-DEV block in ${id}`);
      }
      return { code: kept.join('\n'), map: null };
    },
  };
}

// Production builds ship without the MSW service worker, so msw stays a
// dev-only tool even when the file exists under public/.
function stripMockWorker(): Plugin {
  let outDir = 'dist';
  let keep = false;
  return {
    name: 'sandadmin:strip-mock-worker',
    apply: 'build',
    configResolved(config) {
      outDir = config.build.outDir;
      keep = ['true', '1'].includes(String(config.env.VITE_ENABLE_MOCKS ?? '').trim());
    },
    closeBundle() {
      if (!keep) rmSync(fileURLToPath(new URL(`./${outDir}/mockServiceWorker.js`, import.meta.url)), { force: true });
    },
  };
}

export default defineConfig(({ mode }) => {
  // 只在明确设置 VITE_API_PROXY 时把 /api 转到本机后端。
  // 去掉转发头，开发登录才能按回环地址放行。
  const proxyTarget = loadEnv(mode, process.cwd(), '').VITE_API_PROXY?.trim();
  return {
  plugins: [
    stripDevBlocks(),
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
  server: proxyTarget
    ? {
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
      }
    : undefined,
  test: {
    environment: 'jsdom',
    setupFiles: ['./src/test/setup.ts'],
    css: false,
    // e2e/ 是 Playwright 冒烟，不进 vitest。
    exclude: [...configDefaults.exclude, 'e2e/**'],
  },
};
});
