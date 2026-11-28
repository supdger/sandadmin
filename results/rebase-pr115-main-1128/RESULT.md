# RESULT — PR #115 接到 origin/main（2026-11-28）

## 结论

- 已按普通 merge 把 `origin/main` 接入 `feat/input-hardening`，未 rebase、未 force push、未 `reset --hard`、未使用 `--no-verify`。
- 合并提交 / 更新后分支头：`ffe7bf6407bed76171681595bcc545af567fecc5`。
- 已普通 push：`a42b332..ffe7bf6  feat/input-hardening -> feat/input-hardening`；远端分支头已核为 `ffe7bf6407bed76171681595bcc545af567fecc5`。
- PR #115 仍为 OPEN、未合并：`https://github.com/supdger/sandadmin/pull/115`。
- 本任务未合并任何 PR、未关闭 PR、未发布、未出生产包、未部署、未启本机隔离测试库、未建库。

## 开工时基线核对

证据：`_artifacts/initial-git-state.log`、`_artifacts/initial-pr-state.json`、`_artifacts/final-git-evidence.log`。

- 开工时 `origin/main`：`fb087f5d7a0bbcc7f09f950a3e99d25209a9acb7`。
- 第 130 号单合并提交：`c5720f6137338588dc0521ae509e28491587eda4`，subject 为 `Merge pull request #130 from supdger/fix/slow-pg-15-17-fix-1128`。
- `git merge-base --is-ancestor c5720f6137338588dc0521ae509e28491587eda4 origin/main`：通过（`ANCESTOR_YES`）。`origin/main` first-parent 近期顺序含 `fb087f5`（#131）后直接含 `c5720f6`（#130）。
- 开工时远端 `feat/input-hardening`：`a42b332bce40eae2ba2b185957cea0cbeec80792`。
- 实测相对关系：`origin/main...a42b332` = 左侧 31、右侧 2（即落后主线 31 个提交、超前 2 个提交；与开工提示的约 28 略有差异，以实测为准）。
- PR #115 开工前状态：`state=OPEN`、`closed=false`、`mergedAt=null`、`headRefOid=a42b332bce40eae2ba2b185957cea0cbeec80792`、`baseRefName=main`、标题 `feat(security): M-08 输入加固——三条禁令静态门禁 + trusted_proxies`。
- 推送前再次核对：`origin/main` 未变，远端 feature 分支仍是 `a42b332...`，没有别人抢先更新该分支。

## merge 与冲突解决

证据：`_artifacts/merge-attempt.log`、`_artifacts/conflict-pre-merge-context.log`、`_artifacts/resolved-pre-merge-head.log`、`_artifacts/resolved-pre-merge-sections.log`、`_artifacts/merge-commit.log`、`_artifacts/post-merge-diff-review.log`。

执行方式：

```bash
git switch -c feat/input-hardening --track origin/feat/input-hardening
git merge origin/main
```

冲突文件只有 1 个：

1. `tools/pre-merge.sh`
   - 分支意图：在 fast 门禁中加入「输入输出三条禁令扫描」，执行 `server/tests/security/scan-input-bans.php`。
   - 主线意图：脚本已重构为与 `.github/workflows/merge-gates*.yml` 同口径的 fast/full 门禁，包含失败聚合、strict types、PHPStan、deptrac、命名自查、基线只减不增、前端检查和 PHPUnit 分段。
   - 解决方式：保留主线重构后的脚本结构与全部既有门禁，在「危险函数白名单扫描」后机械插入分支带来的「输入输出三条禁令扫描」；同步更新 fast 用法说明和后续步骤编号。未借解冲突新增其他功能，未重构其他文件。

合并提交：

- `ffe7bf6407bed76171681595bcc545af567fecc5`
- parents：`a42b332bce40eae2ba2b185957cea0cbeec80792` + `fb087f5d7a0bbcc7f09f950a3e99d25209a9acb7`
- `git merge-base --is-ancestor origin/main HEAD`：通过。

`git diff --cached --check` 在提交前对主线带入的 `web/patches/`、`sandadmin-artd/patches/` patch 文件报了空格/空白提示；这些文件来自 `origin/main`，不是本任务改动，未为避免提示而改动主线内容。

