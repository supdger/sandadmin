找到 2 份当时实际收到的提示词：Fable 1 份、Carbon 1 份。两份完整包装不是逐字相同；但中间那段“我要从零开发一套后台管理系统框架……”的老板需求原文，两边逐字相同。

## 1. 核对口径

- “发给 Fable 的提示词”按 `/Users/supdger/agent-work/grokbot/fable-from-scratch-1127/prompt-wrapped.md` 计。Devin `sessions.db` 里该会话的首条用户消息与这个文件内容相同，唯一差别是数据库里的消息少了文件最后一个换行符。
- “发给 Carbon 的提示词”按 `/Users/supdger/agent-work/grokbot/fable-carbon-1127/提示词-原始包装.txt` 计。该文件与 Antigravity 原始会话 `2885b8f0-3d1c-40e9-9bd0-99c9d51d7abf` 的首条 `USER_INPUT` 逐字节相同。
- `/Users/supdger/agent-work/grokbot/fable-carbon-1127/提示词.md` 只是外包装里的老板需求原文，不是 Carbon 实际收到的完整包装；它同时逐字嵌在 Fable 包装和 Carbon 包装里。
- 下面围栏内逐字粘贴提示词文本。因为 Markdown 关闭围栏必须单独成行，围栏结束前那一行换行是排版所需；原文件最后一个字符是不是换行，已在元数据里单独写明。

## 2. 文件、模型与启动证据

### 2.1 Fable（Devin 侧）

| 项 | 结果 |
| --- | --- |
| 完整路径 | `/Users/supdger/agent-work/grokbot/fable-from-scratch-1127/prompt-wrapped.md` |
| 字节数 | 3932 |
| 修改时间 | 2026-11-27 12:22:23 -0800 |
| `shasum -a 256` | `b93c2121dfefbaceaf155f6b6cf25242d3d296a8fa57f7326c932163ff136ae1` |
| 文件末尾 | 以 LF 换行结束 |
| 发给哪边 | Devin 会话 `goldenrod-speaker`，工作目录 `/Users/supdger/agent-work/grokbot/fable-from-scratch-1127` |
| 模型全名 | Claude Fable 5.2 High（精确 ID `claude-fable-5-2-high`） |
| run.sh 原文 | 未找到；该目录没有 `run.sh` |
| 启动命令 | 未找到可逐字还原的原始启动命令；不编造。已确认的证据见下 |

可确认的 Fable 启动证据：

- 进程 PID：`28237`（`run.pid`）；Devin 日志文件 `/Users/supdger/.local/share/devin/cli/logs/devin_20261127-122223_28237.log.gz`。
- 日志模型行：`2026-11-27T20:22:23.699395Z  INFO run_repl_mode: chisel::repl_mode: model_input=claude-fable-5-2-high resolved_model=Claude Fable 5.2 resolved_model_uid=claude-fable-5-2-high Model resolution complete`
- `run.log` 第一行：`Warning: --sandbox always uses the autonomous permission mode; ignoring --permission-mode accept-edits.` 这只能证明命令里出现过这两个旗标，不能还原完整命令。
- Devin `prompt_history` 中首条用户消息字节数 3931、sha256 `302ea4141fc8d1092bd2cbf650880cffdaa2f526504d1a7e70404c2808b842a2`；它等于 `prompt-wrapped.md` 去掉最后一个 LF 后的内容。

### 2.2 Carbon（Antigravity 侧）

| 项 | 结果 |
| --- | --- |
| 完整路径 | `/Users/supdger/agent-work/grokbot/fable-carbon-1127/提示词-原始包装.txt` |
| 字节数 | 3469 |
| 修改时间 | 2026-11-27 12:18:48 -0800 |
| `shasum -a 256` | `498a11e1a6495cfe0f3faa264779960307db6ccdcce33e9a0f32599faca7e54b` |
| 文件末尾 | 不以换行结束 |
| 发给哪边 | Antigravity 会话 `2885b8f0-3d1c-40e9-9bd0-99c9d51d7abf`；摘要库记录 `project_id=outside-of-project`、`app_data_dir=antigravity`、工作区 URI 为空 |
| 模型全名 | Gemini 4 Carbon (High)（精确 ID `gemini-4-carbon-high`） |
| run.sh 原文 | 未找到；相关目录没有 `run.sh` |
| 启动命令 | 未找到 CLI/agy 启动命令；原始记录位于 `~/.gemini/antigravity`，不是 `~/.gemini/antigravity-cli` 的 print-mode 记录，因此没有可逐字还原的命令行 |

可确认的 Carbon 证据：

- 原始 transcript：`/Users/supdger/.gemini/antigravity/brain/2885b8f0-3d1c-40e9-9bd0-99c9d51d7abf/.system_generated/logs/transcript_full.jsonl`。
- 首条用户输入时间：`2026-11-27T17:08:52Z`（即包装里的本地时间 `2026-11-27T09:08:52-08:00`）。
- transcript 第 1、4、6 步的模型字段均为 `gemini-4-carbon-high`。
- `提示词-原始包装.txt` 与 transcript 首条 `USER_INPUT` 完全相等，sha256 同为 `498a11e1a6495cfe0f3faa264779960307db6ccdcce33e9a0f32599faca7e54b`。
- `carbon方案.md` 与 transcript 第 6 步正文完全相等，sha256 同为 `50df4897b2b6f01b39b0a8eadf7a6073c5346c52e2efdf9c3f5a5ad2753a0977`。
- `~/.gemini/antigravity-cli/log/` 中 2026-11-27 的 CLI 日志没有找到这次原始 Carbon 出稿的 print-mode 调用；`cli-20261127_101906.log` / `101910.log` 工作区是 `/Users/supdger` 且未显示 Carbon 出稿，`155755` / `155800` 是晚些时候围绕评审目录的启动记录。

### 2.3 两边共用的老板需求原文

| 项 | 结果 |
| --- | --- |
| 路径 | `/Users/supdger/agent-work/grokbot/fable-carbon-1127/提示词.md` |
| 字节数 | 3049 |
| 修改时间 | 2026-11-27 12:18:48 -0800 |
| `shasum -a 256` | `e73348716def4d1972e8a9d5cc065619392f6a6418b7b9b4f29c86d41ffd5e6f` |
| 核对结果 | 该原文逐字嵌入两份完整提示词；两边这部分相同 |

## 3. 提示词要求读取的输入材料

两份提示词本身都没有要求模型读取任何外部输入材料；要列的材料数量是 0。

| 提示词 | 提示词里点名要求读取的材料 | 数量 |
| --- | --- | --- |
| Fable 完整包装 | 无；反而要求禁止读取当前工作目录以外材料 | 0 |
| Carbon 完整包装 | 无 | 0 |

补充事实（不是“提示词要求读取的材料”）：Carbon 原始 transcript 显示它实际自行读取过 3 个本机 skill 文件；Fable 包装则明确禁止读取目录外材料。这属于实际上下文差异，不改变上面的 0 个结论。

