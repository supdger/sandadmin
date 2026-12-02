# grokbot「从零方案」原稿查找结果

找到了。完整材料是 2026-11-27 那一轮：Carbon 有一份干净原稿，Fable 有一份干净重出稿；另外还找到一份 Fable 早先在现有 1.x 目录里写出来的“污染样本”，它主张不要从零、在 1.x 上补，正式互审没有用它。两份正式从零稿都不能照原文直接开工；交叉审两份都在，结论是“方向可用，但必须改”。没有找到单独题为“技术总监裁定”的 11-27 原稿，找到的是技术总监据互审和 1.x 对照定下的《技术总监已定规则》：不按独立稿直接开工，数据库仍按 MySQL 8.4 LTS，把高危审批、防泄密、数据范围三类规则吸收进现行 1.x 方案。

## 2. 找到的每个相关文件

时间均为本机文件系统时间；内容日期另注。类别判断依据写在最后一列。

### 2.1 原稿、任务书、评审与裁定类核心文件

| 完整路径 | 大小 | 修改时间 | 类别 | 判断依据 |
|---|---:|---|---|---|
| `/Users/supdger/agent-work/grokbot/fable-carbon-1127/提示词-原始包装.txt` | 3,469 B | 2026-11-27 12:18:48 | 任务指令 / Carbon 模型证据 | 内含 `<USER_REQUEST>` 原题、本地时间 `2026-11-27T09:08:52-08:00`、模型设置改为 Gemini 4 Carbon (High)。 |
| `/Users/supdger/agent-work/grokbot/fable-carbon-1127/提示词.md` | 3,049 B | 2026-11-27 12:18:48 | 任务指令 | 正文就是“我要从零开发一套后台管理系统框架”，与 devin 原稿提示词相同。 |
| `/Users/supdger/agent-work/grokbot/fable-carbon-1127/carbon方案.md` | 22,044 B | 2026-11-27 12:18:48 | **Carbon 稿** | 文首是“架构师前置纠偏”，正文为《Webman + Semi UI AI 原生后台框架技术方案》；末尾仍问数据库选型和初始化目录，说明是从零稿。 |
| `/Users/supdger/agent-work/grokbot/fable-carbon-1127/devin原稿-提示词.md` | 3,049 B | 2026-11-27 12:21:01 | 任务指令 | 与 `提示词.md` 内容相同，是 Devin/Fable 侧保存的原题。 |
| `/Users/supdger/agent-work/grokbot/fable-carbon-1127/devin-1x目录原稿.md` | 15,472 B | 2026-11-27 12:21:01 | **Fable 早稿（污染样本）** | 开头自述主代理是 Claude Fable 5.2，且明确说读取了当前 SandAdmin 1.x 现状、建议“在 1.x 上补缺口”；后续材料注明它受污染、不作独立样本。 |
| `/Users/supdger/agent-work/grokbot/fable-carbon-1127/devin-config-fable-scratch.json` | 839 B | 2026-11-27 12:22:23 | 任务配置 / 模型证据 | `agent.model` 为 `claude-fable-5-2-high`，权限只放开干净写稿目录。 |
| `/Users/supdger/agent-work/grokbot/fable-carbon-1127/devin-config-fable-review.json` | 841 B | 2026-11-27 15:58:04 | 评审配置 / 模型证据 | `agent.model` 为 `claude-fable-5-2-high`，权限只放开 Fable 评审目录。 |
| `/Users/supdger/agent-work/grokbot/fable-from-scratch-1127/AGENTS.md` | 379 B | 2026-11-27 12:22:23 | 任务约束 | 明确“从零设计”“不要读取本目录以外”“不要派发”“只写技术方案.md”。 |
| `/Users/supdger/agent-work/grokbot/fable-from-scratch-1127/prompt-wrapped.md` | 3,932 B | 2026-11-27 12:22:23 | 任务指令 | 在原题前追加 5 条隔离与模型约束，后接同一原题。 |
| `/Users/supdger/agent-work/grokbot/fable-from-scratch-1127/技术方案.md` | 40,856 B | 2026-11-27 12:29:56 | **Fable 稿（正式干净重出稿）** | 标题为《技术方案：Webman + Semi UI · AI 原生后台管理框架》，完整覆盖原题 6 部分；后续对照材料明确互审使用这份干净稿。 |
| `/Users/supdger/agent-work/grokbot/fable-from-scratch-1127/run.log` | 2,718 B | 2026-11-27 12:30:08 | 完成与模型证据 | 写明方案完成、主 Agent 为 Claude Fable 5.2 High、未派子代理。 |
| `/Users/supdger/agent-work/grokbot/fable-from-scratch-1127/session-export.md` | 229,899 B | 2026-11-27 12:30:08 | 会话证据 | ATIF 转储记录模型、开始/完成时间戳和实际生成模型；未拷贝，因为不属于四类原稿。 |
| `/Users/supdger/agent-work/grokbot/fable-review-carbon-1127/AGENTS.md` | 289 B | 2026-11-27 15:58:04 | 评审约束 | 限定只据提示词和待审方案交叉评审，不读外部、不派发。 |
| `/Users/supdger/agent-work/grokbot/fable-review-carbon-1127/prompt-review.md` | 1,299 B | 2026-11-27 15:58:04 | 评审任务指令 | 逐项要求评覆盖、错误、安全、采纳与否、先改/后补。 |
| `/Users/supdger/agent-work/grokbot/fable-review-carbon-1127/提示词.md` | 3,049 B | 2026-11-27 15:58:04 | 评审输入 | 与原始题目相同。 |
| `/Users/supdger/agent-work/grokbot/fable-review-carbon-1127/待审方案.md` | 22,044 B | 2026-11-27 15:58:04 | 评审输入副本 | 与 Carbon 原稿同尺寸同内容，是 Fable 审 Carbon 的对象。 |
| `/Users/supdger/agent-work/grokbot/fable-review-carbon-1127/评审意见.md` | 25,127 B | 2026-11-27 16:05:37 | **交叉审意见：Fable 评 Carbon** | 文首即写“评审依据只有本目录的提示词和待审方案”，结论为“方向可用，但不能照原文直接开工”。 |
| `/Users/supdger/agent-work/grokbot/fable-review-carbon-1127/run.log` | 2,760 B | 2026-11-27 16:05:53 | 完成与模型证据 | 自述 Claude Fable 5.2 High、未派发；概述评审结论。 |
| `/Users/supdger/agent-work/grokbot/fable-review-carbon-1127/session-export.md` | 244,886 B | 2026-11-27 16:05:53 | 会话证据 | ATIF 转储记录评审会话模型与时间；未拷贝，因为不属于四类原稿。 |
| `/Users/supdger/agent-work/grokbot/carbon-review-fable-1127/prompt-review.md` | 1,299 B | 2026-11-27 15:58:04 | 评审任务指令 | 与 Fable 侧评审任务书相同。 |
| `/Users/supdger/agent-work/grokbot/carbon-review-fable-1127/提示词.md` | 3,049 B | 2026-11-27 15:58:04 | 评审输入 | 与原始题目相同。 |
| `/Users/supdger/agent-work/grokbot/carbon-review-fable-1127/待审方案.md` | 40,856 B | 2026-11-27 15:58:04 | 评审输入副本 | 与 Fable 干净重出稿同尺寸同内容，是 Carbon 审 Fable 的对象。 |
| `/Users/supdger/agent-work/grokbot/carbon-review-fable-1127/评审意见.md` | 24,668 B | 2026-11-27 16:05:02 | **交叉审意见：Carbon 评 Fable** | 标题为《待审方案》交叉评审意见，结论为骨架方向对但不能直接照开工。 |
| `/Users/supdger/agent-work/grokbot/carbon-review-fable-1127/agy.log` | 28,265 B | 2026-11-27 16:05:17 | 运行与模型证据 | 记录工作目录为 carbon-review-fable-1127、Print mode 模型 `gemini-4-carbon-high`、会话 ID。 |
| `/Users/supdger/agent-work/grokbot/carbon-review-fable-1127/run.log` | 1,739 B | 2026-11-27 16:05:17 | 完成证据 | Carbon 汇报评审意见已写入，列 9 项开工前必改、6 项后补。 |
| `/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-1128/input/给总监的互审对照.md` | 4,519 B | 2026-11-28 07:39:49 | 交叉审对照汇总 | 文内日期 2026-11-27，明确说明两份独立稿、两份互审、共同结论和主要翻车点。 |
| `/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-1128/input/给总监的1x对照.md` | 26,008 B | 2026-11-28 07:39:51 | 其他：与现行 1.x 对照 | 文内日期 2026-11-27，说明“不是按独立稿开工”，逐主题比较独立稿和当前 1.x。 |
| `/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-1128/input/给总监的1x对照-出处备注.md` | 11,656 B | 2026-11-28 07:39:52 | 其他：出处与证据备注 | 明确对照样本五个文件，并记载“技术总监 2026-11-27 16:32 PT 原话；任务要求”。 |
| `/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-1128/input/技术总监已定规则-1127.md` | 6,634 B | 2026-11-28 07:39:47 | **总监裁定类（能找到的最接近原稿）** | 文件自称“技术总监按已定事项，以及当天 Fable / Carbon 独立方案互审和对照当前 1.x 之后定下的方案规则”，整理日期 2026-11-27。 |
| `/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-1128/input/方案补丁-1128.md` | 2,506 B | 2026-11-28 07:39:48 | 其他：裁定落地补丁说明 | 说明 11-27 定稿的三块已写进现行 1.x 方案，未改代码、未合并、未发布。 |

### 2.2 进度与索引证据

| 完整路径 | 大小 | 修改时间 | 类别 | 判断依据 |
|---|---:|---|---|---|
| `/Users/supdger/agent-work/grokbot/account-handoff/account-handoff/retired-bots-2026-11-27.md` | 42,995 B | 2026-11-28 07:55:26 | 流程证据 | 第 9 行写明 11-27 已定新流程：Devin 用 Fable、Antigravity 用 Carbon 各出一稿再交叉审，不一致由技术总监裁定。 |
| `/Users/supdger/agent-work/grokbot/account-handoff/account-handoff/进度.md` | 247,431 B | 2026-12-01 21:57:48 | 进度证据 | 第 508 行附近写总设计流程；第 975 行后主要是 11-29 后续技术总方案链，不是 11-27 从零原稿本身。 |
| `/Users/supdger/agent-work/grokbot/交接-实时进度.md` | 84,450 B | 2026-12-01 23:05:32 | 进度证据 | 第 541 行附近的 13b 记录只写“两类变动”并指向结果目录；没有直接展开从零方案内容。 |
| `/Users/supdger/agent-work/grokbot/aq-push-12c-1128/sandadmin-queue/results/13b-read-grokbot-changes-1128/RESULT.md` | 19,528 B | 2026-11-28 00:25:58 | 既有只读盘点 | 逐项列出 11-27 四个“AI 互评技术方案”目录，并核对提示词、待审方案副本的一致性。 |

### 2.3 重复副本

以下后续目录里的同名 input 文件与 2.1 中对应文件字节相同，属于为后续写稿/评审准备的副本，不是另一份原稿：

- `技术总监已定规则-1127.md` 的同哈希副本：`/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-rev-1129/input/技术总监已定规则-1127.md`、`/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-review-fable-1129/input/技术总监已定规则-1127.md`、`/Users/supdger/agent-work/grokbot/1x-tech-design-fable-1129/input/技术总监已定规则-1127.md`、`/Users/supdger/agent-work/grokbot/fable-review-tech-1128/input/技术总监已定规则-1127.md`
- `给总监的互审对照.md`、`给总监的1x对照.md`、`给总监的1x对照-出处备注.md` 的同哈希副本分别存在于：`/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-rev-1129/input/`、`/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-review-fable-1129/input/`、`/Users/supdger/agent-work/grokbot/1x-tech-design-fable-1129/input/`
- `方案补丁-1128.md` 的同哈希副本：`/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-rev-1129/input/方案补丁-1128.md`、`/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-review-fable-1129/input/方案补丁-1128.md`、`/Users/supdger/agent-work/grokbot/1x-tech-design-fable-1129/input/方案补丁-1128.md`、`/Users/supdger/agent-work/grokbot/fable-review-tech-1128/input/方案补丁-1128.md`

### 2.4 容易混淆的后续“技术总方案”链（不是本次 11-27 从零原稿）

