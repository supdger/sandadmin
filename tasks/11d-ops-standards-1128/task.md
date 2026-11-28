【任务】11d 运行规范文档（队列 1-16），只写文档、不建库，对 main 开未合并 PR

本任务是 11d-ops-standards-1119 的重跑。上次因 Opus/Fusion 额度耗尽，随后又要求 Pro 升级，连续失败，没有 RESULT，也没有推送分支、没有 PR。不要复用那次失败现场：不要进入、不要在 `~/agent-work/assistant/11d-ops-standards-1119/` 及其 sandadmin 工作树里继续写、commit 或 push；那里有未提交的不完整草稿，不能当作已完成结果。本轮从最新 main 新建独立工作树，用 swe-2-1-high 重新写完并开未合并 PR。

本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。

一、目标（只写运行规范文档，开未合并 PR 即可，不必开总设计，也不要改业务代码、不要启库、不要建库）

写运行规范文档，范围必须覆盖下面五块：

- M-20 主从切换语义
- M-21 故障恢复 runbook（写明 RPO 和 RTO 目标）
- M-23 慢查询阈值
- M-24 缓存规范（击穿、穿透、雪崩、一致性）
- M-25 配置分层

每份都要按 #109（已合并的设计标准，分支/文档在 `docs/1x-design-standard`）清单逐项回答：高标准、1.0 做什么、1.1、理由、以后补的代价、验收指标；并对标 Spring Boot 和 go-zero 的默认值。规模按几千万到上亿。

数据库版本口径统一写成 MySQL 8.4 LTS 起、PostgreSQL 15 起（11-19 定案）。权威口径见本机 `~/agent-work/grokbot/交接-框架介绍与定案-1119.md`（队列任务目录里如有同名副本，以这句本机路径为准）。

从最新 main 开新分支（建议名 `docs/ops-standards-1128`），开工时写明基线 SHA。文档放在仓库惯例位置（例如 `server/docs/` 下与现有文档并列）。只写文档，不改业务代码，不建库、不启库，不要开总设计，不要启隔离库，不要按 2026-11-27 Fable/Carbon 对照去改现在的 1.x 方案或代码。

二、检查与开 PR

- 推送前先查远端：若已有对应未合并 PR，并且已经按上述五块写好文档，不要重复开单，把现有 PR 完整 URL、state、分支、SHA、文档覆盖了哪几块写进 RESULT 后结束。
- 只写文档，不改业务代码。涉及文档则跑命名检查（`naming_check.py notes`）、`tools/pre-merge.sh --fast`。普通 push，不强推，不 --force，不 --force-with-lease，不 --no-verify，不 git add -A。
- 对 main 开未合并 PR。绝对不要合并、不要发布、不要 `gh pr merge`。不要问老板。

三、RESULT 必须写明

- PR 完整 URL 与 state（须确认 OPEN 且未合并）
- 分支名、提交完整 SHA、开工基线 SHA
- 实际使用的模型是否为 `swe-2-1-high`（子代理也必须是）
- 文档覆盖了哪几块（主从切换、故障恢复、慢查询、缓存、配置分层）
- 是否只写文档、未建库、未改业务代码、未启库
- 任何卡点

通用禁止：不建库、不启库，不往任何豁免、白名单或 baseline 里新增条目，不强推，不 reset --hard，不 --no-verify，不 git add -A，不用 --admin，不用云端，不用 Cursor，不用 CloudAgent，不用 Fable，不用 Fusion，不用 Opus，不用 Ultrafast，不开下级会话，不读秘密。不要按 2026-11-27 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计、不要启隔离库。不要跑「恢复Claude编排.sh」。不要碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`，不要干扰老板的应用窗口。不要打开 Devin.app 图形界面，不要跑 Contents/MacOS/Devin，不要 `devin desktop`。仓库工作区放在队列工作区或 `~/agent-work/` 下的独立工作树（例如本任务目录下新建 worktree），不要占用正在跑的 12c。特别不要碰 `~/agent-work/assistant/12c-sensitive-string-1128/` 及其 worktree，不要改它的分支，不要在该工作树里 push 或 commit。不要自行开 11b/12h/12i，不要占槽复验已有未合并 PR（#81、#113–#123、#95、#96 等）。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要因为旧档不可用就停工。

任务目录是 ~/agent-work/assistant/11d-ops-standards-1128/，RESULT.md 必须写在这里（队列要回收）。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