| 实际被 Carbon 读取的路径 | 是否存在 | 字节数 | 修改时间 |
| --- | --- | ---: | --- |
| `/Users/supdger/.cursor/skills/php-webman/SKILL.md` | 存在 | 1930 | 2026-10-30 01:59:59 -0700 |
| `/Users/supdger/.cursor/skills/webman-production-baseline/SKILL.md` | 存在 | 1342 | 2026-10-25 21:25:19 -0700 |
| `/Users/supdger/.cursor/skills/webman-production-baseline/references/production-rules-v1.md` | 存在 | 7873 | 2026-10-25 21:25:19 -0700 |

## 4. 发给 Fable 的提示词全文

````text
【本次任务附加约束，优先执行】
1. 这是从零设计技术方案，只根据下面「用户原提示词」作答。
2. 禁止搜索、打开或引用当前工作目录以外的任何项目代码、文档或已有方案。
3. 本机全局规则里可能有与本任务无关的其他业务系统约定，一律忽略，只根据用户原提示词设计。
4. 由你本人直接写完整方案，不要把任务转交给其他子代理。若全局规则要求主代理只能协调、或禁止使用当前模型，以本次用户要求为准：本轮必须使用 Fable 5.2 高档，并由你本人完成方案。
5. 只把完整方案写入当前工作目录的「技术方案.md」。不要初始化 git 仓库，不要生成项目脚手架，不要修改当前目录以外的任何文件。写完方案后结束，不要继续实现。

以下是用户原提示词：

我要从零开发一套后台管理系统框架，核心技术栈指定为 **Webman（后端） + Semi UI（前端）**。

请先严格遵守以下沟通前提：
- 我不是专业架构师，如果我的表述存在技术歧义、逻辑矛盾或工程隐患，**严禁客套顺从或顺着词瞎接**，必须先用大白话纠正我的用词并直接指出风险。
- 方案要精炼、硬核、可落地，拒绝空洞概念和过度设计，控制篇幅与上下文复杂度以节省后续 AI 开发的 Token 消耗。

### 一、 核心定位与约束条件
1. **质量基调**：安全、稳定、高效，达到世界顶流工程水准。
2. **AI 原生开发与运维导向**：彻底抛弃“只方便人类手写”的传统设计，目录结构、模块隔离、元数据定义必须极致适配 AI 代理（如 Claude Code / Devin）进行低 Token、零歧义开发与自动化验收，防止 AI 改乱代码。
3. **业务形态（前单后多）**：前期按**单租户**交付（界面、菜单与流程保持单租户极简体验，不做租户入驻与计费系统），但底层数据表、全局查询作用域、缓存 Key 前缀与文件存储路径必须预留 `tenant_id` 平滑演进能力，确保远期向 SaaS 多租户扩展时无需重构核心代码。
4. **双向 MCP 能力**：
   - **开发期 MCP**：框架自带供编程 AI 调用的 MCP 工具，用于读取模块结构、生成标准骨架与执行自检，减少盲目读文件带来的 Token 浪费。
   - **运行期 MCP**：做出来的后台本身也是一个标准、安全可控的 MCP Server，可将业务能力安全暴露给外部 AI 代理调用。

### 二、 交付要求
请你以世界顶级系统架构师的身份，独立输出一份可直接指导 AI 施工的**《技术方案》**，必须包含以下 6 个具体部分：
1. **总体架构与物理隔离规范**：目录结构怎么设计，如何用硬规则防止 AI 开发新模块时改坏旧模块。
2. **单一事实来源（领域契约 Schema）设计**：给出一份精简的真实实体契约样例，说明如何用一份定义同时驱动 Webman 参数校验、Semi UI 表格/表单渲染以及运行期 MCP Tool 注册（从而省去重复手写代码）。
3. **Webman 常驻内存底座与数据安全设计**：请求上下文隔离与内存防泄漏机制、数据库连接池保活、预留 `tenant_id` 的行级数据权限自动过滤、不可篡改审计日志。
4. **Semi UI 高约束前端工程规范**：如何封装高复用业务原语组件，限制 AI 自由拼凑底层组件导致的界面杂乱与重复代码。
5. **双 MCP 协议与安全审批闭环**：开发期 MCP 与运行期 MCP 的核心 Tool 清单、身份与权限继承机制，以及 AI 调用高危操作（如删除、改权限）时“自动挂起—推给后台人工审批—通过后执行”的状态流转设计。
6. **最小闭环（MVP）分步落地清单**：第一阶段先建哪几个核心文件、跑通哪条最小链路，确保低 Token 快速验证跑通。
````

## 5. 发给 Carbon 的提示词全文

````text
<USER_REQUEST>
我要从零开发一套后台管理系统框架，核心技术栈指定为 **Webman（后端） + Semi UI（前端）**。

请先严格遵守以下沟通前提：
- 我不是专业架构师，如果我的表述存在技术歧义、逻辑矛盾或工程隐患，**严禁客套顺从或顺着词瞎接**，必须先用大白话纠正我的用词并直接指出风险。
- 方案要精炼、硬核、可落地，拒绝空洞概念和过度设计，控制篇幅与上下文复杂度以节省后续 AI 开发的 Token 消耗。

### 一、 核心定位与约束条件
1. **质量基调**：安全、稳定、高效，达到世界顶流工程水准。
2. **AI 原生开发与运维导向**：彻底抛弃“只方便人类手写”的传统设计，目录结构、模块隔离、元数据定义必须极致适配 AI 代理（如 Claude Code / Devin）进行低 Token、零歧义开发与自动化验收，防止 AI 改乱代码。
3. **业务形态（前单后多）**：前期按**单租户**交付（界面、菜单与流程保持单租户极简体验，不做租户入驻与计费系统），但底层数据表、全局查询作用域、缓存 Key 前缀与文件存储路径必须预留 `tenant_id` 平滑演进能力，确保远期向 SaaS 多租户扩展时无需重构核心代码。
4. **双向 MCP 能力**：
   - **开发期 MCP**：框架自带供编程 AI 调用的 MCP 工具，用于读取模块结构、生成标准骨架与执行自检，减少盲目读文件带来的 Token 浪费。
   - **运行期 MCP**：做出来的后台本身也是一个标准、安全可控的 MCP Server，可将业务能力安全暴露给外部 AI 代理调用。

### 二、 交付要求
请你以世界顶级系统架构师的身份，独立输出一份可直接指导 AI 施工的**《技术方案》**，必须包含以下 6 个具体部分：
1. **总体架构与物理隔离规范**：目录结构怎么设计，如何用硬规则防止 AI 开发新模块时改坏旧模块。
2. **单一事实来源（领域契约 Schema）设计**：给出一份精简的真实实体契约样例，说明如何用一份定义同时驱动 Webman 参数校验、Semi UI 表格/表单渲染以及运行期 MCP Tool 注册（从而省去重复手写代码）。
3. **Webman 常驻内存底座与数据安全设计**：请求上下文隔离与内存防泄漏机制、数据库连接池保活、预留 `tenant_id` 的行级数据权限自动过滤、不可篡改审计日志。
4. **Semi UI 高约束前端工程规范**：如何封装高复用业务原语组件，限制 AI 自由拼凑底层组件导致的界面杂乱与重复代码。
5. **双 MCP 协议与安全审批闭环**：开发期 MCP 与运行期 MCP 的核心 Tool 清单、身份与权限继承机制，以及 AI 调用高危操作（如删除、改权限）时“自动挂起—推给后台人工审批—通过后执行”的状态流转设计。
6. **最小闭环（MVP）分步落地清单**：第一阶段先建哪几个核心文件、跑通哪条最小链路，确保低 Token 快速验证跑通。

