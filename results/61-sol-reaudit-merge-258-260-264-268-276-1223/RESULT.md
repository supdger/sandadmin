# 核心第 2 批 PR (#258/#260/#264/#268/#276) Sol 终审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

### PR #258（N05）｜退回返修

- **P1：现有发布流程打出的编译包会在启动时退出。** `Bootstrap/ExecutionAssemblyGuard.php:24` 调用装配守卫，`Bootstrap/ContractIntegrityGuard.php:48–64` 强制读取默认的 `assembly/current.json`。`tools/build-release.sh:55,69` 导出源码并标记为 `compiled`，但整个发布流程没有生成、签署或激活装配；候选分支也没有随包指针。
- **最小返修与验收：** 在 `tools/build-release.sh` 完成源码剔除和配置落位后，生成已签名的不可变装配并原子激活。用正式打包入口产出的制品启动 Worker，确认运行时与就绪检查读取同一装配代次，重启后仍可挂载。

### PR #260（N09）｜退回返修

- **P1：失锁的执行器仍能修改共享状态。** `Module/Package/PackageExecutor.php:1430,1467–1474` 在租约检查抛错后仍执行装配回滚和文件恢复。卸载错误路径 `:902–932` 同样会恢复文件和账本。**返修与验收：** 在这些分支停止旧执行器的一切共享补偿写，由持有效租约的执行器恢复。用两个执行器验证交接后，旧执行器无法修改目录、装配指针或插件账本。
- **P1：独立执行器可跳过迁移，并在发布前覆盖运行产物。** `Module/Lifecycle/LifecycleExecutorFactory.php:62–76` 没有接入迁移和装配端口。`Module/Package/PackageExecutor.php:1358–1403,1435–1459` 在允许执行的安装或升级路径上可跳过迁移与对象登记，随后写入成功终态。默认装配实现 `Module/Package/ContractAssemblyPort.php:44` 又通过 `Contract/Build/ContractBuild.php:169–184,234` 直接覆盖当前生成物，内存回滚无法恢复这些文件。**返修与验收：** 接入真实迁移执行器和 N05 不可变发布。用 PostgreSQL、MySQL 的正常签名包验证迁移和对象登记，并确认发布中断后旧代次完整可用。
- **网页入口仍有两处接线缺口。** `Module/Package/PackageOps.php:673–738` 入队时没有传递分离签名，`Module/Package/PackageSignature.php:29–34` 会拒绝该申请。`Module/Package/PackageExecutor.php:1257–1267` 也未核对包清单与已批准的插件及版本。**返修与验收：** 在保留签名门禁的前提下传递签名，并在写入前核对批准范围。有效签名且目标一致时应能完成安装，目标不一致时应拒绝且不改变插件状态。

### PR #264（N07）｜退回返修

- **P1：停用后仍可执行插件。** `Module/Package/DbalPluginRegistry.php:34–36` 对停用和升级中的插件仍返回已安装版本，`Infra/Db/Connection/PluginExecutionScope.php:85,124,215–222` 和 `Infra/Db/Connection/PluginConnectionIdentity.php:52–55` 仍用该查询判定执行资格。**返修与验收：** 将 HTTP、文件、任务入口和连接复核统一接入可执行状态查询。停用提交后，新调用及既有执行身份的后续取用均应被拒绝。
- **P1：PostgreSQL 部分提交会被误报为整批回滚。** `Module/Package/RunnerMigrationPort.php:162–180` 将 PostgreSQL 异常标记为已回滚，但 `Infra/Migration/MigrationRunner.php:676–703` 按文件独立提交。`Module/Package/PackageExecutor.php:1551–1564,1657–1672` 因此可能在部分结构已变更时恢复旧代码和旧执行状态。**返修与验收：** 按真实账本及未结迁移记录判定已提交或未知状态，保留恢复记录。分别验证「首份已提交、次份失败」和「提交结果未知」，两条路径均不得恢复旧版执行资格。
- **P1：迁移超出租约后，恢复可与原迁移并发修改插件文件。** `Module/Package/LifecycleLease.php:16–17` 定义了续租间隔，但 `LifecycleLockGuard.php:51–60` 只校验租约。`PackageExecutor.php:1543–1549` 同步运行迁移，恢复分支 `:987–1003` 未协调同一迁移锁便可回滚文件。**返修与验收：** 接通实际续租和接管校验，用超出租约时长的迁移验证恢复进程无法同时修改现场。
- **合批阻断：** #260 与 #264 都在 PostgreSQL 和 MySQL 下新增不同语义的宿主 `0041`，分别见 `0041_drop_plugin_state_check.sql:5` 和 `0041_add_lifecycle_payload.sql:6`。`Infra/Migration/MigrationCatalog.php:48–53` 会直接拒绝重复版本。#264 的 `Module/Package/FileAssemblyPort.php:23–31` 使用的 `active-release` 也与 #258 Worker 消费的 `current.json` 不兼容。**返修与验收：** 合为一套生命周期迁移序列和 N05 发布协议，再用双库验证升级，并确认真实 Worker、CLI 和恢复流程读取同一装配代次。