进度文件 975 行以后提到的是 11-28/11-29 的正式 1.x 技术总方案链。它们与本轮从零试验有继承关系，但不是老板问的“从零方案”原稿，本次未拷贝：

| 完整路径 | 大小 | 修改时间 | 说明 |
|---|---:|---|---|
| `/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-1128/技术方案.md` | 206,782 B | 2026-11-28 08:09:23 | Carbon 按现行 1.x 材料写技术总方案。 |
| `/Users/supdger/agent-work/grokbot/fable-review-tech-1128/评审意见.md` | 59,781 B | 2026-11-28 18:33:30 | Fable 审上述 Carbon 技术稿。 |
| `/Users/supdger/agent-work/grokbot/fable-review-tech-1128/技术总监裁定-1129.md` | 15,856 B | 2026-11-29 05:08:07 | 总监对上一轮技术稿交叉审的裁定。 |
| `/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-rev-1129/技术方案.md` | 281,108 B | 2026-11-29 05:53:35 | Carbon 修订稿。 |
| `/Users/supdger/agent-work/grokbot/1x-tech-design-fable-1129/技术方案.md` | 171,927 B | 2026-11-29 06:09:56 | Fable 独立技术总方案。 |
| `/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-review-fable-1129/评审意见.md` | 47,213 B | 2026-11-29 08:37:09 | Carbon 审 Fable 独立技术总方案。 |
| `/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-review-fable-1129/技术总监裁定-1129-fable独立稿.md` | 13,879 B | 2026-11-29 10:02:09 | 总监裁定 Fable 独立稿交叉审。 |
| `/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-close-1129/技术方案.md` | 321,999 B | 2026-11-29 10:50:49 | Carbon 收口技术稿；超过 300 KB。 |
| `/Users/supdger/agent-work/grokbot/1x-tech-design-carbon-revise2-1129/技术方案.md` | 341,409 B | 2026-11-29 17:08:53 | 后续补改定稿；超过 300 KB。 |

## 3. grokbot 当时是怎么布置的

### 3.1 两边共同拿到的原题（原样摘录）

```text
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
```

### 3.2 Fable 干净重出时额外加的约束（原样摘录）

```text
【本次任务附加约束，优先执行】
1. 这是从零设计技术方案，只根据下面「用户原提示词」作答。
2. 禁止搜索、打开或引用当前工作目录以外的任何项目代码、文档或已有方案。
3. 本机全局规则里可能有与本任务无关的其他业务系统约定，一律忽略，只根据用户原提示词设计。
4. 由你本人直接写完整方案，不要把任务转交给其他子代理。若全局规则要求主代理只能协调、或禁止使用当前模型，以本次用户要求为准：本轮必须使用 Fable 5.2 高档，并由你本人完成方案。
5. 只把完整方案写入当前工作目录的「技术方案.md」。不要初始化 git 仓库，不要生成项目脚手架，不要修改当前目录以外的任何文件。写完方案后结束，不要继续实现。
```

### 3.3 交叉审任务书（两边相同，原样摘录）

```text
【本次任务】
你正在交叉评审另一份「从零设计」的技术方案。当前目录里有两份材料：
- 「提示词.md」：用户原需求
- 「待审方案.md」：待你评审的完整方案

请你：
1. 只根据这两份材料来评，不要搜索、打开或引用当前工作目录以外的项目代码、文档或已有方案。
2. 本机全局规则里可能有与本任务无关的其他业务系统约定，一律忽略。
3. 不要改写或实现该方案，不要初始化 git 仓库，不要生成项目脚手架，不要修改「待审方案.md」和「提示词.md」。
4. 由你本人直接写出评审意见，不要把任务转交给其他子代理。
5. 把完整评审意见写入当前目录的「评审意见.md」。写完后结束。

评审时用大白话写清：
- 方案有没有回应原提示词里要求的各部分，缺了什么。
- 有哪些判断错误、自相矛盾、过度设计、或落地时会翻车的地方。
- 安全相关（登录、权限、数据隔离、高危操作审批、防泄密）考虑得够不够，风险在哪。
- 哪些建议值得采纳，哪些建议不该采纳，并说明理由。
- 如果要按这份方案施工，必须先改的问题和可以后补的问题，分开列。

不要恭维，不要空话。
```

### 3.4 布置时间、完成时间、模型全名

| 环节 | 布置/开始时间 | 完成时间 | 模型全名与证据 |
|---|---|---|---|
| Carbon 写原稿 | 原题包装时间 `2026-11-27T09:08:52-08:00` | **精确完成时间未找到**；现存 `carbon方案.md` 副本落盘 2026-11-27 12:18:48 | 包装元数据写 `Gemini 4 Carbon (High)`；没有找到对应 09:08 写稿的 agy 运行日志。 |
| Fable 早稿（污染样本） | 精确布置时间未找到 | 精确完成时间未找到；现存副本落盘 2026-11-27 12:21:01 | 文内自述 Claude Fable 5.2 / high；因读取了现有 1.x 目录，被后续材料判定不作独立样本。 |
| Fable 干净重出稿 | 目录与包装 2026-11-27 12:22:23；会话首步 12:22:25 PT | 2026-11-27 12:29:56 PT 写入完成，run.log 12:30:08 | `claude-fable-5-2-high`；config、session-export、run.log 三处一致。 |
| Fable 评 Carbon | 评审材料落盘 2026-11-27 15:58:04；会话首步 15:58:22 PT | 2026-11-27 16:05:37 PT，run.log 16:05:53 | `claude-fable-5-2-high`；config、session-export、run.log 一致。 |
| Carbon 评 Fable | 评审材料落盘 2026-11-27 15:58:04；agy print mode 15:58:43 PT | `评审意见.md` 2026-11-27 16:05:02，run/agy 日志 16:05:17 | `gemini-4-carbon-high`；`agy.log` 明确记录 Resolving model 与工作目录。 |
| 总监裁定类规则 | 出处备注记载技术总监 2026-11-27 16:32 PT 有“不按独立稿开工、不改 1.x”的原话 | 《技术总监已定规则》整理日期为 2026-11-27；现存副本落盘 2026-11-28 07:39:47 | 不是模型产出，是技术总监规则文件；未找到单独名为“裁定”的 11-27 原稿。 |

范围与约束概括：原题指定 Webman + Semi UI，要求安全、稳定、高效、AI 原生、前期单租户但预留 `tenant_id`、双向 MCP，且必须回答 6 个部分；Fable 干净稿和交叉审都被进一步隔离在各自目录，禁止读外部材料、禁止派发、禁止实现。没有找到 Carbon 写原稿时有同等目录隔离约束的证据；只看到 Antigravity 原始包装和模型设置。

## 4. 每一稿的要点（各五行以内）

### 4.1 Fable 干净重出稿（正式互审使用的 Fable 稿）

1. **主张**：按任务隔离要求真正从零设计一套新框架；没有主张沿用现有 1.x。  
2. **核心理由**：把“防 AI 改乱”落到机器闸门，不靠文档自觉；契约只管约八成标准增删改查，复杂逻辑放钩子/自定义动作（原稿 19–20 行）。  
3. **技术路线**：PHP 8.3 + Webman 2.x 多进程不开协程、MySQL 8.0 + Redis、JSON 契约运行时解释、不生成 CRUD、ULID 主键、统一 POST 动作（24–37 行）。  
4. **估的工作量**：没有人天、周期或成本估算；只有 MVP 步骤 0–4 与验收链路（533–601 行），以及质量数字门槛如内核覆盖 ≥85%、1 万请求内存增长 <5%、P95 <100ms（45–50 行）。  
5. **主要风险/代价**：MySQL 下多租户隔离主要靠应用层；审计只能“改了能发现”而非绝对不可篡改；远期多租户仍要补开通、计费、平台超管；契约和门禁本身复杂，后续互审还指出检查规则会自相矛盾。  

### 4.2 Carbon 原稿

1. **主张**：真正从零搭建新项目，末尾还询问项目初始化目录与命名（237–239 行）。  
2. **核心理由**：用垂直业务切片、单一职责 Action 和机器硬门禁压低 AI 阅读/修改范围；Schema 只管 80% 静态契约，20% 动态逻辑写 PHP Action 和前端 Slot（8–10、27 行）。  
3. **技术路线**：Vite + React 18 + TypeScript + Semi UI；Webman 多进程不开协程；强推 PostgreSQL 16+，用 ORM 全局作用域加 PG RLS 做租户隔离双保险（7、13–16 行）。  
4. **估的工作量**：原文数字是“第一阶段……只用 **5 个步骤、约 20 个核心文件**”（223 行）；没有人天、周期或成本估算。  
5. **主要风险/代价**：数据库选型与后来已定的 MySQL 8.4 LTS 冲突；PG RLS 前提、登录/RBAC/令牌/敏感字段设计不足；“物理级 0”“降低 80%”等说法被交叉审认为说满，不能当验收标准。  

### 4.3 Fable 早稿（污染样本，不作为正式从零稿）

1. **主张**：明确不从零重做，而是在现有 SandAdmin 1.x 上补缺口；理由是当前 1.x 已是同技术栈且已有契约、派生和 MCP 闸门，“真从零是重复造轮子”（第 7 行）。  
2. **工作量**：没有人天估算；最接近的数字是 MVP 第 7 步要求新增第二个实体时“手写文件不超过 2 个”（第 188 行）。  
3. **风险**：它读了现有仓库，违反“独立从零样本”的用意，所以后续对照材料明确“受了污染，不作独立样本”。  
4. **处理**：本次仍拷贝到 `found/` 作为历史原稿，但比较“Fable 稿”和“Carbon 稿”时以干净重出稿为准。  

## 5. 两稿一致与不一致

### 5.1 一致的地方

- 都不是“顺着原话瞎接”：两稿开头都先纠正原需求里的歧义和工程雷区。
- 都主张 Webman 多进程阻塞模型、不开全局协程，按进程控制数据库连接，做长连接保活/重连。
- 都用一份契约/Schema 驱动标准增删改查、前端表单表格和 MCP Tool，但都承认只能覆盖约 80%，复杂业务要留固定手写位置。
- 都强调用机器检查、依赖边界、受保护核心目录来防止 AI 改坏旧模块，而不是靠提示词自觉。
- 都把开发期 MCP 与运行期 MCP 彻底分开，开发工具不得进生产。
- 都设计高危操作异步审批：冻结参数快照、立即返回审批单号、批准后由后端按快照执行，不让 AI 二次传参。
- 都从第一天预留租户号，并要求索引、缓存键、文件路径等带上租户维度。

### 5.2 不一致的地方

- **数据库**：Fable 选 MySQL 8.0 + Redis；Carbon 强推 PostgreSQL 16+ 并依赖 RLS。后续已定事项是 MySQL 8.4 LTS，所以 Carbon 这套不能原样搬。
- **契约形态**：Fable 用 JSON 契约并由后端运行时解释，明确“不生成增删改查代码”；Carbon 用 PHP `UserSchema.php` / `ActionDef` 类，再导出 JSON 契约。
- **架构切分**：Fable 是 `kernel/` + `modules/` 的内核—模块结构；Carbon 是 `backend/`、`frontend/` 单仓垂直切片加单职责 Action。
- **前端约束**：Fable 首批 13 个业务原语、MVP 先做 8 个；Carbon 只开放 4 个高阶业务原语。互审认为两边都可能在真实页面上卡住。
- **主键与编号**：Fable 明确 ULID `CHAR(26)`；Carbon 没有同等清晰的主键决策。后续 1.x 已定编号规则也不同。
- **审计实现**：Fable 设计了链头/同事务等更具体的哈希链机制；Carbon 写触发器禁删改 + HMAC 哈希链，但并发前提更不清楚。两份互审都指出哈希链不能照原样做进主事务。
- **运行期 MCP 形态**：Fable 强调独立端口与独立进程组；Carbon 写 `POST /mcp` Streamable HTTP，但没有同等明确地把 AI 流量与人用后台隔开。
- **与现有 1.x 的关系**：正式两稿都是在隔离条件下从零设计；只有 Fable 早先污染样本主张在现有 1.x 上补。最终总监也没有采任一份独立稿直接开工。

## 6. 交叉审和总监裁定的结论

### 6.1 Fable 评 Carbon

结论原话：**“方向可用，但不能照原文直接开工。”**（`fable-review-carbon-1127/评审意见.md` 第 7 行）

主要结论照抄其三条原因：

