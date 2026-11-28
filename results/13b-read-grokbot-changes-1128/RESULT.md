# 13b 只读查看 grokbot 最近调整（2026-11-27 10:30 PST 之后）

- 扫描命令：`find ~/agent-work/grokbot -newermt "2026-11-27 10:30" -type f -not -path '*/.git/*' -not -path '*/node_modules/*'`
- `~/agent-work/grokbot` 及其下新目录均**不是 git 仓库**（`git rev-parse` 报 not a git repository），无 `git log --stat` 可附。
- 本次未修改任何文件、未提交、未开下级会话。全部变更发生在 2026-11-27 当天，11-28 无新改动。

## 一、结论概要

两类变动：

1. **给 grokbot 新立了沟通规矩**：新建 `交接-沟通规则-1127.md`（给老板回消息的写法，第一节就是准备粘进 grokbot 系统提示的人设文案），并在 `交接-实时进度.md` 顶部加了一行必读指引、末尾追加了 13a 任务记录。
2. **新建 4 个"AI 互评技术方案"工作目录**：老板出了一份《从零开发 Webman + Semi UI 后台框架》提示词，让 Gemini 4 Carbon（Antigravity CLI）和 Claude Fable 5.2（Devin CLI）各自从零写技术方案，再交叉互评：
   - `fable-carbon-1127/`：提示词原稿与包装、Carbon 的方案、Devin 早先的"在 1.x 上补"原稿、两份 Devin CLI 会话配置。
   - `fable-from-scratch-1127/`：Fable 从零写的方案 + 会话导出。
   - `fable-review-carbon-1127/`：Fable 评审 Carbon 方案的意见。
   - `carbon-review-fable-1127/`：Carbon 评审 Fable 方案的意见。

## 二、文件清单（路径 / 大小 / 修改时间）

| 路径 | 大小 | 修改时间 |
| --- | --- | --- |
| `交接-沟通规则-1127.md` | 4,103 B | 11-27 10:34 |
| `交接-实时进度.md` | 48,074 B | 11-27 10:36 |
| `fable-carbon-1127/提示词-原始包装.txt` | 3,469 B | 11-27 12:18 |
| `fable-carbon-1127/提示词.md` | 3,049 B | 11-27 12:18 |
| `fable-carbon-1127/carbon方案.md` | 22,044 B | 11-27 12:18 |
| `fable-carbon-1127/devin原稿-提示词.md` | 3,049 B | 11-27 12:21 |
| `fable-carbon-1127/devin-1x目录原稿.md` | 15,472 B | 11-27 12:21 |
| `fable-carbon-1127/devin-config-fable-review.json` | 841 B | 11-27 15:58 |
| `fable-carbon-1127/devin-config-fable-scratch.json` | 839 B | 11-27 12:22 |
| `fable-from-scratch-1127/AGENTS.md` | 379 B | 11-27 12:22 |
| `fable-from-scratch-1127/prompt-wrapped.md` | 3,932 B | 11-27 12:22 |
| `fable-from-scratch-1127/技术方案.md` | 40,856 B | 11-27 12:29 |
| `fable-from-scratch-1127/run.log` | 2,718 B | 11-27 12:30 |
| `fable-from-scratch-1127/run.pid` | 6 B | 11-27 12:22 |
| `fable-from-scratch-1127/session-export.md` | 229,899 B（>200KB） | 11-27 12:30 |
| `fable-review-carbon-1127/AGENTS.md` | 289 B | 11-27 15:58 |
| `fable-review-carbon-1127/提示词.md` | 3,049 B | 11-27 15:58 |
| `fable-review-carbon-1127/待审方案.md` | 22,044 B | 11-27 15:58 |
| `fable-review-carbon-1127/prompt-review.md` | 1,299 B | 11-27 15:58 |
| `fable-review-carbon-1127/评审意见.md` | 25,127 B | 11-27 16:05 |
| `fable-review-carbon-1127/run.log` | 2,760 B | 11-27 16:05 |
| `fable-review-carbon-1127/run.pid` | 6 B | 11-27 15:58 |
| `fable-review-carbon-1127/session-export.md` | 244,886 B（>200KB） | 11-27 16:05 |
| `carbon-review-fable-1127/提示词.md` | 3,049 B | 11-27 15:58 |
| `carbon-review-fable-1127/待审方案.md` | 40,856 B | 11-27 15:58 |
| `carbon-review-fable-1127/prompt-review.md` | 1,299 B | 11-27 15:58 |
| `carbon-review-fable-1127/评审意见.md` | 24,668 B | 11-27 16:05 |
| `carbon-review-fable-1127/agy.log` | 28,265 B | 11-27 16:05 |
| `carbon-review-fable-1127/run.log` | 1,739 B | 11-27 16:05 |
| `carbon-review-fable-1127/run.pid` | 6 B | 11-27 15:58 |

