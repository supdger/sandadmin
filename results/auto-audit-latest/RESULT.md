# 本机自动巡检审合最新快照

- 更新时间：2026-12-30 01:01:02 EST
- 本轮合入主干：无
- 本轮退回/未合：#258(Sol_reject)

## Sol 批次 (258)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR #258 暂缓合入。** 实际审查了 `7da3933 → 4fd9212` 的差异和源码。本地 `origin/main` 是 PR 头提交的祖先，可以无冲突合入，`git diff --check` 通过。发现以下 P1 阻断。其余已审查的发布并发、运行时完整性和权限路径未发现 P0/P1。

1. **P1 · 带插件的正式制品经 CLI 首装后无法启动。** `tools/build-release.sh:313` 支持生成含非空插件集合的正式制品。`server/plugin/sandadmin/app/command/SandInstallCommand.php:152–189` 只执行宿主迁移，随后创建管理员并写安装完成锁，随包插件未登记。下一次启动会按 `server/plugin/sandadmin/src/Bootstrap/ContractIntegrityGuard.php:154` 读取空的插件账本，触发 `server/plugin/sandadmin/src/Contract/Build/AssemblyManifest.php:596` 的集合不一致错误。**最低验收**　在 PostgreSQL 和 MySQL 的空库上，用含已签名插件的正式制品执行 `sand:install`，确认插件登记完成后才落锁，重启及 `/health/ready` 均通过。

2. **P1 · 含插件迁移的实例装配无法恢复首装或继续升级。** `server/plugin/sandadmin/src/Module/Setup/SetupService.php:300` 把插件迁移写入共享账本。后续登记或建管理员失败时，首装重试会先执行第 673 行的宿主迁移。该入口在 `server/plugin/sandadmin/src/Infra/Migration/MigrationCommand.php:97` 只加载宿主目录，导致 `server/plugin/sandadmin/src/Infra/Migration/LedgerConsistency.php:43` 将已应用的插件迁移判为缺文件。带这类账本的实例也会在 `deploy/release-artifact.sh:229` 的常规升级步骤中止。当前正式插件 ZIP 拒绝迁移载荷，此项限含迁移目录的实例装配。**最低验收**　双库均验证插件迁移成功后，登记或建管理员发生一次失败，原首装入口仍可恢复，且常规升级可完成，已有迁移记录和数据保留。

本轮未修改 `./repo`，未执行安装或迁移。GitHub CLI 无法连接，提权重试返回 `approval request failed`，线上头提交、CI 和审批状态未独立核验。

主 Agent 实际记录为 `gpt-6.2-sol / high / openai`。子任务请求与实际模型及档位一致，实际 provider 均为 `openai`。

- `gpt6astra_medium__assembly_publish`、`gpt6astra_medium__runtime_integrity` 各为 `gpt-6-astra / medium`
- `gpt6sol_high__dual_database`、`gpt6sol_high__merge_baseline` 各为 `gpt-6.1-sol / high`

=== RUN COMPLETE ===
