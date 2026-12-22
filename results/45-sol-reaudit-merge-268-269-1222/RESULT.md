# 全绿返修 PR (#268/#269) Sol 复审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

### PR #268 `67c98cb` — REJECT · P1

宿主侧栏、菜单管理和角色授权树已清退内置 AI 条目，角色保存会保留存量旧权限。生成的 TS 和 PHP 路由均通过 `AI_ROUTE_RESIDUE` 规则复算，路由测试也已排除 404 通配并补上失效链接反例。 [MenuService.php:82–99](https://github.com/supdger/sandadmin/blob/67c98cb/server/plugin/sandadmin/src/Module/Menu/MenuService.php#L82-L99) · [RoleService.php:343–388](https://github.com/supdger/sandadmin/blob/67c98cb/server/plugin/sandadmin/src/Module/Org/RoleService.php#L343-L388) · [index.test.tsx:24–40](https://github.com/supdger/sandadmin/blob/67c98cb/admin-web/src/routes/index.test.tsx#L24-L40)

**上一轮要求的真实零插件验收仍缺证据。** 浏览器配置强制启用 mock，CI 的 E2E 步骤只检查套件是否存在。同一提交连接真实后端后，工作台空态、菜单管理、角色授权及系统路由有权和无权路径均缺运行记录。 [playwright.config.ts:16–24](https://github.com/supdger/sandadmin/blob/67c98cb/admin-web/playwright.config.ts#L16-L24) · [merge-gates-slow.yml:194–213](https://github.com/supdger/sandadmin/blob/67c98cb/.github/workflows/merge-gates-slow.yml#L194-L213)

### PR #269 `37382d2` — REJECT · P1

- **真实候选仍走非阻断检查。** CI 使用 `audit`，有违例也返回 0。`strict` 正例使用手写表名夹具，缺少同一候选的 PostgreSQL 和 MySQL 真实空安装证据。核心扫描仍静默跳过未知扩展名。 [merge-gates.yml:84–90](https://github.com/supdger/sandadmin/blob/37382d2/.github/workflows/merge-gates.yml#L84-L90) · [check-core-purity.php:345–362](https://github.com/supdger/sandadmin/blob/37382d2/tools/check-core-purity.php#L345-L362) · [tests/purity/run.php:196–215](https://github.com/supdger/sandadmin/blob/37382d2/tests/purity/run.php#L196-L215)
- **正式构建已检查待发归档，也修正了开发依赖声明误报。** 归档检查仍可省略权威发行清单，现有 CI 自检在打包前退出，缺少同一组合候选的真实归档通过及异常归档拒绝记录。 [build-release.sh:251–270](https://github.com/supdger/sandadmin/blob/37382d2/tools/build-release.sh#L251-L270) · [check-release-artifact.php:499–545](https://github.com/supdger/sandadmin/blob/37382d2/tools/check-release-artifact.php#L499-L545)

**组合复审 · P1。** 以 `f362146d` 做只读三方比较，27 个路径重叠，其中 24 个文本冲突、1 个修改／删除冲突。即使解冲突并重生成契约，严格检查仍会命中保留的 AI 业务代码、双库 `sand_ai_*` 表登记，以及 #268 的失效路由负例。调整合入顺序无法消除这些阻断。 [生成契约:4](https://github.com/supdger/sandadmin/blob/67c98cb/admin-web/src/api/v1/contract.generated.ts#L4) · [AI 契约测试:8](https://github.com/supdger/sandadmin/blob/37382d2/server/plugin/sandadmin/tests/Contract/Generated/AiContractTest.php#L8) · [AI 业务代码:8](https://github.com/supdger/sandadmin/blob/67c98cb/server/plugin/sandadmin/src/Domain/Ai/AiAgentRegistry.php#L8) · [PG:2074](https://github.com/supdger/sandadmin/blob/67c98cb/server/plugin/sandadmin/database/migrations/schema-contract.json#L2074) · [MySQL:1709](https://github.com/supdger/sandadmin/blob/67c98cb/server/plugin/sandadmin/database/migrations/mysql/schema-contract.json#L1709) · [路由负例:26、38](https://github.com/supdger/sandadmin/blob/67c98cb/admin-web/src/routes/index.test.tsx#L24-L40)

本轮完成只读源码核对、规则复算和三方比较。GitHub 日志查询受连接及权限限制，未独立复核 CI 状态。工作树干净，未执行合入。

模型记录为主 Agent `gpt-6.2-sol / high / openai`。子任务 `pr268`、`pr269` 各自请求 `gpt-6.2-sol / high`，实际均为 `gpt-6.2-sol / high / openai`。
=== RUN COMPLETE ===