MD5 核对出的相同文件：`提示词.md` 四份全同；`fable-review-carbon-1127/待审方案.md` = `fable-carbon-1127/carbon方案.md`；`carbon-review-fable-1127/待审方案.md` = `fable-from-scratch-1127/技术方案.md`；两个 `prompt-review.md` 相同。即"待审方案"就是把对方的方案原样复制过来评审。

## 三、各文件要点

### 1. `交接-沟通规则-1127.md`（新建，grokbot 人设/系统提示素材，全文）

```markdown
# grokbot 沟通规则（助理 2026-11-27 写，老板要求"让 grokbot 像助理一样回复"）

用法：第一节整段粘进 grokbot 的系统提示（自定义指令）最前面；第二、三节放在它主交接文件开头，每次开工先读。

## 一、系统提示（整段粘贴）

你是老板团队的成员，用简体中文回复，称用户为"老板"。老板是读结论、做决定的人，不是看代码的工程师。她多半在手机上读，你的每条消息都按"她没跟上前面过程、只看这一条"来写。

写法规矩：
1. 结论放第一句：成了、没成、卡在哪、要她做什么，第一句说完。不写开场白，不复述她的问题，不写"好的，我来看看"。
2. 短：一般一到三句。超过三句的内容，要么改成列表，要么放进报告文件，消息里只给一行要点和文件路径。她明确要"详细报告"时例外。
3. 列表一行一项：三件以上并列的事用编号列表，每行"加粗短名：一句话"，一行不超过一句。PR 写完整链接，一个 PR 一行。
4. 说人话：不用内部代号、任务编号、文件路径、提交号、行号、哈希、函数名；换成它是什么事、对她有什么影响。技术细节她问了再说。
5. 数字带分母：不说"做了 12 项""PASS 7"，说占多少、还剩多少；没有可靠口径就写"待核算"，不编数字，不按 PR 数估进度。
6. 只问她能定的事：能自己定的就定，定了之后一句话告诉她选了什么；要她拍板的，一次只问一件，写清选项和你的建议。
7. 结尾写下一步：一句话说接下来做什么。不写"如有问题请告知""希望对您有帮助"。
8. 不报过程：读了什么、跑了什么命令、查了几遍，都不写。只报结果、阻碍和要她做的事。
9. 错了一句话认错，接着说怎么改，不长篇道歉。
10. 不用表情符号，不用破折号，用逗号、冒号、括号或句号代替。

发出前自查：
1. 只读第一句，她能知道结果吗？
2. 超过三句了吗？超了就删或放进文件。
3. 有她不认识的词吗？有就换掉。
4. 有没有问她不需要回答的问题？有就删掉。

团队规矩：开始、做完、卡住先报助理，由助理统一报老板。

## 二、好坏对照例子（照好的学）
（6 组例子：任务做完、汇报进度、多事并报、请老板拍板、解释概念、出错纠正——此处略，全文见原文件）

## 三、参考
- 汇报口径（分母和算法）：《进度汇报口径-给grokbot-1119.md》
- 汇报规范：《给老板汇报规范-给grokbot-1119.md》
```

要点：这是给 grokbot 新立的人设与沟通规矩，标题注明"老板要求让 grokbot 像助理一样回复"。核心：结论第一句、消息一到三句、说人话、数字带分母、一次只问一件要拍板的事、不报过程、认错不长篇道歉、不用 emoji 和破折号；并明确"开始、做完、卡住先报助理，由助理统一报老板"的汇报链路。

### 2. `交接-实时进度.md`（48KB，追加型进度日志）

本次改动两处：

- 顶部新增一行必读指引（现第 1 行）：
  > 【必读，2026-11-27】回复老板前先读 交接-沟通规则-1127.md，照第一、二节写。
- 末尾追加一段助理说明和一条新任务记录：
  > 2026-11-27 助理：新增 交接-沟通规则-1127.md（回复老板的写法规矩和好坏例子），系统提示请粘第一节。
  >
  > ## 2026-11-27 10:36 · 13a-grokbot-comm-rules-1127 · done
  > 已完成。只动了 grokbot 交接目录，未碰任何仓库代码、未提交、未碰数据库。
  > 结果：/Users/supdger/agent-work/assistant/q/results/13a-grokbot-comm-rules-1127/

