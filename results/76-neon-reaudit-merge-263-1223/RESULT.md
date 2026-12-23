# PR #263 解决冲突后 Gemini 4 Neon 复审与合入主干结果

- 实际合入主干：#263
- 退回返修：无
- 合入失败：无
- 跳过项：无

---

## PR #263

VERDICT: APPROVE

### 复核结论
已结合 PR #263 最新元数据、CI 状态与完整 diff 复核合并 `origin/main` 后的冲突解决及新增修复提交，**未发现 P0/P1 安全、权限或破坏性缺陷，CI 全绿，同意放行**。

1. **停用插件冻结账本拒绝与插件 HTTP 鉴权链路安全**
   - `server/plugin/sandadmin/src/Http/BizKernel.php` 与 `server/plugin/sandadmin/src/Infra/Db/Connection/PluginExecutionScope.php` 在 `dispatchPluginHttp()` 中通过已解析/冻结的 `$scope->installedVersion($pluginCode)` 判定插件安装状态（即便后续装配传入 `plugins: null` 也不绕过），在进入插件控制器前稳定返回 HTTP 403 `PLUGIN_DISABLED`。
   - `assertPluginHttpPermission()` 在状态检查之前先完成契约路由/处理器绑定校验、会话认证（401 `UNAUTHENTICATED`）与细粒度权限判定（403 `PERMISSION_DENIED`），避免匿名或越权探测插件安装状态；`PluginExecutionCatalog` 与 `tools/check-route-permission.php` 对 `permission_kind` / `permission_codes` 均按 fail-closed 严格校验。
   - `ConnectionRegistryTest` 已覆盖冻结账本拒绝、匿名/无权/有权及探针夹具端到端路径。

2. **PostgreSQL 63 字节标识截断清单对齐正确**
   - `tools/sand-plugin-migration-contract.php` 新增 `spmcPostgresIdentifier()`，对 `pk_{$table}` 超长标识按 PostgreSQL `NAMEDATALEN - 1 = 63` 字节规则截断，并同步对齐 `constraints`、`indexes` 键名与索引定义 SQL；`sand-plugin-init.php` 已前置约束表名为纯 ASCII 且 `<= 63` 字节，无多字节截断风险。
   - `ProbeMigrationSchemaTest::testPostgresPrimaryKeyShapeMatchesTruncatedIdentifier()` 已补充边界单测。

3. **合并 `main` 冲突解决与 CI 门禁状态**
   - 完整 diff 无任何合并冲突残留标记；`MigrationRunner::downgrade()` 放行 `'0000'` 初始空边界仅用于受 `MigrationDownPolicy` 约束的测试库回退闭环，无生产破坏性风险。
   - PR 状态为 `MERGEABLE`，全部 CI 门禁（`pre-merge --fast`、`phpunit`、`phpstan`、`security-regression`、`test-integrity`、`dependency-audit`、`postgres-integration-pg15/17`、`mysql-integration-mysql8.4` 及 `Devin Review`）均为 `SUCCESS`。

---

## Merge Log
```
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/263	Devin fixed all 2 findings
dependency-audit	pass	1m11s	https://github.com/supdger/sandadmin/actions/runs/51340710922/job/158610951167	
dependency-audit	pass	1m12s	https://github.com/supdger/sandadmin/actions/runs/51340722099/job/158610985878	
mysql-integration-mysql8.4	pass	3m35s	https://github.com/supdger/sandadmin/actions/runs/51340710761/job/158610951147	
mysql-integration-mysql8.4	pass	4m48s	https://github.com/supdger/sandadmin/actions/runs/51340722031/job/158610986766	
phpstan	pass	22s	https://github.com/supdger/sandadmin/actions/runs/51340710761/job/158610951356	
phpstan	pass	24s	https://github.com/supdger/sandadmin/actions/runs/51340722031/job/158610986666	
phpunit	pass	24s	https://github.com/supdger/sandadmin/actions/runs/51340710761/job/158610951420	
phpunit	pass	29s	https://github.com/supdger/sandadmin/actions/runs/51340722031/job/158610986458	
postgres-integration-pg15	pass	2m42s	https://github.com/supdger/sandadmin/actions/runs/51340710761/job/158610951559	
postgres-integration-pg15	pass	2m39s	https://github.com/supdger/sandadmin/actions/runs/51340722031/job/158610986767	
postgres-integration-pg17	pass	3m19s	https://github.com/supdger/sandadmin/actions/runs/51340710761/job/158610951482	
postgres-integration-pg17	pass	2m54s	https://github.com/supdger/sandadmin/actions/runs/51340722031/job/158610985941	
security-regression	pass	13s	https://github.com/supdger/sandadmin/actions/runs/51340710761/job/158610951115	
security-regression	pass	14s	https://github.com/supdger/sandadmin/actions/runs/51340722031/job/158610986542	
test-integrity	pass	14s	https://github.com/supdger/sandadmin/actions/runs/51340710761/job/158610950745	
test-integrity	pass	17s	https://github.com/supdger/sandadmin/actions/runs/51340722031/job/158610986818	
快档：pre-merge --fast（本地同一套门禁）	pass	3m19s	https://github.com/supdger/sandadmin/actions/runs/51340710761/job/158610951102	
快档：pre-merge --fast（本地同一套门禁）	pass	3m54s	https://github.com/supdger/sandadmin/actions/runs/51340722031/job/158610986576	
```

=== RUN COMPLETE ===
