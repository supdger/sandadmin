# 本机自动巡检审合最新快照

- 更新时间：2026-12-29 14:10:59 EST
- 本轮合入主干：无
- 本轮退回/未合：#258(Sol_reject)

## Sol 批次 (258)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR #258：暂缓合入。** 本地 `origin/main`（`2e13c1841e0b`）是审查提交（`86830f9b0c8f`）的祖先，Git 层面无冲突。实际 diff 和源码核验发现 3 项 P1。

| 阻断项 | 精确位置与影响 | 最低验收标准 |
|---|---|---|
| **P1 · 重载混用装配代次** | `server/support/bootstrap.php:70` 复用主进程的旧路由快照，`server/plugin/sandadmin/src/Bootstrap/ContractIntegrityGuard.php:97` 却按当前指针挂载新执行目录。Worker 可能仍提供旧路由，就绪接口却报告新代次。 | 发布含路由增删的新代次后，验证重载和 Worker 补建时，实际路由、权限、执行绑定及就绪报告始终同代。若切换必须完整重启，升级入口须明确要求重启，旧 Worker 须保持同代。 |
| **P1 · 含插件制品首装后拒启** | `server/plugin/sandadmin/src/Module/Setup/SetupService.php:371` 写入安装锁时，随包插件尚未入账。`server/plugin/sandadmin/src/Bootstrap/ContractIntegrityGuard.php:125` 随即要求空账本与非空签名装配一致，MySQL 和 PostgreSQL 均受影响。 | 两种数据库各用含插件的签名制品完成首装、自动重载和重启，验证插件可调用，迁移、安装账本与签名清单一致。 |
| **P1 · 升级中断可使现役代次拒启** | `tools/contract-build:293` 在切换指针前改写现役文件，`tools/contract-build:371` 仅在异常处理时从内存恢复。进程被强制终止后，旧指针可能对应已改写或半写的文件，重启时摘要校验失败。 | 在改写现役文件后、切换指针前强制终止升级进程，验证重启能加载完整且验签通过的代次，并能安全重试升级。 |

`git diff --check`、91 个 PHP 文件和 3 个 Bash 脚本的语法检查均通过。签名与离线插件验签路径未发现额外 P0/P1。本轮全程只读，双库运行和发布制品测试未重跑。GitHub CLI 联网审批请求未完成，远端 CI 与审批状态未独立核实。

模型记录（provider 均为 `openai`）。主 Agent 为 `gpt-6.2-sol / high`。子任务请求与实际一致，`gpt6astramedium__trust` 为 `gpt-6-astra / medium`，`gpt61solhigh__publication` 和 `gpt61solhigh__databases` 均为 `gpt-6.1-sol / high`。

=== RUN COMPLETE ===
