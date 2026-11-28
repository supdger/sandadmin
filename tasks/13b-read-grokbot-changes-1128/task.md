# 13b 只读查看 grokbot 最近的调整（不改任何文件）

1. 列出 `~/agent-work/grokbot/` 下 2026-11-27 10:30（PST）之后新建或改过的文件：`find ~/agent-work/grokbot -newermt "2026-11-27 10:30" -type f -not -path '*/.git/*' -not -path '*/node_modules/*'`，写进 RESULT.md（路径、大小、修改时间）。
2. 对其中每个文本文件（.md/.txt/.json/.yaml/.sh，单个不超过 200KB），把新增或改动的要点写进 RESULT.md；文件不大的直接贴全文，大的贴和沟通规则、汇报、系统提示、规矩相关的段落原文。若是 git 仓库，附 `git log --since="2026-11-27 10:30" --stat`。
3. 特别找：grokbot 的系统提示、自定义指令、规则或人设文件有没有改，写了什么；`交接-实时进度.md` 最后 40 行原文。
4. 不贴任何密码、Key、token、.env 内容，遇到就写“[已略去]”。
5. 不改任何文件，不提交任何仓库，不开下级会话。

最后一行输出：
=== RUN COMPLETE ===
