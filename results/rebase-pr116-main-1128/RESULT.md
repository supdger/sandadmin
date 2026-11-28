# PR #116 接主线结果（2026-11-28T20:11Z）

## 结论

完成：`feat/package-reject-migrations` 已在独立克隆中接入当前 `origin/main`，冲突已解，merge commit 已用普通 push 推到原 PR 分支。PR #116 仍为 OPEN，未合并。

- 仓库：`https://github.com/supdger/sandadmin`
- PR：`https://github.com/supdger/sandadmin/pull/116`
- 分支：`feat/package-reject-migrations`
- 开工 head：`00c772dc5aac144219a793990f5bb725270e3a08`
- 最终 head / merge commit：`91cf4542e7444f771315cb5a9b6aed3285fea45b`
- merge commit parents：`00c772dc5aac144219a793990f5bb725270e3a08` + `ec6bb8798b153ebe09b07641d08dc2551b31db16`
- 最终净差异（`git diff --shortstat origin/main..HEAD`）：`26 files changed, 219 insertions(+), 46 deletions(-)`
- 工作目录：`/Users/supdger/agent-work/assistant/rebase-pr116-main-1128/repo`
- `model.txt`：开工核对已是精确值 `swe-2-1-high`，未改动。

明确声明：**未合入、未发布、未出生产包、未部署**。未合并/关闭本 PR 或任何其他 PR；未启动本机隔离测试库；未建库；未跑慢档/全矩阵，也不声称主线慢档已经全部绿。

## 主线锚点核验

开工 `git fetch origin --prune` 后：

```text
origin/main = ec6bb8798b153ebe09b07641d08dc2551b31db16
git merge-base --is-ancestor ec6bb8798b153ebe09b07641d08dc2551b31db16 origin/main
=> exit 0（YES）
```

该提交本身证据：

```text
ec6bb8798b153ebe09b07641d08dc2551b31db16
parents: 1cd67b2a478c426346f1ac4bc55e5c5b32435717 9acac4c00fa26a2e287647616cd10f6ad096b83a
subject: Merge pull request #117 from supdger/feat/outbound-http
```

因此接的是包含 PR #117 merge commit 的当前主线，不是只接到 `1cd67b2a478c426346f1ac4bc55e5c5b32435717`。

推送后远端核验：

```text
origin/feat/package-reject-migrations = 91cf4542e7444f771315cb5a9b6aed3285fea45b
git merge-base --is-ancestor ec6bb8798b153ebe09b07641d08dc2551b31db16 origin/feat/package-reject-migrations
=> exit 0（YES）
origin/main = ec6bb8798b153ebe09b07641d08dc2551b31db16
```

## PR 状态

开工查询（`gh pr view 116`）：

```json
{
  "state": "OPEN",
  "closed": false,
  "mergedAt": null,
  "mergeCommit": null,
  "headRefName": "feat/package-reject-migrations",
  "headRefOid": "00c772dc5aac144219a793990f5bb725270e3a08",
  "baseRefName": "main",
  "mergeable": "CONFLICTING",
  "mergeStateStatus": "DIRTY",
  "isDraft": false
}
```

`git ls-remote` 同时确认远端分支与 `refs/pull/116/head` 都是 `00c772dc5aac144219a793990f5bb725270e3a08`；远端分支当时不包含 `ec6bb8798b153ebe09b07641d08dc2551b31db16`。

最终查询：

```json
{
  "state": "OPEN",
  "closed": false,
  "mergedAt": null,
  "mergeCommit": null,
  "headRefOid": "91cf4542e7444f771315cb5a9b6aed3285fea45b",
  "mergeable": "MERGEABLE",
  "mergeStateStatus": "UNSTABLE"
}
```

`UNSTABLE` 的原因见下方“远端 CI 观察”；它不是已合并状态，PR 仍 OPEN。

## 冲突与解法

执行的是：

```bash
git checkout -b feat/package-reject-migrations --track origin/feat/package-reject-migrations
git merge origin/main
```

未使用 rebase、force push、`reset --hard`、`--no-verify`。

共有 21 个冲突文件。`contract/openapi.yaml` 自动合并成功：主线新增内容保留，PR 新增的 `PLUGIN_MIGRATIONS_FORBIDDEN` 错误码及三个插件端点的 `x-error-codes` 也保留。

### 1. `tools/package-ops`（2 个真实内容冲突）

两侧意图：

- PR 侧：失败输出透出结构化 `error_code`，让 `PLUGIN_MIGRATIONS_FORBIDDEN` 可机读。
- 主线侧：CLI 文案改走 `PackageText::message()` 本地化/集中文案，并有信任根相关改造。

解法：不整文件选边，保留两边意图：

- `check` 失败路径：先输出非空 `error_code`，再输出 `PackageText::message('cli_check_failed')`。
- `install/upgrade/uninstall` 失败路径：先输出 `PackageText::message('cli_stage_failed', ...)`，再输出非空 `error_code`。
- 未新增功能，未按后续规则重构既有代码。

附加语法证据：`php -l tools/package-ops` exit 0，输出 `No syntax errors detected in tools/package-ops`。

