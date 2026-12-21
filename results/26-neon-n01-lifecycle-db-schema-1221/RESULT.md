# 26-neon-n01-lifecycle-db-schema-1221 执行结果

- 模型：gemini-4-neon-medium | 退出码：0 | 耗时：1117s | 基线：origin/main
- 分支：feat/1x-n01-lifecycle-db-schema-1221（HEAD: d0bc955）
- PR：https://github.com/supdger/sandadmin/pull/251

## Neon 报告

正在运行 `bash tools/pre-merge.sh --fast` 全量快档门禁，等待执行完成。
正在重新生成规范化 `schema-contract.json` 并运行 `bash tools/pre-merge.sh --fast` 全量快档门禁，等待结果。
已提交 N01 改动（带 DCO 签名），正在已提交分支上运行完整 `bash tools/pre-merge.sh --fast` 门禁（含 `origin/main...HEAD` 命名、SQL 与基线检查），等待结果。
已清理命名警告并更新本地提交，正在运行包含前端三道在内的完整 `bash tools/pre-merge.sh --fast`，等待结果。
正在推送分支 `feat/1x-n01-lifecycle-db-schema-1221` 并创建 PR，等待完成。
施工包 **N01（插件生命周期及对象所有权数据库结构）** 已完成提交、推送并创建 PR，所有改动严格限定在 N01 独占范围，未触及 N02/N03/N04/N06 独占目录，未启动任何子代理或开发用 Docker 数据库容器。

### 1. PR 与提交信息
- **PR 链接**：https://github.com/supdger/sandadmin/pull/251
- **分支**：`feat/1x-n01-lifecycle-db-schema-1221` → `main`（基线 `f362146`，已含 N00 冻结契约）
- **提交**：`d0bc955`（带 DCO `Signed-off-by`）

