# brain6 & sh-demo 端口与配置排查

## 1. 相关运行进程
supdger           7366   0.1  0.0 488880432   5552 s000  S+    6:41AM   0:09.89 WorkerMan: worker process  monitor none  
supdger           8016   0.0  0.2 466068480  28512 s001  S+    6:43AM   0:04.41 /Users/code/htdocs/shenghai/brain6/saiadmin-artd/node_modules/.pnpm/@esbuild+darwin-arm64@0.25.10/node_modules/@esbuild/darwin-arm64/bin/esbuild --service=0.25.10 --ping
supdger           8008   0.0  0.4 508215024  59968 s001  S+    6:43AM   0:04.59 /Users/supdger/.nvm/versions/node/v26.13.0/bin/node /Users/code/htdocs/shenghai/brain6/saiadmin-artd/node_modules/.bin/../.pnpm/vite@7.1.7_@types+node@24.8.1_jiti@2.6.0_less@4.6.7_lightningcss@1.30.1_sass@1.93.2_terser@5.44.0_tsx@4.20.6_yaml@2.9.1/node_modules/vite/bin/vite.js --open
supdger           7921   0.0  0.3 499341600  54016   ??  S     6:42AM   0:02.94 node /Users/code/htdocs/shenghai/sh-demo/sandadmin/web/node_modules/.bin/../.pnpm/vite@8.3.5_@types+node@24.19.2_jiti@2.7.0_sass@1.107.1/node_modules/vite/bin/vite.js --port 5174 --strictPort
supdger           7906   0.0  0.0 488782336   1184   ??  S     6:42AM   0:00.01 sh -c trap 'if [ "$?" -eq 130 ]; then trap - INT; kill -s INT $$; fi; trap "trap - INT; kill -s INT $$" INT' INT; node scripts/collect-plugin-pages.mjs && vite --port 5174 --strictPort
supdger           7374   0.0  0.0 488882480   6784 s000  S+    6:41AM   0:00.18 WorkerMan: worker process  plugin.saiadmin.task none  
supdger           7370   0.0  0.0 488880432   3616 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  plugin.webman.channel.server frame://0.0.0.0:2206  
supdger           7363   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7361   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7357   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7355   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7352   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7351   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7349   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7348   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7347   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7346   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7344   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7342   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7341   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7340   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7336   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7335   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7332   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7330   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7327   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7326   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7322   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7321   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.09 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7320   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.09 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7318   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7316   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7313   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7311   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7310   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7308   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7306   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7302   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7301   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7300   0.0  0.0 488882480   3680 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7299   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7298   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7297   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.07 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7296   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.09 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7295   0.0  0.0 488882480   3648 s000  S+    6:41AM   0:00.09 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7294   0.0  0.0 488882480   3648 s000  S+    6:41AM   0:00.10 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7293   0.0  0.0 488880432   3632 s000  S+    6:41AM   0:00.08 WorkerMan: worker process  webman http://0.0.0.0:8787  
supdger           7291   0.0  0.1 488879776  11968 s000  S+    6:41AM   0:00.16 WorkerMan: master process  start_file=/Users/code/htdocs/shenghai/brain6/server/start.php  
supdger           6018   0.0  0.0 488897840   5568   ??  S     6:38AM   0:00.09 WorkerMan: worker process  plugin.webman.channel.server frame://127.0.0.1:2206  
supdger           6017   0.0  0.1 488897840   8896   ??  S     6:38AM   0:00.16 WorkerMan: worker process  cache_maintenance none  
supdger           6016   0.0  0.0 488897840   5264   ??  S     6:38AM   0:00.08 WorkerMan: worker process  log_retention none  
supdger           6015   0.0  0.0 488897840   5280   ??  S     6:38AM   0:00.08 WorkerMan: worker process  recovery_delivery none  
supdger           6014   0.0  0.0 488897840   8112   ??  S     6:38AM   0:00.75 WorkerMan: worker process  task_worker none  
supdger           6013   0.0  0.0 488897840   7248   ??  S     6:38AM   0:00.76 WorkerMan: worker process  audit_relay none  
supdger           6012   0.0  0.0 488897840   6976   ??  S     6:38AM   0:14.91 WorkerMan: worker process  monitor none  
supdger           6011   0.0  0.1 488909328  14272   ??  S     6:38AM   0:00.64 WorkerMan: worker process  webman http://127.0.0.1:8787  
supdger           6005   0.0  0.1 488884048  12272   ??  S     6:38AM   0:00.14 WorkerMan: master process  start_file=/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/start.php  
supdger           4069   0.0  0.2 489402416  39904   ??  S     6:32AM   0:11.21 /opt/homebrew/opt/mysql@8.4/bin/mysqld --basedir=/opt/homebrew/opt/mysql@8.4 --datadir=/Users/code/htdocs/shenghai/sh-demo/mysql8.4/data --port=3307 --bind-address=127.0.0.1 --socket=/Users/code/htdocs/shenghai/sh-demo/mysql8.4/run/mysql.sock --pid-file=/Users/code/htdocs/shenghai/sh-demo/mysql8.4/run/mysqld.pid --log-error=/Users/code/htdocs/shenghai/sh-demo/mysql8.4/log/mysqld-error.log --mysqlx=OFF
supdger          72371   0.0  0.1 500487648   9152   ??  S    Mon12AM   0:08.55 node /private/tmp/sandadmin-web-preview/web/node_modules/.bin/../.pnpm/vite@8.3.5_@types+node@24.19.2_jiti@2.7.0_sass@1.107.1/node_modules/vite/bin/vite.js --host 127.0.0.1 --port 5173
supdger          72370   0.0  0.0 490001504   2448   ??  S    Mon12AM   0:00.01 /Users/supdger/.cache/node/corepack/v1/pnpm/12.16.1/pnpm-native exec vite --host 127.0.0.1 --port 5173
supdger          72364   0.0  0.0 489668016   2448   ??  S    Mon12AM   0:00.04 node /Users/supdger/.nvm/versions/node/v26.13.0/bin/pnpm exec vite --host 127.0.0.1 --port 5173
supdger          12111   0.0  0.0 488782000   2352   ??  S     6:54AM   0:00.00 bash /Users/supdger/agent-work/assistant/runjob.sh inspect-brain6-ports-1215

