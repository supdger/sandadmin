# RESULT — rate-limit-2-3-1129

## 模型与 base

- 主代理实际模型：`swe-2-1-high`（SWE-2.1 High）。
- 子代理：未使用；没有另开下级会话。
- 开工及推送前核到的 `origin/main`：`c4533e700dab85270ee23dc36c2a50476b9f53c8`。
- 交付分支 HEAD：`644733c0d2bac9bf102d1f889bbaeab9fd41bc64`。

## 做了什么

- 新增共享固定窗口限流端口 `RateLimitStore` / `RateLimitDecision`。
- 新增数据库驱动 `DatabaseLimitStore`：复用既有 `sand_system_auth_throttle`，不新建编号表；subject 哈希前带 `rate-limit` 命名空间；单条 PostgreSQL upsert 原子完成窗口重置与计数。
- 新增 Redis 驱动 `RedisLimitStore`：`INCR + EXPIRE + PTTL` Lua 脚本同事务语义执行，跨 worker/实例共享计数；键只存摘要。
- 新增 `RateLimitMiddleware` 并插入全局中间件链：先计公开面全局 IP 桶；登录/找回再计登录 IP 桶与规范化账号桶；验证码按端点单独计 IP 桶；OPTIONS 不计数。
- 覆盖现有 `/core/login`、`/core/captcha`，并预留 `/api/auth` / `/api/admin/v1/auth` 登录、验证码、找回路径。健康探针 `/health/live`、`/health/release` 按契约必须不依赖 DB/Redis，未纳入计数面。
- 429 使用契约错误码 `RATE_LIMITED`，带 `Retry-After` 和 request_id；契约错误目录及 20 个生成产物已用 `php tools/contract-build` 重建。存储不可用时当前安全敏感批次 fail-closed 为 503。
- 账号失败软阈值、验证码票据、锁定链未做，仍属后续登录链任务；连接复用、就绪检查、MySQL 方言、CI 改动未做。
- `dev-login` 路径最初曾列入计数面，但因生产源码 dev-only 引用门禁，最终从生产中间件移除；不通过豁免绕过门禁。

## 验证命令与结果

- `php tools/contract-build`：退出码 0，`PASS 契约构建完成（20 个产物，103 个 operation）`。
- `php tools/contract-build --check`：退出码 0，`PASS 产物与契约源一致`。
- `cd server && vendor/bin/phpstan analyse --no-progress`：退出码 0，无错误。
- `cd server && vendor/bin/phpunit --testsuite contract`：退出码 0，257 tests / 645 assertions / 103 incomplete（生成骨架按仓库既有状态 incomplete）。
- `cd server && vendor/bin/phpunit tests/Unit/Http/Middleware/RateLimitMiddlewareTest.php`：退出码 0，8 tests / 26 assertions。
- `cd server && vendor/bin/phpunit tests/Unit/Infra/Security/RedisLimitStoreTest.php`：退出码 0，3 tests / 13 assertions。
- `cd server && vendor/bin/phpunit tests/Unit/Application/Security/ClientIpBucketTest.php`：退出码 0。
- `cd server && SAND_TEST_DB_URL='pgsql://iso1129_pg_rw:[REDACTED]@127.0.0.1:25443/iso1129pg' vendor/bin/phpunit tests/Integration/Infra/Security/DatabaseLimitStoreTest.php`：退出码 0，2 tests / 18 assertions，包含跨进程原子固定窗口验证。
- `tools/pre-merge.sh --fast`：退出码 0，最终输出 `全部门禁通过`。其中前端 125 个测试文件、536 passed / 2 skipped；PHPUnit unit 1035 tests / 7967 assertions；契约一致性、路由权限、危险函数、输入输出、出站 HTTP、dev-only、TypePHP、strict types、PHPStan、deptrac、命名、基线只减不增均通过。
- 证据文件在 `/Users/supdger/agent-work/assistant/rate-limit-2-3-1129/evidence/`。

## 修复单

- URL：https://github.com/supdger/sandadmin/pull/137
- state：`OPEN`
- mergedAt：`null`
- mergeCommit：`null`
- base：`main`
- head：`feat/rate-limit-login-public-1129`
- head 完整 SHA：`644733c0d2bac9bf102d1f889bbaeab9fd41bc64`
- 差异范围：`contract/openapi.yaml`、`server` 限流配置/中间件/端口/双驱动/测试、契约生成产物、`web/src/api/v1/contract.generated.ts`；35 files changed，1077 insertions / 24 deletions。

## 数据库与发布边界确认

- 是否碰现有业务库或旧任务库：否。
- 是否清空过非本任务新建的库：否。
- 是否停止或清空两套隔离库：否。
- 是否使用隔离库：只使用 PostgreSQL `127.0.0.1:25443` / `iso1129pg` 跑集成验证；口令只从既有收紧权限 secret 文件读取，未写入仓库或 RESULT 明文。未使用 MySQL 隔离库。
- 是否合并 PR：否。
- 是否发布/出生产包：否。
- 是否 force push / reset --hard / --no-verify / git add -A：均否。

## 限制与卡点

- Redis 驱动有单元测试和脚本形状/窗口语义验证，但本机及隔离环境没有可用 Redis 实例，未做真实 Redis 集成验证。
- 数据库驱动是当前 PostgreSQL-only 主线实现；MySQL 方言明确未做。
- `sand_system_auth_throttle` 表注释提到清库任务，但仓库当前没有对应清理任务；本 PR 未新增后台清理任务。固定窗口过期后不会再被计数命中，但历史行仍需后续清理机制处理。
