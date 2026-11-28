# slow-pg-15-17-fix-1128 交付结果

## 结论

已在未合并 PR 中修复慢档 PostgreSQL 15/17 PHPUnit 红灯，并在最终提交上完成远端慢档验证：

- PR：<https://github.com/supdger/sandadmin/pull/130>（`OPEN`，未合并，`mergedAt=null`）
- 分支：`fix/slow-pg-15-17-fix-1128`
- 最终 HEAD：`559d35a6e2d14976461917264ab63aa6bbf1e55a`
- 手动触发慢档 run：<https://github.com/supdger/sandadmin/actions/runs/46167896605>
  - run conclusion：`success`
  - `postgres-15`：`success`，`Tests: 1208, Assertions: 8688, Incomplete: 101`
  - `postgres-17`：`success`，`Tests: 1208, Assertions: 8688, Incomplete: 101`
  - `mysql-8.4` 与 `e2e` job 原始结论仍为 `failure`，但这是仓库既有允许失败槽位；本次未修改这些登记。

## 基线差异

用户给定基线/失败 run headSha 是 `f1e7c5c8bca4229e00e696d828ead2ab80d49520`；开始施工时 `origin/main` 已前进到 `0b1fee11c39dd9915565641ae12d1da2de034adb`（merge PR #129）。为避免基于过期主线修复，本分支从当前 `origin/main` 的 `0b1fee11c39dd9915565641ae12d1da2de034adb` 拉出。当前 `origin/main` 仍是该 SHA。

原始失败证据：`https://github.com/supdger/sandadmin/actions/runs/46137841899`，postgres-15 job `140957031217`、postgres-17 job `140957031079` 均为 `Tests: 1208, Assertions: 8571, Errors: 24, Failures: 1, Incomplete: 101`。

## 根因

1. `.github/workflows/merge-gates-slow.yml` 用 `database/migrations/*.sql` 直接铺 PG 测试库，连 `*.down.sql` 也被当升级脚本执行；`0007_align_metric_sample_columns.down.sql` 在旧列结构上失败后中断后续 `0007` 升级，导致 `sand_system_metric_sample` 仍保持旧列，`MetricSampleColumnsTest::testColumnsMatchServerStatusFields` 按当前口径失败。
2. Dict/Package/Lifecycle 集成夹具使用不存在的服务端用户 id（如 actor 7、requested_by 9），违反 `created_by`/`updated_by`/audit actor/`requested_by` 外键。
3. 生命周期批量升级夹具的 `kind/target_code/items` 组合不满足 `ck_sand_system_lifecycle_request_batch`；未知 `stage_key='bogus'` 也被 `ck_sand_system_lifecycle_request_stage_key` 明确禁止。
4. 草稿公告夹具 `state='draft'` 却带非空 `published_time`，违反 `ck_sand_system_announcement_published`。
5. 第一轮修正后，远端慢档又暴露两个此前被 FK/CHECK 错误遮住的测试口径问题：PostgreSQL `jsonb` 不保留对象键写入顺序，断言不能依赖键序；生命周期单飞约束不允许同一用例同时存在两张活动申请。

## 提交与改动

共 3 个提交：

- `f17e8f6` `fix(test): 对齐慢档 PG 集成夹具与迁移执行`
- `84284c4` `fix(test): 对齐 jsonb 键序与生命周期单飞夹具`
- `559d35a` `fix(test): 统一 jsonb 规范化方法命名`

最终相对 `origin/main` 的 8 个文件差异：

- `.github/workflows/merge-gates-slow.yml`：PG 铺库改为 `php bin/migrate.php up --recovery-point=...`；迁移步骤失败按 `matrix.known_failure` 处理，PG15/17 为 false，MySQL 8.4 既有 true 不变。
- `server/tests/Support/UserFixture.php`：新增测试用户/部门 ensure 夹具，返回真实用户 id。
- `server/tests/Support/JsonCanonical.php`：新增 jsonb 断言用递归键序规范化；列表顺序仍参与严格比较。
- `server/tests/Support/LifecycleFixture.php`：`requested_by` 改用真实夹具用户 id。
- `server/tests/Integration/Module/Dict/DictServiceTest.php`：actor 使用真实用户 id；jsonb changes 断言先规范化键序。
- `server/tests/Integration/Module/Package/PackageOpsTest.php`：actor 使用真实用户 id；批量 items 断言先规范化键序；外部 executor 用例遵守单飞约束。
- `server/tests/Integration/Module/Lifecycle/LifecycleRepositoryTest.php`：批量/items 夹具满足 CHECK；未知 stage key 用例正向断言数据库拒绝非法值。
- `server/tests/Integration/Module/Notification/NotificationRepositoryTest.php`：草稿公告补 `published_time=null`，符合 draft/published 不变量。

## 明确未触碰/未使用

