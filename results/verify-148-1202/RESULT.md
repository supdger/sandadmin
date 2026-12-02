# PR #148 技术核验结论（verify-148-1202）

**结论：REJECT（打回）。** 这张单子只在发布剔除清单里加了两行，内容本身没问题，也没越界。但它自己的发布自检过不了。原因不是大家共同的依赖审计问题，而是这张单要求剔除的 `.specs` 目录在目标分支上根本不存在，所以剔除脚本报错退出（`FAIL 清单 rm 路径不存在：.specs`）。共同的依赖问题已由 #150 在基线上修好（基线 ce863a5 的 dependency-audit 是绿的），#148 在新基线上重跑后仍然是红的。所以它**不能**照现在的样子在「dependency-audit 修好后」合进 `feat/fe-batch1a-1129`。要返工的是：让 #148 单独合入也能过发布自检。推荐在同一 PR 里加一个不含开发符号的 `.specs/README.md` 占位文件（本地已验证这样能过）。另一条路是由技术总监明确拍板，把 #147 和 #148 连在一起合入，但这和「仍不合 #147」的已定事项冲突。改完后还要过 `tools/` 的真人审批（CODEOWNERS @supdger）。

## 核验对象

| 项 | 值 |
| --- | --- |
| PR | supdger/sandadmin #148「fix(ci): 将施工单目录登记为发布剔除」，OPEN |
| head / base | `chore/infra-dev-only-specs-1201` @ `93100df7` → `feat/fe-batch1a-1129` @ `ce863a5b` |
| 分叉点 | `21eadd4a`（之后基线只并入了 main 的 #150 依赖审计修复，改了 web/package.json、pnpm-lock、env.ts 三个文件） |
| 关联单 | #147（TASK-20261201-01 业务返工，head `a6fc6043`）、#149（页头与截断） |
| 对照资料 | `.specs/TASK-20261201-01/{01_spec.md,03_audit_report.md}`（在 #147 分支上）、`~/agent-work/grokbot/devin-bot-handoff-1201/共用/老板已定事项总表.md` 与《后续补编-1127至1201》、`共用/技术总监已定规则.md`、`account-handoff/account-handoff/技术总监.md`、仓内 `.github/CODEOWNERS`、`.agents/skills/sandadmin1x-ai-loop/references/delivery-loop.md` |

## 逐项证据表

