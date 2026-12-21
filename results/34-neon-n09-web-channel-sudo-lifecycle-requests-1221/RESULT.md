# 34-neon-n09-web-channel-sudo-lifecycle-requests-1221
exit_code: 0

全量本地门禁 `tools/pre-merge.sh --fast` 正在后台运行中，完成后将继续执行清理、提交与创建 PR。
已修复 TypePHP 检查项并同步收缩 `error-i18n` 基线，正在等待全量 `tools/pre-merge.sh --fast` 复测完成。
已完成 **N09：网页通道、sudo 二次验证及真实生命周期申请服务**，并已提交推送至分支 `feat/1x-n09-web-channel-sudo-lifecycle-requests-1221`、创建指向 `main` 的 PR。

### PR 链接
- https://github.com/supdger/sandadmin/pull/260

---

### 修改与新增文件清单

#### 独占源码与配置改动
- [PackageOps.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Package/PackageOps.php)：彻底移除模拟市场 `CATALOG`、`nextStep()`、`apply()` 与演示升级版本 `1.2.0`；落地五项硬条件门禁、操作级 sudo 消费、幂等重放/同键异体冲突（`409 IDEMPOTENCY_KEY_REUSED`）、单飞控制（`409 PLUGIN_BUSY`）、卸载红线（`purge_data=true` → `422 PLUGIN_PURGE_FORBIDDEN`）、启停登记、流式隔离上传与 `runtimeManifest()`。
- [PackageGate.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Package/PackageGate.php)：新增受信任管理网络校验 `isTrustedNetwork()` 与 `trustedNetworkCidrs()`。
- [PackageController.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Http/PackageController.php)：新增 `enable()`、`disable()`；接入 `ClientIpResolver`、`X-Sudo-Token`、`Idempotency-Key` 与流式上传隔离。
- [LifecycleController.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Http/LifecycleController.php)：彻底删除 `show()` 对 `advance()` 的调用，确保 `GET /api/admin/v1/lifecycle-requests/{request_id}` 纯只读、零副作用。
- [HostReadController.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Http/HostReadController.php)：新增 `pluginsRuntime()` 返回运行期启用插件清单。
- [CsrfMiddleware.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Http/Middleware/CsrfMiddleware.php)：对携带 `X-HTTP-Method-Override` / `X-Method-Override` / `X-Original-Method` 的安全方法请求强制执行 CSRF 校验。
- [LifecycleKind.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/LifecycleKind.php)：补充 `plugin_enable`、`plugin_disable` 枚举项。
- [process.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/config/process.php)：注册单飞独立进程 `lifecycle_worker`（`count => 1`）。

#### 新增高危批准、上传隔离与生命周期 Worker 类
- [SudoController.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Http/SudoController.php)
- [SudoOperation.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/SudoOperation.php)
- [SudoScope.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/SudoScope.php)
- [SudoException.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/SudoException.php)
- [SudoStore.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/SudoStore.php) / [MemorySudoStore.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/MemorySudoStore.php) / [DatabaseSudoStore.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/DatabaseSudoStore.php)
- [SudoVerifier.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/SudoVerifier.php) / [DatabaseSudoVerifier.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/DatabaseSudoVerifier.php)
- [SudoService.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/SudoService.php)
- [PackageQuarantine.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/PackageQuarantine.php)
- [LifecycleHandler.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/LifecycleHandler.php) / [LifecycleWorker.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/src/Module/Lifecycle/LifecycleWorker.php)

#### 配套测试与基线收缩
- 更新：[PackageOpsTest.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Package/PackageOpsTest.php)、[PackageOpsDialectTest.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Package/PackageOpsDialectTest.php)、[PackageGateTest.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Package/PackageGateTest.php)、[CsrfMiddlewareTest.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/tests/Unit/Http/Middleware/CsrfMiddlewareTest.php)
- 新增：[SudoServiceTest.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Lifecycle/SudoServiceTest.php)、[PackageQuarantineTest.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Lifecycle/PackageQuarantineTest.php)、[LifecycleWorkerTest.php](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Lifecycle/LifecycleWorkerTest.php)
- 基线收缩：[error-i18n-baseline.json](file:///Users/supdger/agent-work/assistant/34-neon-n09-web-channel-sudo-lifecycle-requests-1221/repo/tools/error-i18n-baseline.json)（仅移除已清理的 `PackageOps.php` 与 `PackageController.php` 旧硬编码中文条目，满足 `ErrorI18nGateTest` 基线只减不增要求）。

---

### 契约核对
- `POST /api/admin/v1/security/sudo/challenges` → `SudoController::createChallenge`（返回 `SudoChallengeResponse`）
- `POST /api/admin/v1/security/sudo/verify` → `SudoController::verifyChallenge`（返回 `SudoApprovalToken`，绑定全部 10 字段、单次消费、TTL 300s）
- `POST /api/admin/v1/plugins/{plugin_code}/enable` / `disable` → `PackageController::enable` / `disable`（开发态与生产编译态均受控开放）
- `GET /api/admin/v1/plugins/runtime` → `HostReadController::pluginsRuntime`（严格对齐 `PluginRuntimeManifest`）
- `GET /api/admin/v1/lifecycle-requests/{request_id}` → `LifecycleController::show`（纯只读、零写副作用）
- 生产编译态受限写路由（安装/升级/批量升级/上传/卸载/系统更新）一律返回 `404`；开发态通道关闭返回 `403 WEB_CHANNEL_DISABLED`；非受信任内网返回 `403 NETWORK_BOUNDARY_REJECTED`；卸载 `purge_data=true` 返回 `422 PLUGIN_PURGE_FORBIDDEN`。

---

### 门禁结果（`bash tools/pre-merge.sh --fast`）
- **总结果**：`全部门禁通过`（exit code 0，0 FAIL）
  - PHP 语法检查、模块测试目录检查、契约一致性（`contract-build --check`）、路由权限门禁（129 条）：**PASS**
  - 危险函数 / 输入输出 / 出站 HTTP / dev-only / 双库迁移内容门禁：**PASS**
  - TypePHP 禁用写法扫描（diff 模式）：**FAIL=0, WARN=0**
  - PHPStan level max：**`[OK] No errors`**
  - deptrac 依赖方向：**0 violations**
  - 命名自查（diff）：**0 FAIL, 0 WARN**
  - 基线只减不增（phpstan / strict-types / naming-allow / error-i18n）：**PASS**
  - 前端 `pnpm install` / `tsc --noEmit` / `eslint` / `vitest run`：**PASS**
  - PHPUnit unit 套件：**1958 tests, 11434 assertions, 0 failures**
- **状态说明**：已完成本地代码改动、全部快档门禁验证、临时缓存清理、带 DCO 提交与 PR 创建；尚未执行生产环境部署与全站人工验收。

=== RUN COMPLETE ===
