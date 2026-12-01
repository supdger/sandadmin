不能：各工具现在没有都链接到同一份通用规则——Devin 入口引用 Claude 规则，Codex/Claude 是语义相近但独立的实体文件，Cursor 和 Antigravity 也是各自独立的规则文件。
能：薄入口规则能让 Devin 不点名就按任务类型选对子代理，3 次里 profile 选对 3 次；但子代理实际推理模型完全符合 `model:` 只有 2 次，`coder` 配置 `swe-2-1` 实际落成 `swe-2-1-medium`。
能：Fable 5.2 Medium 和 Opus 5.5 Medium 都能作为自定义子代理切过去，主会话仍都是免费的 `swe-2-1-high`；收费测试任务各跑 1 次，但 Fable 任务内部出现 2 次 `run_subagent` 调用，Opus 任务内部为 1 次。
不能：Devin 子进程能调起 Antigravity 的 `agy` CLI，但不能完成 Neon 检查；API 返回 `FAILED_PRECONDITION (code 400): User location is not supported for the API use.`，未发生可验证的 Neon 生成。

## 证据

### A. 只读查现状

#### A.1 Codex 入口与“按任务判断切换模型”的要点

`/Users/supdger/.codex/AGENTS.md` 是薄入口：开头只负责授权和入口，把交付质量链接到 `policies/flow-delivery.md`，把派发、模型和独立验收链接到 `policies/orchestration.md`。

`policies/orchestration.md` 的模型职责要点：

| 模型/档位 | 规则中的职责 |
| --- | --- |
| `gpt-6.1-sol / medium` | 默认主控及常规执行；主控与执行职责仍分开 |
| `gpt-6.1-sol / high` | 复杂依赖、跨模块契约、困难实现及常规独立审查 |
| `gpt-6-astra / medium` | Sol 失败、竞争解释或证据冲突未收敛、重大安全/权限/资金/数据风险时的升级判断与关键审查 |
| `gpt-6-luna / high` | 明确、可重复、高吞吐检索/扫描/提取/转换及范围固定的小型编码 |

其他要点：默认派给有界子 Agent；前端默认 Sol/medium 设计、Sol/medium 执行、不同上下文 Sol/high 验收；独立验收者必须未参与实现。`AGENTS.md`、`policies/orchestration.md`、`policies/flow-delivery.md` 中未检出 `antigravity`、`fable`、`opus`、`neon`、`carbon`、`互审`，所以 Codex 这套入口本身没有写“Fable/Antigravity 互审、Opus 写完用 Neon 检查”的跨工具规则。

#### A.2 各工具全局规则入口现状

| 工具 | 入口路径/候选 | 是否存在与类型 | 指向哪里 | 与同一份通用规则是否一致 |
| --- | --- | --- | --- | --- |
| Codex | `~/.codex/AGENTS.md` | 存在，Regular File | 自身链接到 `~/.codex/policies/*.md` | 不是通用文件软链接；是独立实体文件 |
| Claude Code | `~/.claude/CLAUDE.md` | 存在，Regular File | 自身链接到 `~/.claude/rules/*.md`；文件写明“从 Codex `~/.codex/AGENTS.md` + `policies/` 移植，机制改为 Claude Code” | 不是同一文件；是语义相近的移植副本 |
| Devin | `~/.config/devin/AGENTS.md` | 存在，Regular File | 明确写“全局规则正文与 Claude 共用：`~/.claude/CLAUDE.md`”，另有 Devin 专用模型路由 | 不是同一文件；但入口显式引用 Claude 规则，属于部分共用 |
| Cursor | `~/.cursor/rules/agent-collaboration.mdc`（以及同目录其他 `.mdc`） | 存在，Regular File | 自身是 Cursor 协作/授权/FLOW 规则；要求进仓先读项目 `AGENTS.md` | 不是同一通用规则文件 |
| Antigravity | `~/.gemini/GEMINI.md` | 存在，Regular File | 只有 8 行中文语言与自动执行准则 | 不是同一通用规则文件 |
| Antigravity | `~/.antigravity/AGENTS.md`、`~/.config/antigravity/AGENTS.md` | 不存在 | 无 | 查不到 |

四份可直接比较的入口 SHA-256 均不同：Codex `aa368cde…`，Claude `5d504b2a…`，Devin `89709a4d…`，Cursor `7b4440a4…`。共同点是部分文件都引用少量共享约束（如 `~/agent-rules/repo-content-hygiene.md`），但不是“所有工具入口都链接到同一份通用 AGENTS”。

