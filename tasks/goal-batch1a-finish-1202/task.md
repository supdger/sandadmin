/goal 把 supdger/sandadmin 第一批页面的三张改动单 #148、#147、#149 各自做到三关通过并合进 feat/fe-batch1a-1129。

先读本队列已有结果作起点（在 ~/agent-work/assistant/ 下对应目录的 RESULT.md）：grokbot-handover-1201（现状核对）、verify-148-1202（#148 核验）、pilot-149-click-1202（#149 第一关）、goal-pilot-rework-1201 和 goal-pilot-devrefs-fix-1201（#147 返工记录）；还没跑完的先等它跑完再读，最多等 30 分钟，不重做它们已做的事。顺序：#148 先合，#147 在 #148 合入后的基线上 rebase、重跑门禁，#149 最后。#147 之前被打回的原因是越界改了 tools/dev-only-paths.txt，不得再犯。各单的施工单在仓库 .specs 下，严禁改 Blast Radius 之外的文件，不得改门禁断言。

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
