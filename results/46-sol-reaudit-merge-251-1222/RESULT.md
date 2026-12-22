# 核心地基 PR #251 (Opus 5.6 返修后) Sol 复审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

**PR #251 `5cac6cfa` · REJECT · 0 P0，2 P1。** 以下内核路径相对于 `server/plugin/sandadmin/`。

1. **P1 · 历史回填会误停用旧版仍可执行的插件。** 双库回填把「隐藏菜单且关闭全部定时任务」判为整插件 `disabled`。旧版这两项配置独立生效，插件仍能取得数据库连接身份，升级后却会被拒绝。另一停用样本直接调用 `suspend()`，绕过旧版在同一事务中写入 `uninstalled` 的流程。真实旧基线、旧约束拒绝非法事件及 `0081` 中断结案后重试已有覆盖。见双库 `database/migrations/{,mysql/}backfill/legacy_plugin_state_to_enabled.sql:18–27`、`src/Infra/Db/Connection/PluginExecutionScope.php:215–222`、`tests/Integration/Infra/Migration/MigrationRunnerTest.php:587–681`。
2. **P1 · 失败恢复仍会丢失原启停状态。** 网页首装已落 `disabled`，单项和批量升级保留 `state` 与 `desired_state`。但已启用插件卸载时，若账本提交 `uninstalled/disabled` 后、写入 `unregistered` 日志前进程中断，`recover` 会恢复目录并结案，真实账本仍为 `uninstalled/disabled`，插件失去执行资格。见 `src/Module/Package/PackageOps.php:557–579`、`src/Module/Package/PackageExecutor.php:99–106,151–153`、`src/Module/Package/PackageJournal.php:105–134` 及仓库根 `tools/package-ops:274–290,311–319`。
3. **对象 DDL 负例通过。** 测试分别断言唯一键和 CHECK 违规，`self::fail()` 位于捕获范围之外。见 `tests/Integration/Infra/Migration/MigrationRunnerTest.php:702–735`。
4. **D01 冻结门禁通过。** 独立锚定 `0015–0040`、续编号 `0041` 和双库 104 份文件。只读复跑确认缩减清单被拒绝，104 份文件均与 `origin/main` 逐字节一致。见仓库根 `tools/check-db-schema.php:43–155,935–950,971–980,1014–1025` 和 `tests/Unit/Tools/DbSchemaGateTest.php:651–685`。

`git diff --check` 和 18 个返修 PHP 文件的语法检查通过。CI 9/9 采用你提供的结果，本轮未能独立刷新，未重跑真库测试、修改文件或执行合入。

主 Agent 实际为 `gpt-6.2-sol / high / openai`。子任务 `gpt62solhigh__migration`、`gpt62solhigh__package`、`gpt62solhigh__freeze` 均请求 `gpt-6.2-sol / high`，实际均为 `gpt-6.2-sol / high / openai`。
=== RUN COMPLETE ===