### 2. 20 个契约生成物（每个文件 1 个冲突，均为源哈希行冲突）

这些文件不是手工整文件选边：在自动合并后的 `contract/openapi.yaml` 上运行仓内权威生成器 `php tools/contract-build`，让生成物同时反映主线当前契约面与 PR 新增错误码；随后 `php tools/contract-build --check` 通过。这样既保留主线生成器/契约现状，也保留 PR 的 `PLUGIN_MIGRATIONS_FORBIDDEN` 契约意图。

逐个文件如下，处理方式均相同（重新生成而非选边）：

| 冲突文件 | 解法 |
| --- | --- |
| `server/config/connection-budget.generated.json` | 由 `php tools/contract-build` 按合并后 openapi 重新生成 |
| `server/config/plugin-routes.generated.json` | 同上 |
| `server/config/route.generated.php` | 同上 |
| `server/src/Contract/Generated/ErrorCodeRegistry.php` | 同上；结果含 `PLUGIN_MIGRATIONS_FORBIDDEN` 常量、HTTP 422 映射和 ALL 条目 |
| `server/src/Contract/Generated/McpToolRegistry.php` | 同上 |
| `server/src/Contract/Generated/PermissionRegistry.php` | 同上 |
| `server/tests/Contract/Generated/AnnouncementsContractTest.php` | 同上 |
| `server/tests/Contract/Generated/ContractSurfaceTest.php` | 同上 |
| `server/tests/Contract/Generated/DashboardContractTest.php` | 同上 |
| `server/tests/Contract/Generated/DictsContractTest.php` | 同上 |
| `server/tests/Contract/Generated/FilesContractTest.php` | 同上 |
| `server/tests/Contract/Generated/LifecycleContractTest.php` | 同上 |
| `server/tests/Contract/Generated/MeContractTest.php` | 同上 |
| `server/tests/Contract/Generated/MenusContractTest.php` | 同上 |
| `server/tests/Contract/Generated/NotificationsContractTest.php` | 同上 |
| `server/tests/Contract/Generated/OrgContractTest.php` | 同上 |
| `server/tests/Contract/Generated/PluginsContractTest.php` | 同上；结果含 `PLUGIN_MIGRATIONS_FORBIDDEN` |
| `server/tests/Contract/Generated/SystemContractTest.php` | 同上 |
| `server/tests/Contract/Generated/TasksContractTest.php` | 同上 |
| `web/src/api/v1/contract.generated.ts` | 同上；结果含 `PLUGIN_MIGRATIONS_FORBIDDEN` 类型与三个端点的 errorCodes |

生成器输出：

```text
warning: 插件 sandadmin 无契约片段，路由走旧机制（config/route.php）
warning: 插件 sandpackage 无契约片段，路由走旧机制（config/route.php）
PASS 契约构建完成（20 个产物，102 个 operation）
```

`php tools/contract-build --check`：`PASS 产物与契约源一致`，exit 0。

### 自动合并但人工复核过的关键文件

- `server/src/Module/Package/PackageArchive.php`：主线 `extract` → `unpack` 改名保留；PR 的 zip 条目 `migrations` 目录段拒收、manifest 非空 `migrations` 字段拒收、`error_code=PLUGIN_MIGRATIONS_FORBIDDEN` 逻辑保留。
- `server/src/Module/Package/PackageExecutor.php`：主线信任根/`PackageTrustStore`、构建清单闸、签名参数改造保留；PR 的 `error_code` 返回字段与 inspect 失败透传保留。
- `server/tests/Unit/Module/Package/PackageArchiveTest.php`、`server/tests/Unit/Module/Package/PackageExecutorTest.php`：PR 新增 migrations 拒收用例保留，同时与主线新的构造参数、签名夹具和 `unpack` 命名共存。
- 上述文件无冲突标记，最终 unit 与 PHPStan 均通过。

## merge 与 push

merge commit：

```text
commit 91cf4542e7444f771315cb5a9b6aed3285fea45b
parents 00c772dc5aac144219a793990f5bb725270e3a08 ec6bb8798b153ebe09b07641d08dc2551b31db16
subject Merge remote-tracking branch 'origin/main' into feat/package-reject-migrations
```

推送前再次 `git fetch origin --prune`：

```text
remote branch = 00c772dc5aac144219a793990f5bb725270e3a08
local head    = 91cf4542e7444f771315cb5a9b6aed3285fea45b
git merge-base --is-ancestor origin/feat/package-reject-migrations HEAD => YES
origin/main = ec6bb8798b153ebe09b07641d08dc2551b31db16
required merge in origin/main => YES
```

普通 push（非 force）结果：

```text
git push origin feat/package-reject-migrations
To https://github.com/supdger/sandadmin.git
   00c772d..91cf454  feat/package-reject-migrations -> feat/package-reject-migrations
exit 0
```

推送后 `git ls-remote origin refs/heads/feat/package-reject-migrations` 为 `91cf4542e7444f771315cb5a9b6aed3285fea45b`，与本地 head 相同。

## 本地检查