### PR #268（S07）｜退回返修

- **P1：仍然有效的宿主权限无法通过角色保存撤销。** `Module/Org/RoleService.php:377–388` 自动保留所有权限树外的存量码。`system:file:cleanup` 虽不在可编辑树中，仍是 `Contract/Generated/PermissionRegistry.php:37,76` 定义的有效宿主权限。保存后即使旧会话失效，角色持有人重新登录仍会取得该授权。
- **最小返修与验收：** 自动保留集合须排除 `PermissionRegistry::CODES` 中的当前宿主权限。#276 的 `Module/Org/RoleService.php:377–387` 已有这项处理，两分支整合时须保留。验证已持有 `system:file:cleanup` 的角色保存空清单后，旧会话失效且重登不再获得该码，同时合法的历史插件授权仍可保留。

### PR #276（N10）｜退回返修

- **历史 SQL 核验通过。** PostgreSQL、MySQL 的 `0015–0040` 共 **104 份升级及回退 SQL** 与 `origin/main` 逐字节一致。当前候选单独新装止于 `0014`。
- **P1 合批阻断：接入本批 `0041` 后，合法的迁移缺口会被判为丢账。** `contract/openapi.yaml:449–450` 明确允许新装及 `0014` 库直接续跑 `0041+`。`Infra/Migration/MigrationRunner.php:502–503` 跳过退役版本，但 `Infra/Migration/LedgerConsistency.php:74–85` 仍按完整目录检查连续性。`0041` 一旦入账，`Infra/Health/ReadinessChecker.php:181` 就会把这些库判为未就绪，后续迁移也会被拒绝。恢复计划 `MigrationRunner.php:1333–1343` 仍会插入退役版本，跨段批次中断后无法匹配原计划。
- **最小返修与验收：** 让执行、账本连续性、就绪检查和恢复重建共用退役规则。保留已有历史账本的 checksum 校验，保持 104 份历史 SQL 原样。双库覆盖空库、`0014`、部分历史区间及完整 `0040` 库升级到 `0041/0042`，并验证再次升级、就绪检查、允许范围内回退和中断恢复。与 #268 整合时，同步移除仍访问已删页面的宿主 E2E 用例，见 `admin-web/e2e/sandai-fixture.ts:327–328`。

以上 `Bootstrap/`、`Contract/`、`Infra/`、`Module/` 路径相对于 `server/plugin/sandadmin/src/`，行号取各候选分支。五个三点 diff 均基于本地 `origin/main=f362146`，`git diff --check` 全部通过，`./repo` 工作树干净。#276 的 41 份新增或修改 PHP 文件通过语法检查。远端审批与 CI 状态未能核实，本轮未执行构建、双库迁移、部署或合入。[Git 三点差异说明](https://git-scm.com/docs/git-diff)

模型实记。主 Agent 为 `gpt-6.2-sol / high / openai`。子任务 `gpt61solhigh__pr258`、`gpt61solhigh__pr260`、`gpt61solhigh__pr264`、`gpt61solhigh__pr268`、`gpt61solhigh__pr276` 各自请求 `gpt-6.1-sol / high`，实际记录均为 `gpt-6.1-sol / high / openai`。
=== RUN COMPLETE ===
