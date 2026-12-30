# 本机自动巡检审合最新快照

- 更新时间：2026-12-30 04:39:43 EST
- 本轮合入主干：无
- 本轮退回/未合：#251(Sol_reject)

## Sol 批次 (251)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR #251 暂缓合入。** 已核对 `pr-251@3cc96c3` 相对本地 `origin/main@7da3933` 的实际差异。目标分支是 PR 的祖先，可无冲突快进。`git diff --check` 和 83 个变更 PHP 文件的语法检查均通过。发现两项 P1 阻断。

1. **P1 默认 Linux 启动会启动已停用插件的自定义进程。** `server/plugin/sandadmin/src/Bootstrap/KernelApp.php:34–35` 在未启用装配时调用 Webman 父类，绕过同文件 `:231–237` 的账本检查。父类会登记插件进程，随后仍会实例化 handler 并调用 `onWorkerStart`。最低验收要求通过真实 `server/start.php` 入口验证，装配开启和关闭时，首装待启用及已停用插件均无进程 handler 执行，已启用插件正常启动。 [锁定版 Webman 启动源码](https://github.com/walkor/webman-framework/blob/263ef955d8ba6a0cb6fbc1bd0912589ed67c0c8d/src/support/App.php) · [进程注册源码](https://github.com/walkor/webman-framework/blob/263ef955d8ba6a0cb6fbc1bd0912589ed67c0c8d/src/support/helpers.php)
2. **P1 双库升级后，直接切回上一版会卡在就绪检查。** 上一版的 `server/plugin/sandadmin/src/Infra/Migration/LedgerConsistency.php:43–46` 会拒绝 `0042` 起的新增账本记录，`server/plugin/sandadmin/src/Infra/Health/ReadinessChecker.php:175–180` 和 `:203–204` 因此判定未就绪，`/health/ready` 返回 503。已用旧目录清单和内存账本复核。候选测试 `server/plugin/sandadmin/tests/Integration/Infra/Migration/MigrationRunnerTest.php:1132–1169` 只验证了旧 Registry。最低验收要求在 PostgreSQL 和 MySQL 分别升级到 `0102`，保留升级后的数据与账本，切回真实上一版制品并通过 `/health/ready`，全程无需执行 down 迁移。

审查全程只读，仓库工作树干净。双库集成测试未重跑。GitHub API 实时复核因网络受限且平台批准请求失败而未完成。

模型记录（请求 → 实际，提供方均为 `openai`）

- 主 Agent `gpt-6.2-sol / high`
- `solhigh__merge`、`solhigh__dualdatabase` 均为 `gpt-6.1-sol / high` → 同配置
- `astramedium__lifecycle` 为 `gpt-6-astra / medium` → 同配置

=== RUN COMPLETE ===