## 插件信任 / 签名 / 吊销边界

- 本任务没有手工编辑插件信任根、签名、吊销相关文件。
- merge 后相对 `origin/main` 的 PR 差异中，`PackageTrust*`、`PackageSignature*`、`package-trust*`、`plugin-signing*` 路径命中为 `NONE`。
- 主线自身带入的相关文件只作为 `origin/main` 的合并内容进入分支历史，不属于本 PR 相对当前主线的差异，也不是本次手工解冲突修改。

## 本地检查结果（未启隔离库、未建库）

支撑准备：fresh clone 内执行过 `cd server && composer install --no-interaction`，退出码 0；日志 `_artifacts/composer-install.log`。Composer 发布步骤曾覆盖两个已跟踪骨架文件 `server/webman`、`server/windows.php`，推送前已用 `git restore -- server/webman server/windows.php` 恢复，未提交这些生成性改动；最终工作树干净。见 `_artifacts/restore-generated-files.log`、`_artifacts/final-git-evidence.log`。

| 检查 | 命令 | 退出码 | 结果 | 日志 |
| --- | --- | ---: | --- | --- |
| PHPUnit unit | `cd server && vendor/bin/phpunit --testsuite unit` | 0 | 通过：785 tests / 7116 assertions | `_artifacts/phpunit-unit.log` |
| PHPStan | `cd server && vendor/bin/phpstan analyse --no-progress` | 0 | 通过：No errors | `_artifacts/phpstan.log` |
| pre-merge fast | `tools/pre-merge.sh --fast` | 0 | 通过：末尾输出 `全部门禁通过`；无 `FAIL:` | `_artifacts/pre-merge-fast.log` |

`tools/pre-merge.sh --fast` 本地实际覆盖：PHP 语法、模块测试目录、契约一致性、危险函数扫描、输入输出三条禁令扫描、dev-only 引用、TypePHP diff 扫描、strict types、PHPStan、deptrac、命名自查、基线只减不增、前端 install/typecheck/eslint/vitest、PHPUnit unit。摘要见 `_artifacts/check-summary.log`。

未运行 `--full`、Integration、三库矩阵或任何需要数据库/隔离库的慢档；本结果不代表主线慢档已经全部绿，也不代表 MySQL/PG 全矩阵通过。

## push 与 PR 最终核对

证据：`_artifacts/pre-push-ref-check.log`、`_artifacts/push.log`、`_artifacts/post-push-pr-state.log`、`_artifacts/post-push-status-checks.json`。

- push 时间：2026-11-28T17:30:45Z 至 2026-11-28T17:30:48Z（UTC）。
- push 类型：普通 `git push origin feat/input-hardening`，非 force。
- 远端 `refs/heads/feat/input-hardening`：`ffe7bf6407bed76171681595bcc545af567fecc5`。
- PR #115 URL：`https://github.com/supdger/sandadmin/pull/115`。
- PR #115 最终查询：`state=OPEN`、`closed=false`、`mergedAt=null`、`baseRefName=main`、`baseRefOid=fb087f5d7a0bbcc7f09f950a3e99d25209a9acb7`、`headRefName=feat/input-hardening`、`headRefOid=ffe7bf6407bed76171681595bcc545af567fecc5`、`mergeable=MERGEABLE`。
- 查询时 `mergeStateStatus=UNSTABLE`；GitHub 状态检查多项仍在 `IN_PROGRESS`（详见 `_artifacts/post-push-status-checks.json`）。本任务未等待也未宣称 CI/慢档全绿。

## 明确未做事项

- 未合并 PR #115 或任何其他 PR。
- 未关闭 PR #115。
- 未新开重复 PR。
- 未发布、未出生产包、未部署。
- 未启动本机隔离测试库，未建库，未做数据库迁移或数据操作。
- 未修改第 127、128、131 号单或其分支；未处理第 128 号单后续事项。
- 未修改第 114 号单或其分支。
- 未把今天的正式规则额外改进到现有代码；只进行主线接入与必要冲突解决。
