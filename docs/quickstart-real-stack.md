# 真实全栈本地快速启动

这套工具只在本地开发使用：PostgreSQL 15 或 MySQL 8.4、Redis、Workerman 后端、零 Mock 前端都会真实运行，数据真实写入数据库。它不是生产部署方式。前端和后端端口只绑定本机 `127.0.0.1`，避免把开发登录入口暴露到局域网。

## 准备

- Docker Engine 或 OrbStack，支持 `docker compose` v2。
- 跑浏览器验收需要本机 Node.js 与 pnpm；只启动后台不需要。
- 不需要 Docker Desktop 专有功能。
- 首次构建会下载系统镜像和依赖，需要能访问镜像仓库。为减少 Docker Hub 限流，开发镜像默认使用 `mirror.gcr.io/library` 的官方镜像缓存；需要改用 Docker Hub 或私有镜像源时，先执行 `export IMAGE_REGISTRY=docker.io/library`（或你的镜像源前缀）再启动。

## 一条命令启动 PostgreSQL 15 全栈

```bash
bash tools/dev-stack/up.sh --db=pgsql
```

`pgsql` 是默认值，也可以省略 `--db=pgsql`。脚本会自动完成：

1. 生成本地随机密钥到 `tools/dev-stack/.runtime/fullstack-pgsql.env`（权限 600，不进仓库）；
2. 构建后端与前端开发镜像；
3. 启动 PostgreSQL 15 和 Redis，并等待健康检查通过；
4. 执行正式迁移 `php bin/migrate.php up --recovery-point=fullstack-dev`；
5. 写入中文企业演示数据；
6. 启动 Workerman API 与 `VITE_ENABLE_MOCKS=false` 的 Vite 前端；
7. 检查 `/health/live`、`/health/ready` 和登录页，全部通过后才输出地址。

成功后打开：

- 前端：<http://localhost:5173>
- 后端健康：<http://localhost:8787/health/ready>

演示账号已经真实落库：

| 角色 | 用户名 | 密码 |
| --- | --- | --- |
| 超级管理员 | `admin` | `SandDemo#2026` |
| 运维管理员 | `opsadmin` | `OpsDemo#2026` |
| 只读审计员 | `auditor` | `AuditDemo#2026` |

如实说明：PR #200 基线还没有真实登录、退出和按账号会话鉴权接口。当前页面只能使用“开发模式一键进入”验证真实后端和真实数据库增删改查；不能把这项当成真实登录验收通过。

## 一条命令启动 MySQL 8.4 全栈

```bash
bash tools/dev-stack/up.sh --db=mysql
```

如果已经用 PostgreSQL 启动过，请先停止，或确认本地演示数据可删后重建：

```bash
bash tools/dev-stack/up.sh --db=mysql --reset
```

`--reset` 只删除 `sandadmin-fullstack` 这个 compose 项目自己的数据卷，不会碰其他 Docker 项目。

## 停止与清理

```bash
# 只停止，保留数据
bash tools/dev-stack/down.sh --db=pgsql

# 停止并删除数据库、Redis、运行缓存数据卷
bash tools/dev-stack/down.sh --db=pgsql --volumes
```

MySQL 把 `--db=pgsql` 换成 `--db=mysql`。

## 单独重灌演示数据

正常启动时脚本已自动灌数；已初始化后重复执行会跳过，避免覆盖你后来改过的演示内容。需要手工补灌时：

```bash
docker compose --project-name sandadmin-fullstack --env-file tools/dev-stack/.runtime/fullstack-pgsql.env \
  -f deploy/compose.fullstack.yml \
  run --rm --no-deps app php /app/tools/dev-stack/seed-demo.php
```

清空业务表并重建（只保留迁移账本）：

```bash
docker compose --project-name sandadmin-fullstack --env-file tools/dev-stack/.runtime/fullstack-pgsql.env \
  -f deploy/compose.fullstack.yml \
  run --rm --no-deps app php /app/tools/dev-stack/seed-demo.php --reset --env=local
```

`--reset` 必须显式搭配 `--env=local` 或 `--env=dev`；如果 `APP_ENV` 是生产环境会直接拒绝。

## 跑真实浏览器验收

先确认全栈已启动，再执行：

```bash
bash e2e/fullstack/run.sh
```

改过端口时，用 `FULLSTACK_BASE_URL` 和 `FULLSTACK_BACKEND_URL` 指到实际地址。

验收内容：

- 后端数据库、Redis、迁移就绪；
- 页面没有 MSW service worker 接管；
- 通过开发入口进入后台；
- 新增公告、编辑公告、强制整页刷新，确认数据仍在（真实落库）；
- 记录 `/api/auth/login` 与 `/api/auth/logout` 当前状态；
- “真实登录、权限拦截、退出后旧会话失效”在 PR #200 基线会明确跳过，不假装通过；等统一会话底座合入后同一项会自动执行。

如果本机没有 Playwright 浏览器，可先执行：

```bash
cd e2e/fullstack
pnpm exec playwright install chromium
```

也可以用系统 Chrome：

```bash
CHROME_PATH=/path/to/chrome bash e2e/fullstack/run.sh
```

## 启动失败怎么定位

脚本任何一步失败都会退出非零，并自动打印 `db`、`redis`、`app`、`web` 最近日志。也可以手工看：

```bash
docker compose --project-name sandadmin-fullstack --env-file tools/dev-stack/.runtime/fullstack-pgsql.env \
  -f deploy/compose.fullstack.yml logs --tail=200 db redis app web
```

## 开发登录为什么仍能满足本机门禁

后端开发登录门禁要求“真实回环直连”。本编排让 Vite 容器通过标准 Compose 的 `network_mode: service:app` 共用后端网络命名空间，前端代理直接连 `127.0.0.1:8787`；后端看到的是真实本机回环连接，不用伪造来源，也没有改业务源码。外部端口只绑定 `127.0.0.1`。