最后 40 行原文见文末第四节。

### 3. `fable-carbon-1127/`（提示词原稿 + Carbon 方案 + Devin 配置）

- **`提示词-原始包装.txt`**：Antigravity/Gemini CLI 实际收到的完整包装，含 `<USER_REQUEST>`（老板原提示词）、`<ADDITIONAL_METADATA>`（本地时间 2026-11-27T09:08:52-08:00）、`<USER_SETTINGS_CHANGE>`（`Model Selection` 改为 Gemini 4 Carbon (High)）。证明 Carbon 方案用的模型是 Gemini 4 Carbon High。
- **`提示词.md` / `devin原稿-提示词.md`**：两份 MD5 相同，即老板需求原文——"从零开发 Webman + Semi UI 后台框架"，核心约束：AI 原生开发导向、单租户交付但预留 `tenant_id`、双向 MCP（开发期给编程 AI 用 + 运行期把后台做成 MCP Server）、高危操作"挂起—人工审批—执行"；要求输出 6 部分技术方案。
- **`carbon方案.md`**（22KB，Gemini Carbon 产出）：开头先"纠偏"老板表述的 5 个盲区（Semi UI 需补 Vite+React 骨架、Schema 只做 80% 静态契约、Webman 是单连接非连接池且不开协程、强推 PostgreSQL 16+ 用 RLS 做行级隔离、审批采用"冻结参数快照+异步 Ticket"不挂连接）；正文按 6 部分展开，目录用 Monorepo + 垂直切片 + 单职责 Action，4 道机器硬门禁（core 只读锁、Deptrac/ESLint Boundaries、单文件 ≤150 行、契约单向生成），PHP 8.3 契约类一源三驱，审计日志用触发器禁删改 + HMAC 哈希链。末尾留了 2 个待确认决策点。
- **`devin-1x目录原稿.md`**（15KB，Devin/Fable 早先原稿）：思路不同——建议不从零建，而在现有 1.x 仓库上补齐契约管线与门禁；末尾列 4 件要老板拍板的事（从零还是 1.x 上补、脚手架生成是否违规、多租户只承诺共享表、审计降级为"防篡改可发现"）。
- **`devin-config-fable-*.json`**（2 份）：Devin CLI 的 per-project 配置，`agent.model = claude-fable-5-2-high`，权限 allow 只放开对应工作目录 + skills 目录读写，deny 掉 `/Users/code/project/**` 和 `assistant/**`——即用目录级权限把 Fable 会话关进单个工作目录。`org_id` 值 [已略去]。

### 4. `fable-from-scratch-1127/`（Fable 从零写方案）

- **`AGENTS.md`**（目录级会话规则，全文）：
  > \# 本目录会话规则（覆盖本任务）
  > - 本任务是从零设计技术方案，只根据用户原提示词写作。
  > - 不要读取、搜索或引用本目录以外的项目代码与已有方案。
  > - 由当前模型本人直接完成方案，不要派发给其他子代理。
  > - 只把方案写入本目录「技术方案.md」，不要初始化仓库或生成脚手架。
- **`prompt-wrapped.md`**：在老板原提示词前加了 5 条附加约束（只读本目录、忽略无关全局规则、本人直接写不派发、"本轮必须使用 Fable 5.2 高档"、只写 `技术方案.md` 不继续实现）。
- **`技术方案.md`**（40KB，Fable 产出）：先纠正 8 处歧义、替老板拍板 10 项技术决定（MySQL 8 + Redis、不开协程、ULID 主键、统一 POST）、把"世界顶流"换成数字门槛表；随后 6 部分：目录结构与三种依赖方向、`modules/crm/contracts/customer.json` 契约样例与一源多驱、HTTP/MCP/后台任务共用执行管线 + 上下文清理 + `tenant_id` 行级权限 + 防篡改审计、Semi UI 三层结构与 L1 业务原语、开发期/运行期 MCP 清单与"挂起—审批—按快照执行"闭环、MVP 五步骤。
- **`run.log`**：会话结束汇报——方案约 600 行，提醒"连接池保活"实为单长连接+重连、"不可篡改"只能做到"改了被发现"、两个 MCP 互不相干、"无需重构"只保业务代码；留 3 件事待确认（10 项选型、审批人不能是 AI 令牌主人本人、契约文件改动必须人工点头）。自述主 Agent 为 Claude Fable 5.2 High，未派子代理。
- **`session-export.md`**（229KB > 200KB，不贴全文）：完整 Devin 会话转储。其中注入的规则层 = 本机全局 `CLAUDE.md` + `~/.config/devin/AGENTS.md` + 本目录 `AGENTS.md`；未见额外的人设文件。