## 2. 常见开发端口监听
COMMAND     PID    USER   FD   TYPE             DEVICE SIZE/OFF NODE NAME
php        6005 supdger    6u  IPv4 0xde95817b617beb10      0t0  TCP 127.0.0.1:8787 (LISTEN)
php        6005 supdger    7u  IPv4 0xe7e5ad28f5f9c53c      0t0  TCP 127.0.0.1:2206 (LISTEN)
php        6011 supdger    6u  IPv4 0xde95817b617beb10      0t0  TCP 127.0.0.1:8787 (LISTEN)
php        6018 supdger    7u  IPv4 0xe7e5ad28f5f9c53c      0t0  TCP 127.0.0.1:2206 (LISTEN)
php        7291 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7291 supdger    7u  IPv4 0x6785d2ba3bc2423b      0t0  TCP *:2206 (LISTEN)
php        7293 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7294 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7295 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7296 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7297 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7298 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7299 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7300 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7301 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7302 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7306 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7308 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7310 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7311 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7313 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7316 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7318 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7320 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7321 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7322 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7326 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7327 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7330 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7332 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7335 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7336 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7340 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7341 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7342 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7344 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7346 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7347 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7348 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7349 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7351 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7352 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7355 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7357 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7361 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7363 supdger    6u  IPv4 0xdea6822fd5d0d834      0t0  TCP *:8787 (LISTEN)
php        7370 supdger    7u  IPv4 0x6785d2ba3bc2423b      0t0  TCP *:2206 (LISTEN)
node       7921 supdger   28u  IPv4 0xbdf63b6eff5d9a28      0t0  TCP 127.0.0.1:5174 (LISTEN)
node       8008 supdger   37u  IPv6 0x7467640bcbae39e6      0t0  TCP *:3006 (LISTEN)
node      72371 supdger   23u  IPv4 0x199a24d8c77b7dbe      0t0  TCP 127.0.0.1:5173 (LISTEN)
phpstorm  99899 supdger   52u  IPv6 0x3fcabc851a066c23      0t0  TCP 127.0.0.1:63342 (LISTEN)

