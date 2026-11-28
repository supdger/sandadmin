【任务】11c 日志留存修正：只推已有提交 6e39287 并开未合并 PR，不要改代码、不要合并、不要发布

本任务是 11c-log-retention-1119 的收尾，不是重做。上次已在本地完成改动并提交，但未推送、未开 PR。不要重写这个提交，不要 amend、rebase，不要再改一遍代码。只定位已有提交、原样推送、对 main 开未合并 PR。

一、定位已有工作（先核再推）
1. 先在队列工作区或 ~/agent-work/ 下独立工作树里定位已有分支 `fix/log-retention`、提交为 `6e39287efe696bb117a604ef9d364d3fa64ef2d3`（短 SHA `6e39287`）的仓库。上次 RESULT 记载工作区是 `~/agent-work/pub-sandadmin`，该仓库里仍保留该分支和该提交，但当前检出可能不是这条分支（另有工作树占用）。优先在这里操作：不必把主工作树切到 `fix/log-retention`，用 `git push origin refs/heads/fix/log-retention`（或等价的按引用推送）即可，避免 checkout 打乱已有工作树。
2. 特别不要碰正在跑或刚结束的 12c 工作目录 `~/agent-work/assistant/12c-sensitive-string-1128/` 及其 worktree，不要改它的分支，不要在该工作树里 push 或 commit。
3. 发现名称含 logrot 的目录一律绕开（包括 `~/agent-work/grokbot/logrot-8809904-1118`），不要进入、不要在里面 git fetch/push/commit，也不要用它作为工作树。
4. 不要碰 /Users/code/project/sandadmin、/Users/code/test/sandadmin、Devin中文.app；不要干扰老板的应用窗口。不要打开 Devin.app 图形界面，不要跑 Contents/MacOS/Devin，不要 `devin desktop`，不要用位置参数路径启动。
5. 核对目标引用必须正好是 `6e39287efe696bb117a604ef9d364d3fa64ef2d3`。若不是该提交，立即停止，把实际 SHA、分支和工作树路径写入 RESULT，不要改代码、不要另做提交。
6. 推送前先查远端：若远端已有该提交，或已有从 `fix/log-retention`（或同一 SHA）对 main 的未合并 PR，不要重复开单，把现有 PR 完整 URL、state、分支、SHA 写进 RESULT 后结束。

二、推送并开未合并 PR
1. 确认 SHA 无误后，把已有分支 `fix/log-retention` 上的已有提交 `6e39287efe696bb117a604ef9d364d3fa64ef2d3` 原样推到 origin（普通 push，不强推，不 --force，不 --force-with-lease，不 --no-verify）。
2. 对 main 开未合并 PR。绝对不要合并、不要发布、不要 gh pr merge。
3. 不要改工作树里的代码，不要 amend，不要 rebase，不要再提交。

三、RESULT 必须写明
- PR 完整 URL 与 state（须确认 OPEN 且未合并）
- 分支名
- 推出的提交完整 SHA
- 实际使用的模型是否为 swe-2-1-high
- 是否确实只推了已有提交 6e39287efe696bb117a604ef9d364d3fa64ef2d3，有无改写、amend、rebase 或混用 logrot 工作树
- 任何卡点

通用禁止：不建库、不启库，不往任何豁免、白名单或 baseline 里新增条目，不强推，不 reset --hard，不 --no-verify，不 git add -A，不用云端，不用 Cursor，不用 CloudAgent，不用 Fable，不用 Fusion，不用 Opus，不用 Ultrafast，不开下级会话，不读秘密。不要按 2026-11-27 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计、不要启隔离库。不要问老板。不要跑「恢复Claude编排.sh」。不要碰 12c-sensitive-string-1128 的工作目录或结果。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要因为旧档不可用就停工。

任务目录是 ~/agent-work/assistant/11c-log-retention-1128/，RESULT.md 必须写在这里（队列要回收）。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
