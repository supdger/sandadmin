# model-routing-test-1201 整体测试：薄入口规则能不能让本机 Devin 按任务类型切换模型

老板 2026-12-01 08:20 的要求（原话）：
> /Users/supdger/.codex/AGENTS.md 你看codex的agents，当时说的要薄入口，然后根据任务判断切换模型，当然用grokbot的时候让devin做的是链接一个通用的agents，所有的codex、cc、antigravity、devin、cursor等等去链接这通用的agents，说是这么说的，做是不是这么做的不知道。因为涉及到方案用fable和antigravity做并互审，核心用功能用opus并用neon检查这种，按codex的agents是否也可以让devin实现模型切换？如果可以，你整体的测试一下。

这是实验，不是开发。上午的两项实验报告可以读：`~/agent-work/assistant/goal-mode-feasibility-1201/RESULT.md`（已确认自定义子代理的 `model:` 生效，核对办法是会话数据库的 generation_model）。

## 硬性约束

- 只在 `~/agent-work/assistant/model-routing-test-1201/` 里新建和修改文件（下称实验目录）。其他地方一律只读：不改 `~/.codex/`、`~/.claude/`、`~/.config/devin/`、Antigravity 和 Cursor 的任何配置和规则文件，不改 `~/agent-work/grokbot/`（本项允许只读其中与通用规则入口有关的文件），不碰任何代码仓库，不提交 git。
- 不运行 Cursor 或 cursor-agent（只读查看它的规则文件是否链接可以）。
- 额度控制：默认一律用免费的非 lightning SWE 模型。收费模型只允许下面 C 段写明的调用，每个收费模型最多调 1 次，题目必须极小（输入输出合计几百字以内），不许重试超过 1 次；模型列表里没有或拿不准型号就不调，写“没验证成”和原因。不许用 max、xhigh、lightning 档。
- 你本身就是执行会话。实验需要时用命令行启动 devin 子进程（`$D --permission-mode dangerous --respect-workspace-trust false -p --prompt-file <文件>`，$D=/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin），同一时刻最多 1 个，单个限时 10 分钟。整项任务不超过 50 分钟，超时就停并照实写。
- 需要人工点击、密码、sudo、登录、钥匙串授权的一律跳过并写明，不等待。不读取、不输出任何凭据、token、Key、邮箱。

## A. 只读查现状

1. 读 `/Users/supdger/.codex/AGENTS.md`：它是不是薄入口、指向哪里、里面关于“按任务判断切换模型”的规则原文要点（哪类任务用哪个模型、谁来互审）。
2. 查 Codex、Claude Code、Antigravity、Devin、Cursor 各自的全局规则入口文件现在是什么（普通文件、软链接还是引用），是否真的都指向同一份通用规则；列一张表：工具、入口路径、是否存在、指向哪里、与通用规则是否一致。查不到就写查不到。
3. `$D models` 里 Fable、Opus 相关型号的名字和是否标 Free（只列名字和是否免费）。
4. 本机有没有 Antigravity 的命令行可无人值守调用、能不能指定 Neon 或 Carbon；只看帮助和版本，不登录。

## B. 薄入口加按任务选模型（只用免费模型）

1. 在实验目录建 `proj/`，放一个极小的玩具代码文件。在 `proj/` 里按 Devin 官方文档写项目级薄入口 `AGENTS.md`，只写路由规则：出方案的活交给子代理 `planner`，写代码的活交给 `coder`，审查的活交给 `reviewer`，主会话不亲自做；规则写法参照 A.1 读到的 Codex 入口的思路。在 `proj/.devin/agents/` 建这三个子代理，B 段三个都用互不相同的免费 SWE 模型。
2. 启动 3 次 devin 子进程，提示词分别只描述任务本身（一个出小方案、一个写一小段代码、一个审查那段代码），不点名子代理、不提模型。
3. 从会话数据库核对每次：是否调用了子代理、调用的是不是对应的那个、子代理实际推理模型是不是它 `model:` 指定的。记成表。
4. 如果机器上的全局规则干扰了路由（例如多派了别的子代理），照实记录，不改全局规则。

## C. 收费模型能不能作为子代理切过去（每个最多 1 次）

1. 把 `planner` 的 `model:` 改成 A.3 查到的 Fable 型号（优先 medium 或默认档），跑 1 次极小的方案任务，核对子代理实际模型。
2. 把 `coder` 的 `model:` 改成 Opus 5.5 的 medium 档型号，跑 1 次极小的写代码任务，核对子代理实际模型。
3. 每次都确认主会话仍是免费 SWE 模型，只有子代理那一段用了收费模型。记下每次子代理的轮数或 token 量（查得到就写，查不到写查不到）。

## D. 调 Antigravity 做检查

如果 A.4 确认有可无人值守的 Antigravity 命令行：让 `reviewer`（免费 SWE 模型）或一个 devin 子进程用命令行调 Antigravity 的 Neon 对 C.2 的代码做 1 次检查，记录能否调起、实际模型能否确认。调不起、要登录或要点击就跳过并写明卡在哪一步。

## RESULT.md

第一段四句结论，每句以“能 / 不能 / 没验证成”开头：
1. 各工具现在是否真的都链接到同一份通用规则（一句话点明哪些是、哪些不是）。
2. 薄入口规则能不能让 Devin 不点名就按任务类型选对子代理和模型（3 次里对了几次）。
3. Fable、Opus 能不能作为子代理切过去，主会话是否仍免费，收费调用各几次。
4. Devin 能不能调起 Antigravity 的 Neon 做检查。

然后列证据：A.2 的表、B.3 的表、完整命令、关键日志片段（各不超过 30 行）、各步用时、实际用到的全部模型及是否免费、没做成的步骤和原因。不写推广建议。

最后一行输出：
=== RUN COMPLETE ===
