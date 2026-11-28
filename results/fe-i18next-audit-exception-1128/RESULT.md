# RESULT — fe-i18next-audit-exception-1128

## 1. 结论

本任务已在上一槽编辑器运行路径补丁之上，为 `sandadmin-artd` 增加一条收窄到单个通告号的 pnpm audit 例外：只忽略 `GHSA-6jcc-5g8w-32mx`（CVE-2026-63402）。本地验证结果为：

- `cd sandadmin-artd && pnpm audit --prod`：exit 0；文本输出为 `1 vulnerabilities found`、`Severity: 1 moderate (1 ignored)`；JSON 输出中 active advisories 为 0，目标 GHSA 不作为未忽略 active advisory 出现。
- 该例外经 YAML 结构检查、受控移除/非匹配实验、pnpm 11.19.0 源码机制核对，证明是按规范化 `github_advisory_id` 做单条精确匹配，不是包名忽略、通配符忽略或整步跳过审计。
- `cd web && pnpm audit --prod` 仍 exit 1，仍包含目标 i18next moderate 通告和 3 条 dompurify low 通告；这是任务条款要求的预期状态，不是本任务失败。
- `bash tools/pre-merge.sh --fast`：exit 0。其输出中的“全部门禁通过”只代表该本地快档脚本通过，不代表远端第一批检查全部通过；本文件不声称第一批检查全部通过。

改动已提交、已推送、已开未合并 PR：<https://github.com/supdger/sandadmin/pull/129>。PR state 为 OPEN，未合并；未发布、未出生产包、未部署、未线上验证。

## 2. 状态分级

| 状态 | 事实 |
| --- | --- |
| 已修改 | 本任务 commit 自身只修改 `sandadmin-artd/pnpm-workspace.yaml`；分支因续做关系仍包含上一槽补丁文件、lockfile 与 workspace `patchedDependencies` / `patch_hash` 改动。 |
| 已本地验证 | artd 审计、单条精确性实验、web 审计预期失败、`pnpm install --frozen-lockfile`、`tools/pre-merge.sh --fast`、命名自查、repository-review 均已本地执行并留证。 |
| 已提交 | 本任务 commit：`a52cc7ac843e47ada4623b48dbe7e0177cb54833`，提交信息 `chore(deps): 按单条 GHSA 放行 sandadmin-artd i18next 审计`。 |
| 已推送 | 远端分支 `origin/fix/fe-i18next-audit-exception-1128` 指向 `a52cc7ac843e47ada4623b48dbe7e0177cb54833`。 |
| 已开 PR | PR #129：<https://github.com/supdger/sandadmin/pull/129>，base `main`，head `fix/fe-i18next-audit-exception-1128` @ `a52cc7ac843e47ada4623b48dbe7e0177cb54833`。 |
| 未合并 | PR state 为 OPEN；本轮没有合并。 |
| 未部署 | 未发布、未出生产包、未部署、未线上验证。 |

## 3. 基线、续做起点与分支关系

- 仓库：`/Users/supdger/agent-work/assistant/fe-i18next-embedded-1128/repo`
- 基线：`f1e7c5c8bca4229e00e696d828ead2ab80d49520`
- 上一本地候选 / 续做起点：`398fe8f35ee21e3aa10e1f101788033b5a9285b4`
- 上一本地候选的父提交：`b1ff1d753f494f84f270bb536d898a9b27ba94f1`
- 本任务分支：`fix/fe-i18next-audit-exception-1128`
- 本任务 commit / 远端分支 SHA：`a52cc7ac843e47ada4623b48dbe7e0177cb54833`
- 本任务 commit 的父提交：`398fe8f35ee21e3aa10e1f101788033b5a9285b4`

范围核对：本任务 commit 自身 diff 只包含 `sandadmin-artd/pnpm-workspace.yaml`（`1 file changed, 9 insertions(+)`）。分支不是从 main 重做补丁，而是在上一槽本地候选之上追加例外，因此分支累计内容仍包含上一槽补丁文件与 lock/workspace `patch_hash`。这属于续做关系，不是本任务 commit 额外扩大改动。

## 4. 例外写在何处，原因与重审条件是否写入例外本身

例外写在 `sandadmin-artd/pnpm-workspace.yaml` 的 pnpm 原生 `audit.ignore` 下，唯一条目为：