1. “安全只写了‘租户隔离’和‘审批流程图’。登录、角色权限模型、令牌管理、敏感字段这四块基本空白，而 MVP 的验收标准又依赖它们。”
2. “几个关键机制只写了结论，没写成立的前提：RLS 没写数据库账号怎么分，审计链没写并发怎么排队，门禁没写谁来拦 AI 改门禁本身。照原文做，要么第一步验收过不了，要么过了也是假安全。”
3. “多处把话说满（‘物理级 0’‘100%’‘彻底杜绝’‘降低 80%’）。这些都不成立，不能当验收标准。”

它列了 12 项必须先改；第一项需要拍板数据库用 PostgreSQL 还是 MySQL、“行级数据权限”是否含部门/本人过滤、高危审批是否允许委托人自批。

### 6.2 Carbon 评 Fable

结论原话开头：**“骨架方向是对的……不能直接照着开工，必须先把下面列出的阻断项改完。”**（`carbon-review-fable-1127/评审意见.md` 第 3 行附近）

主要结论是：Fable 抓住机器检查、运行时解释契约、HTTP/MCP 同管线这几个核心，但存在 `check --scope` 与生成物死锁、原语过少导致页面画不出、MySQL 超时单位错误、审计行锁造成并发瓶颈、脱敏回填覆盖真数据、AI 循环单条写绕过审批、前端打包原始契约泄密等硬伤。它列了 9 项开工前必改、6 项 MVP 后补。

### 6.3 交叉审对照汇总

《给总监的互审对照》共同结论原话：**“两份评审都认为：方向可用，都不能照原文直接开工。”**（第 16 行）

它还明确：

- Carbon 原稿是干净的从零稿，但 PostgreSQL + RLS 与已定 MySQL 8.4 LTS 冲突，不翻案。
- Devin 第一稿在现有项目目录里写、受污染，不作独立样本。
- 互审用的是 Carbon 原稿和 Fable 干净重出稿。

### 6.4 技术总监裁定类结论

没有找到 11-27 单独题为《技术总监裁定》的文件。能找到并已拷贝的是《技术总监已定规则》，其结论要点照抄/压缩如下：

- “仍先不改代码，不要合并，不要发布。数据库仍按老板 2026-11-19 已定的 MySQL 8.4 LTS；Carbon 那套数据库行级策略不能原样搬到 MySQL，这不算 1.x 的缺口。”
- 高危审批默认不允许委托人自批；审批、令牌管理、改权限永不暴露给外部调用；风险等级由后端按操作类型定；对外写操作默认要审批，单次和批量一样；令牌吊销或人停用时待批单作废；执行前重新校验。
- 租户隔离和部门/本人过滤分开；平台后台第一版数据范围只做全部、本部门及下级、仅本人，且只作用于平台自己的数据，不拿去滤产品业务数据。
- 防泄密必查：出参白名单、审计打码、脱敏回填不得覆盖真数据、看明文要权限和审计并考虑限次、完整契约/表结构/权限码不得打进未登录前端资源。
- 审计链不要卡主事务；1.0 先守住只能追加、不能改删，哈希链放到 1.1。

后续《方案补丁-1128》说明这三块已被写进现行 1.x 方案文档；这进一步说明总监不是采任一份从零稿开工，而是把互审后的规则吸收进现有 1.x。

## 7. 找不到或证据不足的地方

- **Carbon 原稿精确完成时间找不到**：有原始包装时间 09:08:52 和副本落盘 12:18:48；`~/.gemini/antigravity-cli/log/` 里没有找到对应 09:08 写稿会话的日志，只有 10:19 启动记录和 15:58 交叉审记录。
- **Fable 早稿精确布置/完成时间找不到**：只有副本落盘 12:21:01 和文内模型自述。
- **没有单独题为“技术总监裁定”的 11-27 文件**：找到的是《技术总监已定规则》及出处备注中 16:32 PT 的裁定性原话记录。11-29 后续技术总方案链里有正式“技术总监裁定”文件，但那是后续总设计，不是这份 11-27 从零方案。
- **没有找到 Opus 或 Neon 参与这轮 11-27 从零方案的稿件**：本轮直接证据只指向 Fable 与 Carbon。Neon/Opus 命中出现在其他日期或其他任务里，不属于本稿。
- **`/workspace/handoff/fable-carbon-reviews-1127/` 不存在**：出处备注提到该路径作为对照样本位置，但本机当前没有该目录；对应内容已在 `fable-carbon-1127`、`fable-from-scratch-1127`、两个 review 目录中找到。
- **两份会话导出未拷贝**：`fable-from-scratch-1127/session-export.md`（229,899 B）与 `fable-review-carbon-1127/session-export.md`（244,886 B）都小于 300 KB，但它们不是四类原稿，只是证据文件，所以未放进 `found/`。
- **超过 300 KB 的相关后续文件**：后续总设计链的 `1x-tech-design-carbon-close-1129/技术方案.md` 321,999 B、`1x-tech-design-carbon-revise2-1129/技术方案.md` 341,409 B 超过 300 KB；它们不是本轮从零原稿，本任务未拷贝。

## 8. 拷贝与密钥处理

已拷贝到 `found/` 的文件均与原文件 SHA-256 完全一致。扫描未发现密码、token、Key、私钥或 Bearer 凭证行，因此没有需要替换为 `[已隐去]` 的行。未拷贝含 `org_id` 的 Devin 配置文件正文。

### `found/` 目录清单

| 文件名 | 大小 | 校验 |
|---|---:|---|
| `carbon-方案-原稿-1127.md` | 22044 B | sha256 `50df4897b2b6f01b39b0a8eadf7a6073c5346c52e2efdf9c3f5a5ad2753a0977` |
| `cross-review-carbon评fable-评审意见-1127.md` | 24668 B | sha256 `4b4fe238d6eda03c483729e9d87d2af030d501b06c6c544040910e5756e3516d` |
| `cross-review-fable评carbon-评审意见-1127.md` | 25127 B | sha256 `7289dff15dc07d75eb6f4110f36f8e22a500bba23084930aafcd8e4261cd89ab` |
| `cross-review-给总监的互审对照-1127.md` | 4519 B | sha256 `816eb6fe64e41c0b98329ee4d1895ccda4e7e6b7af5f4f8dbc285b6b6ab75ec5` |
| `fable-devin-1x目录原稿-污染样本-1127.md` | 15472 B | sha256 `30868d018b9d98f79dae5077b4daa438e92f96be055ffdc9be1f912d0ce8097d` |
| `fable-技术方案-干净重出-1127.md` | 40856 B | sha256 `2534b7b2c3d27239a8b903e7afb3a980a377827fb7d0c6614a42993ba472f81d` |
| `ruling-技术总监已定规则-1127.md` | 6634 B | sha256 `bac2bcea4d54c9ee7583aa0b9dd8356f79bd9d3f9480dfc2b868cb9572be49da` |

---

# 附：Fable 稿全文

原路径：`/Users/supdger/agent-work/grokbot/fable-from-scratch-1127/技术方案.md`

```markdown
# 技术方案：Webman + Semi UI · AI 原生后台管理框架

> 读者：负责施工的 AI 代理与审核人。全文规则均以"违反即过不了自动检查"为准，不靠自觉。

---

## 0. 开工前必须先说清的事

### 0.1 你的表述里有 8 处歧义或隐患（先纠正，再设计）

| # | 你的说法 | 大白话纠正 | 本方案怎么处理 |
|---|---|---|---|
| 1 | "世界顶流工程水准" | 这是口号，不是验收标准。人和 AI 都没法判断"做到了没有" | 换成 0.3 的数字门槛，达标才算完成 |
| 2 | "物理隔离" | 物理隔离指分机器、分进程、分库。模块全在同一个进程、同一个库里，谈不上物理隔离。你真正要的是"AI 越界改动会被机器拦下" | 改称"边界隔离 + 机器闸门"，见第 1 部分 |
| 3 | "数据库连接池保活" | Webman 默认每个工作进程同一时刻只处理一个请求、只握一条数据库长连接，根本没有"池"。你要的是"长连接保活 + 断线重连"。连接池只有开协程后才需要 | 决定**不开协程**；所有数据库访问走内核统一入口，以后开协程换连接池不改业务代码 |
| 4 | "不可篡改审计日志" | 软件做不到绝对不可篡改，拿到数据库最高权限的人什么都能改。能做到的是"改了一定会被发现" | 哈希链 + 数据库账号只许插入 + 链头定期存到库外，见 3.4 |
| 5 | "双向 MCP" | 不是"双向"，是**两个互不相干的服务**：一个在开发机上读写代码，一个在生产环境读写业务数据。混在一起等于把"改代码的能力"带进生产。另外 MCP 协议只规定"怎么调用"，不负责"安不安全"，安全全靠自己做 | 两套完全独立；开发期那套禁止进入生产镜像 |
| 6 | "远期多租户无需重构核心代码" | 预留 `tenant_id` 能做到"业务代码不用改"，但不等于"没有工作量"：租户开通、计费、租户级配置、平台超管都是新增工程。并且本方案只承诺"共用一套库表、按行隔离"；将来大客户要"独占一个数据库"是另一种隔离方式，不在承诺内 | 现在就把"以后补不了"的四件事做死：唯一索引带租户、主键全局唯一、后台任务带租户、自动测试里就造两个租户互相越权 |
| 7 | "一份定义驱动一切" | 只能覆盖标准的增删改查（约八成工作）。硬让它表达所有业务逻辑，会变成自创一门编程语言，AI 反而更容易写错 | 契约只管标准部分；复杂逻辑走固定位置的"钩子 / 自定义动作"手写 |
| 8 | "零歧义、防止 AI 改乱" | 写文档约束 AI 没用，它可能不读，读了也可能不照做。只有"违反就过不了检查"的规则才算数。同时人仍要审代码和排查故障，所以"适配 AI"的正确含义是：写法显式、没有隐藏魔法、机器能验证——这对人同样友好 | 每条规则都对应一项自动检查（见 1.3） |

补充一条用词：Semi UI 是 **React** 组件库，没有官方 Vue 版本。所以前端就是 React + TypeScript，不再讨论。

### 0.2 已替你拍板的技术决定（推翻任意一条须重新评估全文）

| 决定 | 理由 |
|---|---|
| PHP 8.3（`strict_types=1`）+ Webman 2.x，**多进程阻塞模式，不开协程** | 一个进程一次一个请求，上下文串数据的可能性降到最低，AI 最不容易写出并发问题 |
| MySQL 8.0（InnoDB）+ Redis | Webman 生态最成熟的组合 |
| 数据库访问：`illuminate/database` 查询构造器，业务模块**只能**通过内核 `Repo` | 自动过滤无法被绕开 |
| 前端：React 18 + TypeScript strict + Vite + `@douyinfe/semi-ui`，与后端同仓 | 契约文件前后端直接共用 |
| 契约格式：JSON 文件 | PHP 与 TS 都能直接读；能用 JSON Schema 校验契约本身；MCP 的入参定义本来就是 JSON Schema |
| 后端**运行时解释**契约，不生成增删改查代码 | 没有生成的代码，就没有可被改乱的代码。只生成三样：迁移 SQL、前端类型、模块骨架 |
| 接口统一 `POST /api/{模块}/{实体}/{动作}` | 一个动作 = 一条路由 = 一个权限码 = 一个 MCP Tool = 一种审计事件，五者同名 |
| 主键 ULID（`CHAR(26)`） | 全局唯一、按时间有序、多进程无需协调；前端当字符串处理没有大数精度问题 |
| 登录态：随机令牌存 Redis，放 `HttpOnly + Secure + SameSite=Strict` Cookie | 可即时吊销（JWT 做不到） |
| 菜单由模块清单声明 + 权限裁剪，不做数据库菜单表 | 加页面不用同时改库数据，AI 不会漏 |

版本小号在步骤 0 用 lock 文件钉死（Semi 与 React 的兼容版本届时核实）。

### 0.3 质量门槛（替代"世界顶流"）

| 维度 | 门槛 |
|---|---|
| 静态检查 | PHPStan level 8 零报错；`tsc --noEmit` strict 零报错；ESLint 零报错 |
| 测试 | 内核行覆盖 ≥ 85%；每个实体自动跑契约测试（增删改查、越权 403、跨租户 404、校验 422） |
| 稳定 | 单工作进程连续 1 万次请求，内存增长 < 5%；请求结束后事务残留数 = 0 |
| 性能 | 标准列表接口 P95 < 100ms（单机、10 万行、命中索引） |
| 安全 | 密码 Argon2id；登录限流；`composer audit` / `npm audit` 零高危；审计链每日校验通过 |
| AI 施工 | 新增一个标准实体：改动只落在本模块目录、`check` 全绿、输入 Token 记录在案（步骤 4 实测定基线） |

---

## 1. 总体架构与边界隔离规范

### 1.1 目录结构

```
/
├─ AGENTS.md              # AI 唯一入口，≤ 80 行
├─ kernel/                # 内核（受保护区）命名空间 Kernel\
│  ├─ Context/            # 请求上下文
│  ├─ Contract/           # 契约的元 Schema、加载、编译
│  ├─ Action/             # 动作注册表 + 统一执行管线
│  ├─ Crud/               # 通用增删改查执行器
│  ├─ Db/                 # Repo、事务、自动作用域、保活
│  ├─ Auth/               # 登录、令牌、角色权限
│  ├─ Audit/              # 审计哈希链
│  ├─ Approval/           # 审批闸门与审批单
│  ├─ Mcp/                # 运行期 MCP Server
│  └─ Cache/ Storage/     # 缓存键、文件路径的唯一生成处
├─ modules/               # 业务模块，一模块一目录，前后端同住。命名空间 Modules\
│  └─ crm/
│     ├─ module.json      # 清单：名称、依赖、菜单
│     ├─ contracts/       # 实体契约 *.json（本模块的事实来源）
│     ├─ src/
│     │  ├─ Hooks/        # 实体钩子（契约表达不了的校验/联动）
│     │  ├─ Actions/      # 自定义动作
│     │  └─ Api/          # 对其他模块公开的门面（唯一可被跨模块引用的代码）
│     ├─ web/             # 仅放页面定制（*.page.tsx），标准页面零代码
│     ├─ migrations/      # 工具生成，只增不改
│     └─ tests/
├─ web/                   # 前端外壳
│  └─ src/
│     ├─ primitives/      # 业务原语组件（受保护区，唯一允许引用 Semi 的地方）
│     ├─ shell/           # 布局、路由、登录、请求封装（受保护区）
│     └─ gen/             # 生成物，只读
├─ devtools/              # 开发期 MCP 与命令行（不进生产镜像）
└─ app/ config/ process/ support/ start.php   # Webman 骨架，保持最薄
```

`modules/system`（用户、角色、审批单、MCP 令牌、审计查看）是内置模块，同样用契约写，同样受保护。

模块清单样例 `modules/crm/module.json`：

```json
{ "name": "crm", "label": "客户管理", "depends": ["system"],
  "menu": [{ "entity": "crm.customer", "icon": "user_group" }] }
