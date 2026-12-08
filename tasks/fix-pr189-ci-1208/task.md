在 `supdger/sandadmin` 仓库的既有分支 `feat/step2-unified-1208`（对应 PR #189：https://github.com/supdger/sandadmin/pull/189）上，修绿 GitHub Actions 的全部 CI 检查，绝不新开 PR，绝不合并 PR，绝不削弱任何安全或审计门禁。

## 当前 CI 失败项（必须全部修绿）
1. **`pre-merge --fast` 的 `naming_check` 3 处命名告警**：
   - `server/src/Infra/Cache/FallbackCache.php:78`：`isKeyApprovedByBatch`（5 词超 4 词上限，改为如 `isKeyBatchApproved` 并同步全部调用点与测试）。
   - `server/src/Infra/Migration/MigrationRunner.php:907`：`assertProtectedTableConsumersAbsent`（5 词超 4 词上限，改为如 `assertTableConsumersAbsent` 并同步全部调用点与测试）。
   - `server/tests/Integration/Infra/Id/IdNodeRepositoryTest.php:115`：`$pipesList`（去掉类型词后缀 `List`，改为如 `$workerPipes`）。
2. **三项双库集成作业（`postgres-integration-pg15`、`postgres-integration-pg17`、`mysql-integration-mysql8.4`）在执行 `php bin/migrate.php up --connection=default` 时报错**：
   - 报错：`命名迁移连接缺少登记的服务端物理身份（server_id），禁止执行`（`server/src/Infra/Migration/MigrationCommand.php:396`）。
   - **严禁削弱 `MigrationCommand.php` 里的 fail-closed 物理身份核对**。
   - 核查 `MigrationCommand.php` 和连接注册表如何读取 `expectedServerId`（环境变量/配置字段），在 `.github/workflows/merge-gates.yml` 里于执行 `bin/migrate.php` 前，从对应的 CI 临时测试库实时查出实际 `server_id` 并通过正式登记环境变量/配置传入，让 CI 严格走通相同的服务端物理身份比对。
3. 推送后用 `gh pr checks 189 -R supdger/sandadmin --watch` 等待全部 GitHub Actions 跑完；如果迁移通过后双库集成测试还有任何具体失败项，按日志在同分支彻底修完再推，直到 PR #189 全部检查全绿。

## 红线
- 不触碰 `pet_retail`、进销存、旧 `sand-package` 或封存的 `0001`–`0007` SQL。
- 不跳过、注释或削弱任何测试或安全检查。
- 不用 `force push`，提交用 `git -c user.name="supdger" -c user.email="supdger@gmail.com" commit`。
- 不合并 PR。

## 验收与汇报
- 本地确认 `bash tools/pre-merge.sh --fast` 退出码 0（含 `naming_check`、PHPUnit、PHPStan）。
- 确认 `gh pr checks 189 -R supdger/sandadmin` 全部 PASS。
- 输出简洁结果（包含最新 commit SHA、改动点、全部检查通过情况），末行输出：`=== RUN COMPLETE ===`
