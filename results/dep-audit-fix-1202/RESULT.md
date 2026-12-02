# dep-audit-fix-1202 RESULT

失败原因不是依赖漏洞本身：#149 的日志里 `composer audit` 通过、`sandadmin-artd` 生产依赖审计步骤也通过，真正打红的是发布链自检在剔除开发专用代码后跑 `tsc` 时，`AppEnv` 类型缺少 `enableMocks`。main 最近一次 `dependency-audit` 是通过的，不是 main 上同样失败。已从最新 main 开 `fix/dependency-audit-1202` 并提交 PR #150，修正这个类型形状，同时把可直接修复的 `dompurify` 升到 3.4.18；PR 上 16 项检查全部成功。尚未合并；剩下的 `i18next` 间接依赖公告没有兼容 20.x 的上游修复版，仓库已有运行补丁，本次没有新增忽略项。

## 1. 只读查明

### #149 失败日志

查看了 #149 两条 `dependency-audit` 失败运行：

| 运行 | 事件 | 结果 | 关键步骤结果 |
|---|---|---|---|
| `46830936428` | `pull_request` | failure | `Audit locked dependencies` success；`Audit production dependencies` success；`Run release pipeline self-check` failure |
| `46830866944` | `push` | failure | 同上 |

失败日志的实际 `##[error]`：

- `web/src/layouts/AnnouncementPopup.tsx(19,19)`：`Property 'enableMocks' does not exist on type 'AppEnv'`
- `web/src/layouts/AnnouncementPopup.tsx(24,11)`：同上
- `web/src/lib/adminClient.ts(124,9)`：同上

原因链：`tools/build-release.sh --self-check` 会按 `tools/dev-only-paths.txt` 把 `web/src/config/env.ts` 里的 `SAND-DEV-BEGIN/END` 块整段剔除。`enableMocks` 原来只在被剔除的哨兵块里声明；#141/#149 所在页面分支在哨兵块外使用它控制 mock 行为，所以普通源码类型检查能过，生产剥离后的类型检查失败。也就是说，红色检查名叫 `dependency-audit`，但失败点不是依赖审计步骤本身。

### main 是否同样失败

main 最近一次 `dependency-audit`：

- 运行 `46346102869`
- head：`b012dad91fed413b9e0fa6bc0b95dbd636820704`
- 结论：success
- 各步骤全 success，包括 `Audit locked dependencies`、`Audit production dependencies`、`Run release pipeline self-check`

所以 main 本身没有同样失败；失败是页面分支新增引用与生产剥离规则之间的类型形状冲突。

### 涉及包、公告、前后端和依赖层级

| 范围 | 包/版本 | 公告 | 直接/间接 | 结论 |
|---|---|---|---|---|
| 后端 composer | 无 | 无 | — | `composer audit --locked` 未发现公告 |
| `sandadmin-artd` 前端生产依赖 | `i18next@20.6.1` | GHSA-6jcc-5g8w-32mx，moderate | 间接：`@wangeditor/editor` → `@wangeditor/core` | 被仓库既有 `audit.ignore` 忽略，因为 `patchedDependencies` 已补 deepExtend；审计步骤退出码 0，不是失败原因 |
| `web` 前端生产依赖 | `dompurify@3.4.16` | GHSA-c6gr-qvv4-5v3f、GHSA-cg2g-xh64-v4q7、GHSA-mrv2-3pqr-j5jr，均 low | 直接依赖 | 已在本次升到 `3.4.18` |
| `web` 前端生产依赖 | `i18next@20.6.1` | GHSA-6jcc-5g8w-32mx，moderate | 间接：`@wangeditor/core` 要求 `^20.4.0` | 无兼容 20.x 修复版；仓库已有本地补丁，不强行跨大版本覆盖，也未新增忽略项 |

补充：当前 `dependency-audit` 工作流只显式审计 `sandadmin-artd` 的生产依赖；`web` 在 release 自检中安装和构建。上面的 `web` 漏洞是本地复核时额外确认的结果，不是 #149 日志里打红的直接原因。

## 2. 修复内容

分支：`fix/dependency-audit-1202`  
提交：`595b3ed11769b24bd60fe03480573b4f3c69f009`（`fix(web): close dependency audit gaps`）  
PR：#150 <https://github.com/supdger/sandadmin/pull/150>，目标 `main`，未合并。

改动文件：