```yaml
audit:
  ignore:
    # Reason: the i18next 26.3.4 deepExtend fix is already applied to the
    # runtime-path embedded copies through patchedDependencies, and an independent
    # probe of the public @wangeditor/editor.i18nAddResources API no longer reproduces it.
    # Re-review and remove this entry if @wangeditor/editor is replaced, or if any
    # patch file, patchedDependencies entry, or lockfile patch_hash is lost.
    - GHSA-6jcc-5g8w-32mx
```

结论：原因和重审/撤销条件已经写进例外旁边的注释本身。

- 原因：官方 i18next 26.3.4 对 deepExtend 的修正已通过 `patchedDependencies` 打进运行路径内嵌副本；公开加语言资源接口 `@wangeditor/editor.i18nAddResources` 的独立探针已证明不再复现。
- 重审/撤销条件：`@wangeditor/editor` 被替换，或任一 patch 文件、`patchedDependencies` 条目、lockfile `patch_hash` 丢失时，必须撤掉本条并重审。

## 5. sandadmin-artd `pnpm audit --prod` 结果

命令：`cd sandadmin-artd && pnpm audit --prod`

提交后复跑结果：

- `audit-artd-post-commit.exit`：`exit=0`
- `audit-artd-post-commit.txt`：

```text
1 vulnerabilities found
Severity: 1 moderate (1 ignored)
```

JSON 复核结果：

- `audit-artd-final.json` 中 `"advisories": {}`。
- `audit-artd-final-json-summary.txt`：`advisories_remaining=0`、`target_present=False`。
- JSON metadata 仍显示 moderate 计数 1；与文本输出 `(1 ignored)` 对应，表示被忽略条目的计数仍存在，但它不作为未忽略 active advisory 出现在 `advisories` 中。

依赖安装复核：`cd sandadmin-artd && pnpm install --frozen-lockfile` exit 0，见 `artd-install-frozen-postcommit.exit` 与 `artd-install-frozen-postcommit.txt`。

## 6. 如何证明只忽略了这一条

### 6.1 例外结构只有一条精确 GHSA

`audit-exception-shape-final.txt` 记录：

```text
ignore_count=1
ignore_entries=['GHSA-6jcc-5g8w-32mx']
exact_only=True
has_package_wildcard=False
```

`audit-exception-scope.txt` 记录：被跟踪配置中只有 `sandadmin-artd/pnpm-workspace.yaml` 出现这条 `audit.ignore`；web workspace audit-related lines 为 `none`。web 未增加 ignore。

### 6.2 受控移除与非匹配实验

受控实验结果见 `audit-artd-controlled-experiment.exit`：

```text
disabled_exit=1
nonmatch_exit=1
restored=yes
```

含义：

- 删除这唯一一条 ignore 后，同一 `pnpm audit --prod` exit 1；`audit-artd-exception-disabled.txt` 仍报告 `GHSA-6jcc-5g8w-32mx`，并显示 `1 vulnerabilities found`、`Severity: 1 moderate`。
- 把条目换成不匹配的 `GHSA-aaaa-bbbb-cccc` 后，同一命令仍 exit 1；`audit-artd-nonmatching-ignore.txt` 仍报告目标 `GHSA-6jcc-5g8w-32mx`。
- 实验后原例外已恢复（`restored=yes`）。

独立验收还在 `/tmp` 副本复现了三组状态：原样 exit 0、移除该条 exit 1、非匹配条目 exit 1。

### 6.3 pnpm 机制是通告号精确匹配

`pnpm-11.19.0-audit-source-excerpt.txt` 显示 pnpm 11.19.0 将 `audit.ignore` 写入 `ignoreGhsas`，随后构造规范化后的 Set，并按 advisory 的规范化 `github_advisory_id` 判断是否精确命中；未命中者保留在 active advisories 中。该机制不是按包名忽略，也不是通配符忽略。

## 7. 补丁与 patch_hash 未回退

`patch-presence.txt` 记录 artd 和 web 两侧均仍存在：

- `@wangeditor__core@1.1.19.patch`
- `@wangeditor__editor@5.1.23.patch`
- `i18next@20.6.1.patch`

两端 `patchedDependencies` 均仍指向上述 patch 文件。lockfile 与 `node_modules` 路径中对应 hash 仍在：

