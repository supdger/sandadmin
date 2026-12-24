# 根部与套件 PR #251/#268/#270 Sol 终审与合入主干结果（第 85 批）

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: 268
- 实际合入主干：#268
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: 268

基于本地 `origin/main` `0f5b310` 和三张 PR 的最新提交完成只读复审。#268 可直接合入该基线，三方合并检查无文本冲突，源码核对未发现对 #251 或 #270 的合入依赖。

### PR #251 `0cab442` · P1 阻断

- **旧卸载日志会删除重装后的插件目录。** `server/plugin/sandadmin/src/Module/Package/PackageJournal.php:138–150` 对已提交的卸载日志按固定路径清理。`server/plugin/sandadmin/src/Module/Package/PackageExecutor.php:131–135、388–396` 允许清理失败留下日志，后续同名重装也未检查待恢复日志。最低验收是在卸载已提交、清理或结案失败后重装，再执行两次恢复，确认新目录和新账本均保留。
- 旧 `unregistered` 日志在账本确认已卸载后会前向清理。卸载与恢复共用同一工作目录的 `flock`。PostgreSQL 和 MySQL 的 `0015–0040` 正向及回退迁移共 **104 份，零变更**。
- **启用入口未满足指定条件。** `server/plugin/sandadmin/src/Module/Package/DbalPluginRegistry.php:83–111` 将首装和重装直接写成 `enabled`，`recordEnable()` 尚无可达业务入口。最低验收是从受支持入口走通首装和重装后的 `disabled` → `enabled`，并确认启用失败后可重试。
- 与 #268 组合存在 **24 个文本冲突文件**，包括 `admin-web/src/api/v1/contract.generated.ts:4`。重新申请合入前，须基于合并后的 OpenAPI 统一生成契约产物并通过一致性检查。

### PR #268 `a86e384` · 通过只读复审

- `server/plugin/sandadmin/src/Module/Org/RoleService.php:349–395、615–624` 要求显式提交的树外码已属于目标角色，并逐项检查操作者权限。同角色按已读取版本并发保存时，事务内 CAS 先取得角色行锁，再改写子表。前置读取仍未绑定客户端提交的版本，存在一致性缺口，本轮未证成新增 P1 越权。
- `admin-web/e2e/acceptance/specs/11-ai-stream-optional.spec.ts:7–30` 已断言旧宿主工作台退役，并切换到独立插件路由。当前分支的 `/plugins/runtime` 仍是目标契约，真实流式用例可条件跳过。独立插件流式尚未验收。

### PR #270 `0459c6c` · P1 阻断

- **HTTP 目标未绑定到实际监听进程。** `tools/perf/lib/WorkerProcess.php:14–47、125–133` 从进程标题识别 Worker，并允许通配监听跨地址族匹配。`tools/perf/lib/IsolationGuard.php:187–207` 据此确认 Master，实际请求仍可能发往同端口的另一服务。最低验收是在首个请求前核实目标地址族、监听 socket、PID 和 Master 的归属，并确认双栈不同服务或只有匹配标题的进程会被拒绝。
- 管理数据库 URL 在首次探针连接前校验，容器动作及恢复使用核验所得 ID，`HttpClient` 显式禁代理。数据库门禁目前依据 `tools/perf/lib/IsolationGuard.php:307–338` 读取的 `.env`，宿主实际生效的连接尚未得到同等核验。
- `LoadRunner` 收割后移除回收资格，发信号前检查进程身份。`tools/perf/lib/WhitelistCommand.php:53–63` 启动 reload 前核验 PID 和 Master 指纹，实际 reload 仍由子命令解析目标。最低验收是 PID 文件或 Master 在核验后发生变化时，替换进程收不到 reload 信号。
- `ReportGenerator` 强制恢复标记明确为已清除，并从 Redis 故障期逐条样本复算结果，拒绝缺失或矛盾的证据。

三张 PR 的 `git diff --check` 和重点 PHP 文件语法检查通过。工作树保持干净。未执行构建、双库测试、浏览器验收或故障演练，未执行合并。

模型记录为主 Agent `gpt-6.2-sol / high / openai`。子任务 `gpt6astra_medium__pr251`、`gpt6astra_medium__pr268`、`gpt6astra_medium__pr270` 均请求 `gpt-6-astra / medium`，实际记录均为 `gpt-6-astra / medium / openai`。
## Merge Log
```
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/268	Devin fixed all 2 findings
dependency-audit	pass	1m7s	https://github.com/supdger/sandadmin/actions/runs/51495846747/job/159142441576	
dependency-audit	pass	1m0s	https://github.com/supdger/sandadmin/actions/runs/51495852312/job/159142459922	
mysql-integration-mysql8.4	pass	4m37s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159145064599	
mysql-integration-mysql8.4	pass	4m36s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460607	
phpstan	pass	23s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159144988286	
phpstan	pass	22s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460518	
phpunit	pass	20s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159145055574	
phpunit	pass	29s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460447	
postgres-integration-pg15	pass	2m47s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159144987813	
postgres-integration-pg15	pass	2m43s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460394	
postgres-integration-pg17	pass	2m35s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159145033787	
postgres-integration-pg17	pass	2m52s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460406	
security-regression	pass	13s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159145054682	
security-regression	pass	17s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460704	
test-integrity	pass	13s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159145040073	
test-integrity	pass	13s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460593	
快档：pre-merge --fast（本地同一套门禁）	pass	3m4s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159144985533	
快档：pre-merge --fast（本地同一套门禁）	pass	3m17s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460128	
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/268	Devin fixed all 2 findings
dependency-audit	pass	1m7s	https://github.com/supdger/sandadmin/actions/runs/51495846747/job/159142441576	
dependency-audit	pass	1m0s	https://github.com/supdger/sandadmin/actions/runs/51495852312/job/159142459922	
mysql-integration-mysql8.4	pass	4m37s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159145064599	
mysql-integration-mysql8.4	pass	4m36s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460607	
phpstan	pass	23s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159144988286	
phpstan	pass	22s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460518	
phpunit	pass	20s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159145055574	
phpunit	pass	29s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460447	
postgres-integration-pg15	pass	2m47s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159144987813	
postgres-integration-pg15	pass	2m43s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460394	
postgres-integration-pg17	pass	2m35s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159145033787	
postgres-integration-pg17	pass	2m52s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460406	
security-regression	pass	13s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159145054682	
security-regression	pass	17s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460704	
test-integrity	pass	13s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159145040073	
test-integrity	pass	13s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460593	
快档：pre-merge --fast（本地同一套门禁）	pass	3m4s	https://github.com/supdger/sandadmin/actions/runs/51495846718/job/159144985533	
快档：pre-merge --fast（本地同一套门禁）	pass	3m17s	https://github.com/supdger/sandadmin/actions/runs/51495852305/job/159142460128	
```

=== RUN COMPLETE ===
