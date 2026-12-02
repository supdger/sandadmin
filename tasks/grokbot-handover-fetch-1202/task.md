# grokbot-handover-fetch-1202 取回 grokbot 新写的交接内容（只读，要快）

你本身就是执行这项任务的会话，不许再开下级会话。不使用 Cursor，不调用 agy。只用默认免费模型。只读，除本任务工作目录外不写任何文件。不输出密码、token、Key。范围不含 pet_retail、进销存。

1. 在 `~/agent-work/grokbot/` 下找 2026-12-01 23:30 之后新建或修改的文件（`find ~/agent-work/grokbot -newermt '2026-12-01 23:30' -type f`，排除 node_modules、.git、日志和大于 300 KB 的文件），列出路径、大小、修改时间。
2. 把其中与交接有关的文件（名字或内容含“交接”“进度”“handover”，或 `进度.md`、`交接-实时进度.md`）原样拷进工作目录 `found/`。`进度.md` 只拷 23:30 之后追加的部分（按小节标题和时间判断，拿不准就拷最后 400 行）。
3. 看 grokbot 有没有写《交接给助理-1201》或类似交接小节，有没有回答《交接-撤两岗方案-1201.md》第 8 节的六个问题。
4. 另外看一眼 `~/agent-work/assistant/grokbot-handover-1201/` 目录：有没有 run.pid、run.log，进程还在不在（`ps -p`），日志最后 30 行，照实写。

RESULT.md 首段三四句大白话：grokbot 交接写了没有、写在哪、覆盖了哪几项、六个问题答了没有、上一项交接核对任务是在跑还是卡住。然后附 found/ 清单，再把交接小节全文原样贴在后面（总长控制在 60 KB 以内）。

最后一行输出：
=== RUN COMPLETE ===
