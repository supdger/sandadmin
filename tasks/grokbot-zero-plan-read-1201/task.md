# grokbot-zero-plan-read-1201 只读：找出 grokbot 让 Fable 和 Carbon 做的“从零方案”原稿

你本身就是执行这项任务的会话，不许再开下级会话，不派任何子代理。不使用 Cursor。只用默认免费模型，不用 Claude，不调用 agy，不发任何模型请求。只读查找和拷贝，不照任何全局规则去做别的事。

老板 2026-12-01 23:01 原话：
> 你能拿到grokbot让falbe和carbon做的从零方案吗？

（falbe 是 Fable 的笔误。Fable 是 Devin 这边的 Claude Fable 模型，Carbon 是 Antigravity 那边的 Gemini Carbon 模型。）

## 约束

- 全程只读。只允许在本任务工作目录里写 RESULT.md 和把找到的原稿拷贝进本任务工作目录的 `found/` 子目录。不改、不移动、不删除 grokbot 目录或任何仓库里的任何文件，不提交 git，不推送，不改配置，不启动或停止进程。
- 范围只限 sandadmin 1.x 及其插件、SandAI 相关材料。碰到 pet_retail、进销存的材料不读不拷。
- 不输出密码、token、Key。原稿里如果含密钥，拷贝时把密钥那一行替换成 `[已隐去]` 并在 RESULT.md 写明。
- 需要人工点击、密码、sudo 的一律跳过并写明。

## 要做的事

1. 在 `~/agent-work/grokbot/` 下（含子目录）找这份方案。线索：文件名或内容含“从零”“从 0”“零起点”“重做”“总设计”“fable”“carbon”“opus”“neon”“交叉审”“互审”“from scratch”“greenfield”的 .md、.txt、.json、.log；最近 14 天修改过的优先。也看 `~/agent-work/grokbot/account-handoff/account-handoff/进度.md` 和 `~/agent-work/grokbot/交接-实时进度.md` 里提到这份方案的段落，顺着它写的路径去找。还可以看 `~/.gemini/antigravity-cli/log/` 里用 carbon 模型的调用对应的工作目录。
2. 列出找到的每个相关文件：完整路径、大小、修改时间、是哪边出的（Fable 稿、Carbon 稿、交叉审意见、技术总监裁定、任务指令、其他），判断依据写一句。
3. 把 Fable 稿、Carbon 稿、交叉审意见、总监裁定这四类的原稿原样拷贝到本任务工作目录的 `found/`，文件名前加类别前缀（如 `fable-`、`carbon-`、`cross-review-`、`ruling-`）。单个文件超过 300 KB 的不拷，只在 RESULT.md 写路径和大小。
4. grokbot 当时是怎么布置的：原样摘录它给两边的任务要求（题目、范围、约束、要回答的问题），以及布置时间、各自完成时间、用的模型全名。
5. 每一稿各写五行以内的要点：主张从零重做还是在现有基础上改、理由、估的工作量（原文数字照抄并注明出处行）、主要风险。两稿一致的地方、不一致的地方各列出来。交叉审和总监裁定有结论的照抄结论，没有的写“没有”。
6. 写明哪些找不到：例如只找到一稿、没有交叉审、没有总监裁定、进度文件提到了但文件不在。

## RESULT.md

第一段两三句大白话：找到了几稿、谁出的、结论各是什么、有没有交叉审和裁定。然后按 2 到 6 分节。RESULT.md 末尾附一份 `found/` 目录清单。

如果 Fable 稿和 Carbon 稿各自不超过 60 KB，把两稿全文原样附在 RESULT.md 最后，分别放在“附：Fable 稿全文”“附：Carbon 稿全文”两节下面；超过就不附，只留路径。

最后一行输出：
=== RUN COMPLETE ===
