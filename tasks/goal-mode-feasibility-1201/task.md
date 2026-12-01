# goal-mode-feasibility-1201 验证本机 Devin 命令行的 /goal 和子代理指定模型，在无人值守方式下能不能用

老板 2026-12-01 要求：先小范围测试验证可行，注意额度控制。这是一次可行性实验，不是开发任务。

## 硬性约束

- 全程只用免费的 SWE 系列模型。任何一步都不许用 Claude、Opus、Fusion 或其他收费模型；拿不准某个模型是否免费就不用。
- 只在 `~/agent-work/assistant/goal-mode-feasibility-1201/` 里新建和修改文件（下称实验目录）。不碰 sandadmin、pet_retail、进销存等任何仓库，不碰 `~/agent-work/grokbot/`，不提交任何 git 仓库，不改 `~/.config/devin/config.json`（需要开关时只记录现状，不改）。
- 不使用 Cursor。你本身就是执行会话；实验需要时，允许用命令行再启动 devin 子进程，但同一时刻最多 1 个，每个子进程用 `timeout` 之类的办法限时 15 分钟，整项任务总时长不超过 45 分钟，超时就停并如实记录。
- 需要人工点击、密码、sudo、登录的一律跳过并写明，不等待。不读取、不输出任何凭据。

devin 程序路径：`/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin`（下称 $D）。队列现在的无人值守调用方式是：`$D --permission-mode dangerous --respect-workspace-trust false -p --prompt-file <文件>`。

## A. 只读摸底（先做）

1. `$D --version`；`$D --help` 以及相关子命令帮助里，和 goal、plan、subagent、agents 有关的原文。
2. `$D models` 列表里 SWE 系列的模型名（只列名字）。
3. 当前配置里子代理（Subagents）是否开启：只报这一项的现状，不输出其他配置内容。
4. 官方文档 https://docs.devin.ai/cli/subagents 和 https://docs.devin.ai/cli/essential-commands 里关于 `/goal` 用法、自定义子代理文件放在哪、`model:` 怎么写的原文要点（能联网就读，读不到就写读不到）。

## B. /goal 在无人值守方式下能不能用

1. 在实验目录建一个玩具项目 `proj/`：先写 `GOAL.md`（目标、验收标准、禁止事项）和 `test.sh`（可直接运行，至少 10 个用例，全过退出码 0），题目自定但要有一点难度，保证第一次实现大概率不能全过（例如版本号范围匹配、带转义的 CSV 解析）。只写验收，不写实现。用本机已有的 python3 或 php，不安装新东西。
2. 用队列同样的无人值守参数启动一个 devin 子进程，工作目录为 `proj/`，提示词以 `/goal` 开头，目标是“让 bash test.sh 全部通过，要求见 GOAL.md，每轮把进度写进 PROGRESS.md”。输出存 `b-goal.log`。
3. 判断并记录：`/goal` 是被当成命令识别了，还是被当成普通文字；子进程是否自己循环“改、跑测试、再改”直到通过才结束；一共几轮、用时多久；结束后你亲自运行 `bash test.sh` 的结果。
4. 如果 `/goal` 在 `-p` 方式下不被识别：换一个新的空实现目录 `proj2/`（同样的 GOAL.md 和 test.sh），用普通提示词写明“循环到 test.sh 全过或满 5 轮为止，每轮写 PROGRESS.md”，同样记录。两种都跑不通就如实写。

## C. 子代理能不能指定模型（仍然只用免费模型）

1. 按文档在 `proj/` 下建一个自定义子代理 `reviewer`，`model:` 指定为一个和主进程不同的免费 SWE 模型（A.2 列表里选；如果只有一个免费模型，就指定同一个并写明无法区分）。
2. 启动一个 devin 子进程，让它调用 reviewer 子代理对照 GOAL.md 审查实现，把结论写进 `REVIEW.md`。输出存 `c-review.log`。
3. 记录：子代理是否真的被调用；能否从日志或会话统计确认它用的是指定的模型；不能确认就写“无法确认”，不要猜。

## RESULT.md

第一段写三句结论，每句以“能 / 不能 / 没验证成”开头：
1. 无人值守方式下 `/goal` 能不能用，不能时普通提示词的循环办法行不行。
2. 子代理能不能开、能不能指定模型。
3. 整个实验用了哪些模型、是否全部免费、总用时。

然后列证据：用到的完整命令、关键日志片段（各不超过 30 行，去掉任何 token、Key、邮箱）、各步用时、没做成的步骤和原因。不要写推广建议。

最后一行输出：
=== RUN COMPLETE ===
