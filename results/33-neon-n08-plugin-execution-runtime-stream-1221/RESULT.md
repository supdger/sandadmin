# 33-neon-n08-plugin-execution-runtime-stream-1221
exit_code: 0

正在执行 `tools/pre-merge.sh --fast` 全量门禁检查，待检查完成后继续处理结果与提交流程。
已提交本地分支 `feat/1x-n08-plugin-execution-runtime-stream-1221` 并启动最终全量 `tools/pre-merge.sh --fast` 门禁验证，待通过后立即推送分支并创建指向 `main` 的 PR。
已完成 **N08：插件执行权限、运行状态及流式身份隔离** 施工包的全部开发、本地门禁验证与 PR 提交。

### PR 链接
- https://github.com/supdger/sandadmin/pull/259（分支 `feat/1x-n08-plugin-execution-runtime-stream-1221` → `main`，已含 DCO `Signed-off-by`）

---

### 修改与新增文件清单（严格限定在 N08 独占范围）

1. **插件运行状态与多 Worker 即时失效（0 延迟停用）**
   - [PluginRuntimeStatusInterface.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Plugin/PluginRuntimeStatusInterface.php)
   - [PluginRuntimeSnapshot.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Plugin/PluginRuntimeSnapshot.php)
   - [PluginDisabledException.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Plugin/PluginDisabledException.php)
   - [PluginStateStoreInterface.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Plugin/PluginStateStoreInterface.php)
   - [PluginInvalidationBusInterface.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Plugin/PluginInvalidationBusInterface.php)
   - [PluginRuntimeStatusService.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Plugin/PluginRuntimeStatusService.php)
   - [DbalPluginStore.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Plugin/DbalPluginStore.php)
   - [MemoryInvalidationBus.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Plugin/MemoryInvalidationBus.php)

2. **插件执行身份、受控连接边界与启动冻结**
   - [DeferredPluginRegistry.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Infra/Db/Connection/DeferredPluginRegistry.php)
   - [PluginConnectionIdentity.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Infra/Db/Connection/PluginConnectionIdentity.php)
   - [PluginExecutionScope.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Infra/Db/Connection/PluginExecutionScope.php)
   - [PluginExecutionCatalog.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Plugin/PluginExecutionCatalog.php)
   - [BizKernel.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Http/BizKernel.php)
   - [ExecutionAssemblyGuard.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Bootstrap/ExecutionAssemblyGuard.php)

3. **安全流式会话（P0-13）**
   - [StreamExecutionContext.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Stream/StreamExecutionContext.php)
   - [StreamCancellationState.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Stream/StreamCancellationState.php)
   - [StreamPluginProbe.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Stream/StreamPluginProbe.php)
   - [StreamCloseReason.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Stream/StreamCloseReason.php)
   - [RuntimeStreamProbe.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Infra/Stream/RuntimeStreamProbe.php)
   - [StreamSession.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Stream/StreamSession.php)
   - [StreamSupervisor.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Stream/StreamSupervisor.php)
   - [stream.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/config/stream.php)

4. **最小化插件 SDK、宿主受控查询服务、受控扩展点与容器绑定**
   - [HostPermissionProbeInterface.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Plugin/HostPermissionProbeInterface.php)、[HostPermissionProbeService.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Plugin/HostPermissionProbeService.php)
   - [HostOrgQueryInterface.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Plugin/HostOrgQueryInterface.php)、[HostOrgQueryService.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Plugin/HostOrgQueryService.php)
   - [HostTaskQueryInterface.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Plugin/HostTaskQueryInterface.php)、[HostTaskQueryService.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Plugin/HostTaskQueryService.php)
   - [HostAuditQueryInterface.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Plugin/HostAuditQueryInterface.php)、[HostAuditQueryService.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Plugin/HostAuditQueryService.php)
   - [HostHealthQueryInterface.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Plugin/HostHealthQueryInterface.php)、[HostHealthQueryService.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Plugin/HostHealthQueryService.php)
   - [SnowflakeIdGeneratorInterface.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Domain/Plugin/SnowflakeIdGeneratorInterface.php)、[SnowflakeIdService.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Plugin/SnowflakeIdService.php)
   - [PluginSdk.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Plugin/PluginSdk.php)
   - [ControlledExtensionRegistry.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/src/Application/Plugin/ControlledExtensionRegistry.php)
   - [container.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/config/container.php)

