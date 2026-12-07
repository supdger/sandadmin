# 批准任务：1 次 ChatGPT CLI Sol 锁定第二步核心施工契约（迁移器一致性 + 节点租约防重）

老板 2026-12-07 已正式批准本任务执行 1 次 ChatGPT CLI Sol。主协调会话用免费 `swe-2-1-high`，仅调用 1 次本机 ChatGPT CLI（`/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex`）的 `gpt-6.2-sol`（高推理档、只读沙箱），严禁调用 Opus、Fable、Fusion 或 Antigravity Neon。

## 背景材料
先读取本机已有的 Sol 审计报告：
`/Users/supdger/agent-work/assistant/audit-step1-neon-step2-sol-1207/step2-sol-audit.md`

## 本次 Sol 只读设计/契约锁定目标（输出到本任务目录 `step2-core-contract.md`）
让 Sol 基于仓库最新 `origin/main` 和 `step2-sol-audit.md`，一次性给出可直接交给免费 `swe-2-1-high` 照单施工的精确契约，涵盖两项核心不变量：

1. **MySQL 迁移器一致性修复契约（切片 1）**：
   - 封住 MySQL“先执行 DDL、再写账本”的中断崩溃窗口（精确到意图记录/结构核验/恢复点绑定状态机、幂等重入判据、失败诊断与人工介入条件）。
   - 给出 PostgreSQL 15+ 与 MySQL 8.4 LTS+ 双库统一语义、生产环境硬禁 down 的门禁规则，以及精确的文件修改清单和必测回归用例清单。
2. **雪花节点租约防重与停发契约（切片 4）**：
   - 锁定 `sand_system_id_node` 永久保留行、固定配置与动态租用互斥规则、雪花时间窗口上界持久化与重租不重叠校验、时钟回拨/数据库恢复失水位后的停发与恢复状态机。
   - 给出免费 SWE-2.1 施工边界（哪些代码/单测可直接按契约施工，哪些核心代码若需后续复核应标记）。

## 执行步骤
1. 先检查 `codex --help` 确认只读参数与模型参数（参考上次 `audit-step1-neon-step2-sol-1207` 成功参数，不瞎猜）。
2. 把相关迁移器、发号器源码摘要和问题清单整理成 `sol-contract-input.md`，**只调用 1 次** `codex`（`gpt-6.2-sol`，read-only sandbox）生成完整契约 `step2-core-contract.md`，保存运行日志到 `sol-contract-run.log`。
3. 核对 `step2-core-contract.md` 已给出清晰的状态机、边界条件、文件清单和必测用例，且本任务未修改仓库任何文件、未建库。

## 结果要求
- 在 `RESULT.md` 首段用 3-5 句大白话汇总两项核心契约的定稿要点，并写清接下来哪些切片可直接排免费 SWE-2.1 施工。
- 同时把 `step2-core-contract.md` 的完整内容或关键施工规范附上（控制在清晰可读篇幅），方便后续免费任务直接引用本机路径 `/Users/supdger/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md`。
- 末行单独输出 `=== RUN COMPLETE ===`。