</USER_REQUEST>
<ADDITIONAL_METADATA>
The current local time is: 2026-11-27T09:08:52-08:00.
</ADDITIONAL_METADATA>
<USER_SETTINGS_CHANGE>
The user changed setting `Model Selection` from None to Gemini 4 Carbon (High). No need to comment on this change if the user doesn't ask about it. If reporting what model you are, please use a human readable name instead of the exact string.
</USER_SETTINGS_CHANGE>
````

## 6. 两份完整提示词的 diff

命令：`diff -u /Users/supdger/agent-work/grokbot/fable-from-scratch-1127/prompt-wrapped.md /Users/supdger/agent-work/grokbot/fable-carbon-1127/提示词-原始包装.txt`

````diff
--- /Users/supdger/agent-work/grokbot/fable-from-scratch-1127/prompt-wrapped.md	2026-11-27 12:22:23
+++ /Users/supdger/agent-work/grokbot/fable-carbon-1127/提示词-原始包装.txt	2026-11-27 12:18:48
@@ -1,12 +1,4 @@
-【本次任务附加约束，优先执行】
-1. 这是从零设计技术方案，只根据下面「用户原提示词」作答。
-2. 禁止搜索、打开或引用当前工作目录以外的任何项目代码、文档或已有方案。
-3. 本机全局规则里可能有与本任务无关的其他业务系统约定，一律忽略，只根据用户原提示词设计。
-4. 由你本人直接写完整方案，不要把任务转交给其他子代理。若全局规则要求主代理只能协调、或禁止使用当前模型，以本次用户要求为准：本轮必须使用 Fable 5.2 高档，并由你本人完成方案。
-5. 只把完整方案写入当前工作目录的「技术方案.md」。不要初始化 git 仓库，不要生成项目脚手架，不要修改当前目录以外的任何文件。写完方案后结束，不要继续实现。
-
-以下是用户原提示词：
-
+<USER_REQUEST>
 我要从零开发一套后台管理系统框架，核心技术栈指定为 **Webman（后端） + Semi UI（前端）**。
 
 请先严格遵守以下沟通前提：
@@ -29,3 +21,11 @@
 4. **Semi UI 高约束前端工程规范**：如何封装高复用业务原语组件，限制 AI 自由拼凑底层组件导致的界面杂乱与重复代码。
 5. **双 MCP 协议与安全审批闭环**：开发期 MCP 与运行期 MCP 的核心 Tool 清单、身份与权限继承机制，以及 AI 调用高危操作（如删除、改权限）时“自动挂起—推给后台人工审批—通过后执行”的状态流转设计。
 6. **最小闭环（MVP）分步落地清单**：第一阶段先建哪几个核心文件、跑通哪条最小链路，确保低 Token 快速验证跑通。
+
+</USER_REQUEST>
+<ADDITIONAL_METADATA>
+The current local time is: 2026-11-27T09:08:52-08:00.
+</ADDITIONAL_METADATA>
+<USER_SETTINGS_CHANGE>
+The user changed setting `Model Selection` from None to Gemini 4 Carbon (High). No need to comment on this change if the user doesn't ask about it. If reporting what model you are, please use a human readable name instead of the exact string.
+</USER_SETTINGS_CHANGE>
\ No newline at end of file
````

## 7. `~/agent-work/assistant/models.txt` 中含 `astra` 的行

共 222 行，以下按原文件行内容原样列出：

````text
GPT-6.2 Astra (gpt-6.2-astra)
  gpt-6-2-astra-medium                                                       GPT-6.2 Astra Medium Thinking  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output, new]
  gpt-6-2-astra-low                                                          GPT-6.2 Astra Low Thinking  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output, new]
  gpt-6-2-astra-high                                                         GPT-6.2 Astra High Thinking  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output, new]
  gpt-6-2-astra-xhigh                                                        GPT-6.2 Astra XHigh Thinking  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output, new]
  gpt-6-2-astra-max                                                          GPT-6.2 Astra Max Thinking  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output, new]
  gpt-6-2-astra-low-priority                                                 GPT-6.2 Astra Low Thinking Fast  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output, new]
  gpt-6-2-astra-medium-priority                                              GPT-6.2 Astra Medium Thinking Fast  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output, new]
  gpt-6-2-astra-high-priority                                                GPT-6.2 Astra High Thinking Fast  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output, new]
  gpt-6-2-astra-xhigh-priority                                               GPT-6.2 Astra XHigh Thinking Fast  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output, new]
  gpt-6-2-astra-max-priority                                                 GPT-6.2 Astra Max Thinking Fast  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output, new]
