/goal 接着上一批，把 1.x 框架下一批“不用建库”的开发活逐项做完、验收并合并。

先读 `~/agent-work/assistant/goal-next-batch-1202/RESULT.md` 和其 `plans/final-plan-1202.md`，以及计划来源（`~/agent-work/grokbot/account-handoff/account-handoff/进度.md` 最新几节、`~/agent-work/grokbot/交接-实时进度.md`）。上一批已合 C6（#151）、C7（#154）；C1–C5 因与旧单 #79/#95 冲突或超时没做，旧单另有会话在了结，本批先挑不碰 #79/#95 同路径、前置已满足、不用建库的项（可以是 C1–C5 中不冲突的部分，也可以是计划里其他项），按 AGENTS.md 三家方案流程出排序和方案，逐项做：每项一张改动单（从最新 main 开分支），测试覆盖、三关验收、合并后再做下一项。排除 #147/#148/#149、Astra 吸收、性能基线压测（另有会话在做）。设计必须对标 Go/Java 一流框架、充分利用 webman/workerman 的常驻内存和多进程优势。RESULT.md 列出已完成、进行中、没做的项和原因。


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