- `@wangeditor/editor@5.1.23`：`9770c74d0f809937063c5db68703b91aefafb3c6606c3ba7b4ca254d735bc2b6`
- `@wangeditor/core@1.1.19`：`3a51376b922256940be5fdde0be4fee87436e20fa0f47cc336cd01460058b3d3`
- `i18next@20.6.1`：`788a55a405cbf644cef2dd1203d6dbe8997dde999c93412f74618b1cc0c8633c`

独立验收还复跑上一槽探针：web/artd 的 cjs-main 与 browser-esm-bundle 均为 `VERIFY_PROBE_PASS`；artd 既有 node tests 为 38/38 通过。

## 8. web 审计结果与预期边界

命令：`cd web && pnpm audit --prod`

提交后复跑结果：

- `audit-web-post-commit.exit`：`exit=1`
- `audit-web-post-commit.txt` 仍包含：
  - `GHSA-6jcc-5g8w-32mx`（i18next moderate）
  - `GHSA-c6gr-qvv4-5v3f`（dompurify low）
  - `GHSA-cg2g-xh64-v4q7`（dompurify low）
  - `GHSA-mrv2-3pqr-j5jr`（dompurify low）
  - 汇总：`4 vulnerabilities found`、`Severity: 3 low | 1 moderate`

结论：web audit 仍 exit 1 是条款要求的预期状态，不是本任务失败。本任务没有忽略 web 里的 dompurify 低危，没有把 web 端 `pnpm audit` 扩进必过检查，也没有为 web 增加 audit ignore。

## 9. 本地检查与卫生检查

`bash tools/pre-merge.sh --fast`：

- `pre-merge-fast.exit`：`exit=0`
- `pre-merge-fast.txt` 关键行：
  - web vitest：`Test Files 125 passed (125)`
  - web vitest：`Tests 536 passed | 2 skipped (538)`
  - PHPUnit：`OK (737 tests, 6877 assertions)`
  - 脚本结束语：`全部门禁通过`

注意：这里的“全部门禁通过”仅是本地 `tools/pre-merge.sh --fast` 的输出，不代表远端第一批检查全部通过。

其他本地检查：

- 命名自查：`naming-checks.exit` 记录 `notes_exit=0`、`code_exit=0`、`terms_exit=0`。
- repository-review：`repository-review.exit` 记录 `record_exit=0`、`check_exit=0`；`repository-review-record.txt` 与 `repository-review-check.txt` 均显示对同一 staged tree 的记录和匹配。
- pre-commit hook 未接入，仓库仅有 sample；本任务没有扩大该改动面，见 `git-hook-check.txt`。
- `cd sandadmin-artd && pnpm install --frozen-lockfile` exit 0。

## 10. PR 与未合并状态

- 完整 URL：<https://github.com/supdger/sandadmin/pull/129>
- number：129
- state：OPEN
- base：`main`
- head：`fix/fe-i18next-audit-exception-1128`
- head SHA：`a52cc7ac843e47ada4623b48dbe7e0177cb54833`
- 未合并：是

`pr-create.txt` 记录推送前/开单前查重：没有同分支或同主题的本类例外重复单；随后 `gh pr create` 成功并返回上述 URL。`pr-view.json` 记录 PR 当前 OPEN、base/head/SHA。

## 11. 未改动范围核对

本任务没有修改以下对象：

- `composer.lock`、`composer.json`
- GitHub workflow
- `tools/pre-merge.sh`
- web 配置
- 业务功能代码

#125 未合入本分支；#125 的锁定清单未塞进本单。本任务也没有重派或改动已结束的 `fe-i18next-embedded-1128`，没有触碰仍在跑的 `12i-safefs-1128`。

## 12. 证据文件索引

以下文件均位于任务目录 `/Users/supdger/agent-work/assistant/fe-i18next-audit-exception-1128/`；本文件只登记实际存在的文件，不虚构额外证据文件。

### 12.1 任务与变更范围

- `task.md`
- `working-tree.diff`
- `final-working-diff.txt`
- `diff-inspection.exit`
- `git-diff-stat.txt`
- `git-diff-check.txt`
- `git-status-before-commit.txt`
- `git-cached-diff.txt`
- `git-cached-diff-stat.txt`
- `git-cached-diff-check.exit`
- `git-cached-diff-check.txt`
- `git-commit.exit`
- `git-commit.txt`
- `post-commit-status.exit`
- `post-commit-status.txt`

