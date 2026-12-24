# RESULT — PR #259 三处 P1 定点修复

## 交付结论

- 仓库：`supdger/sandadmin`
- 分支：`feat/1x-n08-plugin-execution-runtime-stream-1221`
- 追加提交：`8694ff08ceb79c8beeffcedaa5ffe7c4f28dab21`
- 提交主题：`fix(plugin): 统一装配代次发布与执行授权边界`
- DCO：`Signed-off-by: supdger <supdger@163.com>` 已在提交尾注中
- 推送结果：远端 `refs/heads/feat/1x-n08-plugin-execution-runtime-stream-1221` 已指向 `8694ff08ceb79c8beeffcedaa5ffe7c4f28dab21`
- 提交规模：31 个文件，1409 行新增、65 行删除；含新增回归测试与测试支撑
- 未新建 PR，未 force-push，未改 `/Users/code`

## 三处 P1 的修复落点

1. **统一活动代次装配与发布入口**
   - `PluginAssemblyInitializer::executionCatalog()` 收口为执行装配的单一构造入口，并在宿主配置缺失时按 `plugin.sandadmin` 配置补齐。
   - `bin/migrate.php`、网页安装 `SetupService`、命令行安装 `SandInstallCommand` 共用同一个迁移后发布回调；`PackageExecutor` / `PackageOps` 也改为通过同一装配入口发布。
   - 装配指纹改为文件内容 SHA-256 + 起止行，不再依赖目录路径；同一制品复制到不同目录会得到同一代次，内容被篡改会得到不同代次。

2. **CLI 与 Web 消费链共用权威状态和活动代次检查**
   - `PluginExecutionScope::assertExecutable` 对缺少权威运行态的账本 fail-closed。
   - `TaskRuntime::fromRegistry` 默认使用 `DeferredPluginRegistry`，并把执行装配 releaseId 传入 `PdoTaskStore`；任务认领 SQL 增加 `sand_system_plugin_runtime_state` 的活动代次闸门。
   - 新增 `PluginHandlerDisabledException` 明确区分两类边界：处理器内部抛出的禁用异常进入终态 `handler_failed`；处理器尚未开始前的资格拒绝走 `releaseClaim`，只回滚认领/清租约，不把任务写成终态失败。
   - 增加 `PdoTaskStore::releaseClaim` 与 `TaskDispatcher::QUEUED_STAGE`，覆盖认领后竞态释放路径。

3. **全局审计权限转授全入口闭环**
   - 新增 `AuditGrantPolicy` 集中判断 `system:audit:global-read` 是否可转授，以及角色集合是否携带该权限。
   - 同一判断接入角色保存、角色复制、删除角色时替换角色、用户角色分配/更新。
   - 用户角色变更只检查本次新增加的角色；越权尝试会记录审计并抛出 `OrgException::denied`，合法授权路径保留。

## 实测与验收记录

- PHPUnit unit 套件：`1983 tests / 11977 assertions`，结果 OK。
- 针对修复的定向测试：`TaskExecutorTest`、`AuditGrantPolicyTest`、`PluginAssemblyFingerprintTest` 合计 26 个测试通过。
- PHPStan level max：`[OK] No errors`。
- `tools/pre-merge.sh --fast`：全部门禁通过；该门禁包含 PHP 语法、模块测试目录、契约一致性、路由权限、危险函数/输入输出/出站 HTTP 扫描、测试完整性、数据库目标 fail-closed 回归、dev-only 引用、双库迁移内容、TypePHP diff、strict types、PHPStan、deptrac、命名、前端检查与 PHPUnit unit 套件。
- `git diff --cached --check`：退出码 0。
- `tools/check-error-i18n.php`：PASS；基线最终只保留一行合法计数变化，无格式化噪音。
- 命名自查：PASS。
- `scan_change_quality.py`：退出码 0，`failures=0`；仅有两个集成测试兼容性 `catch` 的 review lead，均为测试在旧库缺少 runtime_state 表时的清理/织入路径，非生产吞错，已逐条审查保留。
- 仓库内容审查：已按实际暂存树 `49f635b56d6097ab2c844deb36fe3855627a5966` 记录；pre-commit 扫描确认提交内容与审查记录一致。
- 独立验收：首轮发现异常边界与集成测试失配后已返工；最终独立复核结论为 PASS，尾部外键、注释错位与 i18n 基线噪音均已闭合。

## 未执行/证据缺口

- 依赖真实数据库的 integration 测试没有在本机执行，因为本仓库规则禁止开发任务擅自启动 MySQL/PostgreSQL 容器，而本次也没有已配置的外部 `SAND_TEST_DB_URL`。这包括：
  - `PluginTaskEligibilityTest` 中旧代次 Worker 不改任务行、当前代次 Worker 完成任务、认领后停用不再执行、竞态释放与终态不可重放等数据库行为；
  - `ConnectionRegistryIntegrationTest` 的权威运行态/连接边界；
  - `OrgFlowTest` 的真实外键与审计写入路径。
- 上述 DB 行为必须通过带数据库的 CI 或合并前 `--full` 门禁复核；本次不能声称已在本机实测。
- 本次是 PR 定点修复，未做生产部署，也未做普通使用者视角的全站人工验收；不把这些未做事项写成已完成。
- 独立验收记录的非阻断观察仍保留：测试/legacy 装配上 `null` releaseId 的理论忙等窗口、滚动升级期 runtime_state 表缺失时的过渡风险、审计授权检查的 TOCTOU 边界、发布先于 journal 完成的排序观察。它们不阻断本次三处 P1 修复，但后续排期可继续收敛。

## 清理

- 临时克隆 `/Users/supdger/agent-work/assistant/79-swe-fix-259-3-p1s-1223/sandadmin-pr259` 已删除。
- 本目录只保留任务输入、运行记录与本 `RESULT.md`。