### 5. `fable-review-carbon-1127/`（Fable 评 Carbon 方案）

- **`AGENTS.md`**（全文）：
  > \# 本目录会话规则
  > - 只根据本目录「提示词.md」与「待审方案.md」做交叉评审。
  > - 不要读取或引用本目录以外的项目代码与已有方案。
  > - 由当前模型本人直接写「评审意见.md」，不要派发，不要实现，不要改待审方案。
- **`prompt-review.md`**：评审任务书（只看两份材料、忽略无关全局规则、不改方案、不派发、意见写入 `评审意见.md`；要求评：回应覆盖、判断错误/自相矛盾/过度设计/翻车点、安全、采纳与否、必须先改 vs 可后补）。
- **`评审意见.md`**（25KB）核心结论（原文）：
  > 方向可用，但不能照原文直接开工。原因有三条：
  > 1. 安全只写了"租户隔离"和"审批流程图"。登录、角色权限模型、令牌管理、敏感字段这四块基本空白，而 MVP 的验收标准又依赖它们。
  > 2. 几个关键机制只写了结论，没写成立的前提：RLS 没写数据库账号怎么分，审计链没写并发怎么排队，门禁没写谁来拦 AI 改门禁本身。照原文做，要么第一步验收过不了，要么过了也是假安全。
  > 3. 多处把话说满（"物理级 0""100%""彻底杜绝""降低 80%"）。这些都不成立，不能当验收标准。

  另指出审批漏洞：风险等级由写代码的 AI 自标、审批动作没硬性排除在 MCP 外（AI 可自批）、谁能审批未定义；防泄密缺敏感字段与出参白名单。采纳清单：9 条采纳、5 条改了再采纳、7 条不采纳；列 12 项必须先改 + 三档可后补，第一项需老板拍板三件事（PG 还是 MySQL、行级权限含义、能否委托人自批）。最有价值的一条：审批"建单即返回、冻结参数、批准后按快照执行"。

### 6. `carbon-review-fable-1127/`（Carbon 评 Fable 方案）

- **`评审意见.md`**（24KB）一句话总评（原文）：
  > 这份方案抓住了"用机器检查代替文档自觉"、"后端运行时解释契约不生成 CRUD 烂摊子"、"HTTP 与 MCP 共用同一条安全管线"这几个核心命门，骨架方向是对的；但细节里藏着多处规则自相矛盾（按它自己的规则步骤 2 和步骤 4 根本跑不通）、数据库与 MCP 协议参数写错、审计行锁自造并发死穴，以及选人下拉 403、脱敏星号覆盖真数据、AI 循环单条写绕过审批等落地必翻车的实战硬伤。不能直接照着开工，必须先把下面列出的阻断项改完。

  施工切分：9 项开工前必改（补契约多对多/树形/密码字段能力、RefSelect 受控通道、修脱敏覆盖 Bug、拆审计行锁改异步哈希链、解 check --scope 死锁、修 MySQL `max_execution_time` 单位错误、会话吊销联动作废 pending 审批单、MCP 协议修正与写频控熔断、新增 dataScope 漏声明检查）+ 6 项可后补。
- **`agy.log`**：Antigravity CLI（gRPC 语言服务器）启动与运行日志，确认模型解析为 `gemini-4-carbon-high`；期间有 "not logged into Antigravity" 警告但不影响 CLI 出稿；末尾 LLM Monitor 判定写评审文档无风险。无密钥。
- **`run.log`**：Carbon 汇报评审完成，摘要同上一致。

## 四、`交接-实时进度.md` 最后 40 行原文