### 2. 改动文件列表（共 164 个文件）
- **PostgreSQL 迁移（0041–0079，39 组 up + down = 78 个文件）**：`server/plugin/sandadmin/database/migrations/0041_*.sql` ~ `0079_*.sql`
- **MySQL 8.4 迁移（0041–0079，39 组 up + down = 78 个文件）**：`server/plugin/sandadmin/database/migrations/mysql/0041_*.sql` ~ `0079_*.sql`
- **历史退役编号冻结清单**：[retired-host-migrations.json](file:///Users/supdger/agent-work/assistant/26-neon-n01-lifecycle-db-schema-1221/repo/server/plugin/sandadmin/database/migrations/retired-host-migrations.json)
- **旧 `installed` 数据幂等回填脚本**：[legacy_plugin_state_to_enabled.sql](file:///Users/supdger/agent-work/assistant/26-neon-n01-lifecycle-db-schema-1221/repo/server/plugin/sandadmin/database/migrations/backfill/legacy_plugin_state_to_enabled.sql)
- **双库结构契约清单**：
  - [schema-contract.json](file:///Users/supdger/agent-work/assistant/26-neon-n01-lifecycle-db-schema-1221/repo/server/plugin/sandadmin/database/migrations/schema-contract.json)（PostgreSQL）
  - [schema-contract.json](file:///Users/supdger/agent-work/assistant/26-neon-n01-lifecycle-db-schema-1221/repo/server/plugin/sandadmin/database/migrations/mysql/schema-contract.json)（MySQL 8.4）
- **静态结构校验与工具修复**：
  - [check-db-schema.php](file:///Users/supdger/agent-work/assistant/26-neon-n01-lifecycle-db-schema-1221/repo/tools/check-db-schema.php)（接入 `retired-host-migrations.json`，拦截 `0015–0040` 篡改与编号复用）
  - [typephp_check.php](file:///Users/supdger/agent-work/assistant/26-neon-n01-lifecycle-db-schema-1221/repo/tools/typephp_check.php)（diff 模式限定 `-- '*.php'`，避免大 JSON 结构清单触发 128MB 内存上限）
- **单元测试**：
  - [LifecycleSchemaN01Test.php](file:///Users/supdger/agent-work/assistant/26-neon-n01-lifecycle-db-schema-1221/repo/server/plugin/sandadmin/tests/Unit/Infra/Migration/LifecycleSchemaN01Test.php)（新增 N01 契约与冻结门禁回归测试）
  - [MysqlMigrationPairingTest.php](file:///Users/supdger/agent-work/assistant/26-neon-n01-lifecycle-db-schema-1221/repo/server/plugin/sandadmin/tests/Unit/Infra/Migration/MysqlMigrationPairingTest.php)（更新覆盖范围至 `0001–0079`）

### 3. 核心契约核对项
- **D01 / P0-09 历史编号冻结**：`0015–0040`（PG 52 份 + MySQL 52 份）已由 `retired-host-migrations.json` SHA-256 锁定并在 `check-db-schema.php` 强制校验（篡改报 `FROZEN_BYTES_CHANGED`，复用报 `RETIRED_VERSION_REUSED`）；宿主新迁移严格从 `0041` 续编。
- **P0-04 插件状态表升级（0041–0056）**：`sand_system_plugin.state` 升级支持 7 态持久状态（`installing`/`disabled`/`enabled`/`upgrading`/`uninstalling`/`uninstalled`/`broken`）并在 expand 阶段兼容旧 `installed`；新增 `resume_state`、`desired_state`、`state_version`、`active_release_id`、`pending_release_id`、`package_sha256`、`publisher_key_id`、`database_requirements`、`migration_namespace`、`last_request_id`、`residue`、`last_error_code` 及对应 CHECK 约束；独立幂等回填脚本负责将历史 `installed` 安全迁为 `enabled`。
- **P0-03 / P0-04 生命周期申请表扩展（0057–0077）**：保留并复用既有 `uk_sand_system_lifecycle_request_single_flight` 单飞唯一索引，**未新建 `active_key`**；放开 `requested_by` 可空以支持 CLI/部署通道；新增 `request_hash`、`actor_type`、`actor_ref`、`fence_token`、`attempt_no`、`release_id`、`previous_release_id`、`migration_batch_id`、`recovery_ref`、`approval_id`、`recovery_required`；扩展 `actor_type`/`source`/`kind`/`state`/`stage_key` CHECK 约束。
- **P0-08 对象所有权登记表（0078–0079）**：新增 `sand_system_plugin_object`，落地唯一约束 `uk_sand_system_plugin_object_identity (database_identity, schema_name, object_type, object_name)`、外键 `fk_sand_system_plugin_object_request`（`ON DELETE SET NULL`）与复合索引 `ix_sand_system_plugin_object_plugin_state (plugin_code, ownership_state)`。
- **双库结构清单同步**：PG 与 MySQL 8.4 两套 `schema-contract.json` 覆盖至 `0079`，`MigrationSchema::catalogProblems` 双库均为 `0`。

### 4. 门禁实跑结果
- **`bash tools/pre-merge.sh --fast`**：退出码 `0`（**全部门禁通过**）
  - `check-db-schema.php`：`PASS issues=0`
  - `PHPStan level max`：`[OK] No errors`
  - `deptrac`：`Violations 0`
  - `typephp_check`：`FAIL=0 WARN=0`
  - `naming_check`（`code`/`notes`/`terms`/`sql`）：0 FAIL / 0 WARN
  - 前端 `pnpm install` + `tsc --noEmit` + `eslint` + `vitest run`：全绿
  - `PHPUnit --testsuite unit`：`1948 tests, 11977 assertions` 全过（含新增 `LifecycleSchemaN01Test` 及 `MysqlMigrationPairingTest` / `DbSchemaGateTest` 共 40 tests / 758 assertions）
- **状态说明**：本轮已完成代码修改、本地 `--fast` 全量门禁验证、临时缓存（`.phpunit.cache`）清理与提交推送；未在本地擅自启库容器跑三库真库集成，三库（PG15/PG17/MySQL8.4）升级/回退/再升级实库验证交由受控 CI 流水线执行。

=== RUN COMPLETE ===