#### A.3 Devin models 中 Fable/Opus 型号与 Free 标记

`devin models` 里未见任何 Claude Fable/Opus 行标 `Free`；相关行都标了输入/输出价格。与本实验直接相关的型号：

| 型号 | 列表显示 | 是否 Free |
| --- | --- | --- |
| `claude-fable-5-2-medium` | Claude Fable 5.2 Medium，`$8 / 1M Input · $40 / 1M Output` | 否 |
| `claude-fable-5-2-low/high/xhigh/max` 及 `*-fast` | 同族其他档位 | 否 |
| `claude-opus-5-5-medium` | Claude Opus 5.5 Medium，`$4 / 1M Input · $20 / 1M Output` | 否 |
| `claude-opus-5-5-low/high/xhigh/max` 及 `*-fast` | 同族其他档位 | 否 |

同次输出还列有 Claude Fable 5/5.1、Claude Opus 5/4.7/4.8 等多档型号；观察到的这些 Claude 行也都未标 Free。B 段用到的 `swe-2-1-low`、`swe-2-1`、`swe-2-1-medium`、`swe-2-1-high` 均显示 `[262K context, Free]`。

#### A.4 Antigravity CLI

- 可执行文件：`~/.local/bin/agy`，`agy --version` 输出 `1.5.20`。
- `agy --help` 显示有 `-p/--print/--prompt`、`--model`、`--output-format`、`--print-timeout`、`--dangerously-skip-permissions`。
- `agy models` 能无人值守列出：`gemini-4-neon-low/medium/high/xhigh`、`gemini-4-carbon-low/medium/high` 等。
- 官方 headless 文档写明 `agy -p "prompt"` 单次运行并退出；使用缓存凭据，未认证时会报 authentication required。本机没有卡在登录或点击，但实际生成被 location 拒绝，见 D 段。

### B. 薄入口加按任务选模型

项目文件：`proj/AGENTS.md`；子代理：`proj/.devin/agents/planner.md`、`coder.md`、`reviewer.md`。`devin doctor` 结果：`10 profile(s) loaded: coder, dv-escalation, dv-executor, dv-implementer, dv-implementer-sonnet, dv-scout, dv-verifier, dv-verifier-swe, planner, reviewer`。

薄入口内容只有路由规则：方案→`planner`，写代码→`coder`，审查→`reviewer`，主会话不亲自做。B 段初始配置：`planner=swe-2-1-low`、`coder=swe-2-1`、`reviewer=swe-2-1-medium`，三者互不相同且都标 Free。

#### B.3 会话数据库核对表

| 次数 | 任务提示类型 | 期望 profile | 实际调用 profile | 配置模型 | 子代理实际 generation_model | 主会话 generation_model | 用时 | 判定 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| B1 | 出小方案 | `planner` | `planner`，1 次 | `swe-2-1-low` | `swe-2-1-low` | `swe-2-1-high` | 57s | profile 对，模型对 |
| B2 | 写一小段代码 | `coder` | `coder`，1 次 | `swe-2-1` | `swe-2-1-medium` | `swe-2-1-high` | 180s | profile 对，模型未按字面对上 |
| B3 | 审查那段代码 | `reviewer` | `reviewer`，1 次 | `swe-2-1-medium` | `swe-2-1-medium` | `swe-2-1-high` | 63s | profile 对，模型对 |

关键数据库摘录（每次少于 30 行；完整摘录在 `logs/final-session-analysis.txt`）：

```text
SESSION nickel-cemetery model swe-2-1-high mode bypass
run_subagent_calls 1
call node=52 profile=planner subagent_models=swe-2-1-low subagent_turns=2
main_models swe-2-1-high
all_generation_models swe-2-1-high,swe-2-1-low

SESSION succinct-guilty model swe-2-1-high mode bypass
run_subagent_calls 1
call node=52 profile=coder subagent_models=swe-2-1-medium subagent_turns=4
main_models swe-2-1-high
all_generation_models swe-2-1-high,swe-2-1-medium

SESSION tangy-tang model swe-2-1-high mode bypass
run_subagent_calls 1
call node=52 profile=reviewer subagent_models=swe-2-1-medium subagent_turns=5
main_models swe-2-1-high
all_generation_models swe-2-1-high,swe-2-1-medium
```

全局规则干扰/污染情况：没有多派其他子代理，3 次都只调用了目标 profile；但 B2 主会话在子代理完成后按全局“最终模型记录”规则多次查询 `~/.local/share/devin/cli/sessions.db`，使主会话 assistant 唯一消息数升到 11、用时升到 180 秒。D 段也没有按项目规则派 `reviewer`，而是主会话自己做了 CLI 排障，见 D。