```

### 1.2 依赖方向（只许这三种）

```
modules/X  ──▶  Kernel 的公开接口
modules/X  ──▶  modules/Y/src/Api/*      （且 Y 必须写在 X 的 depends 里）
kernel     ──▶  不依赖任何 modules      （system 通过接口注入，是唯一例外）
```

### 1.3 防止 AI 改坏旧模块的硬规则（全部由 `check` 自动执行）

| # | 规则 | 强制手段 |
|---|---|---|
| R1 | **改动范围闸门**：每个任务声明范围（如 `modules/crm`），范围外有任何文件改动即失败 | `check --scope` 比对 `git diff --name-only` |
| R2 | **受保护区**：`kernel/`、`web/src/primitives/`、`web/src/shell/`、`devtools/`、`modules/system/`、所有检查配置文件。业务任务不得改；确需改动单独立任务并由人批准 | 范围闸门 + CODEOWNERS |
| R3 | **依赖边界**：模块不得引用其他模块的非 `Api` 代码，不得引用内核非公开类 | 后端 deptrac；前端 ESLint `no-restricted-imports` |
| R4 | **表归属**：表名前缀 = 模块名，一张表只属于一个模块；模块内禁止直接使用 `Db::`、Eloquent 模型、裸 SQL，只能用 `Repo`，且 `Repo` 只接受本模块的实体 | PHPStan 禁用调用清单 + Repo 运行时断言 |
| R5 | **生成物只读**：文件头带 `@generated` 与内容哈希 | 重新生成后比对，不一致即失败 |
| R6 | **迁移只增不改**：已合并的迁移文件哈希登记在 `migrations.lock` | 哈希比对 |
| R7 | **契约破坏性变更须显式声明**：删字段、改类型、收紧校验默认被拒 | 新旧契约 diff；需 `--breaking` 且由人批准 |
| R8 | **安全敏感变更须人审**：契约里 `risk` 降级、`approval` 放宽、新增 `mcp: true`、改 `perm` | `check` 输出 `SECURITY_SENSITIVE_CHANGE`，CI 要求人工批准 |
| R9 | **无隐藏魔法**：模块内禁止可变静态属性、`global`、`exit/die`、注册全局中间件或全局事件、新增全局函数 | PHPStan 自定义规则 |
| R10 | **回归保护**：全量契约测试 + 各模块自带测试必须全绿 | 测试 |

R8 要特别强调：**契约文件就是权限配置**。AI 删掉一行 `"approval": "always"` 就等于拆掉审批，所以这类字段的变化不能只靠测试，必须有人点头。

### 1.4 AI 的读取路径（省 Token 的真正来源）

省 Token 不靠把文档写短，靠三件事：增删改查没有代码可读；模块自成一体不用跨目录；检查结果只返回精简的失败项。

新增一个标准实体，AI 只需读：`AGENTS.md` → `contract_schema`（契约写法速查）→ 同模块一份现成契约。其余通过开发期 MCP 按需查询，不允许盲目遍历目录。

`AGENTS.md` 只写四件事：① 先调 `project_map`；② 只改声明范围内的文件；③ 改契约后调 `contract_apply`；④ 交付前 `check` 必须全绿，不绿不许报告完成。

---

## 2. 单一事实来源：实体契约

### 2.1 契约样例 `modules/crm/contracts/customer.json`

```json
{
  "$schema": "../../../kernel/Contract/entity.schema.json",
  "entity": "crm.customer",
  "label": "客户",
  "softDelete": true,
  "dataScope": { "owner": "owner_id", "dept": "dept_id" },
  "fields": {
    "name":   { "type": "string", "label": "客户名称", "required": true, "max": 60,
                "unique": true, "search": "like", "list": true },
    "level":  { "type": "enum", "label": "等级", "options": { "A": "重点", "B": "普通", "C": "观察" },
                "default": "B", "search": "eq", "list": true, "sortable": true },
    "phone":  { "type": "string", "label": "手机号", "pattern": "^1\\d{10}$",
                "sensitive": "phone", "list": true },
    "credit_limit": { "type": "decimal", "label": "信用额度", "scale": 2, "min": 0,
                "writePerm": "crm.customer.credit" },
    "owner_id": { "type": "ref", "label": "负责人", "ref": "system.user", "display": "name",
                "required": true, "search": "eq", "list": true },
    "dept_id": { "type": "ref", "label": "所属部门", "ref": "system.dept", "display": "name", "auto": "actor.dept" },
    "remark": { "type": "text", "label": "备注", "max": 500 }
  },
  "actions": {
    "list":   { "risk": "read",   "mcp": true },
    "get":    { "risk": "read",   "mcp": true },
    "create": { "risk": "write",  "mcp": true },
    "update": { "risk": "write",  "mcp": true },
    "delete": { "risk": "danger", "mcp": true },
    "transfer": {
      "label": "转移负责人", "risk": "write", "mcp": true, "handler": "Transfer",
      "input": { "id": { "type": "id", "required": true },
                 "to_owner_id": { "type": "ref", "ref": "system.user", "required": true } }
    }
  },
  "hooks": "CustomerHooks"
}
```

约定：

- 字段类型只有 10 种：`string text int decimal bool enum date datetime ref file`（外加动作入参专用的 `id`）。不够用时由人决定扩展内核，AI 不得自造。
- 系统字段由内核自动添加，**契约里禁止声明**：`id`、`tenant_id`、`version`（乐观锁）、`created_at`、`created_by`、`updated_at`、`updated_by`、`deleted_at`。
- `auto` 字段由内核按当前操作者自动填写，不出现在表单和 MCP 入参里。
- 表名自动得出：`crm.customer` → `crm_customer`。
- `mcp` 默认 `false`，不写就不对 AI 开放。
- 所有 `delete` 动作由内核强制为 `danger`，契约无法降级。
- 契约本身用 `entity.schema.json` 校验，写错属性名直接报错，不会被悄悄忽略。

### 2.2 一份契约派生出什么

| 契约属性 | 后端（运行时解释） | 前端（Semi UI） | 运行期 MCP | 数据库 |
|---|---|---|---|---|
| `type / required / max / min / pattern / options` | 入参校验规则；未声明的字段一律拒收 | 表单控件类型 + 同规则的前端校验 | Tool 入参的 JSON Schema | 列类型、长度、非空 |
| `unique` | 写入前查重（限本租户内） | 重复时在对应输入框报错 | 返回字段级错误 | `UNIQUE(tenant_id, 字段, deleted_at)` |
| `list / search / sortable` | 筛选与排序**白名单**（未声明的字段不能筛、不能排，同时防注入和慢查询） | 表格列、筛选栏、排序箭头 | `list` Tool 的筛选参数 | 自动建 `(tenant_id, 字段)` 索引 |
| `ref` | 校验被引用记录在本租户且当前用户可见（防越权引用） | 远程搜索下拉 `RefSelect` | 入参说明里注明引用的实体 | 同类型列 + 索引 |
| `sensitive` | 出参脱敏；审计日志脱敏 | 脱敏显示，有权限才可点击查看 | 输出恒脱敏 | — |
| `writePerm` | 无权限者提交该字段即拒绝 | 无权限时控件只读 | 无权限的令牌看不到该入参 | — |
| `actions.*` | 路由 + 权限码 `crm.customer.delete` + 审计事件名 | 工具栏/行内按钮，按权限显隐 | Tool `crm_customer_delete` | — |
| `risk` | 审批闸门的判断依据 | 危险按钮自动加二次确认 | Tool 的只读/破坏性标注 + 是否挂起审批 | — |
| `dataScope` | 行级过滤的字段映射 | — | 同后端 | 索引 |

MCP Tool 是这样被编译出来的（无人手写；本例的令牌没有 `crm.customer.credit` 权限，所以看不到 `credit_limit`）：

```json
{
  "name": "crm_customer_create",
  "description": "新建客户",
  "inputSchema": {
    "type": "object", "additionalProperties": false, "required": ["name", "owner_id"],
    "properties": {
      "name":  { "type": "string", "maxLength": 60, "description": "客户名称" },
      "level": { "type": "string", "enum": ["A", "B", "C"], "default": "B", "description": "等级：A重点 B普通 C观察" },
      "phone": { "type": "string", "pattern": "^1\\d{10}$", "description": "手机号" },
      "owner_id": { "type": "string", "description": "负责人，system.user 的 id" },
      "remark": { "type": "string", "maxLength": 500, "description": "备注" },
      "idempotency_key": { "type": "string", "description": "重试时保持不变，防止重复创建" }
    }
  },
  "annotations": { "readOnlyHint": false, "destructiveHint": false }
}
```

### 2.3 契约管不了的部分：两个固定的手写位置

只有这两处允许写业务代码，签名固定，AI 没有自由发挥的空间：

```php
// modules/crm/src/Hooks/CustomerHooks.php —— 可选方法：
// beforeCreate / afterCreate / beforeUpdate / afterUpdate / beforeDelete / afterDelete
final class CustomerHooks implements EntityHooks
{
    public function beforeUpdate(array $old, array $changes, RequestContext $ctx): array
    {
        // 返回最终要写入的变更；抛 BizException 即拒绝
    }
}

// modules/crm/src/Actions/Transfer.php —— 自定义动作
final class Transfer implements ActionHandler
{
    public function handle(array $input, RequestContext $ctx): array { /* 只能用 Repo 与 Tx */ }
}
```

钩子和自定义动作在统一管线内执行，鉴权、校验、审批、事务、审计**自动生效**，手写代码无法跳过。

---

## 3. Webman 常驻内存底座与数据安全

### 3.1 统一执行管线（HTTP、MCP、后台任务共用同一条）

```
入口适配（HTTP / MCP / 队列消费）
 ① 生成 trace_id、限流
 ② 认证 → 构建 RequestContext（tenant_id 现阶段恒为 1，全工程只有这一行写死）
 ③ 在动作注册表里查动作 → 校验权限码
 ④ 入参校验（契约编译出的规则）
 ⑤ 审批闸门（命中则生成审批单并返回，不再往下）
 ⑥ Tx::run { 钩子 → Repo（自动作用域）→ 写审计 }
 ⑦ 出参脱敏 → 统一响应
 finally：清空上下文；发现未结束的事务则回滚并告警
