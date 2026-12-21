# 施工包 N02　多命名空间迁移执行器（Neon 核心开发）

> 已获老板批准（INBOX-27：批准 Neon 执行 N01/N02/N03/N04/N06）。
> 严禁调用任何子代理；严禁擅自启 Docker/独立 MySQL/PG 容器做开发（仅自动化测试可用）；交付前必须跑通门禁并清理临时产物。

## 权威设计依据
请先完整阅读 `../design_contract.md`（Astra 6.3 独立深审定案）及仓内 `N00` 已冻结契约（`contract/openapi.yaml`、`contract/api-conventions.md`、`server/plugin/sandadmin/contract/kernel-api-surface.json`）。

## 本包范围与交付
独占范围：
- `server/plugin/sandadmin/src/Infra/Migration/`
- `server/plugin/sandadmin/src/Infra/Db/Connection/NamedMigrationConnectionProvider.php`
- `server/plugin/sandadmin/bin/migrate.php`
- 配套迁移器单元测试与集成测试

交付要求（严格对照 `../design_contract.md` 的 N02 与 P0-01/P0-02/P0-09）：
1. 引入 `MigrationTarget` 与命名空间级执行计划，支持宿主与多插件命名空间边界隔离，禁止跨命名空间操作。
2. 支持方言结构清单加载、数据库角色与身份核验、退役编号区间（`0015–0040`）支持。
3. 落死 PG（DDL 事务回滚）与 MySQL 8.4（DDL 隐式提交中断恢复、第 N 条 SQL 失败矩阵与人工结案条件）的明确失败契约。
4. 插件 SQL 许可范围校验，统一升级、状态、诊断与结案命令接口。
5. 严禁修改 N01/N03/N04/N06 独占目录。

## 验收与提交流程
1. 跑通 `bash tools/pre-merge.sh --fast`（含 PHPUnit、PHPStan、deptrac 等）及本包新增全部测试，确保全部 PASS。
2. 清理所有临时缓存和产物，提交到分支 `feat/1x-n02-multi-ns-migrator-1221`（带 DCO `Signed-off-by`）并推送到 `origin`。
3. 使用 `gh pr create --base main --head feat/1x-n02-multi-ns-migrator-1221 --title "feat(migration): 落地 N02 多命名空间迁移执行器与历史接管"` 创建 PR（如果 `origin/main` 尚未包含 N00，请先基于含 N00 的基线创建 PR）。
4. 输出 PR 链接、改动文件列表、核心契约核对项与门禁实跑结果。