依赖准备：`cd server && composer install --no-interaction`，exit 0。Composer 过程中重复出现既有提示 `Class support\Plugin is not autoloadable, can not call post-package-install script`，但最终 autoload 生成和 `php support/sand-publish.php` 完成。该发布步骤曾按骨架覆盖 `server/webman`、`server/windows.php`，造成与主线意图无关的工作树副作用；提交前已用 `git restore -- server/webman server/windows.php` 恢复，最终差异不含这两个文件。

| 命令 | 退出码 | 结果摘要 |
| --- | ---: | --- |
| `php tools/contract-build` | 0 | PASS，20 个产物，102 个 operation；仅有 sandadmin/sandpackage 无契约片段 warning |
| `php tools/contract-build --check` | 0 | `PASS 产物与契约源一致` |
| `php -l tools/package-ops` | 0 | `No syntax errors detected in tools/package-ops` |
| `cd server && vendor/bin/phpunit --testsuite unit` | 0 | `OK (880 tests, 7392 assertions)` |
| `cd server && vendor/bin/phpstan analyse` | 0 | `[OK] No errors`（611 个文件） |
| `tools/pre-merge.sh --fast` | 0 | 末尾 `全部门禁通过`；其中前端 Vitest `125 passed` 文件、`536 passed`/`2 skipped`，PHPUnit unit `OK (880 tests, 7392 assertions)` |

`tools/pre-merge.sh --fast` 已先读脚本确认：脚本文头明确“不启动容器、不建库”，`--fast` 只跑无需数据库的 unit 套件；本次也未配置 `PRE_MERGE_DB`、未启动数据库、未建库、未跑 integration/慢档。

命名自查在 pre-merge 中无 FAIL，但有 WARN/INFO，按要求说明：

- `WARN 空泛词 server/src/Module/Package/PackageExecutor.php:415 $dataRemoved`：`dataRemoved` 是主线/PR 既有返回字段与参数名；本行因给既有 `report()` 签名追加 `errorCode` 而被 diff 扫描命中。重命名属于既有契约/代码改造，不是本次解冲突所需，且任务明确禁止借机按正式规则改造现有代码，故保留。
- `WARN 注释占比 *.php 29.9%`：主要来自 PR 既有实现/测试中对“迁移执行器未实现前的过渡闸”的约束性说明；未通过删注释或重排代码来机械消 WARN。
- `INFO 注释占比 *.ts 25.0%`：生成 TS 差异附近的说明性注释比例提示，非 FAIL。

证据日志已留在任务目录：

- `contract-build.log`
- `contract-check.log`
- `package-ops-lint.log`
- `phpunit-unit.log`
- `phpstan.log`
- `pre-merge-fast.log`
- `push.log`

## 远端 CI 观察（不作为本地快档替代）

推送后 GitHub 同时触发 push 与 pull_request 两套 `merge-gates`：

- push event run `46184658039`（同一 head `91cf4542e7444f771315cb5a9b6aed3285fea45b`）：`phpstan`、`phpunit`、`security-regression`、`快档：pre-merge --fast` 全部 pass；其中 fast 为 `2m32s`。
- dependency audit 两个事件均 pass：`46184658061`（56s）与 `46184662418`（1m19s）。
- pull_request event run `46184662380`：`phpstan`、`phpunit`、`security-regression` pass，但 `快档：pre-merge --fast` job `141101756244` fail。

失败点不是 PHP 单测、PHPStan、契约一致性或冲突文件：Vitest 显示 `Test Files 125 passed (125)`、`Tests 536 passed | 2 skipped (538)`，但额外有 1 个 unhandled error：

```text
TypeError: Cannot read properties of null (reading 'nodeType')
@douyinfe/semi-foundation ... isElement.js
@douyinfe/semi-ui ... tooltip/index.js
This error originated in "src/pages/org/depts/DeptsPage.test.tsx" test file.
FAIL: vitest
```

归因证据：

- 同一 head 的 push event fast job 已 pass，pull_request event fast job fail，表现为前端测试未处理异步/环境不稳定性。
- 本 PR 相对主线的净 diff 在 `web/` 下只有 `web/src/api/v1/contract.generated.ts`；`web/src/pages/org/depts/DeptsPage.test.tsx` diff 行数为 0，`web/package.json`/`web/pnpm-lock.yaml` diff 行数为 0。
- 本次冲突解法没有改前端运行时代码、依赖或该测试。

因此该远端失败不能写成通过；按现有证据它更像主线既有/环境性前端 flake，不是本次冲突解错，但本任务没有擅自改测试或 CI 去掩盖它。相关完整 job 日志保存在 `ci-pull-request-pre-merge-fast-job.log`。

## 未做事项与边界

- 未合并 PR #116，未关闭任何 PR。
- 未发布、未出生产包、未部署。
- 未启动本机隔离测试库、未建库、未跑 integration/慢档/三库矩阵。
- 未做 12k、第 128 后续、新项，未进入第 121 单。
- 未修改 `feat/graceful-drain`、`feat/graceful-drain-1128`、`feat/observability-base`、`feat/route-permission-gate`、`feat/outbound-http`。
- 未改 mysql-8.4 或 e2e 已登记允许失败口径。
- 未声称主线慢档已经全部绿。
