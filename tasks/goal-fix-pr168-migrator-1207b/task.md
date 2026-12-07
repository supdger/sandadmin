# 续做说明：上一轮已向 PR #168 分支推送 8 个修复提交后因免费限速中断；请直接基于远端最新 `feat/step2-migrator-consistency-1207` 检查剩余缺口、跑通本地与 GitHub 三库 CI、完成独立 reviewer 复审 PASS。

# 目标任务：修复 PR #168 迁移器一致性全部 9 项审核缺口并让三库集成转绿（纯免费 SWE）

先读取两份本机材料：
1. `/Users/supdger/agent-work/assistant/q/results/goal-step2-migrator-impl-1207/RESULT.md`（9 项未完成与 reviewer REJECT 清单）
2. `/Users/supdger/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md`（§2 切片 1 权威契约）

核对 `~/agent-work/assistant/models.txt` 确认 `swe-2-1-high` 为 Free。本任务全程只用免费 `swe-2-1-high` 和本目录 `reviewer`，严禁调用任何收费模型、ChatGPT CLI 或 Antigravity。

## 目标与交付（直接更新 PR #168 分支 `feat/step2-migrator-consistency-1207`，不合并、禁 force push）
1. 切到 `feat/step2-migrator-consistency-1207`，逐条修复上一轮 reviewer 打回的全部 9 项缺口：
   - 修复 `upgrade()` 对所有 pending 文件提前断言中间前态的 bug，确保 fresh `0000→0007` 多版本连续升级正常通过；
   - 补齐 `MigrationSchema` 结构探针覆盖范围（表、列类型/可空/默认、索引、约束、外键及未声明额外对象检测）；
   - 修复 `reconcile`：必须复核原文件 checksum、manifest hash、plan hash、原账本边界和恢复点；修复 abort 结案不得写满 `completed_steps` 及 `markError` 条件写；
   - 修复 MySQL legacy baseline 接管的原子性边界，符合契约 §2；
   - 修复 CLI 布尔开关、status/diagnose 开放意图退出码、锁释放未知映射、reconcile down 目标来源；
   - 更新 `MigrationRunnerTest` 与双库集成测试以匹配新协议与严格 down 门禁，补齐 §2.12 必测单测与恢复矩阵测试，并在 `DEPLOYMENT.md`、`server/README.md` 同步文档；
   - 对于 `schema-contract.json`：按 CI 干净 PG15/PG17/MySQL8.4 临时库可验证的规范结构补齐导出与校验逻辑（严禁伪造跳测或弱化 fail-closed；若确需从 CI 干净参考库生成并核验，用脚本生成并在 PR 与 RESULT 中如实说明采集来源）。
2. 本地跑 `tools/pre-merge.sh --fast`（可用仓库外临时 PHPRC 调高 PHP CLI memory_limit）全绿。
3. 推送更新到 PR #168，等待并核对 GitHub Actions 全量检查（含 `postgres-integration-pg15`、`postgres-integration-pg17`、`mysql-integration-mysql8.4`）全部 PASS。
4. 调用本目录 `reviewer` 逐条复核全部 9 项缺口与最新 CI 结果，直到 PASS。**不合并 PR**。

## 结果要求
- 在 `RESULT.md` 首段用大白话说明 PR #168 的 9 项缺口修复情况、本地与三库 CI 结果及 `reviewer` 结论。
- 末行单独输出 `=== RUN COMPLETE ===`。
