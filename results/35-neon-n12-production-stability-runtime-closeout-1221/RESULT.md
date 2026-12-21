# 35-neon-n12-production-stability-runtime-closeout-1221
exit_code: 0

正在运行全量快速门禁 `bash tools/pre-merge.sh --fast`，待执行完成后汇报结果并推进提交与 PR 创建。
已修复 `check-dev-refs`、`typephp_check` 闭包调用形态与 `ErrorI18nGateTest` 文案键问题，正在复跑全量快速门禁 `bash tools/pre-merge.sh --fast`。
已隔离 PHPStan 缓存目录避免同机并发干扰，正在等待 `bash tools/pre-merge.sh --fast` 全量通过。
已修复 PHPStan level max 的 8 处类型精确性告警，正在运行最终全量 `bash tools/pre-merge.sh --fast` 门禁。
已消除测试中 3 处不可达语句告警，正在等待全量快速门禁 `bash tools/pre-merge.sh --fast` 执行完成。
已提交 N12 改动（带 DCO 签名），正在对最终提交运行全量 `bash tools/pre-merge.sh --fast` 门禁（含 `origin/main...HEAD` 命名 diff 检查）。
已完成施工包 **N12：生产稳定性与宿主剩余基础能力收口**，已清理临时文件并创建指向 `main` 的 PR。

### PR 链接
- **Pull Request**: https://github.com/supdger/sandadmin/pull/261
- **分支 / 提交**: `feat/1x-n12-production-stability-runtime-closeout-1221` (`f1859a5`，已含 DCO `Signed-off-by`)

---

### 修改与新增文件清单（共 23 个文件，100% 位于 N12 独占范围内）

#### 1. 数据库连接恢复、主从治理、预算与事务边界
- [ProcessDatabase.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Db/ProcessDatabase.php)（断连恢复代次递增、主备只读降级识别重连、迁移断连禁止自动重连、重连耗时指标与可测试连接器注入）
- [PdoError.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Db/PdoError.php)（新增 `isReadOnlyFailover()` 识别 PG `25006` 与 MySQL `1290`/`1836`）
- [DatabaseSession.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Db/DatabaseSession.php) & [SqlDialect.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Db/SqlDialect.php)（补充 `PURPOSE_REPLICA` 只读副本会话超时初始化口径）
- [DatabaseStartupCheck.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Runtime/DatabaseStartupCheck.php)（支持按用途区分是否强制主库可写断言）
- [ReplicaRouter.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Db/ReplicaRouter.php)（新增：主从读写路由、写后读粘性、强一致读走主、从库故障自动回主与冷却恢复、禁止非幂等写静默重试）
- [ConnectionBudget.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Db/ConnectionBudget.php)（新增：70% 连接容量红线静态复算与运行期并发槽位即时拒绝守卫）
- [TransactionGuard.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Db/TransactionGuard.php)（新增：事务嵌套深度边界断言、异常全量回滚与慢事务观测指标）

#### 2. Worker 资源监控、内存回收与健康就绪观测
- [WorkerSnapshot.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Observability/WorkerSnapshot.php)（新增：Worker 低基数运行态快照与分角色 RSS 红线判定）
- [WorkerMonitor.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Observability/WorkerMonitor.php)（新增：Linux `/proc/self/status` `VmRSS` / FD / uptime / 预热后 RSS 基线增长率采集与 Prometheus 指标发布）
- [ProcessRecycle.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Runtime/ProcessRecycle.php)（纳入真实进程 RSS 水位触发 `SIGUSR2` 优雅软回收，补充只读运行指标方法）
- [MetricsController.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Http/MetricsController.php)（接入 `WorkerMonitor` 完整导出低基数 Worker 观测指标）
- [ReadinessChecker.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Health/ReadinessChecker.php) & [ReadinessReport.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Infra/Health/ReadinessReport.php)（支持可选 `runtime_budget` 就绪检查位）

#### 3. 只读部署环境初始化适配与安装向导补缺
- [SetupLayout.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Module/Setup/SetupLayout.php)（新增：适配宿主只读目录 + 独立可写 `SANDADMIN_RUNTIME_DIR` / `SANDADMIN_ENV_FILE` 卷布局）
- [SetupCoordinator.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Module/Setup/SetupCoordinator.php)（新增：基于目标库会话级互斥锁的 PG/MySQL 多实例唯一初始化协调器）
- [SetupService.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Module/Setup/SetupService.php)、[SetupLock.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Module/Setup/SetupLock.php)、[SetupToken.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Module/Setup/SetupToken.php)、[SetupEnvironment.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/src/Module/Setup/SetupEnvironment.php)（全链路支持 `SetupLayout` 只读布局，保留默认端口 `8791`，新增 `.env` 禁止策略键校验）

#### 4. 配套自动化测试
- [DatabaseGovernanceTest.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/tests/Unit/Infra/Db/DatabaseGovernanceTest.php)
- [WorkerMonitorTest.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/tests/Unit/Infra/Observability/WorkerMonitorTest.php)
- [ReadOnlySetupTest.php](file:///Users/supdger/agent-work/assistant/35-neon-n12-production-stability-runtime-closeout-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Setup/ReadOnlySetupTest.php)

---

### 契约核对
- **独占范围与越界检查**：未触碰 N00/N01/N02/N03/N04/N05/N06/N07/N08/N09/N10/N11 任何独占文件（`openapi.yaml`、`api-conventions.md`、`kernel-api-surface.json`、`error_detail.php`、迁移脚本、`composer.json` 等均零改动）。
- **设计基线对齐**：覆盖 `design_contract.md` 中 D1（主从路由与故障回主）、D2（70% 连接预算复算与准入）、D5/T3（事务边界断言与超时）、H3/H4/8.5（断连恢复、主备只读降级、迁移断连禁重连、就绪检查）、O2/P5/P6/8.2（Worker RSS/FD/uptime/基线增长率观测与水位软回收）、P0-16/G1/10.2（只读部署分离卷、多实例唯一初始化、默认端口 `8791`、不隐式建库、`.env` 只放环境差异项）。
- **禁止项遵守**：未使用任何子代理；未擅自启动独立 MySQL/PG 容器；未向 `vendor/` 写入任何未发包代码。

---

### 门禁验证结果（`bash tools/pre-merge.sh --fast`）
- **总结果**：`全部门禁通过`（退出码 `0`）
  - **PHPStan level max**：`[OK] No errors`（1110 个文件，基线 0 -> 0）
  - **deptrac**：`Violations: 0`
  - **命名自查（`origin/main...HEAD`）**：`0 FAIL`
  - **TypePHP 禁用写法扫描**：`FAIL=0 WARN=0`
  - **契约一致性 / 路由权限 / dev-only / 双库迁移 / error-i18n**：全部 `PASS`
  - **PHPUnit unit**：`1961 tests, 11472 assertions, 0 failures`（含本次新增 18 个用例）
  - **前端 `pnpm` / `tsc` / `eslint` / `vitest`**：全部通过
- **交付状态说明**：已完成代码修改、本地全量快速门禁验证、提交推送与 PR 创建；真实生产部署与全站人工验收将按主干集成发版流程推进。

=== RUN COMPLETE ===