- `web/src/config/env.ts`：`enableMocks` 在 `AppEnv` 类型层改成可选字段。运行值仍留在 `SAND-DEV` 哨兵块中，生产剥离后不存在该运行配置；哨兵块外代码把缺失当 false/undefined 处理，类型与剥离后的真实形状一致。
- `web/package.json`、`web/pnpm-lock.yaml`：`dompurify` `3.4.16` → `3.4.18`。

版本选择：`dompurify 3.4.18` 发布于 2026-11-14，距 2026-12-02 超过两周；未选 2026-11-22 发布、尚不足两周的 `3.5.0`。

未做的事：

- 未关闭检查；
- 未新增忽略名单；
- 未降低审计等级或门禁；
- 未修改、rebase 或合并其他改动单。

## 3. 本地验证

| 命令/检查 | 结果 |
|---|---|
| `tools/pre-merge.sh --fast` | 通过；含 PHPStan、deptrac、契约一致性、dev-only 引用、命名自查、前端 typecheck/eslint/vitest、PHPUnit unit 等 |
| `cd server && vendor/bin/phpunit --testsuite unit,contract` | 退出码 0；1446 tests、9184 assertions、104 incomplete |
| `cd server && vendor/bin/phpstan analyse --no-progress` | 通过（包含在 pre-merge 快档内） |
| `cd web && pnpm build` | 通过 |
| `bash tools/build-release.sh --self-check` | 通过，输出 `OK 自检通过` |
| `php tests/http-error-data-test.php` | 通过 |
| `cd server && composer validate --strict --no-check-publish` | 通过 |
| `cd server && php bin/ci/check-release-tags.php` | 通过，14 个 workerman/webman 包均有 release tag |
| `cd server && composer audit --locked` | 通过，未发现公告 |
| `cd sandadmin-artd && pnpm install --frozen-lockfile --ignore-scripts && pnpm audit --prod` | 退出码 0；仍有 1 条 moderate 显示为既有补丁忽略 |
| `cd web && pnpm audit --prod` | `dompurify` 三条 low 已消失；只剩 `i18next` GHSA-6jcc-5g8w-32mx 一条 moderate（见“剩余项”） |
| 命名自查 `naming_check.py code/notes/terms --diff` | 均退出码 0 |
| #149 复现验证 | 导出 `origin/feat/fe-batch1-leftovers-1201`，只套用本次 `AppEnv` 类型修正并执行生产剥离后，`cd web && pnpm typecheck` 通过 |

说明：本地未跑 PostgreSQL/MySQL 集成库测试，因为本任务没有配置测试数据库；对应两项已在 PR CI 上运行并通过。

## 4. PR 远端检查结果

PR #150 最终 `mergeStateStatus`：`CLEAN`。`statusCheckRollup` 共 16 条，全部 `SUCCESS`。因为分支 push 和 pull_request 各触发一次，下列检查均有两条成功记录。

| 检查 | pull_request 结果 | push 结果 |
|---|---|---|
| `dependency-audit` | SUCCESS（run `46842955583`） | SUCCESS（run `46842943999`） |
| `merge-gates` / 快档：pre-merge --fast（本地同一套门禁） | SUCCESS（run `46842955650`） | SUCCESS（run `46842943958`） |
| `merge-gates` / phpunit | SUCCESS（同上两个 run） | SUCCESS（同上两个 run） |
| `merge-gates` / phpstan | SUCCESS（同上两个 run） | SUCCESS（同上两个 run） |
| `merge-gates` / security-regression | SUCCESS（同上两个 run） | SUCCESS（同上两个 run） |
| `merge-gates` / postgres-integration-pg15 | SUCCESS（同上两个 run） | SUCCESS（同上两个 run） |
| `merge-gates` / postgres-integration-pg17 | SUCCESS（同上两个 run） | SUCCESS（同上两个 run） |
| `merge-gates` / mysql-integration-mysql8.4 | SUCCESS（同上两个 run） | SUCCESS（同上两个 run） |

## 5. 剩余项

1. `i18next@20.6.1` 是 `@wangeditor/core@1.1.19` 的间接依赖，上游声明范围 `^20.4.0`；公告修复版本是 `>=26.3.4`，没有兼容 20.x 的官方修复版。仓库已经用 `patchedDependencies` 把 deepExtend 的修复补进运行包；本次按要求没有强行跨 6 个大版本覆盖，也没有新增 audit ignore。
2. PR #150 未合并。现有 #141–#149 也尚未 rebase 或合入这次主干修复，所以那些改动单不会因为本 PR 自动变绿；后续需要先合并/吸收 main 中的修复，再重跑各自检查。

=== RUN COMPLETE ===
