# 36c-neon-n07-lifecycle-executor-recovery-1221
exit_code: 0

正在运行 `tools/pre-merge.sh --fast` 全量本地门禁验证，待结果返回后继续提交与复核。
已提交 N07 全部改动，正在对 `origin/main...HEAD` 差异运行完整 `tools/pre-merge.sh --fast` 门禁，待结果返回后继续清理与创建 PR。
已将 `LifecycleJob` 统一重命名为 `LifecycleTask` 以满足词表命名规则，正在重跑最终版 `tools/pre-merge.sh --fast` 全门禁验证。
N07 插件生命周期唯一执行器与恢复系统已完成实现、本地全门禁验证并创建指向 `main` 的 PR。

### PR 链接
- **PR #264**：https://github.com/supdger/sandadmin/pull/264
- 分支：`feat/1x-n07-lifecycle-executor-recovery-1221` → `main`（提交 `41177bb`，含 DCO `Signed-off-by`）

---

### 改动清单（严格限定在 N07 独占文件范围，零越界）

**修改的独占文件**
- [PackageExecutor.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php)：升级为唯一生命周期执行器，支持 `install`、`installAndEnable`、`upgrade`、`enable`、`disable`、`uninstall`（D03 红线）、保留数据重装、`purgeOffline`、`claimAndExecute`、`recover` 与 `status`。
- [PackageJournal.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/PackageJournal.php)：升级为关联申请单（`request_public_id`/`fence_token`）、文件落盘回执、迁移回执、装配回执与 `unconfirmed_residue` 的持久恢复日志，新增结构化 `rollbackDetailed()`。
- [PluginRegistry.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/PluginRegistry.php)：保持基础 4 方法向后兼容，指向扩展契约 `LifecycleRegistry`。
- [DbalPluginRegistry.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/DbalPluginRegistry.php) & [MemoryPluginRegistry.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/MemoryPluginRegistry.php)：实现 `LifecycleRegistry`，支持 7 态状态机、0 延迟 `enabledVersion()`/`isExecutable()`、事务内 `state_version` 递增与 `sand_system_plugin_object` 对象所有权登记（DBAL 版同时兼容 0001 基线表与 N01 扩展表）。
- [package-ops](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/tools/package-ops)：新增 `install-enable`、`enable`、`disable`、`status [--json]`、`claim`，修正 `recover` 默认连接真实数据库账本。

**新增类与测试**
- 7 态与所有权：[PluginState.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/PluginState.php)、[PluginRuntimeState.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/PluginRuntimeState.php)、[PluginRecord.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/PluginRecord.php)、[OwnershipRecord.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/OwnershipRecord.php)、[LifecycleRegistry.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/LifecycleRegistry.php)、[LifecycleException.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/LifecycleException.php)
- 冻结锁顺序与租约：[LifecycleLease.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/LifecycleLease.php)、[LifecycleLeasePort.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/LifecycleLeasePort.php)、[DbalLeasePort.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/DbalLeasePort.php)、[MemoryLeasePort.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/MemoryLeasePort.php)、[LifecycleLockGuard.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/LifecycleLockGuard.php)
- 统一申请队列：[LifecycleTask.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/LifecycleTask.php)、[LifecycleQueue.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/LifecycleQueue.php)、[DbalLifecycleQueue.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/DbalLifecycleQueue.php)、[MemoryLifecycleQueue.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/MemoryLifecycleQueue.php)
- N02/N05/N06 适配与离线清理：[MigrationPort.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/MigrationPort.php)、[MigrationReceipt.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/MigrationReceipt.php)、[AssemblyPort.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/AssemblyPort.php)、[AssemblyReceipt.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/AssemblyReceipt.php)、[ContractAssemblyPort.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/ContractAssemblyPort.php)、[PackageCompatGate.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/PackageCompatGate.php)、[PurgeApproval.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/src/Module/Package/PurgeApproval.php)
- 单元与故障注入测试：[LifecycleExecutorFaultTest.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Package/LifecycleExecutorFaultTest.php)、更新 [PackageExecutorTest.php](file:///Users/supdger/agent-work/assistant/36c-neon-n07-lifecycle-executor-recovery-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Package/PackageExecutorTest.php) 校验 D03 红线。

---

### 契约核对
1. **7 态状态机与 0 延迟停用（P0-04 / P0-06）**：`installing`/`disabled`/`enabled`/`upgrading`/`uninstalling`/`uninstalled`/`broken` 严格按状态图迁移；`installedVersion()` / `enabledVersion()` / `isExecutable()` 显式分离，停用后立即不可执行。
2. **冻结锁顺序（P0-03）**：强制 `L0 幂等 -> L1 单飞 -> L2 租约 -> L3 迁移锁 -> 释放 L3 -> L4 发布切换 -> 复核 L2 -> 释放 L2`，租约丢失立即返回 `LIFECYCLE_LEASE_LOST` 且绝不激活制品。
3. **回执、双库失败边界与真实恢复（P0-02 / P0-04）**：PG 事务回滚可自动清理恢复；MySQL DDL 隐式提交产生的 `unconfirmed_residue` 标记 `broken` + 保留 journal，`recover()` 绝不报告成功（持续返回 `PLUGIN_RECOVERY_REQUIRED`）。
4. **D03 卸载保留数据与 P0-08 离线清理**：普通卸载携带非 `keep` 策略一律返回 `PLUGIN_PURGE_FORBIDDEN`；`purgeOffline()` 校验全部 10 条硬条件，严禁按前缀推导删表、严禁先删账本，中途失败置 `broken` + `PLUGIN_RECOVERY_REQUIRED`。

---

### 门禁结果（本地实测）
执行 `bash tools/pre-merge.sh --fast`（隔离 `TMPDIR` 避免跨工作区 PHPStan 缓存干扰）：**退出码 0，全部门禁通过**
- PHP 语法检查、模块测试目录检查、契约一致性、路由权限门禁、安全扫描、测试完整性、数据库目标回归、dev-only 引用、双库迁移检查、strict types：**PASS**
- TypePHP diff 扫描：**0 FAIL**
- PHPStan level max：**`[OK] No errors`**
- deptrac：**`Violations 0`**
- 命名自查（`code` / `notes` / `terms`）与基线只减不增（含 `error-i18n`）：**0 FAIL**
- 前端三道（`pnpm install` / `tsc` / `eslint` / `vitest`）：**PASS**
- PHPUnit unit 套件：**`1952 tests, 11542 assertions` 全部通过**

> 现状说明：以上为本地代码改动、静态/单元测试门禁与 PR 提交；真实 PostgreSQL/MySQL 双库集成矩阵（`--full`）、生产部署与全站人工验收待与 N01/N02/N03/N05/N06 合龙后按发布流水线执行。

=== RUN COMPLETE ===