- 未给 PG15/17 使用 `known_failure`、allow failure、skip，也未降低 `MetricSampleColumnsTest` 的结构断言。
- 未修改 mysql-8.4 与 e2e 已登记允许失败槽位。
- 未修改 `dependency-audit` 工作流、`composer.lock`。
- 未启动本机隔离测试库，未新建 Docker/PG/MySQL 实例；远端 GitHub Actions 使用 workflow 自带服务容器。
- 未合并 PR，未发布、未部署、未出生产包。
- 未改 #114/#125/#126/#127/#128/#129 或 hr1c 作业目录。
- 最终 diff 不包含 `server/webman`、`server/windows.php` 等 composer 副产物。

## 本地验证（均未启隔离测试库）

- `composer install`：通过；一度生成的 `server/webman`/`server/windows.php` 已恢复，不在 diff。
- `php -l`：本次改动的 PHP 文件均无语法错误。
- Symfony YAML 组件解析 `.github/workflows/merge-gates-slow.yml`：通过。
- `MigrationCatalog::load()` 静态检查：只收录 0001–0007 升级文件，不收录 `.down.sql`。
- `cd server && vendor/bin/phpunit --testsuite unit`：`OK (737 tests, 6877 assertions)`。
- `cd server && vendor/bin/phpstan analyse --no-progress`：`[OK] No errors`。
- `naming_check.py code`：exit 0，无 FAIL/WARN。
- `naming_check.py notes`：exit 0，仅 INFO（第二轮注释占比 11.1%，第三轮 0.0%；第一轮 2.9%）。
- `naming_check.py terms tools/naming-terms.tsv`：exit 0。
- `naming_check.py sql`：exit 0；本次无 SQL 文件变更。
- `scan_change_quality.py`：`failures=0 review_leads=0 incomplete=0`。
- `git diff --check`：通过。
- 仓库内容审查：第二轮、第三轮均按实际 staged tree 执行 prepare/record/check；第一轮在注意到该规则后于仓库外克隆重建同一 staged tree 补做，`scan` 与 review check 均通过。首轮未能在真实仓库提交前执行是该流程偏差，已在这里明示。
- `cd server && vendor/bin/phpunit`（最终 HEAD、本机无 `SAND_TEST_DB_URL`）：exit 2，`Tests: 1212, Assertions: 7758, Errors: 4, Skipped: 190, Incomplete: 101`。4 个错误均为 `MigrationRunnerTest::tearDown()` 在无测试库时访问未初始化 typed property `$conn`（日志：`local-full-phpunit-final.log`）。这不是 PG15/17 原失败形态，且本任务明确不启本机隔离库，故未扩大修复范围。

## 远端验证

- 手动慢档 run `46167231139`（中间提交 `f17e8f6`）：PG 从 24 errors + 1 failure 收敛到 1 error + 2 failures，暴露 jsonb 键序与单飞夹具两个后续问题。
- 手动慢档 run `46167658368`（中间提交 `84284c4`）：整体 `success`，PG15/17 `success`。
- 手动慢档 run `46167896605`（最终提交 `559d35a`）：整体 `success`，PG15/17 `success`，两侧 PHPUnit 摘要均为 `Tests: 1208, Assertions: 8688, Incomplete: 101`。
- PR #130 快档最终状态：`dependency-audit`、`phpunit`、`phpstan`、`security-regression`、`快档：pre-merge --fast` 均为 pass（push 与 pull_request 两组触发均 pass）。
- PR #130 当前仍为 OPEN/未合并；`mergeable=MERGEABLE` 只是 GitHub 状态，不代表已合并或获准合并。

## 证据文件

- 原始失败日志：`evidence/pg15-job.log`、`evidence/pg17-job.log`
- 中间验证日志：`evidence-pr130/pg15-job.log`、`evidence-pr130/pg17-job.log`
- 最终慢档日志：`evidence-final/pg15-job.log`、`evidence-final/pg17-job.log`
- 本机无库全量 PHPUnit：`local-full-phpunit-final.log`
- staged 命名检查输入：`staged.diff`、`staged-round2.diff`、`staged-round3.diff`
- 仓库内容审查记录：`repository-review.json`、`repository-review-round2.json`、`repository-review-round3.json`

## 剩余风险/未做项

- `Incomplete: 101` 为仓库既有测试状态，本次未解释为通过，也未展开处理。
- 本机无库环境下 `MigrationRunnerTest::tearDown()` 仍有 4 个 typed-property 错误；远端有库慢档不受该问题影响。是否修这个 harness 问题应另起小修。
- mysql-8.4 方言迁移与 e2e 套件仍是仓库既有缺口，本次只保留其既有允许失败登记，未掩盖也未修复。
- 本次包含 GitHub Actions 门禁文件和测试语义修正，虽然慢档整体与快档已通过，仍需人工 review 后由有权限者决定是否合并。

## 执行记录

- 执行角色：`dv-implementer`；系统标识模型：SWE-2.1 High。
- 本结果文件路径：`/Users/supdger/agent-work/assistant/slow-pg-15-17-fix-1128/RESULT.md`
