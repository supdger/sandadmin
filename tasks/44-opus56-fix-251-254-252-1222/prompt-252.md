你是 SandAdmin 1.x 核心开发工程师（当前正在 `supdger/sandadmin` 仓库的 `feat/1x-n03-lifecycle-locks-leases-1221` 分支，对应 PR #252，已合入最新 #251 基线）。

请严格阅读仓库根 `AGENTS.md`，并一次性闭环修复以下 **GPT Sol 独立终审（`gpt-6.2-sol` high）** 查出的全部 5 项 P1 问题（内核文件路径相对于 `server/plugin/sandadmin/`）：

1. **协调器终态事务持锁复核通过，生产路径仍可直接结案**
   - 现状：`src/Infra/Lock/DatabaseLeaseBackend.php:45–69` 和 `src/Infra/Lock/DatabaseLeaseLock.php:267–323` 已在事务内持锁校验，但 `src/Module/Package/PackageOps.php:272–307` 仍在独立路径按申请 ID 直接写成功。
   - 修改要求：让真实生产终态入口（`PackageOps` 及相关调用点）统一经由持锁事务门禁提交终态，补测「业务写入后、事务提交前租约失权」时业务写入随事务整体回滚。

2. **L4 发布切换未接入真实发布指针切换**
   - 现状：`src/Infra/Lock/ReleaseSwitchLock.php:42–65` 调用 `src/Infra/Lock/DatabaseReleaseStore.php:45–95` 更新数据库，但候选目录未参与实际发布，生产入口未调用这条链路。
   - 修改要求：把当前申请、发布目标、候选代次与 fence 绑定到真实发布入口，在同一 L4 发布临界区内按预期旧代次执行同文件系统的原子指针切换（symlink/rename 原子替换），并明确且测试数据库更新与指针切换任一步失败后的确定性恢复/回滚行为。

3. **幂等重放已修，接管和崩溃恢复仍有缺口**
   - 现状：`src/Infra/Lock/LifecycleCoordinator.php:134–164` 在锁行比较旧 owner/fence，但 `src/Infra/Lock/DatabaseFlightGate.php:77–115` 更新申请行时未原子比较该申请的旧 `executor_id` 与确切旧 fence；申请先落库再授租约，进程退出可遗留未绑定的 `queued`；`LifecycleCoordinator.php:316–371` 与 `DatabaseLeaseLock.php:230–245` 也可能留下租约已释放的 `running`。
   - 修改要求：更新申请执行权时原子比较申请行与租约行的旧 `executor_id` 和旧 `fence_token`；为「未绑定租约的遗留 `queued`」与「租约已释放/过期的遗留 `running`」提供明确的崩溃恢复路径，并补齐可复现测试。

4. **MySQL DDL 未绑定到持有 L3 的物理会话**
   - 现状：`src/Infra/Lock/MigrationLockBridge.php:29–47` 接受独立目标标识，`src/Infra/Lock/LifecycleCoordinator.php:196–218,342–350` 在 L3 内复核 L2 后执行独立回调，`src/Infra/Lock/DatabaseFlightGate.php:119–151` 未把开放迁移意图与实际目标库及执行 SQL 的物理会话绑定。
   - 修改要求：从持有 L3 迁移锁的物理会话确定真实物理目标库与方言，强约束迁移回调必须在该持锁物理会话上执行，并在 L3 内核对绑定「申请 ID + 物理目标 + fence」的持久开放迁移意图（未绑定或会话不匹配直接 fail-closed 拒绝）。

5. **真库多进程测试覆盖与 #251 基线对齐**
   - 现状：`tests/Integration/Infra/Lock/LifecycleConcurrencyIntegrationTest.php:234–293,466–544` 的长 DDL 用例在 `ALTER` 完成后另行休眠，且 DDL 与 L3 使用不同连接；`:187–201` 的 `installed` 夹具会被最新 #251 的 `0081_add_plugin_state_check.sql` 拒绝；`src/Infra/Lock/SingleFlightTicket.php:17–18,49–50` 拒绝最新 #251 的 `0071_add_lifecycle_request_source_check.sql` 已允许的 `web`。
   - 修改要求：对齐夹具状态（用合法七态如 `disabled`/`enabled`）与来源枚举（支持 `official/upload/web/cli/deployment`）；修正长 DDL 并发用例使其在持有 L3 的同一物理连接上真实执行长 DDL 期间验证独立续租保活与失权拦阻；补齐真实入口、并发接管与提交边界测试。

## 交付硬要求
- 在原分支 `feat/1x-n03-lifecycle-locks-leases-1221` 上追加提交（`git commit -s` 带 DCO），**禁止 force-push，禁止新开 PR**。
- 提交前必须实跑并通过：`bash tools/pre-merge.sh --fast` 与全部 `Lock` 相关 PHPUnit 单元/集成测试。
- 全部通过后执行 `git push origin feat/1x-n03-lifecycle-locks-leases-1221`，输出简明修复摘要与验证结果后结束。