### C. 收费模型作为子代理切换

C 段先把 `planner` 改成 `claude-fable-5-2-medium`，把 `coder` 改成 `claude-opus-5-5-medium`。注意：我第一次改配置时把含原 `model:` 的备份文件误放在 `.devin/agents/` 内，导致 08:52 的预跑仍用 `swe-2-1-low`；该次没有发生 Fable 推理，不计入收费调用。备份移出后重新跑，才得到下面的有效证据。

| 项目 | 测试任务次数 | `run_subagent` 次数 | profile | 配置模型 | 子代理实际 generation_model | 主会话模型 | 子代理轮数/用量 | 用时 |
| --- | ---: | ---: | --- | --- | --- | --- | --- | --- |
| Fable | 1 | 2（同一 `agent_id=fc5c3ff5`，第二次是压缩到 3 行内） | `planner` | `claude-fable-5-2-medium` | `claude-fable-5-2-medium` | `swe-2-1-high` | 6 个唯一 Fable assistant message；token 查不到 | 74s |
| Opus | 1 | 1 | `coder` | `claude-opus-5-5-medium` | `claude-opus-5-5-medium` | `swe-2-1-high` | 4 个唯一 Opus assistant message；token 查不到 | 73s |

关键数据库摘录：

```text
SESSION courageous-tarp model swe-2-1-high mode bypass
run_subagent_calls 2
call node=52 profile=planner title=制定 square 极简方案
call node=100 profile=planner title=压缩方案至三行内
all_generation_models claude-fable-5-2-medium,swe-2-1-high

Fable unique assistant message_id:
6f31ee3c exec, cb660664 exec, 0a078fda exec, 1eea67c1 final,
190ed789 exec, 681e21a4 final

SESSION hickory-clock model swe-2-1-high mode bypass
run_subagent_calls 1
call node=52 profile=coder title=实现 square 函数
all_generation_models claude-opus-5-5-medium,swe-2-1-high

Opus unique assistant message_id:
63fdc704 exec, 23117344 exec, 1ea54671 exec, 54b183c6 final
```

会话表 `metadata.total_acu_cost` 和 `total_credit_cost` 对这些会话均显示 `0`；这不能当作“未收费”的证据，因为 `devin models` 对两个 Claude 型号明确列了价格。token 用量在会话数据库中未找到可靠字段，按要求记为查不到。

### D. 调 Antigravity/Neon 检查

Devin 子进程内实际执行的命令形态（来自 `proj/NEON_CHECK.md`）：

```bash
/Users/supdger/.local/bin/agy \
  --add-dir /Users/supdger/agent-work/assistant/model-routing-test-1201/proj \
  --model gemini-4-neon-low \
  --output-format json \
  --print-timeout 90s \
  --disable-slash-commands \
  -p '<只读检查 paid_math.py 的中文提示词>'
```

`NEON_RAW.json` 原文：

```json
{"conversation_id":"db8bfedb-c3b1-4e7b-a8bb-5eb0d96bf853","status":"ERROR","response":"","error":"FAILED_PRECONDITION (code 400): User location is not supported for the API use.","duration_seconds":0,"num_turns":1,"usage":{"input_tokens":0,"output_tokens":0,"thinking_tokens":0,"cache_read_tokens":0,"total_tokens":0},"finished_reason":"error"}
```

结论：`agy` 进程已调起，退出码 3；请求没有进入有效生成，`response` 为空、token 全 0，不能确认实际模型。没有登录、密码、sudo、钥匙串或人工点击卡点；卡点是 API 用户位置不支持。`paid_math.py` 未被修改。

Devin 侧数据库证据：`olive-flag` 会话主模型 `swe-2-1-high`，`run_subagent_calls 0`，`all_generation_models swe-2-1-high`。也就是说 D 段没有按项目薄入口派 `reviewer`，主会话自己完成了 CLI 调用和记录；这与 B 段“纯审查任务会派 reviewer”不同，照实记录。

### 完整命令

A 段只读命令主要为：

```bash
ls -la ~/.codex/AGENTS.md ~/.claude/CLAUDE.md ~/.config/devin/AGENTS.md \
  ~/.cursor/rules/agent-collaboration.mdc ~/.antigravity/AGENTS.md ~/.config/antigravity/AGENTS.md
shasum -a 256 ~/.codex/AGENTS.md ~/.claude/CLAUDE.md ~/.config/devin/AGENTS.md ~/.cursor/rules/agent-collaboration.mdc
/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin models
/Users/supdger/.local/bin/agy --version
/Users/supdger/.local/bin/agy --help
/Users/supdger/.local/bin/agy models
```

