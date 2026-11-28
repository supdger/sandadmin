【任务】12j HR5-b systemd 模板和 kill -9 脚本（1-13，12j-systemd-selfheal-1128）

本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要开总设计，不要开 Fable 或 Carbon。不要按 11-19 旧稿去做 Fusion 设计、再派 SWE-2 写代码的分工。

一、背景与目标

前置 12a（3I-5a 常驻内存安全基座，PR #114，https://github.com/supdger/sandadmin/pull/114）已于 2026-11-28 10:14:38 太平洋时间合进 main。合并提交为 `7d747a2fe66246c7f2523d872207b56cf1b013c7`（parents 为 #115 的 `fee29cbb4f78758bf08a93ddeb396f5f69946f22` 与 #114 head `3fa67c295c77e7531c77bdf7b6048aca40fae778`），现为主线头。前置已满足，不要再写「等 12a」或「等 #114」后结束。

11-19 那次 12j（任务目录 `~/agent-work/assistant/12j-systemd-selfheal-1119/`，结果在 `~/agent-work/assistant/q/results/12j-systemd-selfheal-1119/`）因当时 #114 未合、按规则写「等 12a」结束，未建分支、未改代码。不要复用那次工作树或「等 12a」结论当成本轮已完成，也不要改那次目录里的文件。

本任务只做 12j / 1-13 / HR5-b 这一件：仓内 systemd 单元模板和 kill -9 验收脚本。不要做 12k / HR6-b（排空和发版序列），不要做第 128 号单的后续，不要另造新项，不要合并，不要发布，不要启隔离库。

需求以 `~/agent-work/assistant/q/results/10g-fix-plan-review2-1119/RESULT.md` 的 M-12、HR5-b、1-13 行为准，并逐项回答 #109 清单里涉及的编号。不要另起一套口径。

必须覆盖：
- 仓内 systemd 单元模板：Restart=always，用 StartLimit 做崩溃循环熔断
- kill -9 验收脚本：目标是 kill -9 一个 worker 后 3 秒内自动拉起，脚本记录耗时
- 只交付仓内模板和测试用例，不部署（不在本机或任何环境安装/enable systemd 单元到系统目录，不碰老板第 53 条）
- 验收：在本机用 19100 到 19199 之间的端口起 webman，kill -9 一个 worker 后 3 秒内拉起，脚本记录耗时；跑完停掉进程，确认端口已释放
- 3 秒是验收目标（10g 取严于清单 P5 的 5 秒；本任务按 10g 已写的 3 秒执行，不必再问）

二、范围（严格收口）

- 从最新 main 开新分支（建议名 `feat/systemd-selfheal`，若该名已被占用则用 `feat/systemd-selfheal-1128`），开工时写明基线 SHA。开工时 main 应已包含 `7d747a2fe66246c7f2523d872207b56cf1b013c7`。不要把未合并单合进本分支。
- 推送前先查远端：若已有只做本范围（systemd 单元模板 + kill -9 验收脚本）且仍开放的未合并 PR，不要重复开单，把现有 PR 完整 URL、state、分支、SHA 与验证结果写进 RESULT 后结束。
- 不要碰前端。如果做到一半发现必须改 web，就停下写进 RESULT，前端部分另排，不要自行改 web。
- 不要做 12k（web 组 stop_timeout、onWorkerStop 排空、发版序列脚本）。不要做 #128 的后续。不要借机大范围重构，不要改后端 composer.lock，不要修慢档检查，不要做插件签名或信任根。
- 不要往任何豁免、白名单或 baseline 里新增条目。
- 面向用户的文字一律走语言包，1.0 只出 zh-CN，不许写死中文字符串；错误信息也走语言包或错误码。
- 本地跑通 unit、phpstan、tools/pre-merge.sh --fast、naming 检查。验收脚本必须可重复运行，RESULT 写明命令、退出码和关键输出（含拉起耗时、端口已释放）。
- 普通 push，不强推，不 --force，不 --force-with-lease，不 --no-verify，不 git add -A。
- 对 main 开未合并 PR。绝对不要合并、不要发布、不要 `gh pr merge`、不要出生产包。不要问老板。本任务只开单不合。
- 不建库、不启库、不启隔离测试库。M-12 里 ready 的真实依赖验收不在本任务范围。

三、RESULT 必须写明

- PR 完整 URL 与 state（须确认 OPEN 且未合并）
- 分支名、提交完整 SHA、开工基线 SHA
- 实际使用的模型是否为 `swe-2-1-high`（子代理也必须是）
- 模板和脚本具体做了什么：Restart=always、StartLimit 怎么写、kill -9 脚本怎么验收、3 秒目标是否达到、耗时数字、端口是否已释放
- 本地 unit、phpstan、pre-merge --fast、naming 的命令、退出码和关键输出
- 对 10g / #109 相关编号的逐项回答
- 是否改了前端、是否动了 composer.lock、是否建库、是否部署、是否合并、是否发布
- 任何卡点。若因必须改 web 而停下，写清已完成部分和未做部分

通用禁止：不建库、不启库，不往任何豁免、白名单或 baseline 里新增条目，不强推，不 reset --hard，不 --no-verify，不 git add -A，不用 --admin，不用云端，不用 Cursor，不用 CloudAgent，不用 Fable，不用 Fusion，不用 Opus，不用 Ultrafast，不开下级会话，不读秘密，本地服务只用 19100 到 19199 端口。不要按 2026-11-27 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计、不要启隔离库。不要跑「恢复Claude编排.sh」。不要碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`，不要干扰老板的应用窗口。不要打开 Devin.app 图形界面，不要跑 Contents/MacOS/Devin，不要 `devin desktop`。仓库工作区放在队列工作区或 `~/agent-work/` 下的独立工作树（例如本任务目录下新建 worktree）。不要碰 `~/agent-work/assistant/12j-systemd-selfheal-1119/`、`~/agent-work/assistant/12k-graceful-drain-1119/`。不要自行改范围，不要占槽复验已有未合并 PR，不要重做已完成并已合入的 #114/#115/#125/#129/#130/#131。不要修慢档。不要合并本单或其他单。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要因为旧档不可用就停工。

任务目录是 ~/agent-work/assistant/12j-systemd-selfheal-1128/，RESULT.md 必须写在这里（队列要回收）。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
