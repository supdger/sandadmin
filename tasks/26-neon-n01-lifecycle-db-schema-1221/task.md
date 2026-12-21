# 施工包 N01　插件生命周期及对象所有权数据库结构（Neon 核心开发）

> 已获老板批准（INBOX-27：批准 Neon 执行 N01/N02/N03/N04/N06）。
> 严禁调用任何子代理；严禁擅自启 Docker/独立 MySQL/PG 容器做开发（仅自动化测试可用）；交付前必须跑通门禁并清理临时产物。

## 权威设计依据
请先完整阅读 `../design_contract.md`（Astra 6.3 独立深审定案）及仓内 `N00` 已冻结契约（`contract/openapi.yaml`、`contract/api-conventions.md`、`server/plugin/sandadmin/contract/kernel-api-surface.json`）。

## 本包范围与交付
独占范围：
- `server/plugin/sandadmin/database/migrations/`
- `server/plugin/sandadmin/database/migrations/mysql/`
- 两套 `schema-contract.json`
- 数据库结构生成与校验相关修改

交付要求（严格对照 `../design_contract.md` 的 N01 与 P0-01/P0-04/P0-08/P0-09/D01）：
1. 冻结宿主旧 AI 迁移编号 `0015–0040`，宿主新迁移从 `0041` 续编（绝不复用历史编号）。
2. 插件状态表升级：支持 7 态持久状态与旧 `installed` 数据安全迁移。
3. 生命周期申请表扩展（复用现有唯一索引实现单飞，不重复建 `active_key`）。
4. 新增对象所有权登记表 `sand_system_plugin_object`（落死对象所有权，禁止插件自报前缀取得删表权）。
5. 发布记录与恢复关联字段、PG 与 MySQL 8.4 双库结构清单（`schema-contract.json`）同步更新。
6. 严禁修改 N02/N03/N04/N06 独占目录。

## 验收与提交流程
1. 跑通 `bash tools/pre-merge.sh --fast`（含 PHPUnit、PHPStan、deptrac 等）及本包新增全部测试，确保全部 PASS。
2. 清理所有临时缓存和产物，提交到分支 `feat/1x-n01-lifecycle-db-schema-1221`（带 DCO `Signed-off-by`）并推送到 `origin`。
3. 使用 `gh pr create --base main --head feat/1x-n01-lifecycle-db-schema-1221 --title "feat(db): 落地 N01 插件生命周期与对象所有权双库表结构"` 创建 PR（如果 `origin/main` 尚未包含 N00，请先基于含 N00 的基线创建 PR）。
4. 输出 PR 链接、改动文件列表、核心契约核对项与门禁实跑结果。
