/goal 做完 1.x 审批专项：先修 X2 审计口径文档矛盾，再把审批单、执行中崩溃收尾、按单号查回执、审批提醒设计到可实施并落地。

先读 `~/agent-work/assistant/goal-astra-absorb-1202/RESULT.md`（8.1-F1、8.3-6、8.1-A1 审批部分的可审计方案和 X2 附带发现）和 `~/agent-work/assistant/astra-absorb-1x-1202/RESULT.md`。第一步：X2 与现行方案 §7.4 审计写入口径矛盾，按现行方案开一张文档修正单，Neon PASS、检查全绿后合并。第二步：审批专项按 AGENTS.md 三家方案流程出最终方案，对标 Go/Java 一流框架的工作流与 saga/outbox 做法，覆盖审批单状态机、执行租约、进程崩溃后收尾、结果不明时按单号查回执不盲目重做、幂等留存不短于最长挂单期、到期提醒和 outbox 投递、审批权限判定。涉及新表和迁移的：编号规则按已定事项（可预见表 int 自增、不可预见表雪花 bigint、接口字符串），先交 core-coder（Opus 5.5）对表结构和迁移做独立审计，审计通过才可建表和写迁移，不过就改到通过；工作流按已定事项是插件，内核只放通用能力，归属不清的写进 RESULT.md。第三步：按方案逐项实现，核心代码用 core-coder，每项一张改动单（从最新 main 开分支），测试覆盖（PG15/PG17/MySQL 8.4 集成测试），登录权限钱相关部分加 Antigravity Carbon 或 Neon 交叉审，三关验收，合并后再做下一项。不碰 #147/#148/#149 和旧单 #79/#95/#96/#121（另有会话在做）。RESULT.md 列出已完成、进行中、没做的项和原因。

## 共同规矩（违反即停）

- 你本身就是这个目标会话，不许再开会话；子代理和 Antigravity 只按本目录 AGENTS.md 的分工用。不使用 Cursor。不上云端。不充值。
- 范围只限 supdger/sandadmin 1.x 及其插件、SandAI；pet_retail、进销存不碰。不建库、不迁移编号表，除非本地 Opus 审计通过。
- 老板已定事项以 `~/agent-work/grokbot/` 下《老板已定事项总表》为准，不得改；和它冲突的做法不做，写进 RESULT.md。
- 前端改动先用本机 Semi MCP（semi）查组件写法，RESULT.md 列出调用记录。界面 Semi Design 2.104.0。
- 交付三关：①在验收环境真点并出点测表和全屏截图；②Neon 独立核验证据；③Neon 逐页体验验收（有问题交 sol-check 复核）。三关都过才算完成，未过不得宣告完成。
- 合并：Neon 核验 PASS（被 sol-check 复核推翻的以 sol-check 为准）、所有必需检查通过（含 dependency-audit；它没转绿就先不合，写明等待）才可合并。不 force push，不改别人的分支历史。
- 不在输出里写密码、token、Key。
- 循环到目标达成就收尾；最长 4 小时，到上限必须停，写明做到哪、卡在哪。
- 工作目录写 RESULT.md：首段四五句大白话（达成没有、做了什么、PR 链接和状态、三关结果、剩什么），然后明细。截图放 `shots/`，单张 400 KB 内。最后一行输出 `=== RUN COMPLETE ===`。
