# Antigravity Neon 修复报告（PR #221 + PR #233 P0/P1）

- 模型：gemini-4-neon-medium | RC=0 | 耗时=1405s

正在运行 PR #221 的 `tools/pre-merge.sh --fast` 门禁检查，待完成后根据结果处理依赖与任何门禁项。
已安装 PHP 依赖并重新启动 PR #221 的完整 `tools/pre-merge.sh --fast` 门禁检查，等待执行完成。
已修复 PHPStan 类型告警与 `StandaloneNodeCommand` 目标身份参数，正在运行完整的 `tools/pre-merge.sh --fast` 门禁检查。
已完成 PR #233 全部安全修复及前后端测试补齐，正在运行 `tools/pre-merge.sh --fast` 与 `admin-web` 构建验证。
已清理硬编码中文文案与 PHPStan 冗余断言，正在重跑 PR #233 的全套 `tools/pre-merge.sh --fast` 与 `admin-web` 构建验证。
已将远端 PR #233 的最新契约更新（`X-Setup-Token` 与 `SETUP_TOKEN_INVALID`）合入并完成对齐，正在重跑全套 `tools/pre-merge.sh --fast` 与 `admin-web` 构建验证。
已清理合并残留并保留完整安全修复与远端最新契约，正在运行 `tools/pre-merge.sh --fast` 与 `admin-web` 构建验证。
已完成 PR #221 与 PR #233 全部审计阻断项的修复、回归测试补齐、门禁验证与分支推送，且已清理全部临时文件（工作区干净，未合并 PR）。

---

### 1. PR #221（分支 `refactor/1x-webman-host-and-plugin-1218`）

- **新 Commit SHA**：`18e63b83b0defa48df42bceea61dd1b36951de86`（已推送至 `origin/refactor/1x-webman-host-and-plugin-1218`）
- **修复内容**：
  1. **P0-01（独立发布包最小安装后验证码 503）**：新增正式发布包可用的单机发号命令 [StandaloneNodeCommand.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Infra/Id/StandaloneNodeCommand.php)，在 [IdGeneratorGuard.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Bootstrap/IdGeneratorGuard.php)、[InstallEnvironment.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/app/command/InstallEnvironment.php) 与 `sand:doctor` 中统一 `SAND_IDGEN_ALLOCATION_MODE=standalone` 校验口径（严格限定 `APP_ENV!=production`、`SANDADMIN_INSTANCES=1` 且禁止混配集群键）。
  2. **P0-02（两套管理员初始化实现冲突）**：删除重复的 `InstallAdmin.php`，将 [SandInstallCommand.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/app/command/SandInstallCommand.php) 与 `sand:init-admin` 统一收敛至内核权威服务 [AdminInitializer.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Module/Auth/AdminInitializer.php)（12 位口令强度 + 弱口令表、`super` 角色绑定、保留首次 `setup_complete_time`，并通过单行安装记录 `FOR UPDATE` 保证双库并发原子性）。
  3. **P0-03（数据库恢复后发号器与存量编号策略不一致）**：在 [LegacyIdPolicy.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Infra/Id/LegacyIdPolicy.php) 增加 `isReady()`，在 [LegacyIdGuard.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Bootstrap/LegacyIdGuard.php) 与 [IdGeneratorGuard.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Bootstrap/IdGeneratorGuard.php) 实现发号许可与存量编号策略同步重试恢复，并在 [ReadinessChecker.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Infra/Health/ReadinessChecker.php) 同步校验两者就绪态。
- **本地验证结果**：
  - `tools/pre-merge.sh --fast`：**全部门禁通过**（PHPStan level max 0 errors、deptrac 0 violations、dev-only/TypePHP/契约/命名门禁全过）
  - PHPUnit unit 套件：**1,758 tests / 10,526 assertions 全部通过**（含新增 `standalone`、恢复一致性与 `AdminInitializer` 回归单测）
  - 集成测试与生产部署人工验收受限于当前无外部数据库环境，未在本地执行。

---

### 2. PR #233（分支 `feat/1x-web-install-wizard-1219`）

- **新 Commit SHA**：`2b9763f6b2c1b9a04dbd8987ee51c9c7e9358351`（已推送至 `origin/feat/1x-web-install-wizard-1219`，含安全修复主提交 `5b454fc5` 及远端 `X-Setup-Token` / `SETUP_TOKEN_INVALID` 契约对齐）
- **修复内容**：
  1. **P0-01（Fail-Open 远程重装接管）**：[SetupService.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Module/Setup/SetupService.php) 只要存在 `.env` 或进程环境已配 `DB_HOST`/`DB_URL`/`SAND_CRYPTO_KEY` 且数据库不可达，一律 fail-closed 返回 `503 DEPENDENCY_UNAVAILABLE` 拒绝重装；`isInstalled()` 在有 `install.lock` 或既有配置时直接返回 `true`，彻底消除 `SpaFallback` 每次匿名 GET 建裸 PDO 的 DoS 面；[SandInstallCommand.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/app/command/SandInstallCommand.php) 同步写入 `runtime/install.lock`（0600）。
  2. **P0-02（未认证 SSRF + 任意路径文件探测）**：新增一次性安装令牌 [SetupToken.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Module/Setup/SetupToken.php)、启动守卫 [SetupTokenGuard.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Bootstrap/SetupTokenGuard.php)（未安装时生成 0600 `runtime/setup.token` 并打印到终端，装完立即销毁）与文件锁 IP 限流器 [SetupRateLimiter.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Module/Setup/SetupRateLimiter.php)，在 [SetupController.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Http/SetupController.php) 强制拦截（无效令牌 `403 SETUP_TOKEN_INVALID`，超限 `429 RATE_LIMITED` + `Retry-After`）；禁止网页端传入 `db_tls_ca`/`db_tls_cert`/`db_tls_key` 及 `verify-full`；对外错误完全脱敏，严禁回显 PDO/OpenSSL 原始异常。
  3. **P1-01（信任 Origin 头写入 `SAND_SITE_ORIGIN`）**：移除从 HTTP `Origin` 请求头推导，改为安装表单显式填写 `site_origin`（前端 [InstallPage.tsx](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/admin-web/src/pages/install/InstallPage.tsx) 用 `window.location.origin` 预填供人工确认），后端严格按 `CsrfConfig::parseStrictOrigin()` 校验。
  4. **P1-02（覆盖既有密钥 + 绕过弱口令表）**：[SetupEnvironment.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Module/Setup/SetupEnvironment.php) 在既有 `.env` 上增量合并，保留合法 `SAND_CRYPTO_KEY`/`DB_CURSOR_HMAC_KEY`/`REDIS_*` 等部署键；删除重复的 `InitialAdmin.php`，直接复用内核 [AdminInitializer.php](file:///Users/supdger/agent-work/assistant/07-neon-fix-pr221-pr233-p0-1219/repo/server/plugin/sandadmin/src/Module/Auth/AdminInitializer.php)（12 位口令 + 弱口令表 + `super` 角色绑定）。
- **本地验证结果**：
  - `tools/pre-merge.sh --fast`：**全部门禁通过**（PHPStan level max 0 errors、deptrac 0 violations、error-i18n 通过、PHPUnit unit 1,783 tests 全过）
  - `admin-web`：`pnpm typecheck`、`pnpm lint`、`pnpm test`、`pnpm build` **全部通过**（`dist/` 产物已清理）。

=== RUN COMPLETE ===