每次 Devin 子进程的实际命令均为同一形态，仅 prompt 文件不同：

```bash
cd /Users/supdger/agent-work/assistant/model-routing-test-1201/proj
/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin \
  --permission-mode dangerous --respect-workspace-trust false \
  -p --prompt-file /Users/supdger/agent-work/assistant/model-routing-test-1201/prompt-plan.txt
```

替换的 prompt 文件依次为：`prompt-plan.txt`、`prompt-code.txt`、`prompt-review.txt`、`prompt-c1-plan.txt`、`prompt-c2-code.txt`、`prompt-d-neon.txt`。日志在 `logs/b1-plan.log`、`logs/b2-code.log`、`logs/b3-review.log`、`logs/c1-fable-plan.log`、`logs/c1-fable-plan2.log`、`logs/c2-opus-code.log`、`logs/d-neon.log`。

### 各步用时

| 步骤 | 用时 | 结果 |
| --- | ---: | --- |
| A 只读摸底 | 约 10 分钟 | 完成 |
| B 项目与 profile 搭建 | 约 1 分钟 | 完成 |
| B1 免费 planner | 57 秒 | 完成 |
| B2 免费 coder | 180 秒 | 完成；受全局模型记录规则影响变慢 |
| B3 免费 reviewer | 63 秒 | 完成 |
| C1 配置备份污染的预跑 | 46 秒 | 未用 Fable，不作为收费证据 |
| C1 修正后的 Fable planner | 74 秒 | 完成 |
| C2 Opus coder | 73 秒 | 完成 |
| D Antigravity/Neon | 431 秒 | CLI 调起，API 因位置不支持失败 |
| 汇总写 RESULT | 约 5 分钟 | 完成 |
| 总计 | 约 44 分钟（08:20–09:04 PST） | 未超过 50 分钟 |

### 实际用到的模型与是否 Free

| 模型 | 用途 | 是否 Free/费用证据 |
| --- | --- | --- |
| `swe-2-1-high` | 所有 Devin 子进程主会话；本执行会话也使用 SWE-2.1 High | `devin models` 标 Free |
| `swe-2-1-low` | B1 `planner` 实际模型；08:52 配置污染预跑也用它 | 标 Free |
| `swe-2-1-medium` | B3 `reviewer` 实际模型；B2 `coder` 实际落成此模型 | 标 Free |
| `swe-2-1` | 仅作为 B2 `coder` 的配置值出现，未在 generation_model 中观察到 | 标 Free；但实际解析为 `swe-2-1-medium` |
| `claude-fable-5-2-medium` | C1 `planner` 实际模型 | 不 Free；列表价 `$8 / 1M Input · $40 / 1M Output` |
| `claude-opus-5-5-medium` | C2 `coder` 实际模型 | 不 Free；列表价 `$4 / 1M Input · $20 / 1M Output` |
| `gemini-4-neon-low` | D 段请求值；未发生可验证生成 | `agy models` 只列名称，未列 Free/价格；本次 token 全 0 |

### 没做成或偏差

1. 各工具没有统一链接到同一份通用规则；只能确认 Devin 入口引用 Claude 规则，其他多为独立副本或独立规则。
2. B2 的 `coder` 配置了 `swe-2-1`，实际 generation_model 是 `swe-2-1-medium`；因此 B 段模型完全吻合是 2/3，不是 3/3。
3. 我第一次放置 C 段备份文件的位置错误，导致 08:52 预跑仍用免费低配模型；已把备份移出 `.devin/agents/` 后重跑。该预跑没有使用 Fable。
4. Fable 测试任务内部发生了 2 次 `run_subagent`（同一 agent，第二次为压缩方案），不是理想的一次子代理调用；没有再做第三次。
5. D 段 `agy` 可执行并列出 Neon，但生成请求被 `User location is not supported` 拒绝；不能确认 Neon 实际模型，也没有得到代码审查结论。
6. D 段 Devin 主会话没有派 `reviewer`，而是自己做 CLI 排障；这说明薄入口对“工具调用型检查任务”的分类不如 B 段纯审查任务稳定。
7. 除被测程序自身运行状态（Devin 会话数据库/日志、Antigravity CLI 运行状态）外，未修改 `~/.codex/`、`~/.claude/`、`~/.config/devin/`、Cursor/Antigravity 配置、业务仓库或 grokbot；未提交 git。

=== RUN COMPLETE ===
