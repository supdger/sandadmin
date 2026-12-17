# sh-demo 数据库 SQL 导出结果（修正版）

```
STATUS=FAIL
ERROR=SQLSTATE[HY000] [2002] Connection refused
```

## vite.config.ts proxy 核对
```
27-}
28-
29-export default defineConfig(({ mode }) => {
30-  // 只在明确设置 VITE_API_PROXY 时把 /api 转到本机后端。
31-  // 去掉转发头，开发登录才能按回环地址放行。
32:  const proxyTarget = loadEnv(mode, process.cwd(), '').VITE_API_PROXY?.trim();
33-  return {
34-  plugins: [
35-    stripMockWorker(),
36-    react(),
37-    // Semi theming: emit Semi styles inside a CSS cascade layer so utility
--
42-  resolve: {
43-    alias: {
44-      '@': fileURLToPath(new URL('./src', import.meta.url)),
45-    },
46-  },
47:  server: proxyTarget
48-    ? {
49:        proxy: {
50-          '/api': {
51:            target: proxyTarget,
52-            changeOrigin: false,
53:            configure(proxy) {
54:              proxy.on('proxyReq', (proxyReq) => {
55:                proxyReq.removeHeader('x-forwarded-for');
56:                proxyReq.removeHeader('x-real-ip');
57:                proxyReq.removeHeader('forwarded');
58-              });
59-            },
60-          },
61-        },
62-      }
```

=== RUN COMPLETE ===
