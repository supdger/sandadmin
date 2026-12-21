# 28-neon-n03-lifecycle-locks-leases-1221 执行结果

- 模型：gemini-4-neon-medium | 退出码：0 | 耗时：864s | 基线：origin/main
- 分支：feat/1x-n03-lifecycle-locks-leases-1221（HEAD: a2777a3）
- PR：https://github.com/supdger/sandadmin/pull/252

## Neon 报告

已完成 N03 全部代码与并发故障测试的编写并完成本地提交，正在等待完整 `tools/pre-merge.sh --fast` 门禁执行完成。
检测到并行工作区共享 PHPStan 系统临时缓存导致冲突，已使用隔离 `TMPDIR` 重新执行完整 `tools/pre-merge.sh --fast` 门禁，正在等待全部绿灯结果。
施工包 **N03（生命周期锁、租约与并发协议）** 已完成开发、本地门禁实跑验证、临时产物清理、DCO 提交推送及 PR 创建。

### PR 与提交信息
- **PR 链接**：https://github.com/supdger/sandadmin/pull/252
- **分支**：`feat/1x-n03-lifecycle-locks-leases-1221` → `main`（基于含 N00 冻结契约的 `origin/main` `f362146`）
- **提交**：`a2777a3`（含 `Signed-off-by`）

---

### 改动文件列表（严格限定在 N03 独占范围，零侵入 N01/N02/N04/N06）

**配置**
- [locks.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/config/locks.php) — 登记 `host.plugin.lifecycle`、`host.plugin.release` 至 `database` 后端及 P0-03 默认租约/心跳策略。

**内核锁与执行权协调（`server/plugin/sandadmin/src/Infra/Lock/`）**
- [LockLevel.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/LockLevel.php) — L0–L4 全局锁级别枚举。
- [LifecycleLeasePolicy.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/LifecycleLeasePolicy.php) — 租约与心跳策略校验（30s TTL / 5s 续租 / 5s 心跳 / 15s 告警 / 5s 迁移等待上限 / 强制不排队）。
- [LockOrderGuard.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/LockOrderGuard.php) — L0→L1→L2→L3→L4 加锁与逆序释放守卫，拦截反向加锁、宿主事务内等迁移锁、宿主迁移中回调插件锁、多目标命名连接乱序加锁与未释 L3 即进 L4。
- [LeaseBackendInterface.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/LeaseBackendInterface.php) / [DatabaseLeaseBackend.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/DatabaseLeaseBackend.php) — 复用 `DatabaseLeaseLock` 的租约与 fencing 后端接口及生产实现。
- [MigrationGateInterface.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/MigrationGateInterface.php) / [MigrationLockBridge.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/MigrationLockBridge.php) — 不修改 N02 的 `MigrationLock.php`，通过冻结接口组合桥接并在物理会话失权后锁定为 `session_broken`（禁止自动重连续用）。
- [LeaseKeeperInterface.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/LeaseKeeperInterface.php) / [RenewalStatus.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/RenewalStatus.php) / [LeaseRenewer.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/LeaseRenewer.php) — 长 DDL 阻塞期间独立续租通道、心跳状态跟踪与失权即止机制。
- [ExecutorProbe.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/ExecutorProbe.php) / [TakeoverDecision.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/TakeoverDecision.php) / [TakeoverVerdict.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/TakeoverVerdict.php) / [ExecutorLiveness.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/ExecutorLiveness.php) — 失联判定与四信号联合接管裁决（旧进程、旧物理会话、迁移锁、发布记录，严禁仅凭心跳过期判死）。
- [SingleFlightTicket.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/SingleFlightTicket.php) / [SingleFlightGateInterface.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/SingleFlightGateInterface.php) — L0/L1 统一单飞门禁接口（CLI 与网页共用，不排队）。
- [ReleaseSwitchStoreInterface.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/ReleaseSwitchStoreInterface.php) / [ReleaseSwitchLock.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/ReleaseSwitchLock.php) — L4 单一发布者切换锁（独占候选目录检查 + 预期旧版本 CAS + 单调 fence 校验）。
- [ExecutionGrant.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/ExecutionGrant.php) / [LifecycleCoordinator.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/src/Infra/Lock/LifecycleCoordinator.php) — 生命周期执行权主协调器（L0–L4 编排、MySQL DDL 边界硬检、接管、首次安装引导例外）。

