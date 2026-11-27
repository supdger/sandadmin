# 13a 给 grokbot 放沟通规则（只动 grokbot 交接目录，不碰任何仓库代码）

1. 把本任务目录里的 `沟通规则-给grokbot-1127.md` 复制到 `~/agent-work/grokbot/交接-沟通规则-1127.md`（本任务目录在 ~/agent-work/assistant/queue 的 assistant-queue 检出里，路径 tasks/13a-grokbot-comm-rules-1127/）。
2. 在 grokbot 主交接文件（`~/agent-work/grokbot/` 下文件名含“交接”且最主要的那份，通常是 HANDOFF 或“交接-总”类文件；找不到就用 `交接-实时进度.md`）的最开头加一行：`【必读，2026-11-27】回复老板前先读 交接-沟通规则-1127.md，照第一、二节写。`
3. 在 `~/agent-work/grokbot/交接-实时进度.md` 末尾追加一条：`2026-11-27 助理：新增 交接-沟通规则-1127.md（回复老板的写法规矩和好坏例子），系统提示请粘第一节。`
4. 不改其他文件，不提交任何仓库，不碰数据库。
5. RESULT.md 写：三处改动的完整路径、加的那一行原文、`ls -l` 结果。

最后一行输出：
=== RUN COMPLETE ===
