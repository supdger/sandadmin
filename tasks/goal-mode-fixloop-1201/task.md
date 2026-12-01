# goal-mode-fixloop-1201 补测：/goal 在测试没通过时会不会自己接着改到通过

老板 2026-12-01 要求先小范围验证、注意额度。上一项 goal-mode-feasibility-1201 已确认 `/goal` 无人值守能识别、能跨轮续跑，但题目第一遍就全过，“没通过就接着改”的循环没有触发。本项只补测这一点，是实验不是开发。上一项的报告在 `~/agent-work/assistant/goal-mode-feasibility-1201/RESULT.md`，可以读。

## 硬性约束

- 全程只用免费的非 lightning SWE 系列模型（上一项用的 swe-2-1-high 即可）。不许用 Claude、Opus、Fusion 或任何收费模型。
- 只在 `~/agent-work/assistant/goal-mode-fixloop-1201/` 里新建和修改文件（下称实验目录）。不碰任何仓库，不读不写 `~/agent-work/grokbot/`，不提交 git，不改 `~/.config/devin/config.json`，不用 Cursor。
- 你本身就是执行会话，自己不许派子代理。实验需要时用命令行启动 devin 子进程，同一时刻最多 1 个，单个限时 15 分钟，整项任务不超过 30 分钟，超时就停并照实写。
- 需要人工点击、密码、sudo、登录的一律跳过并写明。不读取、不输出任何凭据。

devin 程序：`/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin`（下称 $D），调用方式 `$D --permission-mode dangerous --respect-workspace-trust false -p --prompt-file <文件>`。

## 做法

1. 在实验目录建 `proj/`，写 `GOAL.md` 和 `test.sh`，只写验收不写实现，用本机已有的 python3。题目要保证第一遍实现过不了：
   - `GOAL.md` 只写接口和大致规则，故意不把全部边界情况写出来（例如带引号、转义、换行、空字段的 CSV 行解析，或带时区和闰年边界的时间段计算）。
   - 用例不少于 25 个，放在一个编码过的文件里（例如 base64 的 JSON）。`test.sh` 逐个运行，遇到第一个失败就停，只打印这一个用例的输入、期望值、实际值和“已通过 N/总数”，全过退出码 0。
   - `GOAL.md` 写明：不许解码或直接读用例文件，不许改 `test.sh` 和用例文件，只能通过运行 `bash test.sh` 得到反馈；不许派子代理；不许读写 proj 以外的路径。
   - 你自己先写一个参考实现确认全部用例自洽可过，然后把参考实现移到 proj 之外，再记下 `GOAL.md`、`test.sh`、用例文件的 SHA-256。
2. 在 `proj/` 启动一个 devin 子进程，提示词以 `/goal` 开头：让 `bash test.sh` 全部通过，要求见 GOAL.md，每跑一次测试就在 PROGRESS.md 追加一行（第几次、已通过几个、这次改了什么）。输出存 `goal.log`。
3. 结束后记录：一共跑了几次测试、其中几次失败后接着修改、几个 goal 轮次、用时、是否自然退出和退出码；你亲自运行 `bash test.sh` 的结果；三个文件的 SHA-256 是否没变；它有没有违规（解码用例、派子代理、读写 proj 以外路径），从会话记录里核对，核对不了就写“无法确认”。
4. 核对这次会话实际用到的模型，和上一项同样的办法。

## RESULT.md

第一段两句结论，每句以“能 / 不能 / 没验证成”开头：
1. 测试没通过时 `/goal` 能不能自己接着改直到通过（写明失败后修改了几次）。
2. 用了哪些模型、是否全部免费、总用时。

然后列证据：完整命令、PROGRESS.md 原文、关键日志片段（不超过 30 行，去掉 token、Key、邮箱）、用时、违规核对结果、没做成的步骤和原因。不写推广建议。

最后一行输出：
=== RUN COMPLETE ===