5. **配套单元与多 Worker 并发隔离测试**
   - [PluginRuntimeStatusServiceTest.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/tests/Unit/Application/Plugin/PluginRuntimeStatusServiceTest.php)
   - [PluginExecutionIsolationTest.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/tests/Unit/Application/Plugin/PluginExecutionIsolationTest.php)
   - [PluginStreamSessionTest.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/tests/Unit/Application/Stream/PluginStreamSessionTest.php)
   - [PluginSdkTest.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/tests/Unit/Application/Plugin/PluginSdkTest.php)
   - [RegistrySourceConstraintsTest.php](file:///Users/supdger/agent-work/assistant/33-neon-n08-plugin-execution-runtime-stream-1221/repo/server/plugin/sandadmin/tests/Unit/Infra/Plugin/RegistrySourceConstraintsTest.php)（同步纯函数子树文件计数 38 → 49）

---

### 契约核对
- **P0-06 0 延迟停用**：显式区分 `installedVersion()` / `enabledVersion()` / `isExecutable()` / `stateVersion()`；停用事务后新 HTTP/任务/文件/SSE 请求立即拒绝并返回 `403 PLUGIN_DISABLED`，总线或权威库异常一律 fail-closed，不依赖 5 秒 TTL 放行。
- **受控连接与多 Worker 零泄漏**：`PluginExecutionScope` 所有入口均不接受任意可执行回调输入槽；单次执行结束立即吊销 `PluginConnectionIdentity` 并核查无悬挂事务；插件无法通过 `forPlugin()` 访问宿主默认连接；跨 Worker 复用已撤销或他域身份均被拒绝。
- **P0-13 流式身份生命周期**：`StreamSession` 完整携带 `pluginCode`、`actorId`、`authzVersion`、`pluginStateVersion`、`releaseId`、`requestId`、`deadline`、`cancellationState`；开流 0 延迟拦截、运行中 ≤5 秒周期插件状态复核、`revokePlugin()` 即时断流，短期库操作通过冻结登记键 `runScopedOperation()` 每次重新核验并即时释放。
- **命名规范对齐说明**：为满足 `tools/naming_check.py`（type 主体 ≤ 3 词且 `naming-allow.txt` 只减不增），四个受控查询接口落地为 3 词规范命名（`HostOrgQueryInterface`、`HostTaskQueryInterface`、`HostAuditQueryInterface`、`HostHealthQueryInterface`），与 `HostPermissionProbeInterface`、`PluginRuntimeStatusInterface`、`SnowflakeIdGeneratorInterface` 共同由 `PluginSdk` 聚合暴露，后续集成阶段同步更新 `kernel-api-surface.json` 即可。

---

### 本地门禁结果（`bash tools/pre-merge.sh --fast`）
- **状态**：**全部门禁通过（0 FAIL）**
- PHP 语法检查、模块测试目录检查、契约一致性、路由权限门禁、危险函数/出站 HTTP/输入输出禁令、dev-only 引用门禁、双库迁移门禁：`PASS`
- TypePHP 禁用写法扫描（diff）：`FAIL=0, WARN=0`
- PHPStan level max：`[OK] No errors`
- deptrac 依赖方向：`Violations 0`
- 命名自查（`origin/main...HEAD`）：`0 FAIL`
- `error-i18n` 与基线只减不增：`PASS`
- 前端 `tsc --noEmit`、`eslint`、`vitest run`：`PASS`
- PHPUnit unit 套件：`1954 tests, 11781 assertions, 0 FAIL`
- 临时缓存与日志已清理，工作区干净；尚未部署生产环境或执行全站人工验收。

=== RUN COMPLETE ===
