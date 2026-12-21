# 修复 PR #251 双库 schema-contract.json 字节对齐

仓库：`supdger/sandadmin`，分支：`feat/1x-n01-lifecycle-db-schema-1221`（PR #251）。

## 背景
PR #251 的 PG15/PG17 和 MySQL 8.4 迁移 `host/0001`–`host/0079` 已全部执行成功，仅 CI 的 `cmp -s /tmp/schema-contract.candidate.json plugin/sandadmin/database/migrations/schema-contract.json` 和 `mysql/schema-contract.json` 字节比对未过（手工编辑的 JSON 与 `build-reference-schema-contract.php` 输出存在字段/顺序/格式差异）。

## 要求
1. 严禁修改任何业务逻辑或迁移语义；仅核对并对齐：
   - `server/plugin/sandadmin/database/migrations/schema-contract.json`
   - `server/plugin/sandadmin/database/migrations/mysql/schema-contract.json`
2. 用一次性测试用 Docker 容器（跑完立刻 `docker rm -f` 销毁，绝不留残留容器）分别在 PostgreSQL 15 和 MySQL 8.4 上执行：
   - `SAND_TEST_SCHEMA_DB_URL=... php server/plugin/sandadmin/tests/Integration/Infra/Migration/build-reference-schema-contract.php > server/plugin/sandadmin/database/migrations/schema-contract.json`
   - `SAND_TEST_SCHEMA_DB_URL=... php server/plugin/sandadmin/tests/Integration/Infra/Migration/build-reference-schema-contract.php > server/plugin/sandadmin/database/migrations/mysql/schema-contract.json`
3. 核对 `git diff` 确认差异合理（仅反映 N01 新增的生命周期列与 `sand_system_plugin_object` 表/索引），运行 `bash tools/pre-merge.sh --fast` 通过。
4. 提交到 `feat/1x-n01-lifecycle-db-schema-1221` 并推送到远端（自动触发 PR #251 CI 重跑），确保销毁临时容器并清理临时文件。
5. 末行输出 `=== RUN COMPLETE ===`。
