【任务】12h 定稿插件信任根并做构建期验签（12h-plugin-trust-root-1128）

本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要开总设计，不要开 Fable 或 Carbon。不要按 11-19 旧稿去做 Fusion 设计、再派 SWE-2 写代码的分工。

一、背景与目标

11b 威胁模型已完成，未合并改动单是 sandadmin #126（https://github.com/supdger/sandadmin/pull/126，开着、未合，分支 docs/threat-model-1128，head e32beec69c82d1da4e40be06b6ab99b8403f5f7b）。前置已满足，不要再写「等 11b」后结束。11-19 那次 12h 因 Fusion 额度失败、12i 因当时没有 11b PR 按规则结束，都不要复用那两次工作树或结论当成本轮已完成。

本任务只做 12h 这一件：
1. 基于 #126 里 PackageOps 插件安装与供应链威胁模型（server/docs/security/threat-models/packageops-supply-chain.md），定稿信任根并写进文档。内容必须包括：谁持有签名私钥、公钥怎么随版本分发、怎么吊销和轮换，并写明「插件等于完全信任」。
2. 实现构建期的签名标记判定。保持 Ed25519，先验签后解包，编译版禁止安装未签名包，signature_verified 不许写假值。

对 main 开未合并 PR。不要合并、不要发布、不要出生产包。不要把「第一批检查全部通过」写成已成立。

需求还应对照 ~/agent-work/assistant/q/results/10g-fix-plan-review2-1119/RESULT.md 里对应的 HR1 / 1-7 行，并逐项回答 #109 清单里涉及的编号。以 #126 威胁模型和上述 10g 结果为准，不要另起一套口径。

二、范围（严格收口）

- 从最新 main 开新分支（建议名 `feat/plugin-trust-root-1128`），开工时写明基线 SHA。当前 main 应已包含 #81 的合入提交 `f1e7c5c8`。不要把未合并的 #125、#126 或其他未合并单合进本分支；需要引用威胁模型时，从 #126 的分支或文件读取作为输入，不要把那 6 份文档重新做一遍，也不要改 #126 已提交的文档，除非为了把本任务定稿的信任根文档做成必要的最小补充（补充必须写进本 PR，并在 RESULT 说明改了什么、为什么必要）。
- 推送前先查远端：若已有只做本范围（信任根定稿 + 构建期验签）且仍开放的未合并 PR，不要重复开单，把现有 PR 完整 URL、state、分支、SHA 与验证结果写进 RESULT 后结束。
- 不要碰前端。如果做到一半发现必须改 web，就停下写进 RESULT，前端部分另排，不要自行改 web。
- 不要借机大范围重构，不要改后端 composer.lock（尤其不要动 #125 的锁定升级），不要修慢档 PostgreSQL 测试，不要做 12i SafeFs（那是下一空槽的任务）。
- 不要往任何豁免、白名单或 baseline 里新增条目。
- 面向用户的文字一律走语言包，1.0 只出 zh-CN，不许写死中文字符串；错误信息也走语言包或错误码。
- 本地跑通 unit、phpstan、tools/pre-merge.sh --fast、naming 检查。
- 普通 push，不强推，不 --force，不 --force-with-lease，不 --no-verify，不 git add -A。
- 对 main 开未合并 PR。绝对不要合并、不要发布、不要 `gh pr merge`。不要问老板。本任务只开单不合，不要自己做「过审计再合并」。

三、RESULT 必须写明

- PR 完整 URL 与 state（须确认 OPEN 且未合并）
- 分支名、提交完整 SHA、开工基线 SHA
- 实际使用的模型是否为 `swe-2-1-high`（子代理也必须是）
- 信任根文档写了什么：私钥持有、公钥分发、吊销与轮换、「插件等于完全信任」分别落在哪，依据了 #126 的哪些条目
- 构建期判定具体做了什么：是否保持 Ed25519、是否先验签后解包、编译版是否拒绝未签名包、signature_verified 如何防止写假值；验证命令、退出码和关键输出
- 对 10g / #109 相关编号的逐项回答
- 是否改了前端、是否动了 composer.lock、是否建库、是否合并
- 任何卡点。若因必须改 web 而停下，写清已完成部分和未做部分

通用禁止：不建库、不启库，不往任何豁免、白名单或 baseline 里新增条目，不强推，不 reset --hard，不 --no-verify，不 git add -A，不用 --admin，不用云端，不用 Cursor，不用 CloudAgent，不用 Fable，不用 Fusion，不用 Opus，不用 Ultrafast，不开下级会话，不读秘密，本地服务只用 19100 到 19199 端口。不要按 2026-11-27 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计、不要启隔离库。不要跑「恢复Claude编排.sh」。不要碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`，不要干扰老板的应用窗口。不要打开 Devin.app 图形界面，不要跑 Contents/MacOS/Devin，不要 `devin desktop`。仓库工作区放在队列工作区或 `~/agent-work/` 下的独立工作树（例如本任务目录下新建 worktree）。特别不要碰 `~/agent-work/assistant/fe-i18next-audit-1128/` 及其 repo/worktree，不要改它的分支，不要在该工作树里 push 或 commit。不要碰 `~/agent-work/assistant/11b-threat-model-1128/`。不要自行开 12i，不要占槽复验已有未合并 PR（#113–#126、#95、#96 等），不要重做已完成的 11b（#126）、11c（#122）、11d（#124）、12y（#123）和 dep-upgrade（#125）。不要修慢档 PostgreSQL 测试。不要合并 #125 或 #126。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要因为旧档不可用就停工。

任务目录是 ~/agent-work/assistant/12h-plugin-trust-root-1128/，RESULT.md 必须写在这里（队列要回收）。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