### 12.2 补丁存在性与 hash

- `patch-presence.exit`
- `patch-presence.txt`

### 12.3 artd 审计、安装与单条例外证明

- `audit-artd-before.exit`
- `audit-artd-before.txt`
- `artd-install-and-audit.exit`
- `artd-install-frozen.txt`
- `artd-workspace.sha256-before-install`
- `artd-workspace.sha256-after-install`
- `audit-artd-after-install.txt`
- `audit-artd-all-scope.exit`
- `audit-artd-all-scope.txt`
- `pnpm-audit-help.txt`
- `pnpm-11.19.0-audit-source-excerpt.txt`
- `pnpm-mechanism-evidence.exit`
- `audit-artd-cli-ignore-experiment.exit`
- `audit-artd-cli-ignore-match.txt`
- `audit-artd-cli-ignore-nonmatch.txt`
- `audit-artd-controlled-experiment.exit`
- `audit-artd-exception-disabled.txt`
- `audit-artd-nonmatching-ignore.txt`
- `audit-artd-with-exception.exit`
- `audit-artd-with-exception.txt`
- `audit-exception-shape.exit`
- `audit-exception-shape.txt`
- `audit-exception-shape-final.exit`
- `audit-exception-shape-final.txt`
- `audit-exception-scope.exit`
- `audit-exception-scope.txt`
- `pnpm-workspace.with-exception.yaml`
- `audit-artd-final.exit`
- `audit-artd-final.txt`
- `audit-artd-final-json.exit`
- `audit-artd-final.json`
- `audit-artd-final-json-summary.txt`
- `audit-artd-final-json.stderr`
- `audit-artd-post-commit.exit`
- `audit-artd-post-commit.txt`
- `artd-install-frozen-postcommit.exit`
- `artd-install-frozen-postcommit.txt`
- `artd-workspace.sha256-before-postcommit-install`
- `artd-workspace.sha256-after-postcommit-install`

### 12.4 web 审计

- `audit-web.exit`
- `audit-web.txt`
- `audit-web-post-commit.exit`
- `audit-web-post-commit.txt`

### 12.5 本地门禁与卫生检查

- `pre-merge-fast-before-commit.exit`
- `pre-merge-fast-before-commit.txt`
- `pre-merge-fast.exit`
- `pre-merge-fast.txt`
- `pre-merge-fast-summary.txt`
- `naming-checks.exit`
- `naming-code.txt`
- `naming-notes.txt`
- `naming-terms.txt`
- `repository-review-prepare.exit`
- `repository-review-prepare.json`
- `repository-review-prepare.stderr`
- `repository-review-record.json`
- `repository-review-record.txt`
- `repository-review-check.txt`
- `repository-review.exit`
- `git-hook-check.exit`
- `git-hook-check.txt`

### 12.6 PR 记录

- `pr-body.md`
- `pr-create.txt`
- `pr-view.json`

## 13. 未成立事项/边界

- PR #129 仍为 OPEN，未合并；不能把本任务写成已合并。
- 未发布、未出生产包、未部署、未线上验证。
- 本文件不声称远端第一批检查全部通过；`tools/pre-merge.sh --fast` 的“全部门禁通过”只是本地快档脚本结果。
- web `pnpm audit --prod` 仍 exit 1，且仍含 3 条 dompurify low；这是条款要求的预期状态，不是本任务失败。
- 远端 dependency-audit 在 #125 合入前仍可能因 composer 侧失败；独立验收本地 `cd server && composer audit --locked` 当前 exit 1（10 条 symfony/twig advisories）。这属于预期边界，本任务未处理，也未为此修改 composer 审计步骤、`composer.lock` 或 `composer.json`。
- artd 审计通过依赖“运行路径补丁仍存在 + 单条 GHSA 精确例外仍存在”这两个条件；若 `@wangeditor/editor` 被替换，或 patch 文件、`patchedDependencies` 条目、lockfile `patch_hash` 丢失，必须撤销例外并重审。
- pre-commit hook 未接入，仅有 sample；本任务未扩大该改动面。
- #125 未合入本分支，#125 锁定清单未塞进本单。
- `12i-safefs-1128` 未被触碰。
