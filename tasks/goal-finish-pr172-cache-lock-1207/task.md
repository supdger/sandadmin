# 目标任务：收尾 PR #172（线路 3 缓存与锁）三库集成失败与独立复审（纯免费 SWE）

PR #172（分支 `feat/step2-line3-cache-lock-1207`）已完成主实现并在本地 fast 全绿，但上一轮因免费限速在三库 CI 排障和 reviewer 复审前中断。

核对 `~/agent-work/assistant/models.txt` 确认 `swe-2-1-high` 为 Free。本任务全程只用免费 `swe-2-1-high` 和本目录 `reviewer`，严禁调用任何收费模型。

## 目标与交付（直接更新 PR #172，不合并、禁 force push）
1. 切到远端 `feat/step2-line3-cache-lock-1207`，查看 GitHub Actions 中 `postgres-integration-pg15`、`postgres-integration-pg17`、`mysql-integration-mysql8.4` 的失败日志，定位并彻底修复原因（严禁 skip 测试或弱化契约）。
2. 本地跑 `tools/pre-merge.sh --fast`（可用仓库外临时 PHPRC 调高 PHP CLI memory_limit）全绿。
3. 推送到 PR #172，确认 GitHub Actions 全部检查（含三库集成）转绿。
4. 调用本目录 `reviewer` 对照 `/Users/supdger/agent-work/assistant/sol-step2-remaining-contract-1207/step2-remaining-contract.md` 线路 3 独立复审，有 REJECT 就修到 PASS。**不合并 PR**。

## 结果要求
- 在 `RESULT.md` 首段写清 PR #172 链接、修复原因、CI 全绿结果与 `reviewer` 结论。
- 末行单独输出 `=== RUN COMPLETE ===`。
