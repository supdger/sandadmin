# 免费 SWE 整改任务：按 Sol 审计清单闭环 PR #172 与 PR #174

先完整读取以下三份本机文件：
1. Sol 审计打回清单：`/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/sol-audit-report.md`
2. 核心契约：`/Users/supdger/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md`
3. 剩余契约：`/Users/supdger/agent-work/assistant/sol-step2-remaining-contract-1207/step2-remaining-contract.md`

核对 `~/agent-work/assistant/models.txt` 确认 `swe-2-1-high` 为 Free。本任务全程只用免费 `swe-2-1-high` 和本目录 `reviewer`，严禁调用任何收费模型、ChatGPT CLI 或 Antigravity。

## 整改目标
在对应远端 PR 分支上直接提交修复（不新开重复 PR、不合并 PR），逐条闭环 Sol 审计报告中关于 **PR #172（修复 PG15/PG17/MySQL8.4 全部 6 项 CI 失败、事务内 fencing 与预热激活）和 PR #174（在线预检物理目标/容量核验与外键折叠补全）** 列出的全部阻断项：
1. 严格逐条修完 Sol 报告里列出的每一个代码、表结构、门禁、测试与文档缺口；严禁跳过或削弱任何测试。
2. 对 Sol 提到的与旧 PR #95/#121 的文件交集，尽量收窄改动面并保持与 `origin/main` 干净可合并（如确为本功能必需的宿主入口文件，在 PR 评论和 RESULT.md 中明确说明无法绕开的最小改动面）。
3. 跑完本地 `tools/pre-merge.sh --fast`（可用仓库外临时 PHPRC 调高 PHP CLI 内存到 1G）与全部新增单测，推送到各自 PR 分支，等待并确认 GitHub Actions 全部检查（含 PG15/PG17/MySQL8.4 集成）全绿。
4. 调用本目录 `reviewer` 逐条对照 Sol 打回清单复核，有 REJECT 就继续修直到 PASS。**不合并 PR**。

## 结果要求
- 在 `RESULT.md` 首段用 3-5 句大白话写清两张 PR 各自修复了哪些阻断项、CI 状态与 `reviewer` 结论。
- 末行单独输出 `=== RUN COMPLETE ===`。
