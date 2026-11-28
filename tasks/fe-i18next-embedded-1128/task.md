【任务】补富文本编辑器运行路径里的内嵌翻译组件（fe-i18next-embedded-1128）

本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要开总设计，不要开 Fable 或 Carbon。

一、背景与裁决（必须遵守）

上一轮 fe-i18next-audit-1128 已按停止条件结束：未开单、未推送。本地候选在 `~/agent-work/assistant/fe-i18next-audit-1128/repo`，分支 `fix/fe-i18next-audit-1128`，提交 `b1ff1d753f494f84f270bb536d898a9b27ba94f1`，基线 `f1e7c5c8bca4229e00e696d828ead2ab80d49520`。那一轮只把官方 26.3.4 对 deepExtend 的修正回移植到了锁定的 i18next@20.6.1（pnpm patchedDependencies），独立验收证明：@wangeditor/editor 和 @wangeditor/core 的发行文件里内嵌了未修副本，走公开的加语言资源接口仍能复现问题。两端 pnpm audit --prod 仍按版本号报红。证据在上一轮作业目录的 RESULT.md、VERIFICATION_REPORT.md、IMPLEMENTATION_REPORT.md。

技术总监已裁定（2026-11-28）：
- 不按「已知风险」接受，也不要把当前候选推成已修复。
- 不能写成已经修好，更不能把第一批检查算全部通过。
- #125 仍先不合，第二批已验收无库单和 #121 仍不合。
- 在现有本地候选上续做，不要把现在这份（b1ff1d7）原样推上去。
- 12h、12i 不要动、不要重派、不要停。

二、做法（四步，按顺序）

1. 先找出所有会进生产运行路径的内嵌副本（编辑器发行文件、上一轮提到的分析核心，以及同类打包进去的副本），不要只补 npm 里那份没用的 i18next@20.6.1。npm 上那份补丁可以保留，但不能当成修好。把清单写进 RESULT：路径、如何确认它会进运行路径。

2. 优先用可复核、可复现的方式，把官方 26.3.4 对 deepExtend 的修正打到这些内嵌副本上（pnpm patchedDependencies 或同等持久补丁）。独立验收必须再用同一条公开加语言资源接口证明问题不再复现，并重跑现有前端测试和快档（含 web vitest、sandadmin-artd 现有测试、tools/pre-merge.sh --fast）。不要编造复现步骤；沿用上一轮独立验收用过的那条公开接口路径。

3. 如果发行文件是压缩过的、补丁不能可靠定位或不能稳定复核，不要硬补一版看起来像修好的文件。改为拦住所有公开的语言资源合并接口，使不受信对象走不到这条有问题的路径，并同样用原复现步骤证明已堵住。这条也做不到就停下报选项（从源码重打包、或以后换掉已停更的编辑器），不要开单、不要冒充已修复。

4. 仍禁止加白名单，禁止用 overrides 强拉 26.x 冲绿，不改业务功能，不动 #125 的 composer.lock，不扩大去改 dompurify。即便运行路径修好，审计仍很可能按版本号报红：那时不要加忽略，不要开单，写证据停下等总监定（审计例外要另批，这次不授权）。

只有第 2 或第 3 步的独立验收通过后，且第 4 步没有触发「审计仍红则停下」时，才对 main 开未合并改动单。不要合并、不要发布、不要出生产包。不要把「第一批检查全部通过」写成已成立。

三、工作方式与范围

- 从上述本地候选续做：在本任务目录下建立独立工作树或副本，基于 `b1ff1d753f494f84f270bb536d898a9b27ba94f1` 接着改。不要直接在 `~/agent-work/assistant/fe-i18next-audit-1128/repo` 里继续 commit 或 push，以免破坏上一轮现场。也不要把 b1ff1d7 原样推上去。分支建议用 `fix/fe-i18next-embedded-1128`（或在候选分支上追加新提交后再改名），开工时写明基线 SHA 与续做起点 SHA。
- 不要把未合并的 #125、#126 或其他未合并单合进本分支。
- 推送前先查远端：若已有只做本范围（修编辑器运行路径内嵌副本，或拦住公开语言资源合并接口）且仍开放的未合并 PR，不要重复开单，把现有 PR 完整 URL、state、分支、SHA 与验证结果写进 RESULT 后结束。
- 不改业务功能。不要借机大范围重构。不要改后端 composer.lock。不要修慢档 PostgreSQL 测试。不要扩大去改 dompurify。
- 不要往任何豁免、白名单或 baseline 里新增条目，不要用 overrides 把 i18next 强拉到 26.x。
- 面向用户的文字一律走语言包，1.0 只出 zh-CN，不许写死中文字符串。
- 普通 push，不强推，不 --force，不 --force-with-lease，不 --no-verify，不 git add -A。
- 绝对不要合并、不要发布、不要 `gh pr merge`。不要问老板。

四、RESULT 必须写明

- 找出的全部运行路径内嵌副本清单，以及 npm 那份补丁是否保留
- 实际采用的是第 2 步（打补丁）还是第 3 步（拦住公开接口）；若两步都做不到，写下停下的选项，不要开单
- 独立验收：同一条公开加语言资源接口的复现/不再复现证据；现有前端测试和快档的命令、退出码和关键输出
- 两端 `pnpm audit --prod` 的结果。若仍按版本号报红，明确写已按第 4 步停下等总监，未开单
- PR 完整 URL 与 state（若开了单，须确认 OPEN 且未合并）；若未开单，写明原因
- 分支名、提交完整 SHA、开工基线 SHA、续做起点 SHA
- 实际使用的模型是否为 `swe-2-1-high`（子代理也必须是）
- 是否改了业务功能、是否动了 composer.lock、是否改了 dompurify、是否加了白名单或 overrides、是否合并

通用禁止：不建库、不启库，不往任何豁免、白名单或 baseline 里新增条目，不强推，不 reset --hard，不 --no-verify，不 git add -A，不用 --admin，不用云端，不用 Cursor，不用 CloudAgent，不用 Fable，不用 Fusion，不用 Opus，不用 Ultrafast，不开下级会话，不读秘密，本地服务只用 19100 到 19199 端口。不要按 2026-11-27 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计、不要启隔离库。不要跑「恢复Claude编排.sh」。不要碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`，不要干扰老板的应用窗口。不要打开 Devin.app 图形界面，不要跑 Contents/MacOS/Devin，不要 `devin desktop`。仓库工作区放在本任务目录下的独立工作树。特别不要碰 `~/agent-work/assistant/12h-plugin-trust-root-1128/` 和 `~/agent-work/assistant/12i-safefs-1128/` 及其 repo/worktree/进程/分支，不要改它们的分支，不要在那些工作树里 push 或 commit，不要停、不要重派这两项。不要在 `~/agent-work/assistant/fe-i18next-audit-1128/repo` 里继续改或推。不要重做已完成的 11b（#126）、11c（#122）、11d（#124）、12y（#123）、dep-upgrade（#125）。不要修慢档 PostgreSQL 测试。不要合并 #125 或 #126。不要把「第一批检查全部通过」写成已成立。本任务由队列在空槽出现时拉起，不要自己再占槽、不要杀其他作业。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要因为旧档不可用就停工。

任务目录是 ~/agent-work/assistant/fe-i18next-embedded-1128/，RESULT.md 必须写在这里（队列要回收）。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
