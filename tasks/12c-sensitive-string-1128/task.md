【任务】12c M-04 SensitiveString 和统一脱敏（1-9，SWE-2.1 高档）
本任务是 12c-sensitive-string-1119 的重跑。上次状态曾被写成完成，实际是子代理模型不可用，仓库没有改动、也没有 PR。前置 #102 已合并，可以开工。不要复用旧工作树里的未完成改动（本来也没有）。

分支 feat/sensitive-string。内容：SensitiveString 类型，__toString、日志、序列化、异常信息里一律输出掩码；建统一脱敏规则表，覆盖密码、令牌、密钥、手机号、证件号；接入日志处理器；能接上 #102 KeyProvider 的地方就接。
验收：把敏感值写进日志、var_export 输出、json_encode 序列化、抛异常，四条路径的单测都看不到明文。
开工规则（技术总监定）：依赖 #81 的项只卡合并不卡开工；有“前置”的项开工时只查一次，不满足就写“等 X”结束，不等待。本任务只开未合并 PR，绝对不要合并、不要发布。原任务里的「审计后合并」一律改成只开 PR、不合；不要用 Fusion 做审计或实现。

通用条款（每项都带上）：
- 从最新 main 开分支，开工时写明基线 SHA。
- 需求以 results/10g-fix-plan-review2-1119/RESULT.md 里对应 M 行和 HR 项为准，并逐项回答 #109 清单涉及的编号。#109 现已合并，清单正文以 main 上 `.agents/skills/sandadmin1x-design-standard/SKILL.md` 为准。上次未完成结果（results/12c-sensitive-string-1119/RESULT.md）已核对：M-04（10g:55）要求 SensitiveString 的 __toString 返回 [REDACTED]；CLI 和日志共用同一个脱敏器，有回归测试；清单涉及 X3、以及与日志处理器相关的 O1。
- 不建库、不启库，不往任何豁免、白名单或 baseline 里新增条目，不强推，不 reset --hard，不 --no-verify，不 git add -A，不用云端，不用 Cursor，不用 CloudAgent，不用 Fable，不用 Fusion，不用 Ultrafast，不读秘密，不读、不打印、不提交 .env、webhook.env、密钥、测试账号，本地服务只用 19100 到 19199 端口。
- Unit 测试不得连库，不得用 pdo_sqlite 内存库。
- 本地跑通 unit、phpstan、pre-merge --fast、naming --diff。
- 交付：一个未合并 PR 加 RESULT（写命令、退出码、关键输出；写明 PR 链接、分支名、是否真正有代码改动、实际使用的模型是否为 swe-2-1-high），最后单独输出一行 === RUN COMPLETE ===（见文末）。未开出 PR 不要称完成。
- 不要按 2026-11-27 Fable/Carbon 对照去改现在的 1.x 方案或代码。不要开总设计、不要启隔离库。
- 这一批都不碰前端。如果做到一半发现要改 web，就停下写进 RESULT，前端部分另排，并先用 Semi MCP。
- 不要问老板。不要跑「恢复Claude编排.sh」。不要碰 /Users/code/project/sandadmin 和 /Users/code/test/sandadmin；代码仓库用队列工作区或 ~/agent-work/ 下的独立工作树（如既有的 ~/agent-work/pub-sandadmin）。

【技术总监 11-19 补充条款（老板定案后）】
- 面向用户的文字一律走语言包，1.0 只出 zh-CN，不许写死中文字符串；错误信息也走语言包或错误码。

【本轮模型】
- model.txt 已指定 swe-2-1-high。子代理也必须用 swe-2-1-high，不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium。不要因为旧档不可用就停工。

任务目录是 ~/agent-work/assistant/12c-sensitive-string-1128/，RESULT.md 写在这里。

全部做完后最后单独输出一行：
=== RUN COMPLETE ===
