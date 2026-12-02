/goal 把 supdger/sandadmin 里卡着的旧改动单 #79、#95、#96、#121 逐张了结，给后面的 C1–C5 腾路。

先读 `~/agent-work/assistant/goal-next-batch-1202/RESULT.md`（“没做的项和原因”一节说明 C1–C5 被这几张单挡住）和 `~/agent-work/assistant/goal-dep-audit-green-1202/RESULT.md`。逐张核对：最新 main 是否已经有它要做的事或已删掉它改的东西；已被取代的关掉并在 PR 里写明被哪张取代；仍有价值的从最新 main 正常 merge 或 rebase 解冲突（不 force push 别人的分支，必要时新开替代分支），补测试，过三关（无页面改动的第①③关写不适用并说明），Neon PASS 且必需检查全绿后合并。改受保护 `tools/` 或 workflow、按 CODEOWNERS 要真人审批的，不自批，写明等审批。不碰 #147/#148/#149（另有会话在做）。RESULT.md 列出每张单的结论（合并、关闭并写取代者、等审批、仍卡住及原因）。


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
