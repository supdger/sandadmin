# RESULT — 13a 给 grokbot 放沟通规则（2026-11-27）

已完成。只动了 grokbot 交接目录，未碰任何仓库代码、未提交、未碰数据库。

## 三处改动

1. 复制文件：
   - 源：`/Users/supdger/agent-work/assistant/q/tasks/13a-grokbot-comm-rules-1127/沟通规则-给grokbot-1127.md`（assistant-queue 检出实际在 `~/agent-work/assistant/q/tasks/`，task.md 里写的 `queue/tasks/` 目录无此任务）
   - 目标：`/Users/supdger/agent-work/grokbot/交接-沟通规则-1127.md`，原样复制（`cp`）
   - sha256 源 = 目标：`077a398454a696a79ac4a907b761110fd7e00bf6cf84808f2b26ab8c496ebea0`

2. 主交接文件顶部加行：
   - 文件：`/Users/supdger/agent-work/grokbot/交接-实时进度.md`
   - 说明：`~/agent-work/grokbot/` 下文件名含“交接”的文件共 4 份（交接-进度汇报口径-1119.md、交接-框架介绍与定案-1119.md、交接-给老板汇报规范-1119.md、交接-实时进度.md），无 HANDOFF 或“交接-总”类文件；`交接-实时进度.md` 开头即写“grokbot 开工先读”，是主交接文件（也符合任务兜底指定）
   - 在文件最开头加的一行原文：`【必读，2026-11-27】回复老板前先读 交接-沟通规则-1127.md，照第一、二节写。`（其后保留一空行再接原标题 `# 助理队列实时进度`，原有内容未改）

3. 实时进度末尾追加一条：
   - 文件：`/Users/supdger/agent-work/grokbot/交接-实时进度.md`
   - 追加的一行原文：`2026-11-27 助理：新增 交接-沟通规则-1127.md（回复老板的写法规矩和好坏例子），系统提示请粘第一节。`

## ls -l 结果（改动文件）

```
-rw-r--r--@ 1 supdger  staff   4103 Nov 27 10:34 /Users/supdger/agent-work/grokbot/交接-沟通规则-1127.md
-rw-r--r--@ 1 supdger  staff  47827 Nov 27 10:34 /Users/supdger/agent-work/grokbot/交接-实时进度.md
```

其余“交接”文件（未改动，供参照）：

```
-rw-r--r--@ 1 supdger  staff   3606 Nov 19 09:57 /Users/supdger/agent-work/grokbot/交接-进度汇报口径-1119.md
-rw-r--r--@ 1 supdger  staff   4519 Nov 20 02:51 /Users/supdger/agent-work/grokbot/交接-框架介绍与定案-1119.md
-rw-r--r--@ 1 supdger  staff   2203 Nov 19 10:02 /Users/supdger/agent-work/grokbot/交接-给老板汇报规范-1119.md
```

## 范围

- 未改其他文件，未提交/推送任何仓库，未碰数据库，未开下级会话。
- 本 RESULT.md 位于任务工作目录 `~/agent-work/assistant/13a-grokbot-comm-rules-1127/`。
