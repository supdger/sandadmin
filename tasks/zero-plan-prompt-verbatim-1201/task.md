# zero-plan-prompt-verbatim-1201 只读：原样取回 grokbot 发给 Fable 和 Carbon 的“从零方案”提示词

你本身就是执行这项任务的会话，不许再开下级会话，不派子代理。不使用 Cursor。只用默认免费模型，不调用 agy，不用 Claude。全程只读，只允许在本任务工作目录写 RESULT.md。不改、不移动、不删除任何文件，不提交 git。范围只限 sandadmin 1.x 及其插件、SandAI；pet_retail、进销存不读。不输出密码、token、Key。

老板 2026-12-01 23:03 原话：
> 用同样的提示词，保持公平公正

背景：老板要在本地用 GPT-6.2 Astra 按同一份提示词再出一稿“从零方案”，和 grokbot 之前让 Fable（Devin 侧）、Carbon（Antigravity 侧）出的两稿横向对比。所以需要两边当时收到的提示词逐字原文。

## 要做的事

1. 在 `~/agent-work/grokbot/`（含子目录）找到这两次调用的提示词文件（常见名 PROMPT.md、task.md、prompt*.md、run.sh 里 `--print=` 或 `--prompt-file` 指向的文件）。可参照 `~/agent-work/grokbot/account-handoff/account-handoff/进度.md`、`~/agent-work/grokbot/交接-实时进度.md` 的记录，以及 `~/.gemini/antigravity-cli/log/` 里 carbon 模型调用的工作目录。
2. 对每份提示词写：完整路径、字节数、修改时间、`shasum -a 256`、发给了哪边、用的模型全名和启动命令（run.sh 原文）。
3. 把每份提示词全文逐字放进 RESULT.md，用四个反引号的代码围栏包住，不改一个字、不省略、不总结。单份超过 80 KB 才不贴，只写路径和大小。
4. 列出提示词里要求模型读取的每个输入材料：路径、是否存在、字节数、修改时间。材料内容不用贴。
5. 用 `diff` 对比发给 Fable 和发给 Carbon 的两份提示词，把 diff 输出原样贴出；完全相同就写“两份逐字相同”。
6. 读 `~/agent-work/assistant/models.txt`，把含 `astra` 的行全部原样列出。
7. 找不到的照实写，写明找过哪些位置。

RESULT.md 第一段用两句大白话说：找到几份提示词、两份是否相同。

最后一行输出：
=== RUN COMPLETE ===