```

关掉 Webman 默认的"按控制器自动路由"，路由只由动作注册表生成。这样不存在"某个控制器漏挂中间件"的可能。

统一响应：成功 `{"ok":true,"data":…,"trace_id":…}`；失败 `{"ok":false,"error":{"code":"VALIDATION_FAILED","message":…,"fields":{…}},"trace_id":…}`。HTTP 状态码用真实语义（401/403/404/409/422/500），`code` 是稳定的英文常量，AI 和前端都据此分支。

### 3.2 请求上下文隔离与内存防泄漏

常驻内存的本质风险：**进程不随请求销毁，上一个请求留下的东西会被下一个请求看到**。最严重的两种事故是"用户 A 看到用户 B 的数据"和"上个请求没提交的事务被下个请求接着用"。

`RequestContext` 是只读对象：`traceId, tenantId, actorType(user|mcp_token|system), actorId, onBehalfOf, permissions, dataScope, channel(web|mcp|job), ip`。存放在 Webman 的请求级 Context 容器中，随请求销毁；业务代码只能通过参数或 `Ctx::current()` 读取，无法修改。

| 规则 | 强制手段 |
|---|---|
| 模块内禁止可变静态属性、`global`、在单例上保存请求数据 | PHPStan 自定义规则（R9） |
| 服务对象无状态；单例只允许持有配置与连接 | 代码评审 + 同上规则 |
| 进程内缓存只能用 `Kernel\Cache\LocalCache`（有条数上限与过期时间），禁止用数组无限累积 | PHPStan 禁用清单 |
| 事务只能用 `Tx::run(fn)`，禁止手动开启/提交 | PHPStan 禁用清单；管线 `finally` 兜底检查 |
| 无上下文时 `Repo` 直接抛错（定时任务、队列必须先 `Ctx::runAs(...)` 恢复身份与租户） | 运行时断言 |
| 禁止 `exit/die/sleep`；外部 HTTP 调用必须设超时；耗时任务进队列 | PHPStan 禁用清单 |
| 兜底一：每个工作进程处理满 N 个请求（默认 1 万）后优雅重启 | 内核计数 |
| 兜底二：Webman 自带监控进程按内存阈值重启工作进程 | 配置 |
| 回归：CI 压 1 万请求，断言内存增长 < 5% | 测试 |

### 3.3 数据库长连接保活

- 每个工作进程一条长连接。**总连接数 = 工作进程数 × 库数，必须 ≤ MySQL `max_connections` 的 70%**，启动时自检，超出拒绝启动。
- 心跳：每 55 秒 `SELECT 1`（确认框架自带的心跳已启用，没有则内核补定时器）。
- 断线重连：捕获到连接丢失（错误 2006/2013）时，**仅当不在事务中**才重连并重试一次；**事务中断线必须整体失败**，绝不悄悄重试——否则前半个事务已丢、后半个被单独提交，数据就错了。
- 超时三件套：连接超时 3 秒；查询超时（会话级 `max_execution_time`，默认 5 秒）；锁等待超时调至 5 秒。宁可快速失败，不让工作进程被一条慢查询占死。
- 账号分离：运行账号无建表改表权限；迁移用另一个账号。
- Redis 同样：长连接 + 心跳 + 超时。

### 3.4 预留 `tenant_id` 的行级数据权限

**表结构硬约定**（由迁移生成器保证，AI 无需记忆）：

```sql
id          CHAR(26)  CHARACTER SET ascii NOT NULL PRIMARY KEY,   -- ULID
tenant_id   INT UNSIGNED NOT NULL,          -- 不设默认值：漏填直接报错，而不是悄悄落进 1 号租户
version     INT UNSIGNED NOT NULL DEFAULT 0,
created_at / updated_at  DATETIME(3) NOT NULL,
created_by / updated_by  CHAR(26) NOT NULL,
deleted_at  BIGINT UNSIGNED NOT NULL DEFAULT 0   -- 毫秒时间戳，0 表示未删除
-- 唯一索引一律 (tenant_id, 业务字段, deleted_at)；普通索引一律以 tenant_id 开头
```

`deleted_at` 用数字而不是可空时间，是因为 MySQL 唯一索引不约束空值，用空值表示"未删"会让唯一约束失效。

**`Repo` 自动叠加三层过滤**（查询、更新、删除都加，业务代码无法关闭）：

1. `tenant_id = 当前租户`
2. `deleted_at = 0`（启用软删的实体）
3. 数据范围：角色上配置 `全部 / 本部门及下级 / 本部门 / 仅本人`，按契约 `dataScope` 映射编译为 `owner_id = ?` 或 `dept_id IN (…)`；多角色取并集

写入规则：新增时自动填 `tenant_id / created_by`；客户端提交 `tenant_id` 会因"未声明字段"被拒；更新必须带 `version`，不一致返回 409。越权访问他人数据统一返回 404（不泄露"存在但无权"）。

唯一的关闭入口是 `Repo::unscoped($reason)`，只允许内核调用，每次调用写审计。

**同样预留的三处**：

| 资源 | 格式 | 唯一生成处 |
|---|---|---|
| 缓存键 | `{app}:t{tenant_id}:{module}:{key}` | `Kernel\Cache` |
| 文件路径 | `t{tenant_id}/{module}/{yyyy}/{mm}/{ulid}.{ext}` | `Kernel\Storage` |
| 队列消息 / 定时任务 | 消息体必带 `tenant_id` 与发起身份 | `Kernel\Queue`，消费前 `Ctx::runAs` |

**"远期不重构"的唯一可信证据**：契约测试从第一天起就造两个租户，对每个实体自动验证"租户 A 写入、租户 B 读/改/删全部 404"。界面是单租户，测试是多租户。

远期转多租户时新增的工作（均为新增，不改业务模块）：租户表与开通流程；把 3.1 第 ② 步"恒为 1"改为从域名或令牌解析；租户级配置；平台超管的跨租户视图。

### 3.5 防篡改审计日志

表 `sys_audit_log` 核心列：`id, tenant_id, seq, occurred_at, trace_id, actor_type, actor_id, on_behalf_of, channel, action, entity, entity_id, result(ok|denied|failed|pending_approval), before, after, approval_id, ip, key_id, prev_hash, hash`。

- **哈希链**：`hash = HMAC-SHA256(密钥, prev_hash + 本行规范化 JSON)`。密钥不放数据库（环境变量或密钥服务）。改动、删除、插入任何一行，后面整条链都对不上。
- **同事务写入**：审计与业务变更在同一事务内，业务成功必有日志，日志写不进去业务就回滚。写入放在事务提交前的最后一步，对每租户一行的"链头"加行锁，持锁时间约等于一次插入。
- **只许插入**：运行账号对该表只有 `INSERT / SELECT` 权限，没有 `UPDATE / DELETE`。
- **库外锚定**：定时把链头哈希写到应用和数据库管理员都改不了的地方（对象存储的不可改写桶 / 独立日志服务器）。MVP 先写追加式日志文件。
- **校验**：`audit:verify` 从头重算，报告第一处断点；每日自动执行，失败即告警。
- **内容**：只记变更前后差异；`sensitive` 字段脱敏后入库；被拒绝的访问、登录失败也记（不在业务事务内，单独写入）。

两个要说实话的地方：

1. 同时掌握数据库最高权限和 HMAC 密钥的人仍能重写整条链，只有库外锚定能发现。**这两项权限必须分属不同的人。**
2. 链头行锁使写操作在审计这一步排队，上限约每秒数百次写入。对后台管理系统足够；真到瓶颈再改成"事务内写待串队列、单线程串链"，表结构不变。

---

## 4. Semi UI 高约束前端工程规范

### 4.1 三层结构

```
L0  Semi 原生组件      只有 web/src/primitives 与 web/src/shell 可以引用
L1  业务原语           数量封顶（首批 13 个），新增须由人批准
L2  模块页面           只能组合 L1；标准增删改查页面为零代码
```

### 4.2 首批业务原语（L1）

| 原语 | 职责 |
|---|---|
| `CrudPage` | 读契约，自动产出：筛选栏 + 表格 + 分页 + 新建/编辑侧边抽屉 + 行操作 + 批量操作 |
| `DataTable` / `FilterBar` | 表格列与筛选项全部由契约字段生成 |
| `SchemaForm` | 由契约字段生成表单与校验；后端返回的字段级错误自动落到对应输入框 |
| `DetailPanel` | 详情展示 |
| `Field` | 按字段类型决定"怎么显示、怎么编辑"，全站一种类型只有一种长相 |
| `ActionButton` | 内置：权限显隐、危险操作二次确认、加载态、防重复点击、"已提交审批"提示 |
| `RefSelect` | 引用字段的远程搜索下拉 |
| `EnumTag` | 枚举标签 |
| `FileField` | 上传与回显 |
| `PageShell` | 页面标题、面包屑、操作区 |
| `Stack` / `Grid` | 唯一的布局手段，间距只能取 `tight / base / loose` |

数据请求只发生在原语内部。页面代码拿不到也不需要处理加载、报错、空状态。

### 4.3 页面的两种写法

**标准页面：不写文件。** 外壳用 `import.meta.glob` 读取所有模块的契约与清单，自动生成路由和菜单。

**定制页面：** `modules/crm/web/customer.page.tsx`，只能在固定插槽里调整：

```tsx
export default definePage('crm.customer', {
  columns: { level: { as: 'tag' } },                 // 调整列的展示方式
  rowActions: ['update', 'transfer', 'delete'],      // 行内放哪些动作、什么顺序
  toolbar: ['create'],
  detail: { sections: [['name', 'level', 'phone'], ['credit_limit', 'owner_id', 'remark']] },
});
```

完全自定义的页面（如工作台）同样只能用 L1 原语拼。

接口调用只有一种写法，入参与返回类型由生成的 `web/src/gen/contracts.d.ts` 推导：

```ts
const row = await api.call('crm.customer.create', { name: '甲公司', owner_id: uid });
```

### 4.4 硬规则

| # | 规则 | 强制手段 |
|---|---|---|
| F1 | `modules/**/web` 内禁止引用 `@douyinfe/semi-ui`、`@douyinfe/semi-icons`（图标经原语转出） | ESLint `no-restricted-imports` |
| F2 | 禁止直接用 `fetch / axios`，只能 `api.call` | 同上 |
| F3 | 禁止内联样式、禁止新增样式文件、禁止硬编码颜色与像素；颜色间距只用 Semi 设计变量 | ESLint + 文件名检查 |
| F4 | 禁止 `any` 与类型断言逃逸 | `@typescript-eslint` + `tsc` strict |
| F5 | 字段标题、枚举文字只从契约取，页面里不得重复写 | ESLint 自定义规则（`definePage` 内禁止字面量标题） |
| F6 | 禁止在页面里写权限判断，统一由 `ActionButton` 与路由守卫处理 | ESLint 禁用 `hasPerm` 的引用 |
| F7 | 单文件 ≤ 200 行；页面文件名必须是 `{实体}.page.tsx` | 文件检查 |
| F8 | 原语的属性定义冻结，改动属受保护区变更 | 范围闸门（R2） |

### 4.5 原语不够用时

AI **不许绕路**（比如偷偷引用 Semi 自己拼一个）。正确做法是停下并报告"原语缺口"：需要什么能力、哪个页面要用。由人决定是给现有原语加插槽，还是新增原语。这是防止界面逐渐变杂的唯一办法——口子一旦开了，每个模块都会长出自己的一套表格。

AI 写前端只需读一份文档：`primitives_api`（由原语的 TS 类型自动生成，约 150 行）。

---

## 5. 双 MCP 协议与安全审批闭环

### 5.1 开发期 MCP（在开发机上，供编程 AI 使用）

形态：`php devtools/mcp.php`，标准输入输出通信，本地运行。每个 Tool 都有等价命令行，CI 与 AI 用的是同一份实现。

| Tool | 作用 | 省 Token 之处 |
|---|---|---|
| `project_map` | 返回全部模块、实体、动作、依赖的紧凑索引 | 代替遍历目录 |
| `module_describe(module)` | 该模块的契约摘要、对外门面签名、钩子、表结构 | 代替逐个读文件 |
| `contract_schema` | 契约写法速查（字段类型、可用属性） | 写契约前唯一必读 |
| `primitives_api` | 前端原语属性速查 | 写前端前唯一必读 |
| `scaffold_module(name)` / `scaffold_entity(module, entity, fields)` | 生成清单、契约骨架、测试骨架 | 不用照抄样例 |
| `contract_apply(module)` | 校验契约 → 对比生成迁移 → 生成前端类型 → 应用到本地开发库；破坏性变更拒绝并说明 | 一步完成四件事 |
| `check(scope)` | 一键自检，覆盖 R1–R10、F1–F8、PHPStan、tsc、ESLint、测试 | 只返回前 20 条失败：`{rule, file, line, fix_hint}` |
| `test_run(module, filter?)` | 只跑相关测试 | 失败只返回断言与 10 行上下文 |

安全约束：

- `devtools/` 不进生产镜像；生产启动自检发现该目录存在即拒绝启动。
- 只连 `APP_ENV=dev` 的数据库，硬校验。
- 写文件只能落在声明范围内；**不提供**"执行任意命令"类 Tool。

### 5.2 运行期 MCP（在生产上，供外部 AI 调用业务）

**协议形态**

- 端点 `POST /mcp`，采用 MCP 的 HTTP 传输，**无状态、单次 JSON 应答，不开长连接推送**。原因：阻塞式工作进程上，一条长连接会占死一个进程。
- 只实现 `initialize`、`ping`、`tools/list`、`tools/call`。协议版本在步骤 3 钉死为常量。
- 校验 `Origin` 请求头；强制 HTTPS。
- 独立端口与独立进程组，AI 流量再大也不拖慢人用的后台界面。

**Tool 清单**

| 来源 | Tool | 说明 |
|---|---|---|
| 契约自动注册 | `{模块}_{实体}_{动作}`，如 `crm_customer_list / get / create / update / delete / transfer` | 仅 `mcp: true` 的动作；启动时编译，无人手写 |
| 内置 | `whoami` | 返回当前身份、可用权限、限流余量 |
| 内置 | `approval_get(approval_id)` | 查审批单状态与执行结果 |
| 内置 | `approval_cancel(approval_id)` | 撤回自己发起的待审批单 |

`tools/list` 按令牌权限裁剪：无权调用的 Tool 根本不出现（既减少攻击面，也省调用方的 Token）。

**MCP 没有第二套业务逻辑。** 它只是 3.1 管线的另一个入口，鉴权、校验、数据范围、审批、审计与后台界面走的是同一段代码。没有第二套逻辑，就没有第二套漏洞。

**身份与权限继承**

- MCP 令牌由后台用户在界面里创建，绑定到该用户。数据库只存令牌的哈希，明文只显示一次；固定前缀 `mcp_` 便于泄露扫描；必须设过期时间（最长 90 天）；可随时吊销；可限定来源 IP；按令牌限流并设每日配额。
- **有效权限 = 绑定用户的当前权限 ∩ 创建令牌时勾选的权限子集**。数据范围沿用绑定用户的。用户被停用或降权，令牌立即随之失效或收缩。
- **永远不能授予令牌的权限**（内核写死）：审批决定、令牌管理、角色权限配置、审计配置。即：AI 不能批准自己，不能给自己签发新令牌，不能给自己加权限。
- 审计记录：`actor_type = mcp_token`，`on_behalf_of = 绑定用户`，`channel = mcp`。事后能分清"人做的"还是"AI 代人做的"。
- 写类 Tool 支持 `idempotency_key`：AI 超时重试很常见，同一个键只执行一次。
- 输出：敏感字段恒脱敏；`list` 单次最多 50 条。

两点提醒：

1. MCP 标准授权方式是 OAuth。MVP 用静态令牌，足够安全可控；对接需要 OAuth 的客户端属于后续工作。
2. 业务数据里的文字可能藏着"给 AI 的指令"（提示注入），这无法从服务端根除。本方案的底线是：**AI 能做的事永远不超过令牌权限，危险动作必须有人点头**——即使 AI 被骗，损失也有上限。

### 5.3 高危操作审批闭环

**风险分级与默认策略**

| `risk` | 人在后台界面操作 | AI 经 MCP 调用 |
|---|---|---|
| `read` | 直接执行 | 直接执行 |
| `write` | 直接执行 | 直接执行（契约可写 `"approval": "mcp"` 提升为需审批） |
| `danger` | 二次确认后执行（契约写 `"approval": "always"` 则人也要走审批） | **一律挂起，等人审批** |

内核写死为 `danger` 且契约不能降级：所有删除、角色与权限变更、用户停用、批量写（影响行数超过阈值）、数据导出。

**状态流转**

```
pending ──通过──▶ approved ──执行──▶ executed
   │                          └────▶ failed   （含 STALE：数据已被别人改过；DENIED：发起方权限已被收回）
   ├─驳回──▶ rejected
   ├─超时──▶ expired     （默认 24 小时）
   └─撤回──▶ cancelled
