/goal 按进度计划把 1.x 框架下一批“不用建库”的开发活逐项做完、验收并合并。

先读计划：`~/agent-work/grokbot/account-handoff/account-handoff/进度.md` 最新几节和《交接给助理-1201》、`~/agent-work/grokbot/交接-实时进度.md`、助理的汇报口径里“无库下一批”的列表；找出还没开工、前置已满足、不用建库的项，排除第一批页面 #147/#148/#149、依赖安全检查和 Astra 吸收（另有会话在做）。让 planner 按价值和依赖排顺序，逐项做：每项一张改动单（从最新 main 开分支），测试覆盖、三关验收、合并后再做下一项。设计必须对标 Go/Java 一流框架、充分利用 webman/workerman 的常驻内存和多进程优势，有性能目标的要有压测数字。RESULT.md 列出已完成、进行中、没做的项和原因。

## 共同规矩（违反即停）

- 你本身就是这个目标会话，不许再开会话；子代理只按本目录 AGENTS.md 的三个用。不使用 Cursor。不上云端。不充值。
- 范围只限 supdger/sandadmin 1.x 及其插件、SandAI；pet_retail、进销存不碰。不建库、不迁移编号表，除非本地 Opus 审计通过。
- 老板已定事项以 `~/agent-work/grokbot/` 下《老板已定事项总表》为准，不得改；和它冲突的做法不做，写进 RESULT.md。
- 前端改动先用本机 Semi MCP（semi）查组件写法，RESULT.md 列出调用记录。界面 Semi Design 2.104.0。
- 交付三关：①在验收环境真点并出点测表和全屏截图；②reviewer 独立核验证据；③product-check 逐页体验验收。三关都过才算完成，未过不得宣告完成。
- 合并：reviewer PASS、所有必需检查通过（含 dependency-audit；它没转绿就先不合，写明等待）才可合并，登录权限钱的改动还要 Carbon 或 Neon 没有阻断意见。不 force push，不改别人的分支历史。
- 不在输出里写密码、token、Key。
- 循环到目标达成就收尾；最长 4 小时，到上限必须停，写明做到哪、卡在哪。
- 工作目录写 RESULT.md：首段四五句大白话（达成没有、做了什么、PR 链接和状态、三关结果、剩什么），然后明细。截图放 `shots/`，单张 400 KB 内。最后一行输出 `=== RUN COMPLETE ===`。