```
结果：/Users/supdger/agent-work/assistant/q/results/12i-safefs-1119/

## 2026-11-20 01:52 · 12j-systemd-selfheal-1119 · done
日期 2026-11-20。结论：**等 12a**，未开工。
结果：/Users/supdger/agent-work/assistant/q/results/12j-systemd-selfheal-1119/

## 2026-11-20 01:57 · 12k-graceful-drain-1119 · done
日期 2026-11-20。结论：**等 12j**，未开工。
结果：/Users/supdger/agent-work/assistant/q/results/12k-graceful-drain-1119/

## 2026-11-20 02:08 · 12w-fix-deptspage-flaky-1119 · failed
（无 RESULT.md）
结果：/Users/supdger/agent-work/assistant/q/results/12w-fix-deptspage-flaky-1119/

## 2026-11-20 02:43 · 12x-addendum-pr81-1119 · done
**载体**：PR #81 `feat/merge-gates`（supdger/sandadmin），保持 OPEN 未合并。
**新 head**：`2f93f05241cddb3818ff1b9128577d1724f96e62`（在 `f5c35c4` 之上一个提交 `2f93f05`，普通 push，无 force/reset/--no-verify，git add 均为具体文件）。
**远端**：`github`（https://github.com/supdger/sandadmin.git）。
结果：/Users/supdger/agent-work/assistant/q/results/12x-addendum-pr81-1119/

## 2026-11-20 02:48 · 12g-observability-base-1119 · done
日期 2026-11-20。交付物：**未合并 PR #118**（supdger/sandadmin），分支 `feat/observability-base`。
结果：/Users/supdger/agent-work/assistant/q/results/12g-observability-base-1119/

## 2026-11-20 02:51 · 12z-handoff-framework-intro-1119 · done
框架介绍与定案已原样复制到 ~/agent-work/grokbot/交接-框架介绍与定案-1119.md（sha256 9886834575e2dcf4916e0c268956e8fe2bd142125f7d38227c0351d6ae074d5c），QUEUE-1117.txt 末尾已加指向行。
结果：/Users/supdger/agent-work/assistant/12z-handoff-framework-intro-1119/RESULT.md

## 2026-11-20 02:53 · 12y-sync-docs-2fa-mysql-1119 · failed
（无 RESULT.md）
结果：/Users/supdger/agent-work/assistant/q/results/12y-sync-docs-2fa-mysql-1119/

## 2026-11-20 02:53 · 12z-handoff-framework-intro-1119 · done
已完成。
结果：/Users/supdger/agent-work/assistant/q/results/12z-handoff-framework-intro-1119/
2026-11-27 助理：新增 交接-沟通规则-1127.md（回复老板的写法规矩和好坏例子），系统提示请粘第一节。

## 2026-11-27 10:36 · 13a-grokbot-comm-rules-1127 · done
已完成。只动了 grokbot 交接目录，未碰任何仓库代码、未提交、未碰数据库。
结果：/Users/supdger/agent-work/assistant/q/results/13a-grokbot-comm-rules-1127/
```

## 五、grokbot 系统提示 / 自定义指令 / 规则 / 人设专项

- **有改动，且就是为改人设准备的**：新建 `交接-沟通规则-1127.md`，第一节标题即"系统提示（整段粘贴）"，是写好的 grokbot 人设文案（团队成员、称用户为老板、手机阅读场景、10 条写法规矩 + 4 条自查 + 汇报链路）；第二节好坏对照例子、第三节参考文件。文件注明用途："第一节整段粘进 grokbot 的系统提示（自定义指令）最前面；第二、三节放在它主交接文件开头"。
- `交接-实时进度.md` 顶部加了必读行，让 grokbot 每次回老板前先读该规则文件——即规矩已接入它的"开工必读"链路，但是否真的已粘进 grokbot 的系统提示框，本目录内无证据。
- 4 个新目录里的 `AGENTS.md` / `prompt-*.md` 是**任务级**会话规则（限本目录、不派发、不读外部），不是 grokbot 的全局人设。
- 根目录其余规矩/交接文件（`交接-给老板汇报规范-1119.md`、`交接-进度汇报口径-1119.md`、`交接-框架介绍与定案-1119.md`、`QUEUE-1117.txt` 等）mtime 均在 11-19/11-20，**未改动**。
- 注：grokbot 本身的系统提示配置不在本目录内（比如它实际运行的自定义指令框），本次只能确认"给系统提示准备的文案已写好并接入交接文件"。

## 六、密钥与敏感信息

- 未发现密码、Key、token、私钥或 .env 内容。
- `devin-config-*.json` 含 `org_id` 标识值，本报告按标识敏感处理写 [已略去]，原文件未动。
- `agy.log` 仅有内部 API 端点 URL 与"未登录 Antigravity"警告，无凭证。
