【任务】只升级两处锁定依赖并开未合并 PR：symfony/http-kernel 与 twig/twig

本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要开总设计，不要开 Fable 或 Carbon。

一、背景与目标

检查门禁已合进 main（sandadmin #81，合入提交 f1e7c5c8）。主仓日常必过项里，dependency-audit 没过，所以第一批还不能算全部通过。失败记录：https://github.com/supdger/sandadmin/actions/runs/46137841903

原因不是这次合入写坏了程序，而是锁定使用的两个外部组件在 11 月 23 日到 25 日之后被公布了新的安全通告。总监核对：`composer audit --locked` 报了 10 条通告：
- symfony/http-kernel：CVE-2026-133743，11-25 公布
- twig/twig：9 条，11-23 至 11-24 公布，修复线到 3.31.1

本任务只做这一件事：把这两处锁定依赖升级到能清掉上述通告的安全版本，更新必要的 lock，对 main 开未合并 PR。过了再由总监算第一批检查通过。不要合并、不要发布、不要出生产包。

二、范围（严格收口）

- 只升级 `symfony/http-kernel` 和 `twig/twig` 这两处锁定依赖。为满足这两个包的安全版本，只允许改与之直接相关的 composer 约束和 lock（以及确属这两包传递依赖、不升就无法清通告的最小相关项）。
- 不要借机大范围升级其他依赖，不要改业务代码，不要改运行规范文档，不要改威胁模型，不要修慢档 PostgreSQL 测试（那是另排的任务，不要放进本 PR）。
- 不要往任何豁免、白名单或 baseline 里新增条目来让审计变绿。必须靠真正升级清掉通告。
- 推送前先查远端：若已有只升级这两处依赖的未合并 PR，不要重复开单，把现有 PR 完整 URL、state、分支、SHA、升级前后版本、`composer audit --locked` 结果写进 RESULT 后结束。
- 从最新 main 开新分支（建议名 `fix/dep-audit-http-kernel-twig-1128`），开工时写明基线 SHA。当前 main 应已包含 #81 的合入提交 `f1e7c5c8`。
- 升级后必须在本机跑 `composer audit --locked`，RESULT 里写明：升级前版本、升级后版本、通告是否清掉（若仍有剩余通告，逐条写出，不得假装全绿）、以及是否只动了这两处相关文件。
- 涉及 PHP/依赖则跑 `tools/pre-merge.sh --fast`。普通 push，不强推，不 --force，不 --force-with-lease，不 --no-verify，不 git add -A。
- 对 main 开未合并 PR。绝对不要合并、不要发布、不要 `gh pr merge`。不要问老板。

三、RESULT 必须写明

- PR 完整 URL 与 state（须确认 OPEN 且未合并）
- 分支名、提交完整 SHA、开工基线 SHA
- 实际使用的模型是否为 `swe-2-1-high`（子代理也必须是）
- 两个包升级前后的锁定版本，以及 `composer audit --locked` 的结果（还剩几条、是哪些）
- 是否只改了与这两处依赖相关的文件、未改业务代码、未建库、未启库、未合并
- 任何卡点

通用禁止：不建库、不启库，不往任何豁免、白名单或 baseline 里新增条目，不强推，不 reset --hard，不 --no-verify，不 git add -A，不用 --admin，不用云端，不用 Cursor，不用 CloudAgent，不用 Fable，不用 Fusion，不用 Opus，不用 Ultrafast，不开下级会话，不读秘密。不要按 2026-11-27 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计、不要启隔离库。不要跑「恢复Claude编排.sh」。不要碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`，不要干扰老板的应用窗口。不要打开 Devin.app 图形界面，不要跑 Contents/MacOS/Devin，不要 `devin desktop`。仓库工作区放在队列工作区或 `~/agent-work/` 下的独立工作树（例如本任务目录下新建 worktree），不要占用正在跑的 11b。特别不要碰 `~/agent-work/assistant/11b-threat-model-1128/` 及其 worktree，不要改它的分支，不要在该工作树里 push 或 commit。不要自行开 12h/12i，不要占槽复验已有未合并 PR（#113–#124、#95、#96 等），不要重做已完成的 11c（#122）、12y（#123）、11d（#124）。不要修慢档 PostgreSQL 测试。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要因为旧档不可用就停工。

任务目录是 ~/agent-work/assistant/dep-upgrade-http-kernel-twig-1128/，RESULT.md 必须写在这里（队列要回收）。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
