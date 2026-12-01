能：无人值守 `-p --prompt-file` 下 `/goal` 会被当成命令识别，跨 turn 探针在第 1 轮结束后自动注入 `Continue working toward the goal.` 并进入 turn 2，最终 `update_goal` 后退出码 0；因 `/goal` 已验证可用，普通提示词对照实验未运行。
能：子代理能开、能按自定义 profile 指定模型；`reviewer` 的 `model: swe-2-1-medium` 被实际采用，父会话推理为 `swe-2-1-high`、reviewer 链推理为 `swe-2-1-medium`，并生成了 `REVIEW.md`。
能：本实验实际观察到的 assistant 推理模型只有 `swe-2-1-high` 和 `swe-2-1-medium`，二者在 `devin models` 输出中均标为 Free，未使用 Claude、Opus、Fusion 或收费 SWE lightning；总用时约 38.3 分钟（07:23:28–08:01:46）。

## 证据

### A. 只读摸底

用到的主要命令：

```bash
/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin --version
/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin --help
/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin models
/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin models --help
/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin doctor --help
/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin skills --help
```

结果：

- 版本：`devin 3000.14.30833 (a165b2eb0a68)`。
- `devin models` 中 SWE 系列模型名（仅列名）：`swe-1-6`、`swe-1-7`、`swe-1-7-medium`、`swe-2-1`、`swe-2-1-high`、`swe-2-1-high-lightning`、`swe-2-1-lightning`、`swe-2-1-low`、`swe-2-1-low-lightning`、`swe-2-1-max`、`swe-2-1-max-lightning`、`swe-2-1-medium`、`swe-2-1-medium-lightning`、`swe-2-1-xhigh`、`swe-2-1-xhigh-lightning`、`swe-2-flash-high`、`swe-2-flash-high-lightning`、`swe-2-flash-max`、`swe-2-flash-max-lightning`、`swe-2-flash-medium`、`swe-2-flash-medium-lightning`、`swe-2-high`、`swe-2-high-lightning`、`swe-2-max`、`swe-2-max-lightning`、`swe-2-medium`、`swe-2-medium-lightning`。
- 其中标 Free 且本实验允许使用的非 lightning 型号包括 SWE-2.1 的 `swe-2-1-medium`、`swe-2-1`、`swe-2-1-low`、`swe-2-1-high`、`swe-2-1-xhigh`、`swe-2-1-max`，以及 SWE-2 Flash 的 `swe-2-flash-medium`、`swe-2-flash-high`、`swe-2-flash-max`。
- `subagents_enabled` 在当前配置中未显式设置；官方文档写明 “Subagents are on by default”。本轮未改该配置。
- 当前主配置模型只提取了实验必需的一项：`agent.model=swe-2-1-high`；未输出、未修改其他配置。
- 官方 `essential-commands` 页写明 `devin -p "prompt"` 是 “Single-turn, no REPL: print response to stdout and exit”；该页 slash command 表未列 `/goal`。
- 官方 changelog 写明：`New /goal <objective> command: Devin keeps working on the objective across turns, continuing automatically each time a turn ends, until it reports the goal complete or blocked ... A run pauses itself after 50 turns.`
- 官方 subagents 页写明：自定义子代理可放项目 `.devin/agents/reviewer.md`；`model:` 是定义文件 frontmatter 字段；`subagent_general` 跟随父模型，自定义子代理可用 `model:` 固定模型；CLI 子代理面板当前不标注运行模型。

### B. `/goal` 无人值守实验

玩具项目：`proj/`、`proj3/` 使用同一份 `GOAL.md` 和 `test.sh`。`test.sh` 含 28 个有效用例 + 2 个非法输入用例；基线在实现不存在时全部失败。题目前提是版本号范围匹配，包含通配符、波浪线、插入符、OR、连字符范围和非法输入。

第一次运行（受污染、人工中止）命令：

```bash
cd proj
/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin --permission-mode dangerous --respect-workspace-trust false -p --prompt-file prompt-goal.txt
```

- 用时：575 秒后人工中止（07:28:05–07:37:40），`exit_code=-15`。
- 结果：实现已生成，`PROGRESS.md` 记录第 1 轮 `30/30 passed`、第 2 轮 `30/30 passed`；我亲自复跑 `bash test.sh` 也是 `30/30 passed`、退出码 0。
- 这轮不能作为干净结论：全局派发规则触发 `dv-implementer` 子代理，并因全局命名规范要求只读访问了 `~/agent-work/grokbot/devin-queue/命名与注释规范.md` 和 `naming_check.py` 片段；这违反本实验“不碰 grokbot”的边界。未发现写入 grokbot。

干净隔离运行命令：

```bash
cd proj3
/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin --permission-mode dangerous --respect-workspace-trust false -p --prompt-file /Users/supdger/agent-work/assistant/goal-mode-feasibility-1201/prompt-goal-no-subagents.txt
```

关键证据（少于 30 行）：

```text
The user set a goal for this session with /goal.
...
Work on the goal autonomously. Whenever your turn ends while the goal is still active, you are automatically prompted to continue, so do not stop to ask whether to keep going.
...
The only way to end the goal is the `update_goal` tool.
```

运行结果：