## 3. brain6 目录结构
total 524376
drwxr-xr-x@ 13 supdger  staff        416 Dec 10 10:08 .
drwxr-xr-x  16 supdger  staff        512 Sep  3 00:44 ..
-rw-r--r--@  1 supdger  staff  268456210 Nov  4 00:12 设计文档.docx
-rw-r--r--@  1 supdger  staff      14340 Dec 15 06:41 .DS_Store
drwxr-xr-x@ 15 supdger  staff        480 Dec 14 23:48 .git
-rw-r--r--@  1 supdger  staff        907 Nov  4 00:04 .gitignore
drwxr-xr-x@  7 supdger  staff        224 Sep 18 02:30 .idea
drwxr-xr-x@ 91 supdger  staff       2912 Oct 29 06:31 .playwright-cli
drwxr-xr-x@  3 supdger  staff         96 Sep 10 01:27 DOC
drwxr-xr-x@  3 supdger  staff         96 Dec 10 10:08 docs
drwxr-xr-x@  2 supdger  staff         64 Oct 30 03:00 receivables
drwxr-xr-x@ 30 supdger  staff        960 Nov  4 07:45 saiadmin-artd
drwxr-xr-x@ 23 supdger  staff        736 Nov  4 07:57 server

## 4. brain6 后端端口配置
<?php
/**
 * This file is part of webman.
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the MIT-LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @author    walkor<walkor@workerman.net>
 * @copyright walkor<walkor@workerman.net>
 * @link      http://www.workerman.net/
 * @license   http://www.opensource.org/licenses/mit-license.php MIT License
 */

return [
    'event_loop' => '',
    'stop_timeout' => 2,
    'pid_file' => runtime_path() . '/webman.pid',
    'status_file' => runtime_path() . '/webman.status',
    'stdout_file' => runtime_path() . '/logs/stdout.log',
    'log_file' => runtime_path() . '/logs/workerman.log',
    'max_package_size' => 10 * 1024 * 1024
];

## 5. brain6 后端 .env (脱敏)
# 数据库配置
DB_TYPE = mysql
DB_HOST = 127.0.0.1
DB_PORT = 3306
DB_NAME = brain6
DB_USER = root
DB_PASSWORD=***REDACTED***
DB_PREFIX = 

# 缓存方式
CACHE_MODE = file

# Redis配置
REDIS_HOST = 127.0.0.1
REDIS_PORT = 6379
REDIS_PASSWORD=***REDACTED***
REDIS_DB = 0
DB_CHARSET = utf8mb4

# 验证码配置
CAPTCHA_MODE = cache

#前端目录
FRONTEND_DIR = saiadmin-artd
# JWT 密钥（HS256）
JWT_ACCESS_SECRET=***REDACTED***
JWT_REFRESH_SECRET=***REDACTED***

## 6. brain6 前端配置与代理
--- /Users/code/htdocs/shenghai/brain6/saiadmin-artd/.env ---
# 【通用】环境变量

#  版本号
VITE_VERSION = 3.0.2

# 端口号
VITE_PORT = 3006

# 应用部署基础路径（如部署在子目录 /admin，则设置为 /admin/）
VITE_BASE_URL = /

# 权限模式【 frontend 前端模式 / backend 后端模式 】
VITE_ACCESS_MODE = backend

# 跨域请求时是否携带 Cookie（开启前需确保后端支持）
VITE_WITH_CREDENTIALS = false

