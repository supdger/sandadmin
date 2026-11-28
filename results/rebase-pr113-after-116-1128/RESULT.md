# RESULT — PR #113 分支接轨已含 PR #116 的 main（2026-11-28）

## 开工基线

- 开工时 `origin/main` 完整 SHA：`7240c5ebfc8b9cdbd5b5a3c8793223f495239763`——**等于**（自然也是祖先）给定主线合并提交 `7240c5e`。
  `git merge-base --is-ancestor 7240c5ebfc8b9cdbd5b5a3c8793223f495239763 origin/main` → YES。
- 开工分支 `feat/route-permission-gate` head：`e7ec20ec2ee4123a3422cdb20096d3e1711e83bb`，
  相对 origin/main ahead 10 / behind 4；`7240c5e` 当时不是其祖先。

## 合并结果

- 在分支上执行 `git merge --no-edit origin/main`：**无任何冲突**，自动合并完成（26 个文件、+219/−46，全部来自主线侧改动）。
- 最终分支 head（merge commit）：`ad505a99c6fa7ebefc4def9d707e24001da42bfc`
  - parents：`e7ec20ec2ee4123a3422cdb20096d3e1711e83bb` 与 `7240c5ebfc8b9cdbd5b5a3c8793223f495239763`
- 核实：`7240c5e` 与 `origin/main`（开工时最新 = `7240c5e` 本身）均为最终 head 的祖先（`git merge-base --is-ancestor` 均 YES）。
- 因无冲突，`tools/pre-merge.sh` 与 `tools/dev-only-paths.txt` 未经手工改动，合并后核实两边意图完整：
  - `tools/pre-merge.sh` 门禁顺序保持主线结构：契约一致性 → **路由权限门禁**（check-route-permission）→ 危险函数白名单扫描 → 输入输出三条禁令 → **出站 HTTP 原语扫描**（唯一豁免 src/Infra/Http/）→ dev-only 引用门禁等，出站扫描未被挤掉。
  - `/health/live` 仍是 `x-permission: public` 的窄例外：`tools/check-route-permission.php` 只认 `LivenessProbe::respond(` 真实静态调用形态证据，不认裸词/注释；未加路径白名单、未加登录、未改本机限制。`/health/ready` 尚未接入（openapi 注明随 3I-5b 另行接入），**没有**与 live 混成一条豁免。
  - `tools/dev-only-paths.txt` 保持双方清单完整（rm/strip 条目齐全）。

## 本地检查（未启隔离测试库，均为本机直接跑）

| 命令 | 退出码 | 结果 |
| --- | --- | --- |
| `cd server && vendor/bin/phpunit --testsuite unit`（首跑） | 1 | Tests: 919, Assertions: 7489, **Failures: 2**，均为 `CurlOutboundClientTest`（见下） |
| `cd server && vendor/bin/phpunit --testsuite unit`（重跑） | 0 | **OK (919 tests, 7490 assertions)** |
| `cd server && vendor/bin/phpstan analyse --memory-limit=1G` | 0 | `[OK] No errors`（level max，623 文件） |
| `bash tools/pre-merge.sh --fast` | 0 | **全部门禁通过**；其内部 phpunit 全绿 OK (919 tests, 7490 assertions)，前端 tsc/eslint/vitest 全过 |

关于首跑 2 个失败的如实说明：

- `testGetReturnsStatusHeadersBody`（断言假服务收到 1 条请求、实际 2 条）与 `testConnectRefusedIsTransportError`（连接拒绝未抛异常）均为 `tests/Unit/Infra/Http/CurlOutboundClientTest.php` 中依赖本机回环时序的用例（FakeHttpServer 停止/端口释放存在竞态，测试注释自述回环环境限制）。
- 合并树与 `origin/main` 在 `server/src/Infra/Http`、`server/src/Domain/Http`、`server/tests/Unit/Infra/Http`、`server/tests/Support/FakeHttpServer.php` **零差异**（`git diff HEAD origin/main -- <这些路径>` 为空）——该测试代码完全是主线内容，失败非本次合并引入，属主线在本机环境的偶发/时序问题。
- 证据：首跑失败日志 `evidence-phpunit-first-run.log`；单独 `--filter CurlOutboundClientTest` 重跑时 connect-refused 仍失败 1 次（23 tests, 1 failure）；随后全量重跑与 pre-merge 内部跑均全绿（`evidence-phpunit-rerun.log`、`evidence-premerge-fast.log`）。
- 本轮未观察到 IconPicker 偶发 TypeError。
- 未使用旧的 815/883/911 数字；以上数字全部来自本次实际运行（919 为本轮真实用例总数）。

## PR #113 状态（push 后 `gh pr view` 记录）

- URL：https://github.com/supdger/sandadmin/pull/113
- state：**OPEN**（未合并、未关闭）
- headRefName：`feat/route-permission-gate`
- headRefOid：`ad505a99c6fa7ebefc4def9d707e24001da42bfc`（与本地最终 head 一致）
- isDraft：false；mergeStateStatus：UNKNOWN（GitHub 尚在计算）

## Push

- 普通 `git push origin feat/route-permission-gate` 一次成功（`e7ec20e..ad505a9`），非 force push，未遇远端竞态。

## 明确声明

- `7240c5e` 已是最终分支祖先。
- 未合并 PR、未关闭 PR、未新开重复 PR。
- 未发布、未出生产包、未部署。
- 未启动隔离测试库、未建库/删库。
- 未 force push、未 rebase、未 `reset --hard`、未用 `--no-verify`。
- 未触碰并行作业 `12k-graceful-drain-1128` 的分支或工作树，未打断其他作业。
- 未做 12k、PR #128 后续、PR #121，未加新功能、未借机改进现有代码。
- 未改 mysql-8.4/e2e 已登记允许失败项；本轮未跑主线慢档，不把慢档写成全部通过；以上仅为 `--fast` 快档与本机三项检查的真实结果。

## 证据文件（本目录）

- `evidence-phpunit-first-run.log`、`evidence-phpunit-rerun.log`
- `evidence-phpstan.log`
- `evidence-premerge-fast.log`
- 工作树：`sandadmin/`（新鲜 clone，非复用旧目录）

## 独立验收补记（2026-11-28 后续）

- 独立验收结论：**PASS**。
- 脏工作树 caveat：验收发现本任务工作树 `sandadmin/` 中 `server/webman`、`server/windows.php` 存在未提交修改（表现为删除 `require_once __DIR__ . '/support/gssencmode.php';` 及相关注释；mtime 与 composer install 相邻，疑似骨架回填覆盖所致）。本地三项检查日志（phpunit / phpstan / pre-merge --fast）均是在该工作树状态下产生的；上述修改未提交、未进入 merge commit `ad505a99`、未进入 PR #113，且 HEAD 与 origin/main 在这两个文件内容上完全一致，不影响远端分支与 PR 内容。
- 交叉证据：精确 head `ad505a99c6fa7ebefc4def9d707e24001da42bfc` 的 GitHub Actions push 事件 `merge-gates` 已完成，四个 job（phpunit、phpstan、快档 pre-merge --fast、security-regression）均 success。此仅为远端快档与门禁的交叉印证，**不代表主线慢档（含 mysql-8.4/e2e 等）全部绿**，慢档结果本文不作断言。
- 否定性事项（未合并 PR、未发布、未部署、未启隔离测试库、未建库等）按证据规则只能表述为「**未见证据**」证明其发生，无法绝对证明其未发生。