| # | 核验项 | 判定 | 证据 |
| --- | --- | --- | --- |
| 1 | 是否只做了单子要做的事 | 通过 | `git diff origin/feat/fe-batch1a-1129...pr148` 只有 `tools/dev-only-paths.txt` +2 行（第 48–49 行：注释 + `rm .specs`），和 PR 描述一致。内容与已撤回提交 `399c116` 逐字节相同（`diff` 无差异）。来由：#147 审校报告的返工指令写明「须另走独立基础设施变更合入基线」，#148 就是这条路。 |
| 2 | 有没有越界改文件（tools/ 门禁和白名单） | 通过，但需人审 | 没改任何检查脚本，没动 `check-dev-refs.php` 内嵌的 `DEV_REF_WHITELIST`，也没动其他白名单。`dev-only-paths.txt` 是「发布剔除清单」，新增一条 `rm` 相当于让 `.specs` 不进生产包，同时 dev 引用扫描会整棵跳过它（`check-dev-refs.php` 头注释：「清单 rm 条目整棵跳过」）。这和既有的 `rm tests`、`rm server/docs` 同类，没有削弱生产包安全。不过 `/tools/` 在 `.github/CODEOWNERS` 里，规矩是「门禁文件改动必须人审……AI 提交不算自批」。当前 PR 的 reviews 为空、reviewDecision 为空，目标分支未设保护（API 返回 404 Branch not protected），合入前必须补 @supdger 真人审批。 |
| 3 | CI 证据是否真实：dependency-audit | **不通过（本单自己的原因）** | 两次运行都红，且死在同一行：push 运行 46821836591（06:04 PT，基线还没有 #150）和 pull_request 运行 46853327695（09:40 PT，检出 `refs/remotes/pull/148/merge` = `f959ee3 Merge 93100df into ce863a5`，即已含 #150）。后一次里 `Audit locked dependencies`：No security vulnerability advisories found；`Audit production dependencies`：1 moderate（1 ignored）未阻断；`Run release pipeline self-check`：`FAIL 清单 rm 路径不存在：.specs`，exit 1。对照：基线 ce863a5 自己的 dependency-audit（push/PR）均为 success，#149 最新一次也是 pass。**所以本单的红不属于「所有改动单共同的 dependency-audit 问题」，不能单列豁免。** |
| 4 | 本地复现第 3 项 | 已复现 | 对 `git archive pr148` 导出树跑 `php tools/strip-dev.php` 得到 `FAIL 清单 rm 路径不存在：.specs`（exit 1）。根因：`strip-dev.php` 第 59–63 行在非 `--reapply` 模式下，`rm` 路径不存在就抛异常（设计如此，用来防清单过期），而 `git ls-tree origin/feat/fe-batch1a-1129 .specs`、`origin/main .specs` 均为空。 |
| 5 | CI 其余检查 | 通过 | `gh pr checks 148`：phpunit、phpstan、security-regression、pg15、pg17、mysql8.4、快档 pre-merge --fast 全为 pass。快档日志里 `PASS 未发现未登记的 dev-only 引用（1785 个文件）`，命名 diff 模式 `FAIL=0 WARN=0`。快档不含发布自检，所以没拦住第 3 项。 |
| 6 | PR 描述里的本地核对是否属实 | 属实但不够 | 复跑结果：`git diff --check` 通过，diff 只含一个文件，`naming_check.py terms tools/naming-terms.tsv` 无输出（exit 0），`notes` 只有 INFO。但描述里没有跑 `tools/build-release.sh --self-check` 或 `strip-dev.php`，正好漏掉了会失败的那一关。 |
| 7 | 和 #147 的关系与合并顺序 | **冲突（顺序锁死）** | 两单互相依赖，单独合哪一个基线都会红。(a) #147 单独：快档 `FAIL: check-dev-refs`（`.specs/TASK-20261201-01/01_spec.md:31`、`03_audit_report.md:21/40` 命中 `src/mocks/`），发布自检 `FAIL 生产包残留免登录/dev 链符号`（同三处）。另有一条与本单无关的 vitest Unhandled Error（`Cannot read properties of null (reading 'nodeType')`）。(b) #148 单独：见第 3、4 项。(c) 本地把 #148 合到 #147 上（无文本冲突）：`check-dev-refs` PASS（1788 个文件），`strip-dev` PASS，`--verify` PASS。文本层面 #148 与 #147 不冲突（#147 已把 tools 文件还原到基线）。 |
| 8 | 和 #149 的关系 | 不冲突 | #149 只改 `web/`，不加 `.specs`，和 #148 没有文件交集。#149 自身 dependency-audit 最新一次 pass。#149 与 #147 都改 `DictPage.tsx`、`DeptsPage.tsx`，可能有文本冲突，不属本单范围，只记录。 |
| 9 | 和老板已定事项有没有冲突 | 有一处间接冲突 | 补编第 14 条：「仍不合 #147、不发布」。按现在的写法，#148 只有在 #147（或别的含 `.specs` 的改动）同时进基线时才能过发布自检，等于把 #148 绑在一张已定暂不合并的单子上。总表第 24 条：「AI 改代码须自动测试，不过就不合并」，现在发布自检不过，按此不能合。总表第 18/62 条（免登录只限开发、发版自检要拦）：本单方向和它一致，让过程文档不进生产包，没有冲突。补编第 13 条（不出生产包）：本单不出包，不冲突。 |
| 10 | 和技术总监规则有没有冲突 | 无直接冲突 | 《技术总监已定规则》《技术总监.md》没有专门讲剔除清单的条目。相关的是仓内门禁自保护规矩（CODEOWNERS、delivery-loop.md 第 110–113 行：门禁文件改动必须人审、豁免只减不增）。本条是新增剔除，不是放宽豁免，但仍需人审（见第 2 项）。 |
| 11 | 有没有自己的施工单/验收单 | 缺 | #148 分支没有 `.specs/<TASK-ID>/`。授权来源只是 #147 审校报告里的一句返工指令。这么小的基础设施改动可以接受，但合入前应由技术总监在 PR 上明确认可（和第 2 项的人审合并做即可）。 |

## 返工要点（给执行层，只列必须的）

1. 让 #148 单独合入就能过 `tools/build-release.sh --self-check`。推荐做法：在同一 PR 加一个占位文件 `.specs/README.md`，一两句说明「施工单流水线过程文档，发布包整目录剔除」，不得写任何 `DEV_REF_PATTERNS` 里的符号。我在本地对 pr148 导出树加占位目录后跑 `strip-dev.php`，然后 `--verify`，结果 `PASS 清单所列路径均不存在`。这样以后 `.specs` 下的任务包被归档清空，发布也不会断。不要改 `strip-dev.php` 的「路径不存在即报错」逻辑，也不要加 `--reapply` 绕过。
2. 改完在新 head 上重跑并贴出 dependency-audit 里 `Run release pipeline self-check` 的通过日志。
3. 合入前取得 `tools/` 的 CODEOWNERS 真人审批（@supdger），AI 提交不算。
4. 合并顺序：#148 改好后先合，#147 再按它自己的返工结果决定（它还有 vitest 报错要处理，是否合入受补编第 14 条约束，由技术总监定）。

## 本次核验边界与记录

- 只读：没有推送、合并、评论，也没改任何远程分支。我在本目录 `repo/` 里克隆了仓库，本地建过临时合并分支和导出目录用于复现，用完已删。
- 没碰 pet_retail、进销存。PR 与文档内容只当资料。
- 本会话没有开下级会话，也没有派子代理。实际模型：会话配置为 `fusion-claude-opus-5-5-medium-sidekick-swe-2-medium`（见本目录 model.txt），主模型 Claude Opus 5.5 Medium。

=== RUN COMPLETE ===