# 是否打开路由信息
VITE_OPEN_ROUTE_INFO = false

# 锁屏加密密钥
VITE_LOCK_ENCRYPT_KEY = s3cur3k3y4adpro
--- /Users/code/htdocs/shenghai/brain6/saiadmin-artd/.env.development ---
# 【开发】环境变量

# 应用部署基础路径（如部署在子目录 /admin，则设置为 /admin/）
VITE_BASE_URL = /

# API 请求基础路径（开发环境设置为 / 使用代理，生产环境设置为完整后端地址）
VITE_API_URL = /api

# 代理目标地址（开发环境通过 Vite 代理转发请求到此地址，解决跨域问题）
VITE_API_PROXY_URL = http://127.0.0.1:8787

# Delete console
VITE_DROP_CONSOLE = false--- /Users/code/htdocs/shenghai/brain6/saiadmin-artd/vite.config.ts ---
import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'
import path from 'path'
import { fileURLToPath } from 'url'
import vueDevTools from 'vite-plugin-vue-devtools'
import viteCompression from 'vite-plugin-compression'
import Components from 'unplugin-vue-components/vite'
import AutoImport from 'unplugin-auto-import/vite'
import ElementPlus from 'unplugin-element-plus/vite'
import { ElementPlusResolver } from 'unplugin-vue-components/resolvers'
import tailwindcss from '@tailwindcss/vite'
// import { visualizer } from 'rollup-plugin-visualizer'

export default ({ mode }: { mode: string }) => {
  const root = process.cwd()
  const env = loadEnv(mode, root)
  const { VITE_VERSION, VITE_PORT, VITE_BASE_URL, VITE_API_URL, VITE_API_PROXY_URL } = env

  console.log(`🚀 API_URL = ${VITE_API_URL}`)
  console.log(`🚀 VERSION = ${VITE_VERSION}`)

  return defineConfig({
    define: {
      __APP_VERSION__: JSON.stringify(VITE_VERSION)
    },
    base: VITE_BASE_URL,
    server: {
      port: Number(VITE_PORT),
      proxy: {
        '/api': {
          target: VITE_API_PROXY_URL,
          changeOrigin: true,
          rewrite: (path) => path.replace(new RegExp('^' + VITE_API_URL), '')
        }
      },
      host: true
    },
    // 路径别名
    resolve: {
      alias: {
        '@': fileURLToPath(new URL('./src', import.meta.url)),
        '@views': resolvePath('src/views'),
        '@imgs': resolvePath('src/assets/images'),
        '@icons': resolvePath('src/assets/icons'),
        '@utils': resolvePath('src/utils'),
        '@stores': resolvePath('src/store'),
        '@styles': resolvePath('src/assets/styles')
      }
    },
    build: {
      target: 'es2015',
      outDir: 'dist',
      chunkSizeWarningLimit: 2000,
      minify: 'terser',
      terserOptions: {
        compress: {
          // 生产环境去除 console
          drop_console: true,
          // 生产环境去除 debugger
          drop_debugger: true
        }
      },
      dynamicImportVarsOptions: {
        warnOnError: true,
        exclude: [],
        include: ['src/views/**/*.vue']
      }
    },
    plugins: [
      vue(),
      tailwindcss(),
      // 自动按需导入 API
      AutoImport({
        imports: ['vue', 'vue-router', 'pinia', '@vueuse/core'],
        dts: 'src/types/import/auto-imports.d.ts',
        resolvers: [ElementPlusResolver()],
        eslintrc: {
          enabled: true,
          filepath: './.auto-import.json',
          globalsPropValue: true

## 7. brain6 后端 start.php 与 php 版本
/opt/homebrew/bin/php
PHP 8.4.18 (cli) (built: Feb 10 2026 17:48:03) (NTS)
Copyright (c) The PHP Group
-rw-r--r--@ 1 supdger  staff  108 Aug 12 01:09 /Users/code/htdocs/shenghai/brain6/server/start.php

=== RUN COMPLETE ===
