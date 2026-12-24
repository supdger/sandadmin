# MCP P0 + N08 (#279/#280/#259) Sol 终审与合入主干结果（第 92 批）

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: 279
- 实际合入主干：#279
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: 279

以本地 `origin/main`（`a090a06`）为基线。先合 #279。#280 和 #259 修复后须基于届时的 `main` 重新复审。

### PR #279 · `b2028e0` · 通过

- `server/app/Mcp/Contract/SignedContractHistory.php:80` 在加载前后及读取缓存时核对独立检查点的序号和根摘要，拒绝旧快照、旧空快照及失效缓存。
- 同文件 `:255` 逐份预检原始契约，`:260` 逐对校验相邻版本。回归用例覆盖中间版本换字段 ID、清除墓碑和降级 `secret_never`。
- 专项复审未发现 P0/P1，与本地 `origin/main` 三方合并无冲突。生产接入仍需提供可独立防回滚的检查点实现。

### PR #280 · `72c3f2a` · 阻断

- **P1** `server/app/Mcp/Dev/DevWriteGuard.php:341–353` 最终复核后才向原句柄写入。目录句柄和 `flock` 无法阻止目录被移动，`:404` 的写后检查只能报错。最低验收标准是提交期间保持路径绑定，并补测最终复核后目录发生变化时，原目录、移走目录和替代目录均无写入。
- 新建目标已用 `link()` 独占发布。迁移查重已改用 `scandir()`，`DB_TYPE` 已收敛为白名单，资源读取已核对路径、句柄及内容摘要以拒绝链接、越界和读取中发生的变化。
- 单独合入当前主干无冲突。合在 #279 之后会冲突于 `.github/workflows/merge-gates.yml:132` 和 `server/plugin/sandadmin/phpunit.xml.dist:12`。解冲突须保留两套测试目录、契约测试显式执行及 Dev 测试发现检查。

### PR #259 · `8694ff0` · 阻断

- **P1** `server/plugin/sandadmin/src/Application/Plugin/PluginExecutionCatalog.php:295–306` 每次读取代次都会重新计算回调指纹，`:358` 实时读取磁盘文件。原地升级后，仍持有旧回调的 Worker 可能报出新代次。最低验收标准是装配时冻结代次，发布新代次后旧 Web 和 CLI 装配拒绝执行，新装配正常消费。
- 发布与消费已接入共同装配和权威状态链。`system:audit:global-read` 的转授检查已覆盖保存角色权限、复制角色、删除角色时替换、创建或更新用户及分配角色。
- 对主干检出 **32 个内容冲突、1 个删除/修改冲突**。主要冲突包括 `contract/openapi.yaml:541`、`server/plugin/sandadmin/bin/migrate.php:17` 及契约生成物。最低验收标准是基于最新主干消除全部冲突、重新生成契约产物，并通过双库回归。

三份差异均通过 `git diff --check`，168 个变更 PHP 文件及入口通过语法检查。仓库未修改。远端头提交及 CI 状态未能核实，本轮未运行 PHPUnit 或构建。

模型记录（提供方均为 `openai`）  
主 Agent `gpt-6.2-sol / high`。子任务 `gpt6astramedium__pr279`、`gpt6astramedium__pr280`、`gpt6astramedium__pr259` 的请求与实际记录均为 `gpt-6-astra / medium`。
## Merge Log
```
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/279	Completed analysis in 1m 14s
dependency-audit	pass	1m13s	https://github.com/supdger/sandadmin/actions/runs/51513137842/job/159199083481	
dependency-audit	pass	1m2s	https://github.com/supdger/sandadmin/actions/runs/51513147897/job/159199116412	
mysql-integration-mysql8.4	pass	4m37s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083922	
mysql-integration-mysql8.4	pass	5m31s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199118165	
phpstan	pass	23s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083954	
phpstan	pass	26s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199118079	
phpunit	pass	27s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083942	
phpunit	pass	26s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199117943	
postgres-integration-pg15	pass	2m36s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083927	
postgres-integration-pg15	pass	3m2s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199117859	
postgres-integration-pg17	pass	2m51s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083980	
postgres-integration-pg17	pass	2m48s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199117931	
security-regression	pass	15s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083631	
security-regression	pass	15s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199118160	
test-integrity	pass	11s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083894	
test-integrity	pass	11s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199117668	
快档：pre-merge --fast（本地同一套门禁）	pass	3m9s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083805	
快档：pre-merge --fast（本地同一套门禁）	pass	4m28s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199118093	
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/279	Completed analysis in 1m 14s
dependency-audit	pass	1m13s	https://github.com/supdger/sandadmin/actions/runs/51513137842/job/159199083481	
dependency-audit	pass	1m2s	https://github.com/supdger/sandadmin/actions/runs/51513147897/job/159199116412	
mysql-integration-mysql8.4	pass	4m37s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083922	
mysql-integration-mysql8.4	pass	5m31s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199118165	
phpstan	pass	23s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083954	
phpstan	pass	26s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199118079	
phpunit	pass	27s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083942	
phpunit	pass	26s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199117943	
postgres-integration-pg15	pass	2m36s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083927	
postgres-integration-pg15	pass	3m2s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199117859	
postgres-integration-pg17	pass	2m51s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083980	
postgres-integration-pg17	pass	2m48s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199117931	
security-regression	pass	15s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083631	
security-regression	pass	15s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199118160	
test-integrity	pass	11s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083894	
test-integrity	pass	11s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199117668	
快档：pre-merge --fast（本地同一套门禁）	pass	3m9s	https://github.com/supdger/sandadmin/actions/runs/51513137875/job/159199083805	
快档：pre-merge --fast（本地同一套门禁）	pass	4m28s	https://github.com/supdger/sandadmin/actions/runs/51513147979/job/159199118093	
```

=== RUN COMPLETE ===
