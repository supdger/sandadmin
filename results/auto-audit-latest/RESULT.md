# 本机自动巡检审合最新快照

- 更新时间：2026-12-30 00:10:08 EST
- 本轮合入主干：无
- 本轮退回/未合：#251(Sol_reject)

## Sol 批次 (251)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR 251 未通过。** 基于 `origin/main` `92703ace99ad` 与 PR 最新本地提交 `54028b83f3c7` 的实际差异和源码核验。主干是 PR 的祖先，可无冲突快进，`git diff --check` 通过。以下 P1 阻止合入。源码路径以 `server/plugin/sandadmin/` 为起点，另列仓库根路径。

1. **停用插件仍可执行。** `src/Module/Package/DbalPluginRegistry.php:76–77` 将首装置为 `disabled`，但 `src/Contract/Build/ContractBuild.php:370–373` 仍登记旧式插件的原生路由，仓库根 `server/support/bootstrap.php:198–226` 直接加载。契约式路由也有回归，`src/Http/BizKernel.php:160` 用安装状态判断停用，导致后续拒绝变成 500。**最低验收**：实装已签名插件，验证停用时旧式路由和启动回调无副作用，契约式路由返回 `403 PLUGIN_DISABLED`，显式启用后恢复正常。
2. **新版启用后切回旧制品会使插件下线。** `src/Module/Package/DbalPluginRegistry.php:97–99` 写入 `enabled`，主干同文件第 30、41 行只识别 `installed`。`tests/Integration/Infra/Migration/MigrationRunnerTest.php:671–746` 的免 `down` 用例只覆盖旧状态。**最低验收**：在 PostgreSQL 和 MySQL 上完成新版首装与启用，再免 `down` 切回实际前版制品，验证启用插件仍可执行、停用插件仍被拒绝。
3. **自定义插件目录可导致宿主拒启。** `src/Module/Package/PackageExecutor.php:108–114,526` 按自定义目录生成和校验契约，`src/Contract/GeneratedIntegrity.php:46,68–72` 却按默认目录复算。**最低验收**：生成、启用和启动守卫使用同一插件根，并以含 OpenAPI 片段的插件验证 `SAND_PLUGIN_DIR` 下的宿主重启与路由调用。
4. **安装或升级中断后，恢复可丢失可运行目录。** `src/Module/Package/PackageExecutor.php:522–534` 写入账本后清理备份，`src/Module/Package/PackageJournal.php:228–241` 的恢复只处理目录并结案。此缺陷在基线已存在，仍影响本 PR 的生命周期路径。**最低验收**：双库覆盖写入账本后、生成契约后及清理备份后的进程中断，恢复后文件、账本和契约属于同一代，恢复失败时保留日志。
5. **启用入口可能按错误数据库校验。** 仓库根 `tools/package-ops:288–304` 已建立真实连接，但 `--db` 缺省仍按 PostgreSQL 处理。`src/Module/Package/PackageExecutor.php:584–585` 用该值判断插件兼容性。**最低验收**：从实际连接确定方言，拒绝冲突的显式 `--db`，并在双库验证单方言插件的正确放行与拒绝。

本轮为只读源码审查，工作区保持干净。双库运行和制品切回未复跑，GitHub CLI 的联网审批请求失败，远端检查与审批状态未独立核实。

主 Agent 实际为 `gpt-6.2-sol / high / openai`。子任务 `pr251_migrations`、`pr251_lifecycle` 均请求继承父配置，实际均为 `gpt-6.2-sol / high / openai`。

=== RUN COMPLETE ===
