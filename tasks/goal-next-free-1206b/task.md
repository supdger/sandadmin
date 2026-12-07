/goal 把 1.x 框架下一批“不用建库、不是核心功能”的开发活逐项做完，开成待合并的改动单。

先读 `~/agent-work/assistant/goal-next-batch-1202/RESULT.md` 和其 `plans/final-plan-1202.md`；12-02 的 `~/agent-work/assistant/goal-next-batch2-1202/` 被中断没交结果，读它的 run.log 末尾和留下的文件，能用的接着用，不重复。#79 已关闭，C1、C2、C3 当时因与 #79 重叠没做，现在重新判断；C4、C5 与 #95 同路径，#95 未合前不碰。按计划挑前置已满足、不建库、不属核心功能、不碰 #95 路径的项，不出多家方案，按 final-plan 直接做。另外修 X2：`~/agent-work/assistant/goal-astra-absorb-1202/RESULT.md` 里写的文档与现行方案 §7.4 审计写入口径矛盾，按现行方案开一张文档修正单（只改文档，不改审计代码）。设计对标 Go/Java 一流框架、利用 webman/workerman 常驻内存和多进程优势。RESULT.md 列出已完成、进行中、没做的项和原因。


## 共同规矩（违反即停）

- 你本身就是这个目标会话，不许再开会话。只用免费模型，见本目录 AGENTS.md。不使用 Cursor。不上云端。不充值。
- 范围只限 supdger/sandadmin 1.x 及其插件、SandAI；pet_retail、进销存不碰。不建库、不建表、不迁移。
- 老板已定事项以 `~/agent-work/grokbot/` 下《老板已定事项总表》为准，不得改；和它冲突的做法不做，写进 RESULT.md。
- 核心功能（登录、会话、权限、令牌、钱、审批、审计、数据隔离、框架内核和运行时）的代码不写，列进“待申请收费模型”。
- 前端改动先用本机 Semi MCP（semi）查组件写法，RESULT.md 列出调用记录。界面 Semi Design 2.104.0。
- 每项一张改动单，从最新 main 开分支，开成 ready 的 PR。交付：①有页面改动的在验收环境真点并出点测表和全屏截图（没有就写不适用）；②reviewer 子代理独立核验 PASS；③所有必需检查（含 dependency-audit）全绿。三条都过就停在 PR 上，**不合并**，在 RESULT.md 列为“待老板批准收费核验后合并”。不 force push，不改别人的分支历史，不用 --no-verify。
- 不碰 #147/#148/#149、#95、#121 及其路径（#95、#121 等老板真人审批）。
- 不在输出里写密码、token、Key。
- 最长 4 小时，到上限必须停，写明做到哪、卡在哪。
- 工作目录写 RESULT.md：首段四五句大白话（达成没有、做了什么、PR 链接和状态、验收结果、剩什么），然后明细和“待申请收费模型”一节。截图放 `shots/`，单张 400 KB 内。最后一行输出 `=== RUN COMPLETE ===`。

补充（2026-12-06 晚）：上一轮因 models.txt 是 11-19 旧清单而停。现已用 `devin models list` 刷新，swe-2-1-high 标为 Free，可以开工。上一轮 RESULT 在 ~/agent-work/assistant/goal-next-free-1206/RESULT.md，可复用其中已读材料，不必重读。
