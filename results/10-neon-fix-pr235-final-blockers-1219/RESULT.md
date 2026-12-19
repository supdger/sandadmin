# Antigravity Neon 终审收口修复报告（PR #235）

- 模型：gemini-4-neon-medium | RC=0 | 耗时=590s

正在等待 `tools/pre-merge.sh --fast` 执行完成，拿到完整门禁结果后继续收尾与提交。
已在 `release/1x-sandai-ready-1219` 分支完成全部 5 项安全修复，并以 DCO 提交推送至 `origin/release/1x-sandai-ready-1219`（未合并 PR，未改写历史）。

### 新 Commit SHA
- `a38bc50de2e2a074aa7de7c8ad5c2a83b4857ba3`（短码 `a38bc50d`）

---

### 5 项修复改动摘要

1. **彻底清退全部律序（`lvxu`）业务代码残留**
   - 删除 `server/plugin/lvxu/` 整个目录（18 个文件）及 [.gitattributes](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/.gitattributes) 对应条目。
   - 删除 `admin-web/src/pages/lvxu/`、`admin-web/src/plugins/lvxu/`、`admin-web/src/routes/modules/lvxu.tsx`、`admin-web/src/routes/modules/lvxu.test.ts`、`admin-web/src/i18n/locales/zh-CN/lvxu.ts`，移除 [paths.ts](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/admin-web/src/routes/paths.ts) 中 `PATH_LVXU_WORKBENCH`，并将 [knowledge.ts](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/admin-web/src/i18n/locales/zh-CN/knowledge.ts)、[adminKnowledge.ts](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/admin-web/src/mocks/handlers/adminKnowledge.ts) 及前端测试中的律序示例全部中性化。
   - 重跑 `php tools/contract-build`（26 个产物，129 个 operation），彻底清除 [PermissionRegistry.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/src/Contract/Generated/PermissionRegistry.php)、[plugin-routes.generated.json](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/config/plugin-routes.generated.json)、[contract.generated.ts](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/admin-web/src/api/v1/contract.generated.ts) 等全部契约产物中的律序业务项。
   - `git ls-tree -r --name-only HEAD server/plugin/lvxu` 返回为空；`admin-web/` 下零律序引用。

2. **修复 `--reconfigure` 静默更换既有密钥**
   - [InstallEnvironment.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/app/command/InstallEnvironment.php) 为 `defaultEnv()` 透传 `$existing` 与 `$siteOrigin`，并新增 `reconfigureEnv()` 读取既有 `.env` 做增量合并。
   - [SandInstallCommand.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/app/command/SandInstallCommand.php) 在 `--reconfigure` 时调用 `InstallEnvironment::reconfigureEnv()`，保留合法既有 `SAND_CRYPTO_KEY`、`DB_CURSOR_HMAC_KEY` 及其他部署键，读取既有 `.env` 失败时直接中止避免覆盖。
   - [SetupEnvironment.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/src/Module/Setup/SetupEnvironment.php) 对齐 `EnvKeyProvider` 密钥版本格式（支持 `v2=...` 等轮换后合法主密钥保留与校验）。
   - 在 [InstallEnvironmentTest.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/tests/Unit/App/Command/InstallEnvironmentTest.php) 补充 `testReconfigureEnvPreservesExistingSecretsAndDeploymentKeys`。

3. **收敛公开状态接口的匿名数据库探测**
   - [SetupService.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/src/Module/Setup/SetupService.php) 的 `status()` 优先依据 `runtime/install.lock` 直接返回已安装状态（`admin_exists: null`），不再连接数据库；新增 `needsDbProbe()` 标识未落锁且存在既有配置的探测场景。
   - [SetupController.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/src/Http/SetupController.php) 新增 `guardDbProbe()`，在 `status()` 与 `envCheck()` 命中未落锁且存在既有配置时强制执行 IP 限流（429 + `Retry-After`）与一次性安装令牌校验（403 `SETUP_TOKEN_INVALID`），阻断匿名数据库探测。
   - 在 [SetupServiceTest.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/tests/Unit/Module/Setup/SetupServiceTest.php) 与 [SetupControllerTest.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/tests/Unit/Http/SetupControllerTest.php) 补充回归单测。

4. **统一 12 位口令按字符数校验**
   - [AdminInitializer.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/src/Module/Auth/AdminInitializer.php) 与 [SetupService.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/src/Module/Setup/SetupService.php) 将 `strlen($password) < 12` 统一改为 `mb_strlen($password, 'UTF-8') < 12`。
   - 在 [AdminInitializerTest.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/tests/Unit/Module/Auth/AdminInitializerTest.php) 与 [SetupServiceTest.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/tests/Unit/Module/Setup/SetupServiceTest.php) 补充多字节中文口令（8 字符/16 字节拒绝、12 字符放行）回归单测。

5. **知识库集合列举补齐统一脱敏与审计**
   - [AiAdminController.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/src/Module/Ai/AiAdminController.php) 的 `collections()` 补齐入参脱敏摘要、返回前统一 `AiRedactor::redactArray()` 脱敏，以及与 `searchKnowledge()` 同口径的 `knowledge_collections` 成功（`succeeded`）与拒绝（`rejected` + `PERMISSION_DENIED`）审计事件。
   - 在 [AiSecurityRegressionTest.php](file:///Users/supdger/agent-work/assistant/10-neon-fix-pr235-final-blockers-1219/repo/server/plugin/sandadmin/tests/Unit/Module/Ai/AiSecurityRegressionTest.php) 补充集合返回脱敏及成功/拒绝审计断言。

---

### 本地验证结果
- **契约构建**：`php tools/contract-build` → `PASS`（26 个产物，129 个 operation）。
- **PHPUnit Unit 全套**：`1929 tests, 11278 assertions, 0 failures, 0 errors`（通过）。
- **PHPStan level max**：隔离临时目录运行 `vendor/bin/phpstan analyse -c plugin/sandadmin/phpstan.neon.dist --memory-limit=512M` → `[OK] No errors`（1099/1099 文件）。
- **TypePHP 检查**：`php -d memory_limit=512M tools/typephp_check.php --diff origin/main` → `FAIL=0 WARN=0 豁免=0`。
- **命名门禁**：`naming_check.py code --diff -` 与 `naming_check.py terms tools/naming-terms.tsv --diff -` → 全部通过（0 违规）。
- **`tools/pre-merge.sh --fast`**：PHP 语法、模块测试目录、契约一致性、路由权限门禁、危险函数/输入输出/出站原语扫描、测试完整性与豁免基线、数据库目标 fail-closed、dev-only 引用、双库迁移门禁、strict types、PHPUnit 全部通过；其中 `typephp_check` 因本机默认 128M 内存限制 OOM（已用 512M 单独确认 `FAIL=0`），`phpstan` 因共享 `/var/folders/.../T/phpstan` 旧 worktree 缓存报错（已用隔离 `TMPDIR` 单独确认 0 errors）。
- **前端 `admin-web` 检查**：本机未安装 `node`/`pnpm`，未在本地执行前端 `typecheck/lint/test/build`，需由 CI 流水线补验。
- **工作区清理**：已删除 `server/plugin/sandadmin/.phpunit.cache/`，`git status` 干净；本次仅完成代码修复、本地后端门禁与推送，未执行生产部署与人工全站验收。

=== RUN COMPLETE ===
