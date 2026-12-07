# 目标任务：收尾 PR #171（线路 4 宿主发号写点与兼容）CI 核验与独立复审（纯免费 SWE）

PR #171（分支 `feat/step2-line4-legacy-id-writers`）已完成主实现并开出 PR，上一轮因免费限速在 CI 核验和 reviewer 复审前中断。

核对 `~/agent-work/assistant/models.txt` 确认 `swe-2-1-high` 为 Free。本任务全程只用免费 `swe-2-1-high` 和本目录 `reviewer`，严禁调用任何收费模型。

## 目标与交付（直接更新 PR #171，不合并、禁 force push）
1. 切到远端 `feat/step2-line4-legacy-id-writers`，检查 PR #171 的 GitHub Actions 全量结果（含 PG15/PG17/MySQL8.4 集成）；若有红灯则彻底修复并推送。
2. 调用本目录 `reviewer` 对照 `/Users/supdger/agent-work/assistant/sol-step2-remaining-contract-1207/step2-remaining-contract.md` 线路 4 独立复审，有 REJECT 就修到 PASS，并确保最终提交上本地 fast 与 GitHub 全量 CI 全绿。**不合并 PR**。

## 结果要求
- 在 `RESULT.md` 首段写清 PR #171 链接、CI 全绿结果与 `reviewer` 结论。
- 末行单独输出 `=== RUN COMPLETE ===`。
