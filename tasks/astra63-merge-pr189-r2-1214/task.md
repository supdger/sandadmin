你是 SandAdmin 1.x 首席独立架构与安全终审官（GPT-6.3 Astra）。本轮对第二步统一整合 PR #189（分支 `feat/step2-unified-1208`，已合入最新 `origin/main` 解决冲突并升级安全依赖且 CI 全绿）做最终只读终审。

所有材料已准备在当前任务目录：
- `prs/pr-189.meta.txt`（PR 元数据与全部 CI 检查快照）
- `repo/`（完整代码库，`origin/main` 为基线，已拉取 PR #189 最新提交到分支 `pr-189`）

请严格核对以下全部要点（直接用 git diff/show 查 `repo/` 中的 `origin/main..pr-189`）：
1. 本次合并 `origin/main` 解决冲突与升级 `server/composer.lock` 后，所有核心数据库底座与安全门禁是否保持完整无回归：
   - `.github/workflows/merge-gates-slow.yml` 保持 `DB_MIGRATION_SERVER_ID`；
   - `server/phpstan/ResidentStateRule.php` 未放宽豁免；
   - 0008/0009 迁移回退锁表门禁、`PluginExecutionScope`、`NamedMigrationConnectionProvider`、`LeasedSnowflake` 租约见证、`DeptService` 乐观锁与版本比对、双库 `schema-contract.json` 完整保留；
   - `server/composer.lock` 仅做最小安全版本升级且 `dependency-audit` 通过。
2. 范围红线：未触碰 `pet_retail`、进销存、旧 `sand-package` 或双库正式迁移目录封存的 `0001-0007` SQL；无为了凑绿而跳过测试或削弱安全门禁。
3. CI 全部通过（覆盖 PG15、PG17、MySQL 8.4、`pre-merge --fast`、PHPUnit、PHPStan、security-regression、test-integrity、dependency-audit）且处于可合并无冲突状态。

输出要求（严格遵守）：
- 第一行必须且只能是：
  `MERGE_ORDER: 189`（若通过可合入）或 `MERGE_ORDER: NONE`（若打回）
- 下面用简明中文逐项列出：绑定 HEAD SHA、裁决（APPROVE / REJECT）、关键核验项（带文件路径）；若打回则明确列出剩余必须修复项。
- 报告末尾以 `=== AUDIT REPORT END ===` 结尾。
