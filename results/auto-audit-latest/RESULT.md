# 本机自动巡检审合最新快照

- 更新时间：2026-12-30 10:30:11 EST
- 本轮合入主干：无
- 本轮退回/未合：#261(Sol_reject)

## Sol 批次 (261)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR #261 暂缓合入。确认 1 项 P1 组织数据越权。** 启用读副本时，会话和权限码从主库校验，但用户列表仍按副本中的部门归属筛选。人员在主库调出部门后，副本同步前，原部门有查看权限的用户仍可能看到该人员的手机号和邮箱。[BizKernel.php:120](https://github.com/supdger/sandadmin/blob/12ad3cb/server/plugin/sandadmin/src/Http/BizKernel.php#L120)、[BizKernel.php:246–252](https://github.com/supdger/sandadmin/blob/12ad3cb/server/plugin/sandadmin/src/Http/BizKernel.php#L246-L252)、[UserService.php:113–130](https://github.com/supdger/sandadmin/blob/12ad3cb/server/plugin/sandadmin/src/Module/Org/UserService.php#L113-L130)、[UserService.php:897–908](https://github.com/supdger/sandadmin/blob/12ad3cb/server/plugin/sandadmin/src/Module/Org/UserService.php#L897-L908)

**最低验收标准**是操作者的数据范围和目标人员的当前部门归属均以主库状态判定。MySQL 和 PostgreSQL 的回归须覆盖主库已完成调动、副本仍保留旧归属的情况，确认原部门查看者的列表及总数均排除该人员。

已核对 `12ad3cbd` 对 `origin/main` `6577655c` 的实际差异。主干是 PR 提交的祖先，GitHub 也确认无合并冲突。CI 门禁通过，本地 `git diff --check` 和 92 个 PHP 文件语法检查通过。安装锁、会话、连接租约、事务清理及双库迁移入口未发现其他 P0/P1。本轮未修改仓库、未执行合并，未在本地重跑双库集成测试。[PR](https://github.com/supdger/sandadmin/pull/261)、[CI](https://github.com/supdger/sandadmin/actions/runs/52777462607)

模型记录（provider 均为 `openai`）

- 主 Agent 实际为 `gpt-6.2-sol / high`。
- `solhigh__setup_auth_review`、`solhigh__database_review` 请求和实际均为 `gpt-6.1-sol / high`。
- `astramedium__org_scope_review` 请求和实际均为 `gpt-6-astra / medium`。

=== RUN COMPLETE ===