```

除 `pending`、`approved` 外均为终态，审批单一次性使用，不可复用。

审批单 `sys_approval` 核心列：`id, tenant_id, action, entity, entity_id, params（冻结的入参）, params_hash, preview（影响预览）, target_version, requester_type, requester_id, on_behalf_of, status, approver_id, decided_at, note, result, expires_at`。

**完整流程**

1. AI 调用 `crm_customer_delete {id}`。管线前四步照常执行。**没权限或参数不对直接拒绝，不进审批**，避免审批人被垃圾请求淹没。
2. 审批闸门命中：不执行，试算影响（读出目标记录，生成"将删除：客户 甲公司，关联联系人 3 条"这样的预览），冻结入参，记下目标记录的 `version`，生成 `pending` 审批单，写审计 `pending_approval`。
3. 返回给 AI：`{"status":"pending_approval","approval_id":"…","expires_at":"…"}`，并明确写"未执行，等待人工审批，请勿重试，用 approval_get 查询结果"。
4. 后台"待审批"页出现一条（红点提示，可配 Webhook 通知）。审批人看到：哪个令牌、代表谁、要做什么、确切参数、影响预览。
5. 审批人点"通过"：
   - 审批人须有 `approval.decide` 权限，且**不能是发起令牌绑定的用户本人**（默认，可由配置放开，放开会写审计）。
   - 用条件更新原子抢占：`UPDATE … SET status='approved' WHERE id=? AND status='pending' AND expires_at>NOW()`，防止双击或两人同时审批。
   - 服务端立即以**发起方身份**、用**冻结的入参**执行：重新校验发起方权限（期间可能被收回）、校验目标 `version` 未变（变了则 `failed: STALE`）。
   - 同一事务内：执行业务 + 写审计（带审批单号与审批人）+ 置 `executed`。
6. AI 调 `approval_get` 得到最终结果。**AI 不需要、也不能"再调一次原 Tool"来完成执行。**

**五条不变量**（都有自动测试）

1. 执行的参数与审批人看到的参数完全一致（`params_hash` 校验）。
2. 同一令牌、同一动作、同一参数已有 `pending` 单时，重复调用返回同一个 `approval_id`，不新建（防 AI 重试刷屏）。
3. 每个令牌的 `pending` 单数有上限（默认 20），防"审批轰炸"让人麻木点通过。
4. MCP 令牌永远调不到审批决定接口。
5. 进程在执行中崩溃：业务事务已回滚，审批单停在 `approved`；定时任务把超过 5 分钟的 `approved` 置为 `failed: INTERRUPTED`，**不自动重试**，由人决定是否重新发起。

MVP 只做一级审批（一个人点头）。多级会签、条件分支属于工作流引擎，不在范围内。

---

## 6. MVP 分步落地清单

**要跑通的唯一链路：**

> 一份 `customer.json` → 自动建表 → 登录 → 接口增删改查 → 前端自动出页面 → MCP 列出 `crm_customer_*` → AI 新建成功 → AI 删除被挂起 → 后台审批通过 → 真正删除 → 审计链校验通过

每一步都以"一条能自动判定通过与否的命令"收尾。上一步不绿，不开下一步。

### 步骤 0：先立闸门，再写代码

| 建什么 | 说明 |
|---|---|
| Webman 骨架、`web/` 的 Vite + React + TS + Semi 骨架、lock 文件 | 钉死版本 |
| `AGENTS.md` | 按 1.4 的四条写 |
| `deptrac.yaml`、`phpstan.neon`、ESLint 边界规则 | R3、R4、R9、F1–F4 |
| `devtools/check.php` | 先实现范围闸门 + 调用上述静态检查 |

验收：故意在 `modules/` 里引用内核内部类、故意改范围外文件，`check` 各报一条失败。

### 步骤 1：后端最小内核

| 文件 | 职责 |
|---|---|
| `kernel/Context/RequestContext.php`、`Ctx.php` | 上下文 |
| `kernel/Contract/entity.schema.json`、`ContractLoader.php`、`ContractCompiler.php` | 契约 → 校验规则、查询白名单、MCP 入参定义 |
| `kernel/Action/ActionRegistry.php`、`ActionPipeline.php` | 动作注册、统一管线、路由生成 |
| `kernel/Db/Repo.php`、`Scope.php`、`Tx.php`、`KeepAlive.php` | 自动作用域、事务、保活 |
| `kernel/Crud/CrudExecutor.php` | 通用增删改查 |
| `kernel/Auth/*` | 登录、会话令牌、用户—角色—权限码 |
| `kernel/Audit/AuditWriter.php`、`AuditVerifier.php` | 哈希链写入与校验 |
| `devtools/contract_apply.php` | 契约 → 迁移 |
| `modules/system/contracts/{user,role,dept}.json` | 内置模块 |
| `modules/crm/module.json`、`contracts/customer.json` | 样板业务模块 |
| `kernel/Testing/ContractTestCase.php` | 自动契约测试（含双租户越权） |

验收：契约测试全绿（增删改查 / 403 / 跨租户 404 / 422 / 409）；`audit:verify` 通过；1 万请求内存增长 < 5%；人为制造未提交事务，下一个请求不受影响。

### 步骤 2：前端最小外壳

| 文件 | 职责 |
|---|---|
| `web/src/shell/*` | 登录页、布局、由契约生成的菜单与路由、`api.call` |
| `web/src/primitives/` 先做 8 个：`CrudPage DataTable FilterBar SchemaForm Field ActionButton RefSelect PageShell` | 其余 5 个按需后补 |
| `devtools/gen_types.php` → `web/src/gen/contracts.d.ts` | 类型生成 |

验收：`modules/crm/web/` 为空的情况下，客户管理页可完成增删改查；一条 Playwright 冒烟通过；`tsc` 与 ESLint 零报错。

### 步骤 3：运行期 MCP 与审批

| 文件 | 职责 |
|---|---|
| `kernel/Mcp/McpServer.php`、`ToolCompiler.php`、`TokenAuth.php` | 协议、Tool 编译、令牌鉴权与权限求交 |
| `kernel/Approval/ApprovalGate.php`、`ApprovalService.php` | 闸门、状态机、通过后执行 |
| `modules/system/contracts/{mcp_token,approval}.json` + 审批页定制 | 令牌管理、待审批页 |

验收（脚本化 MCP 客户端，全部自动断言）：`tools/list` 只含有权限的 Tool；新建成功；删除返回 `pending_approval` 且记录仍在；重复调用返回同一审批单；发起人自己审批被拒；通过后记录消失且审计含审批单号；过期单不可执行；目标被改后通过得到 `STALE`；令牌调审批接口被拒；`audit:verify` 通过。

### 步骤 4：开发期 MCP 补全与盲测

| 文件 | 职责 |
|---|---|
| `devtools/mcp.php` | 把 5.1 的 Tool 接到已有命令行实现上 |
| `scaffold_*`、`project_map`、`module_describe`、`test_run` | 补齐 |

验收（**整个 MVP 最重要的一条**）：新开一个 AI 会话，只提供 `AGENTS.md` 与开发期 MCP，要求它新增实体 `crm.contact`（联系人，引用客户）。判定标准：改动只落在 `modules/crm/`；`check` 全绿；页面与 MCP Tool 自动出现；记录本次输入 Token 作为基线。这条不过，说明"AI 原生"没有成立，回头修内核，而不是修提示词。

### MVP 明确不做

多租户开通与计费、多级审批与工作流引擎、报表图表、国际化、消息中心、文件预览、可视化代码生成界面、协程、微服务拆分、插件市场、MCP 的 OAuth 对接。

### 落地顺序的理由

先闸门（步骤 0）后代码，是因为没有闸门时写下的代码就是第一批"没人拦的越界"。先后端管线（步骤 1）后 MCP（步骤 3），是因为 MCP 只是管线的另一个入口——管线对了，MCP 只剩协议适配；管线不对，MCP 只会把漏洞对外开放。
```

# 附：Carbon 稿全文

原路径：`/Users/supdger/agent-work/grokbot/fable-carbon-1127/carbon方案.md`

```markdown
### 零、 架构师前置纠偏：你表述里的 5 个认知盲区与工程雷区

按你的要求，不客套，先把你需求里容易踩大坑的地方用大白话挑明并直接拍板：

1. **“Semi UI（前端）”只是皮肤零件，缺了骨架会让 AI 把前端写成浆糊**
   - **问题**：Semi UI（`@douyinfe/semi-ui`）只是字节跳动的 React 组件库，不管路由、网络状态缓存和打包构建。如果不锁死底层框架，AI 一会儿手写 `useEffect + axios`，一会儿乱引 Redux，上下文极度混乱；另外纯后台系统**严禁上 Next.js（SSR）**，服务端渲染对管理后台毫无收益，只会让复杂度和 Token 消耗翻倍。
   - **拍板**：前端技术栈锁死 **Vite + React 18 LTS + TypeScript (`strict: true`) + TanStack Query v5 + React Router v6 + Semi UI**（选 React 18 LTS 是为了与 Semi UI 保持 100% 稳定兼容，避开 React 19 生态适配坑）。
2. **“一份 Schema 同时驱动一切”一旦贪多，必变成“自研畸形低代码泥潭”**
   - **问题**：想靠一份配置解决 100% 业务是外行最大的幻觉。简单增删改查很爽，一旦遇到“跨字段联动校验”、“复杂算账逻辑”，如果硬往 Schema 里塞规则，Schema 会膨胀成一套没人看得懂、AI 每次必改错的畸形配置语言。
   - **拍板**：严格执行**二八边界**——Schema 只管 **80% 静态结构契约**（字段类型、基础校验、表格列、表单控件、MCP 参数描述）；剩下 **20% 动态业务逻辑必须写在标准 PHP `Action` 类与前端 `Slot` 插槽里**。
3. **“Webman 连接池保活”存在进程与协程的认知误区**
   - **问题**：Webman 默认是**多进程同步模型**（1 个 Worker 进程同一时刻只处理 1 个请求）。不开协程却去配多线程式的“连接池”，只会白白耗光数据库的 `max_connections`；而如果盲目开协程，AI 只要引入任何一个同步阻塞的第三方库，就会卡死整个 Worker 事件循环。
   - **拍板**：采用 **Webman 标准多进程模型（不开全局协程，AI 开发零心智负担）**，慢任务走 `webman/redis-queue` 独立进程；每个 Worker 维持 **1 条长连接 + 定时心跳与断线重连**（全局连接上限 = `Worker 数 × 实例数`，精确可控）。数据库强推 **PostgreSQL 16+**（原因见下一条）。
4. **“预留 `tenant_id` 靠全局查询作用域”会被 AI 一行原生 SQL 直接击穿**
   - **问题**：如果只靠 PHP ORM 自动拼 `WHERE tenant_id = ?`，AI 写复杂统计时一旦手滑写了原生 SQL 或漏写关联条件，未来切多租户就会发生灾难级的**跨租户数据泄露**。此外，单租户期 `tenant_id` **严禁存 `NULL` 或 `0`**（SQL 标准里唯一索引允许多个 `NULL` 并存，会导致唯一约束失效）。
   - **拍板**：单租户期固定注入 **`tenant_id = 1`（`BIGINT NOT NULL DEFAULT 1`）**，所有唯一索引强制建成 `(tenant_id, biz_key)`；采用 **ORM 全局作用域 + PostgreSQL 原生 RLS（行级安全策略）内核级强隔离** 双保险。
5. **“MCP 高危操作自动挂起—人工审批—通过后执行”绝不能挂起网络连接**
   - **问题**：外部 AI 调删除接口时，管理员可能 2 小时后才点同意。如果让 HTTP/SSE 请求一直卡在那里等，Webman 进程会被瞬间占满假死；如果审批通过后让外部 AI 再调一次接口，AI 可能会幻觉篡改参数。
   - **拍板**：采用 **“同步拦截冻结参数快照 + 毫秒级返回异步审批单号（Ticket） + 管理员批准后由后端直接拿冻结快照执行”**，网络立刻释放，参数经 SHA-256 锁定不可篡改。

---

# 《Webman + Semi UI AI 原生后台框架技术方案》

## 1. 总体架构与物理隔离规范

抛弃传统的“全项目 Controller 放一起、Service 放一起”的水平分层（改一个功能要跨 8 个目录翻文件，极耗 Token 且易误伤）。采用 **单仓（Monorepo）+ 垂直业务切片（Vertical Slice）+ 单一职责 Action** 架构。

### 1.1 标准目录结构
```text
repo-root/
├── AGENTS.md                   # AI 全局施工路由表（严格控制在 ≤80 行）
├── contracts/                  # 【编译产物 - AI 只读】由后端 Schema 自动导出的跨端 JSON 契约
│   └── modules/user.schema.json
├── backend/                    # Webman 后端 (PHP 8.3+, strict_types=1)
│   ├── core/                   # 【底座禁区】上下文、PG RLS、审计链、Schema 引擎、MCP 网关、审批机
│   ├── modules/                # 【业务模块区 - 物理隔离】
│   │   └── User/
│   │       ├── UserSchema.php          # 模块唯一事实源（字段 + 路由 + 权限 + MCP 声明）
│   │       ├── Models/User.php         # 仅放表映射与关联，继承 BaseTenantModel
│   │       ├── Actions/                # 单一职责用例类（HTTP 与运行期 MCP 共用同一入口！）
│   │       │   ├── ListUserAction.php
│   │       │   ├── SaveUserAction.php
│   │       │   └── DeleteUserAction.php
│   │       ├── Http/UserController.php # 极薄适配层（≤30行，无分支逻辑）
│   │       └── Tests/UserActionTest.php
│   └── support/dev-mcp/        # 开发期 MCP Server（仅本地开发运行，不打入生产镜像）
└── frontend/                   # Vite + React 18 + TS + Semi UI
    ├── src/core/               # 【底座禁区】请求客户端、SchemaPage/Form/Table 高阶原语组件
    └── src/modules/            # 与后端 modules 严格镜像对称
        └── user/
            ├── index.tsx       # 标准页面（≤40行，直接渲染 <CrudPage schema={userSchema} />）
            └── slots/          # 仅存放 20% 复杂自定义交互组件
```

### 1.2 防止 AI 改坏旧模块的 4 道机器硬门禁（不靠提示词自觉）
1. **底座只读锁（Core Lock）**：Git pre-commit 与 CI 检查 `backend/core/**`、`frontend/src/core/**`、`contracts/**`（非命令生成改动）。无人工审批标签 `[ALLOW_CORE]` 直接拒绝提交。
2. **跨模块物理隔离（Deptrac + ESLint Boundaries）**：后端用 `qossmic/deptrac`，前端用 `eslint-plugin-boundaries`。硬性规定：`Modules\A\*` **严禁**引用 `Modules\B\Models\*` 或内部类；跨模块通信只能调用对方显式标记为公开的只读 `Action`，违者静态检查直接报错退出。
3. **单文件复杂度熔断**：砍掉臃肿的 `XxxService`（动辄上千行），拆为独立 `Action` 类（如 `DeleteUserAction`）。PHPStan / ESLint 卡死业务单文件 **≤ 150 行**，AI 改任何功能只需读取 1 个 Schema + 1 个 Action，Token 消耗降低 80%。
4. **契约单向生成**：`contracts/*.schema.json` 只能由 `php webman contract:export` 自动生成，禁止手改。

---

## 2. 单一事实来源（领域契约 Schema）设计

以 **PHP 8.3 强类型契约类** 作为唯一源（兼顾 IDE 补全、PHPStan 静态检查、OPcache 常驻内存零解析开销），通过命令行一键导出 JSON 供前端消费。

### 2.1 真实实体契约样例（`backend/modules/User/UserSchema.php`）
```php
<?php
declare(strict_types=1);

namespace Modules\User;

use Core\Contract\{EntitySchema, Field, ActionDef, RiskLevel};
use Modules\User\Actions\{ListUserAction, SaveUserAction, DeleteUserAction};

final class UserSchema extends EntitySchema
{
    public static function module(): string { return 'user'; }
    public static function label(): string  { return '系统用户'; }
    public static function table(): string  { return 'sys_users'; }

    /** 字段契约：同时驱动后端入参校验、Semi 表格列/搜索栏/表单项、MCP 参数 JSON Schema */
    public static function fields(): array
    {
        return [
            'id' => Field::id('ID')->table(width: 80),
            'username' => Field::string('登录账号', min: 3, max: 32)
                ->required()->regex('/^[a-zA-Z0-9_]+$/')->uniquePerTenant()
                ->searchable('eq')
                ->form(component: 'Input', immutable: true, placeholder: '字母数字下划线，创建后不可改'),
            'role_code' => Field::enum('角色', ['admin' => '管理员', 'ops' => '运营', 'viewer' => '只读'])
                ->required()->searchable('eq')
                ->table(tagColors: ['admin' => 'red', 'ops' => 'blue', 'viewer' => 'grey'])
                ->form(component: 'Select'),
            'status' => Field::enum('状态', [1 => '启用', 0 => '禁用'], default: 1)
                ->searchable('eq')->table(badge: true)->form(component: 'RadioGroup'),
            'created_at' => Field::datetime('创建时间')->readonly()->table(width: 170),
        ];
    }

    /** 动作契约：自动绑定 HTTP 路由、RBAC 权限点、风险等级与运行期 MCP Tool */
    public static function actions(): array
    {
        return [
            'list' => ActionDef::query('查询用户列表', ListUserAction::class)
                ->perm('user:read')
                ->mcp(expose: true, summary: '按账号、角色、状态分页检索用户'),
            'save' => ActionDef::mutation('新增或编辑用户', SaveUserAction::class)
                ->input(['id', 'username', 'role_code', 'status'])
                ->perm('user:write')->risk(RiskLevel::MEDIUM),
            'delete' => ActionDef::mutation('删除用户', DeleteUserAction::class)
                ->input(['id'])
                ->perm('user:delete')->risk(RiskLevel::HIGH) // AI 调用时强制触发挂起审批！
                ->mcp(expose: true, summary: '按 ID 删除指定用户（高危，需人工审批）'),
        ];
    }
}
```

### 2.2 一源三驱工作机制
1. **驱动 Webman 路由与参数校验**：启动时自动注册 `/api/user/{list,save,delete}`；请求到达 `Action` 前，`SchemaValidator` 按 `input()` 提取白名单字段（根除批量赋值漏洞），自动执行类型转换、正则/枚举校验及 `(tenant_id, username)` 唯一性检查。
2. **驱动 Semi UI 渲染**：执行 `php webman contract:export` 导出 `contracts/modules/user.schema.json`。前端 `<CrudPage>` 读取后自动生成搜索栏、带色标枚举与列宽的 `<Table>`、带必填/正则校验且编辑态自动锁死 `immutable` 字段的 `<SideSheet>` 抽屉表单。
3. **驱动运行期 MCP 注册**：MCP 网关扫描所有 `mcp(expose: true)` 的动作，将关联 `Field` 实时编译为标准 JSON Schema `inputSchema`，自动暴露 `user.list`、`user.delete` 两个 MCP Tool，零手写重复协议代码。

---

## 3. Webman 常驻内存底座与数据安全设计

### 3.1 请求上下文隔离与防内存泄漏
- **无状态铁律**：所有 `Controller` 与 `Action` 强制声明为 `final readonly class`，**禁止定义可变实例属性与 `static` 缓存数组**（PHPStan 自定义规则直接拦截）。
- **请求级上下文 `ReqCtx`**：基于 `Webman\Context` 存储只读快照 `{ traceId, tenantId, actorType(HUMAN|MCP_AGENT), actorId, mcpClientId, permissions }`。
- **确定性释放**：全局最外层中间件 `ContextLifecycleMiddleware` 使用 `try { return $next($req); } finally { ReqCtx::clear(); DbSession::reset(); }`，无论正常返回还是抛未捕获异常，100% 清空上下文。外部连接（PG/Redis）严格在 `onWorkerStart` 后按进程创建，严禁父进程继承。

### 3.2 数据库连接预算与保活机制
- **全局连接预算**：`1 条连接/进程 × Worker 数 × 容器实例数 < PostgreSQL max_connections × 70%`。
- **心跳保活与安全重连**：Worker 内置 45 秒空闲 `SELECT 1` 定时器保活；捕获 `SQLSTATE 08006/08003/57P01` 断连异常时，**仅在事务深度 `txDepth === 0` 时自动重连重试 1 次**，事务执行中途断连直接抛错回滚，严防半截事务静默提交。

### 3.3 “前单后多” `tenant_id` 平滑演进与行级安全双保险
- **底层预留规范（单租户期无感运行）**：
  - 鉴权层在单租户期硬编码注入 `tenantId = 1`（界面无任何租户概念；远期升级 SaaS 仅需将此处改为从 Token/域名解析 `tenantId`，业务模块零改动）。
  - 所有表必含 `tenant_id BIGINT NOT NULL DEFAULT 1`，所有复合索引与唯一约束首列必为 `tenant_id`。
  - 缓存与文件统一走内核门面，自动强制拼接 `t:{tenant_id}:{module}:{key}` 与 `tenants/{tenant_id}/{yyyy}/{mm}/{uuid}`，业务层禁用原生 `Redis` 与裸路径。
- **数据隔离双保险**：
  1. **应用层**：`BaseTenantModel` 自动附加查询条件 `WHERE tenant_id = ReqCtx::tenantId()`，写入时强制覆盖 `$model->tenant_id = ReqCtx::tenantId()`（防前端报文篡改租户 ID）。
  2. **数据库内核层（PostgreSQL RLS 兜底）**：每次执行业务 SQL 事务前，连接层自动执行 `SELECT set_config('app.tenant_id', '1', true);`（`true` 表示事务级局部生效，绝不污染后续请求）。每张业务表强制启用策略：
     ```sql
     ALTER TABLE sys_users ENABLE ROW LEVEL SECURITY;
     ALTER TABLE sys_users FORCE ROW LEVEL SECURITY;
     CREATE POLICY tenant_isolation ON sys_users
       USING (tenant_id = current_setting('app.tenant_id')::bigint)
       WITH CHECK (tenant_id = current_setting('app.tenant_id')::bigint);
     ```
     **效果**：就算 AI 在复杂模块写了原生 `Db::select('SELECT * FROM sys_users')`，数据库内核也会强制拦截，跨租户泄露风险降为物理级 0。

### 3.4 不可篡改审计日志（触发器禁删改 + HMAC 哈希链）
- **表保护**：`sys_audit_logs` 挂载 PostgreSQL `BEFORE UPDATE OR DELETE` 触发器，任何修改或删除直接抛数据库级异常拒绝；数据库常规运行账号剥离 `TRUNCATE` 与 DDL 权限。
- **密码学防篡改链**：每条写操作（含变更前后字段级 `diff`、操作人、`mcp_client_id`）与业务事务同提交，按租户串联计算：
  `curr_hash = HMAC_SHA256(AUDIT_KEY, tenant_id | prev_hash | actor_id | action_code | canonical_json(after_diff) | created_at)`
  内置 `php webman audit:verify` 巡检命令，哪怕超级管理员进底层篡改磁盘数据页，哈希链断裂即刻暴露。

---

## 4. Semi UI 高约束前端工程规范

用编译期规则锁死 AI 的自由发挥空间，彻底消灭“十个页面十种弹窗写法”。

1. **ESLint Import 物理封锁**：
   在 `eslint.config.js` 配置 `no-restricted-imports`：**严禁 `src/modules/**` 直接从 `@douyinfe/semi-ui` 导入 `Table, Form, Modal, SideSheet, Pagination, Popconfirm`**。AI 敢裸写底层表格或弹窗，CI 和开发期自检直接报错。
2. **仅开放 4 个高阶业务原语组件（`src/core/primitives/`）**：
   - `<CrudPage schema={...} />`：标准列表页一体化原语（搜索栏 + 权限工具栏 + 受控表格 + 分页 + 抽屉表单）。常规模块页面代码量硬压缩在 **30 行以内**。
   - `<SchemaForm schema={...} />`：统一右侧 `<SideSheet>` 抽屉承载（禁止乱用居中 Modal），自动对接后端 `422` 字段级校验错误标红回显。
   - `<ActionTrigger action={...} />`：内置 RBAC 权限显隐控制、防抖 loading 锁、`RiskLevel::HIGH` 二次输入确认。
   - `<AuditTimeline targetModule="..." targetId={...} />`：标准数据变更轨迹抽屉。
3. **样式零魔法值 + Slot 受控逃生舱**：
   全面采用 Semi Design Token CSS 变量（如 `var(--semi-color-bg-1)`、`var(--semi-spacing-base)`），禁止手写 hex 色值与内联像素。遇到 20% 非标业务（如树形授权面板），通过 `<CrudPage rowExtraActions={[...]} formSlots={{...}} />` 插入局部组件，绝不允许推翻整页重写。

---

## 5. 双 MCP 协议与安全审批闭环

物理隔离双端：**开发期 MCP 走本地 STDIO**（绝不部署上线）；**运行期 MCP 走 Webman `POST /mcp` Streamable HTTP**（无长连接内存滞留风险）。

### 5.1 核心 Tool 极简清单（控制数量以节省 AI 上下文窗口）

| 归属 | Tool 名称 | 核心用途 |
| :--- | :--- | :--- |
| **开发期 MCP**<br>*(供编程 AI 调用)* | `dev.project.map` | 约 300 Tokens 返回全项目模块清单、表名与公开 Action 索引，免去盲目扫盘 |
| | `dev.module.inspect` | 输入模块名，精准返回该模块 `Schema` 定义、表结构与跨模块可用契约 |
| | `dev.module.scaffold` | 输入模块契约草稿，一键生成标准目录、迁移文件、前后端样板并导出 JSON 契约 |
| | `dev.verify.module` | 串行执行 `contract:export -> PHPStan -> Deptrac -> PHPUnit -> 前端 tsc/eslint`，仅回传精简报错行 |
| **运行期 MCP**<br>*(供外部业务 AI 调用)* | `<module>.<action>` | 自动暴露 `EntitySchema` 中声明 `mcp(expose: true)` 的业务能力（如 `user.list`、`user.delete`） |
| | `mcp.ticket.status` | 外部 AI 凭 `ticket_id` 查询高危挂起任务的人工审批状态与最终执行结果 |

### 5.2 身份与权限最小交集继承
外部 AI 严禁使用独立超管账号，必须使用人类管理员在后台创建的 **Agent 委托令牌（`ast_xxx`）**。网关实时计算有效权限：
$$\text{Effective Permissions} = \text{委托人实时 RBAC 权限} \cap \text{令牌勾选 Scope 白名单}$$
委托人一旦被降权或禁用，令牌毫秒级同步失效；AI 调用自动绑定委托人所属 `tenant_id`，受同一套 PG RLS 约束。

### 5.3 高危操作“挂起—人工审批—执行”异步状态流转
当外部 AI（`actorType = MCP_AGENT`）调用 `RiskLevel::HIGH` 动作（如删除、改角色、敏感配置变更）时，`McpExecutionGateway` 自动拦截：

```mermaid
stateDiagram-v2
    [*] --> PENDING: 1. AI 调用高危 Tool，校验权限与参数通过，冻结参数快照 + SHA256 签名落库
    PENDING --> REJECTED: 管理员点击驳回（记审计）
    PENDING --> EXPIRED: 超过 24h 未审批自动失效
    PENDING --> EXECUTING: 2. 管理员点击批准（CAS 原子抢锁 + 校验签名未篡改）
    EXECUTING --> EXECUTED: 3. 后端直接用冻结快照在事务内调原 Action 成功（写不可篡改审计链）
    EXECUTING --> FAILED: 业务执行报错（记录失败原因）
```

- **关键安全细节**：
  1. 第 1 步落库后，HTTP 请求**立即毫秒级返回** `{ status: "PENDING_APPROVAL", ticket_id: "apr_xxx" }`，绝不阻塞 Worker 进程。
  2. 第 3 步管理员点击“批准”时，**由后端直接反序列化数据库里锁定的参数快照执行 `DeleteUserAction`**，绝不让外部 AI 二次传参，彻底杜绝“审批看一套参数、执行传另一套参数”的调包攻击。
  3. 外部 AI 后续通过 `mcp.ticket.status` 轮询（或接收 Webhook）获取最终结果。

---

## 6. 最小闭环（MVP）分步落地清单

第一阶段不做任何花哨外围功能，只用 **5 个步骤、约 20 个核心文件**，纵向跑通 **`User`（用户管理）+ `Approval`（AI 审批单）** 全链路样板间：

| 步骤 | 落地核心文件 | 最小闭环验收标准 |
| :--- | :--- | :--- |
| **Step 1<br>底座与安全表** | `docker-compose.yml` (PG 16 + Redis 7)<br>`backend/database/migrations/001_init_core.sql`<br>`backend/core/Context/ReqCtx.php`<br>`backend/core/Database/RlsManager.php`<br>`backend/core/Audit/AuditChainWriter.php` | 1. 跑通 PG RLS 测试：插入 `tenant_id=2` 数据，默认上下文（`tenant_id=1`）下原生 SQL 查出 0 行；<br>2. 对 `sys_audit_logs` 执行 `DELETE/UPDATE` 直接被触发器报错拦截。 |
| **Step 2<br>契约与首个模块** | `backend/core/Contract/{EntitySchema,Field,ActionDef,SchemaValidator}.php`<br>`backend/core/Console/ContractExportCommand.php`<br>`backend/modules/User/{UserSchema.php,Models/User.php,Actions/*}`<br>`deptrac.yaml` & `phpstan.neon` | 1. `php webman contract:export` 成功生成 `contracts/modules/user.schema.json`；<br>2. `user/list`、`user/save` 接口跑通，`php webman audit:verify` 哈希链校验通过。 |
| **Step 3<br>Semi UI 原语页** | `frontend/eslint.config.js`（含 Semi 底层组件封锁规则）<br>`frontend/src/core/primitives/{CrudPage,SchemaForm,ActionTrigger}.tsx`<br>`frontend/src/modules/user/index.tsx` | 1. `user/index.tsx` ≤ 35 行完成列表筛选、抽屉新增编辑、删除确认；<br>2. 故意在 `modules/user` 里 `import { Table } from '@douyinfe/semi-ui'`，`pnpm lint` 立即红线拦截。 |
| **Step 4<br>运行期 MCP 与审批** | `backend/core/Mcp/{RuntimeMcpController,McpExecutionGateway}.php`<br>`backend/modules/Approval/{ApprovalSchema.php,Actions/ApproveTicketAction.php}`<br>`frontend/src/modules/approval/index.tsx` | 模拟 AI 调 `POST /mcp` 执行 `user.delete` -> 返回 `PENDING_APPROVAL` 且数据未删 -> 在复用 `<CrudPage>` 渲染出的后台审批页点“批准” -> 数据删除且审计链记录 `MCP_AGENT` 与审批人 ID -> AI 查 `mcp.ticket.status` 返回 `EXECUTED`。 |
| **Step 5<br>开发期 MCP 闭环** | `backend/support/dev-mcp/server.php`<br>`.mcp.json` & `AGENTS.md` | 调用 `dev.module.scaffold` 自动生成第二个模块骨架，跑 `dev.verify.module` 一次性通过全套前后端静态分析与单测。 |

---

### 下一步确认（准备开工前对齐 2 个决策点）

如果你认可上述架构方案，请确认以下两点，确认后我即可直接在工作区创建项目骨架并从 **Step 1** 开始落地代码：
1. **数据库选型确认**：是否同意按本方案使用 **PostgreSQL 16+**（利用原生 RLS 实现内核级 `tenant_id` 防漏防击穿），还是你有硬性历史包袱必须用 MySQL？
2. **项目初始化目录与命名**：当前未打开具体项目目录，是否直接在 `/Users/supdger/.gemini/antigravity/scratch/<你的项目英文名>`（或你指定的如 `~/Projects/<项目名>`）下初始化仓库？
```
