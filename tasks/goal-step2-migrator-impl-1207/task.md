# 目标任务：按 Sol 定稿契约施工切片 1（迁移器一致性与生产 down 门禁，纯免费 SWE）

先读取本机 Sol 定稿契约全文：
`/Users/supdger/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md`（重点 §2 切片 1）

核对 `~/agent-work/assistant/models.txt` 确认 `swe-2-1-high` 为 Free。本任务全程只用免费 `swe-2-1-high` 和本目录 `reviewer`，严禁调用任何收费模型、ChatGPT CLI 或 Antigravity。

## 目标与交付（基于最新 `origin/main` 开 1 张 ready PR，不合并）
严格按照 `step2-core-contract.md` §2 实现迁移器一致性与安全门禁：
1. **控制面与执行意图**：新增 `MigrationAttempt`、`MigrationJournal`、`MigrationSchema`、`MigrationDownPolicy`、`MigrationDownDeniedException` 及 `sand_system_migration_attempt` 受控自举逻辑；业务迁移 SQL 前必须先独立提交意图，主账本更新与意图结案同事务；遇未结案意图普通 up/down 返回退出码 `4`，只允许 `reconcile` 按证据人工结案，严禁自动重放。
2. **严格 down 门禁**：建连前仅允许规范化后的 `test` 环境（其他一律退出码 `6`），建连后必须命中 `/etc/sandadmin/migration-test-targets.json`（root 所有、非软链、父目录不可被组/其他人写）白名单。
3. **结构核验与 CLI**：更新 `MigrationCommand`、`MigrationRunner`、`MigrationDialect`、`MigrationLedger`、`MigrationLock`、`MigrationCatalog`、`MigrationFile`、`LedgerConsistency`，落实 `--recovery-point`、`status` 只读、`diagnose`、`reconcile` 及退出码 0/1/2/3/4/5/6；提供结构清单导出脚本壳与测试夹具（不在本机连接或修改任何真实业务数据库）。
4. **测试与验证**：补齐契约 §2 列出的必测单测与双库回归测试（覆盖无意图零 DDL、down 门禁先于连接、开放尝试阻断、中断不重放、结构漂移报告等）；跑 `tools/pre-merge.sh --fast`（可用仓库外临时 PHPRC 调高 PHP CLI memory_limit）并确保 GitHub CI 全绿。
5. 调用本目录 `reviewer` 逐条对照契约 §2 独立审查，直到 PASS。推送并开 ready PR，**不合并**。

## 结果要求
- 在 `RESULT.md` 首段用大白话写清 PR 链接、实现范围、测试结果与 `reviewer` 结论，并单列「待申请收费模型」说明哪些核心状态机/双库故障恢复环节需后续 Sol 独立复核。
- 末行单独输出 `=== RUN COMPLETE ===`。
