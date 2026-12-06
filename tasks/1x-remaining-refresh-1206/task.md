只读任务，只写文本，不改仓库、不开 PR、不开会话、不派子代理。只用免费 swe-2-1-high（见本目录 AGENTS.md）。

把 1.x 框架核心“剩余工作清单”按今天的 main 更新一遍。输入：`~/agent-work/assistant/1b-core-breakdown-1119/RESULT.md`（11-19 的剩余拆分，第 1 节各表和第 2.0 节无库总表），`~/agent-work/assistant/1x-progress-overview-1201/RESULT.md`，以及 supdger/sandadmin 2026-11-19 之后合进 main 和 feat/fe-batch1a-1129 的 PR（用 `gh pr list --state merged` 和 `gh pr view` 查，写 PR 链接）。

逐行标：已完成（写 PR 链接）、部分完成（写剩什么）、未开始；每行保留原人天区间和“需建库/核心功能/未拍板”标记。然后按五组归类：一 无库非核心（免费模型可做）、二 数据库底座、三 鉴权与用户权限、四 业务基础能力与页面、五 上线前关口（压测、故障演练、安全复查）；每组写项数和剩余人天合计（下限加下限、上限加上限），不编数字，查不到的写“待核算”。不算完成百分比。

工作目录写 RESULT.md：首段五行以内写各组项数和剩余人天，然后明细表。不写密码、token、Key。最后一行输出 `=== RUN COMPLETE ===`。