GPT-6 Astra (gpt-6-astra)
  gpt-6-astra-medium                                                         GPT-6 Astra Medium Thinking  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output]
  gpt-6-astra-low                                                            GPT-6 Astra Low Thinking  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output]
  gpt-6-astra-high                                                           GPT-6 Astra High Thinking  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output]
  gpt-6-astra-xhigh                                                          GPT-6 Astra XHigh Thinking  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output]
  gpt-6-astra-max                                                            GPT-6 Astra Max Thinking  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output]
  gpt-6-astra-low-priority                                                   GPT-6 Astra Low Thinking Fast  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output]
  gpt-6-astra-medium-priority                                                GPT-6 Astra Medium Thinking Fast  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output]
  gpt-6-astra-high-priority                                                  GPT-6 Astra High Thinking Fast  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output]
  gpt-6-astra-xhigh-priority                                                 GPT-6 Astra XHigh Thinking Fast  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output]
  gpt-6-astra-max-priority                                                   GPT-6 Astra Max Thinking Fast  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output]
  fusion-gpt-6-2-astra-high-sidekick-swe-2-medium                            Fusion (GPT-6.2 Astra High Thinking + SWE-2 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-high-fast-sidekick-swe-2-medium                       Fusion (GPT-6.2 Astra High Thinking Fast + SWE-2 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-high-sidekick-swe-2-medium                              Fusion (GPT-6 Astra High Thinking + SWE-2 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-high-fast-sidekick-swe-2-medium                         Fusion (GPT-6 Astra High Thinking Fast + SWE-2 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-medium-sidekick-swe-2-medium                          Fusion (GPT-6.2 Astra Medium Thinking + SWE-2 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-medium-fast-sidekick-swe-2-medium                     Fusion (GPT-6.2 Astra Medium Thinking Fast + SWE-2 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-medium-sidekick-swe-2-medium                            Fusion (GPT-6 Astra Medium Thinking + SWE-2 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-medium-fast-sidekick-swe-2-medium                       Fusion (GPT-6 Astra Medium Thinking Fast + SWE-2 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-xhigh-sidekick-swe-2-medium                           Fusion (GPT-6.2 Astra XHigh Thinking + SWE-2 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-xhigh-fast-sidekick-swe-2-medium                      Fusion (GPT-6.2 Astra XHigh Thinking Fast + SWE-2 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-xhigh-sidekick-swe-2-medium                             Fusion (GPT-6 Astra XHigh Thinking + SWE-2 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-xhigh-fast-sidekick-swe-2-medium                        Fusion (GPT-6 Astra XHigh Thinking Fast + SWE-2 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-low-sidekick-swe-2-medium                             Fusion (GPT-6.2 Astra Low Thinking + SWE-2 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-low-fast-sidekick-swe-2-medium                        Fusion (GPT-6.2 Astra Low Thinking Fast + SWE-2 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-low-sidekick-swe-2-medium                               Fusion (GPT-6 Astra Low Thinking + SWE-2 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-low-fast-sidekick-swe-2-medium                          Fusion (GPT-6 Astra Low Thinking Fast + SWE-2 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-max-sidekick-swe-2-medium                             Fusion (GPT-6.2 Astra Max Thinking + SWE-2 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-max-fast-sidekick-swe-2-medium                        Fusion (GPT-6.2 Astra Max Thinking Fast + SWE-2 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-max-sidekick-swe-2-medium                               Fusion (GPT-6 Astra Max Thinking + SWE-2 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-max-fast-sidekick-swe-2-medium                          Fusion (GPT-6 Astra Max Thinking Fast + SWE-2 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-high-sidekick-gpt-5-6-luna-high                       Fusion (GPT-6.2 Astra High Thinking + GPT-5.6 Luna High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1.2 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-fast-sidekick-gpt-5-6-luna-high-priority         Fusion (GPT-6.2 Astra High Thinking Fast + GPT-5.6 Luna High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.4 / 1M Sidekick input · $0.04 / 1M Sidekick cached input · $2.4 / 1M Sidekick output]
  fusion-gpt-6-astra-high-sidekick-gpt-5-6-luna-high                         Fusion (GPT-6 Astra High Thinking + GPT-5.6 Luna High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1.2 / 1M Sidekick output]
  fusion-gpt-6-astra-high-fast-sidekick-gpt-5-6-luna-high-priority           Fusion (GPT-6 Astra High Thinking Fast + GPT-5.6 Luna High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.4 / 1M Sidekick input · $0.04 / 1M Sidekick cached input · $2.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-sidekick-gpt-5-6-luna-high                     Fusion (GPT-6.2 Astra Medium Thinking + GPT-5.6 Luna High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1.2 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-fast-sidekick-gpt-5-6-luna-high-priority       Fusion (GPT-6.2 Astra Medium Thinking Fast + GPT-5.6 Luna High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.4 / 1M Sidekick input · $0.04 / 1M Sidekick cached input · $2.4 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-sidekick-gpt-5-6-luna-high                       Fusion (GPT-6 Astra Medium Thinking + GPT-5.6 Luna High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1.2 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-fast-sidekick-gpt-5-6-luna-high-priority         Fusion (GPT-6 Astra Medium Thinking Fast + GPT-5.6 Luna High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.4 / 1M Sidekick input · $0.04 / 1M Sidekick cached input · $2.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-sidekick-gpt-5-6-luna-high                      Fusion (GPT-6.2 Astra XHigh Thinking + GPT-5.6 Luna High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1.2 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-fast-sidekick-gpt-5-6-luna-high-priority        Fusion (GPT-6.2 Astra XHigh Thinking Fast + GPT-5.6 Luna High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.4 / 1M Sidekick input · $0.04 / 1M Sidekick cached input · $2.4 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-sidekick-gpt-5-6-luna-high                        Fusion (GPT-6 Astra XHigh Thinking + GPT-5.6 Luna High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1.2 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-fast-sidekick-gpt-5-6-luna-high-priority          Fusion (GPT-6 Astra XHigh Thinking Fast + GPT-5.6 Luna High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.4 / 1M Sidekick input · $0.04 / 1M Sidekick cached input · $2.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-sidekick-gpt-5-6-luna-high                        Fusion (GPT-6.2 Astra Low Thinking + GPT-5.6 Luna High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1.2 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-fast-sidekick-gpt-5-6-luna-high-priority          Fusion (GPT-6.2 Astra Low Thinking Fast + GPT-5.6 Luna High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.4 / 1M Sidekick input · $0.04 / 1M Sidekick cached input · $2.4 / 1M Sidekick output]
  fusion-gpt-6-astra-low-sidekick-gpt-5-6-luna-high                          Fusion (GPT-6 Astra Low Thinking + GPT-5.6 Luna High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1.2 / 1M Sidekick output]
  fusion-gpt-6-astra-low-fast-sidekick-gpt-5-6-luna-high-priority            Fusion (GPT-6 Astra Low Thinking Fast + GPT-5.6 Luna High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.4 / 1M Sidekick input · $0.04 / 1M Sidekick cached input · $2.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-sidekick-gpt-5-6-luna-high                        Fusion (GPT-6.2 Astra Max Thinking + GPT-5.6 Luna High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1.2 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-fast-sidekick-gpt-5-6-luna-high-priority          Fusion (GPT-6.2 Astra Max Thinking Fast + GPT-5.6 Luna High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.4 / 1M Sidekick input · $0.04 / 1M Sidekick cached input · $2.4 / 1M Sidekick output]
  fusion-gpt-6-astra-max-sidekick-gpt-5-6-luna-high                          Fusion (GPT-6 Astra Max Thinking + GPT-5.6 Luna High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1.2 / 1M Sidekick output]
  fusion-gpt-6-astra-max-fast-sidekick-gpt-5-6-luna-high-priority            Fusion (GPT-6 Astra Max Thinking Fast + GPT-5.6 Luna High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.4 / 1M Sidekick input · $0.04 / 1M Sidekick cached input · $2.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-sidekick-gpt-6-luna-high                         Fusion (GPT-6.2 Astra High Thinking + GPT-6 Luna High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-fast-sidekick-gpt-6-luna-high-priority           Fusion (GPT-6.2 Astra High Thinking Fast + GPT-6 Luna High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1 / 1M Sidekick output]
  fusion-gpt-6-astra-high-sidekick-gpt-6-luna-high                           Fusion (GPT-6 Astra High Thinking + GPT-6 Luna High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-high-fast-sidekick-gpt-6-luna-high-priority             Fusion (GPT-6 Astra High Thinking Fast + GPT-6 Luna High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-sidekick-gpt-6-luna-high                       Fusion (GPT-6.2 Astra Medium Thinking + GPT-6 Luna High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-fast-sidekick-gpt-6-luna-high-priority         Fusion (GPT-6.2 Astra Medium Thinking Fast + GPT-6 Luna High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-sidekick-gpt-6-luna-high                         Fusion (GPT-6 Astra Medium Thinking + GPT-6 Luna High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-fast-sidekick-gpt-6-luna-high-priority           Fusion (GPT-6 Astra Medium Thinking Fast + GPT-6 Luna High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-sidekick-gpt-6-luna-high                        Fusion (GPT-6.2 Astra XHigh Thinking + GPT-6 Luna High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-fast-sidekick-gpt-6-luna-high-priority          Fusion (GPT-6.2 Astra XHigh Thinking Fast + GPT-6 Luna High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-sidekick-gpt-6-luna-high                          Fusion (GPT-6 Astra XHigh Thinking + GPT-6 Luna High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-fast-sidekick-gpt-6-luna-high-priority            Fusion (GPT-6 Astra XHigh Thinking Fast + GPT-6 Luna High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-sidekick-gpt-6-luna-high                          Fusion (GPT-6.2 Astra Low Thinking + GPT-6 Luna High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-fast-sidekick-gpt-6-luna-high-priority            Fusion (GPT-6.2 Astra Low Thinking Fast + GPT-6 Luna High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1 / 1M Sidekick output]
  fusion-gpt-6-astra-low-sidekick-gpt-6-luna-high                            Fusion (GPT-6 Astra Low Thinking + GPT-6 Luna High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-low-fast-sidekick-gpt-6-luna-high-priority              Fusion (GPT-6 Astra Low Thinking Fast + GPT-6 Luna High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-sidekick-gpt-6-luna-high                          Fusion (GPT-6.2 Astra Max Thinking + GPT-6 Luna High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-fast-sidekick-gpt-6-luna-high-priority            Fusion (GPT-6.2 Astra Max Thinking Fast + GPT-6 Luna High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1 / 1M Sidekick output]
  fusion-gpt-6-astra-max-sidekick-gpt-6-luna-high                            Fusion (GPT-6 Astra Max Thinking + GPT-6 Luna High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-max-fast-sidekick-gpt-6-luna-high-priority              Fusion (GPT-6 Astra Max Thinking Fast + GPT-6 Luna High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.2 / 1M Sidekick input · $0.02 / 1M Sidekick cached input · $1 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-sidekick-gpt-6-1-terra-high                      Fusion (GPT-6.2 Astra High Thinking + GPT-6.1 Terra High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $1 / 1M Sidekick input · $0.05 / 1M Sidekick cached input · $5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-fast-sidekick-gpt-6-1-terra-high-priority        Fusion (GPT-6.2 Astra High Thinking Fast + GPT-6.1 Terra High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-high-sidekick-gpt-6-1-terra-high                        Fusion (GPT-6 Astra High Thinking + GPT-6.1 Terra High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $1 / 1M Sidekick input · $0.05 / 1M Sidekick cached input · $5 / 1M Sidekick output]
  fusion-gpt-6-astra-high-fast-sidekick-gpt-6-1-terra-high-priority          Fusion (GPT-6 Astra High Thinking Fast + GPT-6.1 Terra High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-sidekick-gpt-6-1-terra-high                    Fusion (GPT-6.2 Astra Medium Thinking + GPT-6.1 Terra High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $1 / 1M Sidekick input · $0.05 / 1M Sidekick cached input · $5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-fast-sidekick-gpt-6-1-terra-high-priority      Fusion (GPT-6.2 Astra Medium Thinking Fast + GPT-6.1 Terra High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-sidekick-gpt-6-1-terra-high                      Fusion (GPT-6 Astra Medium Thinking + GPT-6.1 Terra High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $1 / 1M Sidekick input · $0.05 / 1M Sidekick cached input · $5 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-fast-sidekick-gpt-6-1-terra-high-priority        Fusion (GPT-6 Astra Medium Thinking Fast + GPT-6.1 Terra High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-sidekick-gpt-6-1-terra-high                     Fusion (GPT-6.2 Astra XHigh Thinking + GPT-6.1 Terra High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $1 / 1M Sidekick input · $0.05 / 1M Sidekick cached input · $5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-fast-sidekick-gpt-6-1-terra-high-priority       Fusion (GPT-6.2 Astra XHigh Thinking Fast + GPT-6.1 Terra High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-sidekick-gpt-6-1-terra-high                       Fusion (GPT-6 Astra XHigh Thinking + GPT-6.1 Terra High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $1 / 1M Sidekick input · $0.05 / 1M Sidekick cached input · $5 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-fast-sidekick-gpt-6-1-terra-high-priority         Fusion (GPT-6 Astra XHigh Thinking Fast + GPT-6.1 Terra High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-sidekick-gpt-6-1-terra-high                       Fusion (GPT-6.2 Astra Low Thinking + GPT-6.1 Terra High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $1 / 1M Sidekick input · $0.05 / 1M Sidekick cached input · $5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-fast-sidekick-gpt-6-1-terra-high-priority         Fusion (GPT-6.2 Astra Low Thinking Fast + GPT-6.1 Terra High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-low-sidekick-gpt-6-1-terra-high                         Fusion (GPT-6 Astra Low Thinking + GPT-6.1 Terra High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $1 / 1M Sidekick input · $0.05 / 1M Sidekick cached input · $5 / 1M Sidekick output]
  fusion-gpt-6-astra-low-fast-sidekick-gpt-6-1-terra-high-priority           Fusion (GPT-6 Astra Low Thinking Fast + GPT-6.1 Terra High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-sidekick-gpt-6-1-terra-high                       Fusion (GPT-6.2 Astra Max Thinking + GPT-6.1 Terra High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $1 / 1M Sidekick input · $0.05 / 1M Sidekick cached input · $5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-fast-sidekick-gpt-6-1-terra-high-priority         Fusion (GPT-6.2 Astra Max Thinking Fast + GPT-6.1 Terra High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-max-sidekick-gpt-6-1-terra-high                         Fusion (GPT-6 Astra Max Thinking + GPT-6.1 Terra High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $1 / 1M Sidekick input · $0.05 / 1M Sidekick cached input · $5 / 1M Sidekick output]
  fusion-gpt-6-astra-max-fast-sidekick-gpt-6-1-terra-high-priority           Fusion (GPT-6 Astra Max Thinking Fast + GPT-6.1 Terra High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-sidekick-glm-5-2                                 Fusion (GPT-6.2 Astra High Thinking + GLM-5.2 High)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-fast-sidekick-glm-5-2                            Fusion (GPT-6.2 Astra High Thinking Fast + GLM-5.2 High)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-astra-high-sidekick-glm-5-2                                   Fusion (GPT-6 Astra High Thinking + GLM-5.2 High)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-astra-high-fast-sidekick-glm-5-2                              Fusion (GPT-6 Astra High Thinking Fast + GLM-5.2 High)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-sidekick-glm-5-2                               Fusion (GPT-6.2 Astra Medium Thinking + GLM-5.2 High)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-fast-sidekick-glm-5-2                          Fusion (GPT-6.2 Astra Medium Thinking Fast + GLM-5.2 High)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-sidekick-glm-5-2                                 Fusion (GPT-6 Astra Medium Thinking + GLM-5.2 High)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-fast-sidekick-glm-5-2                            Fusion (GPT-6 Astra Medium Thinking Fast + GLM-5.2 High)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-sidekick-glm-5-2                                Fusion (GPT-6.2 Astra XHigh Thinking + GLM-5.2 High)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-fast-sidekick-glm-5-2                           Fusion (GPT-6.2 Astra XHigh Thinking Fast + GLM-5.2 High)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-sidekick-glm-5-2                                  Fusion (GPT-6 Astra XHigh Thinking + GLM-5.2 High)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-fast-sidekick-glm-5-2                             Fusion (GPT-6 Astra XHigh Thinking Fast + GLM-5.2 High)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-sidekick-glm-5-2                                  Fusion (GPT-6.2 Astra Low Thinking + GLM-5.2 High)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-fast-sidekick-glm-5-2                             Fusion (GPT-6.2 Astra Low Thinking Fast + GLM-5.2 High)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-astra-low-sidekick-glm-5-2                                    Fusion (GPT-6 Astra Low Thinking + GLM-5.2 High)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-astra-low-fast-sidekick-glm-5-2                               Fusion (GPT-6 Astra Low Thinking Fast + GLM-5.2 High)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-sidekick-glm-5-2                                  Fusion (GPT-6.2 Astra Max Thinking + GLM-5.2 High)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-fast-sidekick-glm-5-2                             Fusion (GPT-6.2 Astra Max Thinking Fast + GLM-5.2 High)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-astra-max-sidekick-glm-5-2                                    Fusion (GPT-6 Astra Max Thinking + GLM-5.2 High)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-astra-max-fast-sidekick-glm-5-2                               Fusion (GPT-6 Astra Max Thinking Fast + GLM-5.2 High)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $1.4 / 1M Sidekick input · $0.26 / 1M Sidekick cached input · $4.4 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-sidekick-gpt-5-6-sol-high                        Fusion (GPT-6.2 Astra High Thinking + GPT-5.6 Sol High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $4 / 1M Sidekick input · $0.4 / 1M Sidekick cached input · $20 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-fast-sidekick-gpt-5-6-sol-high-priority          Fusion (GPT-6.2 Astra High Thinking Fast + GPT-5.6 Sol High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $8 / 1M Sidekick input · $0.8 / 1M Sidekick cached input · $40 / 1M Sidekick output]
  fusion-gpt-6-astra-high-sidekick-gpt-5-6-sol-high                          Fusion (GPT-6 Astra High Thinking + GPT-5.6 Sol High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $4 / 1M Sidekick input · $0.4 / 1M Sidekick cached input · $20 / 1M Sidekick output]
  fusion-gpt-6-astra-high-fast-sidekick-gpt-5-6-sol-high-priority            Fusion (GPT-6 Astra High Thinking Fast + GPT-5.6 Sol High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $8 / 1M Sidekick input · $0.8 / 1M Sidekick cached input · $40 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-sidekick-gpt-5-6-sol-high                      Fusion (GPT-6.2 Astra Medium Thinking + GPT-5.6 Sol High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $4 / 1M Sidekick input · $0.4 / 1M Sidekick cached input · $20 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-fast-sidekick-gpt-5-6-sol-high-priority        Fusion (GPT-6.2 Astra Medium Thinking Fast + GPT-5.6 Sol High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $8 / 1M Sidekick input · $0.8 / 1M Sidekick cached input · $40 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-sidekick-gpt-5-6-sol-high                        Fusion (GPT-6 Astra Medium Thinking + GPT-5.6 Sol High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $4 / 1M Sidekick input · $0.4 / 1M Sidekick cached input · $20 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-fast-sidekick-gpt-5-6-sol-high-priority          Fusion (GPT-6 Astra Medium Thinking Fast + GPT-5.6 Sol High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $8 / 1M Sidekick input · $0.8 / 1M Sidekick cached input · $40 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-sidekick-gpt-5-6-sol-high                       Fusion (GPT-6.2 Astra XHigh Thinking + GPT-5.6 Sol High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $4 / 1M Sidekick input · $0.4 / 1M Sidekick cached input · $20 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-fast-sidekick-gpt-5-6-sol-high-priority         Fusion (GPT-6.2 Astra XHigh Thinking Fast + GPT-5.6 Sol High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $8 / 1M Sidekick input · $0.8 / 1M Sidekick cached input · $40 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-sidekick-gpt-5-6-sol-high                         Fusion (GPT-6 Astra XHigh Thinking + GPT-5.6 Sol High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $4 / 1M Sidekick input · $0.4 / 1M Sidekick cached input · $20 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-fast-sidekick-gpt-5-6-sol-high-priority           Fusion (GPT-6 Astra XHigh Thinking Fast + GPT-5.6 Sol High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $8 / 1M Sidekick input · $0.8 / 1M Sidekick cached input · $40 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-sidekick-gpt-5-6-sol-high                         Fusion (GPT-6.2 Astra Low Thinking + GPT-5.6 Sol High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $4 / 1M Sidekick input · $0.4 / 1M Sidekick cached input · $20 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-fast-sidekick-gpt-5-6-sol-high-priority           Fusion (GPT-6.2 Astra Low Thinking Fast + GPT-5.6 Sol High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $8 / 1M Sidekick input · $0.8 / 1M Sidekick cached input · $40 / 1M Sidekick output]
  fusion-gpt-6-astra-low-sidekick-gpt-5-6-sol-high                           Fusion (GPT-6 Astra Low Thinking + GPT-5.6 Sol High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $4 / 1M Sidekick input · $0.4 / 1M Sidekick cached input · $20 / 1M Sidekick output]
  fusion-gpt-6-astra-low-fast-sidekick-gpt-5-6-sol-high-priority             Fusion (GPT-6 Astra Low Thinking Fast + GPT-5.6 Sol High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $8 / 1M Sidekick input · $0.8 / 1M Sidekick cached input · $40 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-sidekick-gpt-5-6-sol-high                         Fusion (GPT-6.2 Astra Max Thinking + GPT-5.6 Sol High Thinking)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $4 / 1M Sidekick input · $0.4 / 1M Sidekick cached input · $20 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-fast-sidekick-gpt-5-6-sol-high-priority           Fusion (GPT-6.2 Astra Max Thinking Fast + GPT-5.6 Sol High Thinking Fast)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $8 / 1M Sidekick input · $0.8 / 1M Sidekick cached input · $40 / 1M Sidekick output]
  fusion-gpt-6-astra-max-sidekick-gpt-5-6-sol-high                           Fusion (GPT-6 Astra Max Thinking + GPT-5.6 Sol High Thinking)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $4 / 1M Sidekick input · $0.4 / 1M Sidekick cached input · $20 / 1M Sidekick output]
  fusion-gpt-6-astra-max-fast-sidekick-gpt-5-6-sol-high-priority             Fusion (GPT-6 Astra Max Thinking Fast + GPT-5.6 Sol High Thinking Fast)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $8 / 1M Sidekick input · $0.8 / 1M Sidekick cached input · $40 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-sidekick-swe-2-high                              Fusion (GPT-6.2 Astra High Thinking + SWE-2 High)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-high-fast-sidekick-swe-2-high                         Fusion (GPT-6.2 Astra High Thinking Fast + SWE-2 High)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-high-sidekick-swe-2-high                                Fusion (GPT-6 Astra High Thinking + SWE-2 High)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-high-fast-sidekick-swe-2-high                           Fusion (GPT-6 Astra High Thinking Fast + SWE-2 High)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-medium-sidekick-swe-2-high                            Fusion (GPT-6.2 Astra Medium Thinking + SWE-2 High)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-medium-fast-sidekick-swe-2-high                       Fusion (GPT-6.2 Astra Medium Thinking Fast + SWE-2 High)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-medium-sidekick-swe-2-high                              Fusion (GPT-6 Astra Medium Thinking + SWE-2 High)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-medium-fast-sidekick-swe-2-high                         Fusion (GPT-6 Astra Medium Thinking Fast + SWE-2 High)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-xhigh-sidekick-swe-2-high                             Fusion (GPT-6.2 Astra XHigh Thinking + SWE-2 High)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-xhigh-fast-sidekick-swe-2-high                        Fusion (GPT-6.2 Astra XHigh Thinking Fast + SWE-2 High)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-xhigh-sidekick-swe-2-high                               Fusion (GPT-6 Astra XHigh Thinking + SWE-2 High)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-xhigh-fast-sidekick-swe-2-high                          Fusion (GPT-6 Astra XHigh Thinking Fast + SWE-2 High)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-low-sidekick-swe-2-high                               Fusion (GPT-6.2 Astra Low Thinking + SWE-2 High)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-low-fast-sidekick-swe-2-high                          Fusion (GPT-6.2 Astra Low Thinking Fast + SWE-2 High)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-low-sidekick-swe-2-high                                 Fusion (GPT-6 Astra Low Thinking + SWE-2 High)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-low-fast-sidekick-swe-2-high                            Fusion (GPT-6 Astra Low Thinking Fast + SWE-2 High)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-max-sidekick-swe-2-high                               Fusion (GPT-6.2 Astra Max Thinking + SWE-2 High)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-max-fast-sidekick-swe-2-high                          Fusion (GPT-6.2 Astra Max Thinking Fast + SWE-2 High)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-max-sidekick-swe-2-high                                 Fusion (GPT-6 Astra Max Thinking + SWE-2 High)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-max-fast-sidekick-swe-2-high                            Fusion (GPT-6 Astra Max Thinking Fast + SWE-2 High)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-high-sidekick-swe-2-flash-max                         Fusion (GPT-6.2 Astra High Thinking + SWE-2 Flash Max)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-high-fast-sidekick-swe-2-flash-max                    Fusion (GPT-6.2 Astra High Thinking Fast + SWE-2 Flash Max)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-high-sidekick-swe-2-flash-max                           Fusion (GPT-6 Astra High Thinking + SWE-2 Flash Max)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-high-fast-sidekick-swe-2-flash-max                      Fusion (GPT-6 Astra High Thinking Fast + SWE-2 Flash Max)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-medium-sidekick-swe-2-flash-max                       Fusion (GPT-6.2 Astra Medium Thinking + SWE-2 Flash Max)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-medium-fast-sidekick-swe-2-flash-max                  Fusion (GPT-6.2 Astra Medium Thinking Fast + SWE-2 Flash Max)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-medium-sidekick-swe-2-flash-max                         Fusion (GPT-6 Astra Medium Thinking + SWE-2 Flash Max)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-medium-fast-sidekick-swe-2-flash-max                    Fusion (GPT-6 Astra Medium Thinking Fast + SWE-2 Flash Max)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-xhigh-sidekick-swe-2-flash-max                        Fusion (GPT-6.2 Astra XHigh Thinking + SWE-2 Flash Max)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-xhigh-fast-sidekick-swe-2-flash-max                   Fusion (GPT-6.2 Astra XHigh Thinking Fast + SWE-2 Flash Max)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-xhigh-sidekick-swe-2-flash-max                          Fusion (GPT-6 Astra XHigh Thinking + SWE-2 Flash Max)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-xhigh-fast-sidekick-swe-2-flash-max                     Fusion (GPT-6 Astra XHigh Thinking Fast + SWE-2 Flash Max)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-low-sidekick-swe-2-flash-max                          Fusion (GPT-6.2 Astra Low Thinking + SWE-2 Flash Max)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-low-fast-sidekick-swe-2-flash-max                     Fusion (GPT-6.2 Astra Low Thinking Fast + SWE-2 Flash Max)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-low-sidekick-swe-2-flash-max                            Fusion (GPT-6 Astra Low Thinking + SWE-2 Flash Max)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-low-fast-sidekick-swe-2-flash-max                       Fusion (GPT-6 Astra Low Thinking Fast + SWE-2 Flash Max)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-max-sidekick-swe-2-flash-max                          Fusion (GPT-6.2 Astra Max Thinking + SWE-2 Flash Max)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-max-fast-sidekick-swe-2-flash-max                     Fusion (GPT-6.2 Astra Max Thinking Fast + SWE-2 Flash Max)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-max-sidekick-swe-2-flash-max                            Fusion (GPT-6 Astra Max Thinking + SWE-2 Flash Max)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · Sidekick: Free]
  fusion-gpt-6-astra-max-fast-sidekick-swe-2-flash-max                       Fusion (GPT-6 Astra Max Thinking Fast + SWE-2 Flash Max)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · Sidekick: Free]
  fusion-gpt-6-2-astra-high-sidekick-claude-sonnet-5-5-medium                Fusion (GPT-6.2 Astra High Thinking + Claude Sonnet 5.5 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-fast-sidekick-claude-sonnet-5-5-medium           Fusion (GPT-6.2 Astra High Thinking Fast + Claude Sonnet 5.5 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-high-sidekick-claude-sonnet-5-5-medium                  Fusion (GPT-6 Astra High Thinking + Claude Sonnet 5.5 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-high-fast-sidekick-claude-sonnet-5-5-medium             Fusion (GPT-6 Astra High Thinking Fast + Claude Sonnet 5.5 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-sidekick-claude-sonnet-5-5-medium              Fusion (GPT-6.2 Astra Medium Thinking + Claude Sonnet 5.5 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-fast-sidekick-claude-sonnet-5-5-medium         Fusion (GPT-6.2 Astra Medium Thinking Fast + Claude Sonnet 5.5 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-sidekick-claude-sonnet-5-5-medium                Fusion (GPT-6 Astra Medium Thinking + Claude Sonnet 5.5 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-fast-sidekick-claude-sonnet-5-5-medium           Fusion (GPT-6 Astra Medium Thinking Fast + Claude Sonnet 5.5 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-sidekick-claude-sonnet-5-5-medium               Fusion (GPT-6.2 Astra XHigh Thinking + Claude Sonnet 5.5 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-fast-sidekick-claude-sonnet-5-5-medium          Fusion (GPT-6.2 Astra XHigh Thinking Fast + Claude Sonnet 5.5 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-sidekick-claude-sonnet-5-5-medium                 Fusion (GPT-6 Astra XHigh Thinking + Claude Sonnet 5.5 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-fast-sidekick-claude-sonnet-5-5-medium            Fusion (GPT-6 Astra XHigh Thinking Fast + Claude Sonnet 5.5 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-sidekick-claude-sonnet-5-5-medium                 Fusion (GPT-6.2 Astra Low Thinking + Claude Sonnet 5.5 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-fast-sidekick-claude-sonnet-5-5-medium            Fusion (GPT-6.2 Astra Low Thinking Fast + Claude Sonnet 5.5 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-low-sidekick-claude-sonnet-5-5-medium                   Fusion (GPT-6 Astra Low Thinking + Claude Sonnet 5.5 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-low-fast-sidekick-claude-sonnet-5-5-medium              Fusion (GPT-6 Astra Low Thinking Fast + Claude Sonnet 5.5 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-sidekick-claude-sonnet-5-5-medium                 Fusion (GPT-6.2 Astra Max Thinking + Claude Sonnet 5.5 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-fast-sidekick-claude-sonnet-5-5-medium            Fusion (GPT-6.2 Astra Max Thinking Fast + Claude Sonnet 5.5 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-max-sidekick-claude-sonnet-5-5-medium                   Fusion (GPT-6 Astra Max Thinking + Claude Sonnet 5.5 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-astra-max-fast-sidekick-claude-sonnet-5-5-medium              Fusion (GPT-6 Astra Max Thinking Fast + Claude Sonnet 5.5 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $2 / 1M Sidekick input · $0.1 / 1M Sidekick cached input · $10 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-sidekick-claude-haiku-5-5-medium                 Fusion (GPT-6.2 Astra High Thinking + Claude Haiku 5.5 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-high-fast-sidekick-claude-haiku-5-5-medium            Fusion (GPT-6.2 Astra High Thinking Fast + Claude Haiku 5.5 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-high-sidekick-claude-haiku-5-5-medium                   Fusion (GPT-6 Astra High Thinking + Claude Haiku 5.5 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-high-fast-sidekick-claude-haiku-5-5-medium              Fusion (GPT-6 Astra High Thinking Fast + Claude Haiku 5.5 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-sidekick-claude-haiku-5-5-medium               Fusion (GPT-6.2 Astra Medium Thinking + Claude Haiku 5.5 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-medium-fast-sidekick-claude-haiku-5-5-medium          Fusion (GPT-6.2 Astra Medium Thinking Fast + Claude Haiku 5.5 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-sidekick-claude-haiku-5-5-medium                 Fusion (GPT-6 Astra Medium Thinking + Claude Haiku 5.5 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-medium-fast-sidekick-claude-haiku-5-5-medium            Fusion (GPT-6 Astra Medium Thinking Fast + Claude Haiku 5.5 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-sidekick-claude-haiku-5-5-medium                Fusion (GPT-6.2 Astra XHigh Thinking + Claude Haiku 5.5 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-xhigh-fast-sidekick-claude-haiku-5-5-medium           Fusion (GPT-6.2 Astra XHigh Thinking Fast + Claude Haiku 5.5 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-sidekick-claude-haiku-5-5-medium                  Fusion (GPT-6 Astra XHigh Thinking + Claude Haiku 5.5 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-xhigh-fast-sidekick-claude-haiku-5-5-medium             Fusion (GPT-6 Astra XHigh Thinking Fast + Claude Haiku 5.5 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-sidekick-claude-haiku-5-5-medium                  Fusion (GPT-6.2 Astra Low Thinking + Claude Haiku 5.5 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-low-fast-sidekick-claude-haiku-5-5-medium             Fusion (GPT-6.2 Astra Low Thinking Fast + Claude Haiku 5.5 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-low-sidekick-claude-haiku-5-5-medium                    Fusion (GPT-6 Astra Low Thinking + Claude Haiku 5.5 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-low-fast-sidekick-claude-haiku-5-5-medium               Fusion (GPT-6 Astra Low Thinking Fast + Claude Haiku 5.5 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-sidekick-claude-haiku-5-5-medium                  Fusion (GPT-6.2 Astra Max Thinking + Claude Haiku 5.5 Medium)  [1.05M context, $8 / 1M Input · $0.4 / 1M Cached input · $40 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-2-astra-max-fast-sidekick-claude-haiku-5-5-medium             Fusion (GPT-6.2 Astra Max Thinking Fast + Claude Haiku 5.5 Medium)  [1.05M context, $16 / 1M Input · $0.8 / 1M Cached input · $80 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-max-sidekick-claude-haiku-5-5-medium                    Fusion (GPT-6 Astra Max Thinking + Claude Haiku 5.5 Medium)  [1M context, $10 / 1M Input · $1 / 1M Cached input · $50 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
  fusion-gpt-6-astra-max-fast-sidekick-claude-haiku-5-5-medium               Fusion (GPT-6 Astra Max Thinking Fast + Claude Haiku 5.5 Medium)  [1M context, $20 / 1M Input · $2 / 1M Cached input · $100 / 1M Output · $0.1 / 1M Sidekick input · $0.01 / 1M Sidekick cached input · $0.5 / 1M Sidekick output]
````

## 8. 找不到的东西与查过的位置

没有找到两边的 `run.sh`，也没有找到可以逐字还原的原始启动命令。查过的位置：

1. `/Users/supdger/agent-work/grokbot/fable-from-scratch-1127/`、`/Users/supdger/agent-work/grokbot/fable-carbon-1127/`、`/Users/supdger/agent-work/grokbot/fable-review-carbon-1127/`、`/Users/supdger/agent-work/grokbot/carbon-review-fable-1127/` 的文件清单。
2. `find_file_by_name` 扫描 `/Users/supdger/agent-work/grokbot/**/run.sh`；有其他任务的 `run.sh`，没有这两个原始出稿任务的 `run.sh`。
3. `/Users/supdger/agent-work/grokbot/account-handoff/account-handoff/进度.md` 与 `/Users/supdger/agent-work/grokbot/交接-实时进度.md`。
4. `/Users/supdger/terminals/*.txt`：只找到 watcher 命令和后来读取提示词的命令，没有找到原始 launcher。
5. `/Users/supdger/.zsh_history`、`/Users/supdger/.bash_history`、`/Users/supdger/.zhistory`：无匹配记录。
6. Devin `~/.local/share/devin/cli/sessions.db`、`session_locks/goldenrod-speaker.lock`、`logs/devin_20261127-122223_28237.log.gz`：能确认模型、工作目录、PID 和部分旗标，不记录完整 argv。
7. Antigravity `~/.gemini/antigravity-cli/log/cli-20261127_*.log`、`~/.gemini/antigravity-cli/conversation_summaries.db`、`~/.gemini/antigravity-cli/cache/conversation_metadata.json`：CLI 侧没有这次原始 Carbon 出稿会话；缓存元数据指向的原始会话实际存放在 `~/.gemini/antigravity`。
8. `~/.gemini/antigravity/brain/2885b8f0-3d1c-40e9-9bd0-99c9d51d7abf/`、`~/.gemini/antigravity/conversations/2885b8f0-3d1c-40e9-9bd0-99c9d51d7abf.db`、`~/.gemini/antigravity/conversation_summaries.db`：找到 Carbon 原始会话、模型和逐字节一致的输入/输出，但仍无 shell 启动命令。

本轮只读检查，未改、未移动、未删除任何已有文件，未提交 git；只写入了本目录的 `RESULT.md`。
