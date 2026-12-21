# Antigravity Neon 收口修复报告（PR #235 最后 2 个 P1）

- 模型：gemini-4-neon-medium | RC=0 | 耗时=509s

PR #235 剩余 2 项 P1 边界已修复、通过本地测试与静态检查，并带 DCO 署名推送至 `origin/release/1x-sandai-ready-1219`。

### 提交信息
- **分支**：`release/1x-sandai-ready-1219`
- **Commit SHA**：`02e511068ffa13f57f6e50385d38c4cb46104b76`（`fix(setup): preserve Dotenv secret refs and unblock interrupted install recovery`）
- **当前状态**：已改过文件、本地检查/单测/构建通过、已提交并推送（未进行线上生产部署与人工验收）。

### 修复要点

#### P1-1：重配置遇 Dotenv 变量引用不再静默换钥
- [SetupEnvironment.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/src/Module/Setup/SetupEnvironment.php)：
  - 新增 `parseDotenvFile()`，使用与运行期一致的 `vlucas/phpdotenv`（`Parser` + `Loader` + 只读进程环境 Adapter + `ArrayAdapter`）按 Dotenv 语义展开 `.env` 中的 `${VAR}` 变量引用，不污染当前进程环境。
  - 在 `defaultEnv()` 中通过 `resolveExistingSecret()` 与 `expandDotenvReferences()` 校验 `SAND_CRYPTO_KEY` 与 `DB_CURSOR_HMAC_KEY`：仅当既有密钥缺失/为空时生成随机密钥；已有非空值按 Dotenv 语义展开后校验，**展开失败、引用未定义、单引号字面量或格式非法时一律抛出 `\RuntimeException` 中止重配置**，严禁静默换钥。
- [InstallEnvironment.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/app/command/InstallEnvironment.php)、[SetupService.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/src/Module/Setup/SetupService.php)、[error_detail.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/resource/translations/zh_CN/error_detail.php)：
  - `reconfigureEnv()` 与 `SetupService::existingEnv()`/`adminExists()` 改用 `parseDotenvFile()`；`SetupService::install()` 在落盘前捕获既有密钥校验异常并返回 422 中文提示（`setup_env_existing_secret_invalid`）。

#### P1-2：打通安装中断后网页令牌恢复路径（保持 fail-closed）
- [SetupService.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/src/Module/Setup/SetupService.php)：暴露 `hasInstallLock()` 与 `hasExistingConfig()`，清晰区分「已落锁完成安装」与「已有配置但未落锁（待恢复）」。
- [SetupTokenGuard.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/src/Bootstrap/SetupTokenGuard.php)：仅在存在 `install.lock` 或确认库内已有超管（`admin_exists === true`）时销毁令牌；安装中断态（`admin_exists === false`）保留/确保一次性安装令牌；数据库暂不可达（`admin_exists === null`）时 fail-closed 既不销毁既有恢复令牌也不新签令牌。
- [SpaFallback.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/src/Http/SpaFallback.php)：`serveIndex()` 增加 `$allowInstallRecovery`（由 `$setup->needsDbProbe()` 注入），在未落锁且已有配置时放行 `GET /install` 供持令牌恢复，不触发任何匿名探库；落锁后继续 302 跳转 `/login`。
- [install.ts](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/admin-web/src/api/install.ts)、[InstallPage.tsx](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/admin-web/src/pages/install/InstallPage.tsx)、[zh-CN/install.ts](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/admin-web/src/i18n/locales/zh-CN/install.ts)：
  - `getInstallStatus(setupToken?)` 与 `getEnvironmentCheck(setupToken?)` 在 GET 请求头携带 `X-Setup-Token`。
  - `InstallPage` 在状态/环境检查收到 `SETUP_TOKEN_INVALID` 时展示令牌恢复表单，验证后自动沿用该令牌完成环境检查、数据库测试、管理员创建并落锁。

### 修改与新增文件清单（共 16 个）
- 后端源码：
  - [SetupEnvironment.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/src/Module/Setup/SetupEnvironment.php)
  - [SetupService.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/src/Module/Setup/SetupService.php)
  - [SetupTokenGuard.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/src/Bootstrap/SetupTokenGuard.php)
  - [SpaFallback.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/src/Http/SpaFallback.php)
  - [InstallEnvironment.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/app/command/InstallEnvironment.php)
  - [error_detail.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/resource/translations/zh_CN/error_detail.php)
- 前端源码：
  - [install.ts](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/admin-web/src/api/install.ts)
  - [InstallPage.tsx](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/admin-web/src/pages/install/InstallPage.tsx)
  - [install.ts (zh-CN)](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/admin-web/src/i18n/locales/zh-CN/install.ts)
- 回归测试：
  - [SetupEnvironmentTest.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/tests/Unit/Module/Setup/SetupEnvironmentTest.php)
  - [InstallEnvironmentTest.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/tests/Unit/App/Command/InstallEnvironmentTest.php)
  - [SetupTokenGuardTest.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/tests/Unit/Bootstrap/SetupTokenGuardTest.php)（新增）
  - [SpaFallbackTest.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/tests/Unit/Http/SpaFallbackTest.php)
  - [SetupControllerTest.php](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/server/plugin/sandadmin/tests/Unit/Http/SetupControllerTest.php)
  - [install.test.ts](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/admin-web/src/api/install.test.ts)（新增）
  - [InstallPage.test.tsx](file:///Users/supdger/agent-work/assistant/12-neon-fix-pr235-p1-edge-cases-1220/repo/admin-web/src/pages/install/InstallPage.test.tsx)

### 实测验证结果
- 定向 PHPUnit（Setup / InstallEnvironment / SetupController / SpaFallback / SetupTokenGuard）：`78 tests, 354 assertions` 全部通过。
- 全量 PHPUnit Unit（`plugin/sandadmin/tests/Unit`）：`1940 tests, 11342 assertions` 全部通过（0 failures, 0 errors）。
- PHPStan（`vendor/bin/phpstan analyse -c plugin/sandadmin/phpstan.neon.dist --memory-limit=1G`）：`1100/1100 [OK] No errors`。
- `admin-web` Vitest（`src/api/install.test.ts` + `src/pages/install/InstallPage.test.tsx`）：`2 files, 12 tests` 全部通过。
- `admin-web` `pnpm typecheck`、`pnpm lint`、`pnpm build`：全部退出码 `0` 通过。

=== RUN COMPLETE ===
