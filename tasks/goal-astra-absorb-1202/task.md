/goal 把三稿对比里该吸收、而现行 1.x 还没有的能力做进 supdger/sandadmin 1.x。

先读 ~/agent-work/assistant/astra-absorb-1x-1202/RESULT.md（还没跑完就等它，最多 40 分钟）里“建议吸收且现行没有”的条目；没有这份结果就停。老板 2026-12-02 定：和现有规矩冲突的一条不用，规矩之外有用的吸收。按价值和风险排序，每条一张单独改动单（从最新 main 开分支，目标 main），每条按 AGENTS.md 的三家方案流程出落地方案再写代码，核心功能交 core-coder，测试必须覆盖。只做不需要建库的条目；需要建库或改编号表的条目只出方案，写进 RESULT.md 等审计。页面无关的条目第三关写“不适用”。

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