**配套并发与故障测试（`server/plugin/sandadmin/tests/Unit/Infra/Lock/`）**
- [LifecycleLockConfigTest.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/tests/Unit/Infra/Lock/LifecycleLockConfigTest.php)
- [LockOrderGuardTest.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/tests/Unit/Infra/Lock/LockOrderGuardTest.php)
- [ExecutorLivenessTest.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/tests/Unit/Infra/Lock/ExecutorLivenessTest.php)
- [LifecycleConcurrencyTest.php](file:///Users/supdger/agent-work/assistant/28-neon-n03-lifecycle-locks-leases-1221/repo/server/plugin/sandadmin/tests/Unit/Infra/Lock/LifecycleConcurrencyTest.php)

---

### 核心契约核对项（对照 `design_contract.md` P0-03 / N03）
- **不改 `MigrationLock.php`**：未触碰 `src/Infra/Migration/`，通过 `MigrationGateInterface` + `MigrationLockBridge` 协作。
- **不新增 `active_key`**：复用既有 `uk_sand_system_lifecycle_request_single_flight` 语义，CLI 与网页统一竞争 `SingleFlightGateInterface`。
- **L0–L4 顺序与禁止行为**：反向加锁、宿主事务内等迁移锁、宿主迁移中回调插件锁、多命名连接交叉加锁、未释 L3 进 L4、共享公开装配目录均被拦截；首次安装空库支持 `bootstrapMode` 例外。
- **MySQL DDL 边界**：`LifecycleCoordinator::runMigration()` 明确禁止仅凭数据库租约保护 MySQL DDL，必须同时具备物理迁移锁与开放意图（缺意图抛 `mysql_ddl_unprotected`）。
- **租约失效与旧执行器复活**：长 DDL 阻塞期间通过独立续租通道保活；若续租失败或租约过期，即使 DDL 已提交至数据库，旧执行器仍被阻断激活制品与写成功状态。
- **失联与接管**：心跳过期仅告警不判死；必须租约过期 + 旧进程、旧物理会话、迁移锁、发布记录四信号全部确认停止/空闲才允许接管，否则拒绝或 fail-closed 转人工恢复。

---

### 门禁实跑结果
- **本包测试**：`vendor/bin/phpunit -c plugin/sandadmin/phpunit.xml.dist plugin/sandadmin/tests/Unit/Infra/Lock` → **PASS（39 tests, 171 assertions）**，含真实 32 进程并发单飞、CLI/网页竞争、长 DDL 独立续租、旧执行器复活拦阻与 L0–L4 锁顺序验证。
- **完整快档门禁**：`bash tools/pre-merge.sh --fast` → **全部门禁通过（exit 0）**：
  - `php -l` / 模块测试目录 / 契约一致性 / 路由权限 / 三项安全扫描 / dev-only 引用 / 双库迁移内容：全过
  - TypePHP 禁用写法（diff 模式）：`FAIL=0, WARN=0`
  - PHPStan level max（含 `ResidentStateRule`、`RawSqlRule`、`MigrationDdlRule`）：`[OK] No errors`
  - deptrac：`Violations: 0, Warnings: 0, Errors: 0`
  - 命名自查（`code` / `notes` / `terms`）：`0 FAIL / 0 WARN`
  - 前端 `pnpm install` + `tsc --noEmit` + `eslint` + `vitest run`：全过
  - PHPUnit unit 全套：**1968 tests, 11500 assertions PASS**
- **收尾清理**：已清理 `server/plugin/sandadmin/.phpunit.cache/` 与测试临时文件，工作区干净。
- **状态说明**：本交付已完成本地编码、静态/单测门禁验证、提交推送与 PR 创建，未涉及生产部署与人工整站验收。

=== RUN COMPLETE ===