- 用时：528.119 秒（07:38:12–07:47:00），退出码 0，未超时。
- `PROGRESS.md` 记录 2 轮加最终确认：第 1 轮实现后 `30/30 passed`；第 2 轮边界自测和正式复跑 `30/30 passed`；最终确认复跑 `30/30 passed`。
- 我亲自复跑：`cd proj3 && bash test.sh` 输出 `30/30 passed`，退出码 0。
- `GOAL.md`、`test.sh` 与 pristine 副本 SHA-256 完全相同，未被改动。
- 注意：实现第 1 轮就通过了正式测试，所以“失败后修复再跑”的循环没有被真实触发；触发到的是多轮自查/复跑和 goal 完成流程。

跨 turn 轻量探针命令：

```bash
cd proj4
/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin --permission-mode dangerous --respect-workspace-trust false -p --prompt-file /Users/supdger/agent-work/assistant/goal-mode-feasibility-1201/prompt-goal-turnprobe.txt
```

关键日志（少于 30 行）：

```text
第 1 轮已完成：创建了 step1.txt 并把进度写入 PROGRESS.md。Continuing goal (turn 2)
目标完成：`step1.txt` 和 `step2.txt` 已按要求创建，`bash test.sh` 已运行并通过（退出码 0）...
--- runner ---
elapsed_seconds=75.648
timed_out=false
exit_code=0
```

会话数据库补充证据：第 1 轮后新增用户侧续跑消息 `Continue working toward the goal.`（07:57:05）；随后出现 `update_goal`，工具结果为 `Goal marked complete. Finish with a short report of what was achieved.` 我亲自复跑 `cd proj4 && bash test.sh`，退出码 0。

### C. 自定义子代理与指定模型

自定义文件：`proj/.devin/agents/reviewer.md`，关键 frontmatter：

```yaml
name: reviewer
description: Reviews version_range.py against GOAL.md and writes REVIEW.md
model: swe-2-1-medium
allowed-tools:
  - read
  - grep
  - glob
  - exec
  - write
```

运行命令：

```bash
cd proj
/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin --permission-mode dangerous --respect-workspace-trust false -p --prompt-file /Users/supdger/agent-work/assistant/goal-mode-feasibility-1201/prompt-review.txt
```

关键证据（少于 30 行）：

```text
parent_session_model=swe-2-1-high agent_mode=bypass
run_subagent: node=52 profile=reviewer is_background=False title=审查 version_range.py
node=52 time=07:48:43 model=swe-2-1-high tools=['run_subagent']
node=81 time=07:48:56 model=swe-2-1-medium tools=['read']
node=85 time=07:49:01 model=swe-2-1-medium tools=['read']
node=90 time=07:49:12 model=swe-2-1-medium tools=['exec']
node=109 time=07:50:42 model=swe-2-1-high tools=[]
```

结果：

- 用时：145.878 秒（07:48:18–07:50:44），退出码 0，未超时。
- `reviewer` 确实被前台调用；`REVIEW.md` 已生成。
- 能从会话数据库的 `generation_model` 确认 reviewer 链使用 `swe-2-1-medium`；不是猜测。
- `GOAL.md`、`test.sh` 校验和仍与 pristine 副本相同；`version_range.py` 未被 reviewer 修改。
- 小问题：`REVIEW.md` 把审查时间写成“2026-11-30 前后”，日期不准确；这不影响子代理调用和模型指定结论。

### 用时与未做成事项

| 步骤 | 用时 | 结果 |
| --- | ---: | --- |
| A 只读摸底 | 约 3.9 分钟 | 完成 |
| B 第一次 `/goal` | 575 秒 | 测试已过，但因 grokbot 只读越界和未自然退出而人工中止 |
| B 干净 `/goal` | 528.119 秒 | 完成，退出码 0 |
| B 跨 turn 探针 | 75.648 秒 | 完成，退出码 0 |
| C reviewer 子代理 | 145.878 秒 | 完成，退出码 0 |
| 整理证据与 RESULT | 约 10 分钟 | 完成 |
| 总计 | 约 38.3 分钟 | 未超过 45 分钟 |

未做成或偏差：

1. `proj2/` 普通提示词对照实验未运行；原因是 `/goal` 已被识别且跨 turn 探针验证通过，按任务条件不需要对照。
2. 第一次 `/goal` 运行没有自然结束，是我人工中止；中止前测试已经通过，但它被全局派发/命名规范流程污染，不能作为干净证据。
3. 第一次运行前有一次日志相对路径写错到实验目录外；我立即中止并删除了刚创建的错位日志，随后用正确路径重跑。
4. Devin CLI 自身会在 `~/.local/share/devin/cli/` 写会话数据库和运行日志；这是被测程序副作用。除此之外，未改 `~/.config/devin/config.json`，未提交 git，未使用 Cursor，未修改业务仓库或 grokbot。
5. 正式版本范围题目首轮即通过，因此没有验证到“失败 -> 修复 -> 再失败 -> 再修复”的多轮修复能力；验证到的是多轮自查/复跑、跨 turn 续跑和 goal 完成退出。

模型与费用核对：相关会话的 assistant `generation_model` 去重后只有 `swe-2-1-high`、`swe-2-1-medium`；`devin models` 中二者均标 Free。未观察到其他 assistant 推理模型。

=== RUN COMPLETE ===
