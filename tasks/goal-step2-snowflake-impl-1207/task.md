# 目标任务：按 Sol 定稿契约施工切片 4（雪花节点租约发号、时间窗口与 fake witness，纯免费 SWE）

先读取本机 Sol 定稿契约全文：
`/Users/supdger/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md`（重点 §3 切片 4）

核对 `~/agent-work/assistant/models.txt` 确认 `swe-2-1-high` 为 Free。本任务全程只用免费 `swe-2-1-high` 和本目录 `reviewer`，严禁调用任何收费模型、ChatGPT CLI 或 Antigravity。

## 目标与交付（基于最新 `origin/main` 开 1 张 ready PR，不合并）
严格按照 `step2-core-contract.md` §3 实现雪花节点租约与防重发号核心代码（不依赖真实生产 witness 服务，用契约规定的接口与 fake witness 完成全套测试）：
1. **配置与时间窗口**：更新 `SnowflakeConfig`、`SnowflakeGenerator`、`SnowflakeRuntime`、`IdGeneratorGuard`、`ReadinessChecker`，实现 `fixed`/`lease` 互斥校验、必填配置项校验、`LeaseWindow` 纯时间窗口算术（`B = 1_767_225_600_000`、`S <= a < U`、小回拨等待上限 100ms、大回拨/异常停发、旧 token 永不复活）。
2. **租约仓储与独立 witness 接口**：新增 `LeasedSnowflake`、`IdNodeRepository`、`IdNodeDialect`、`IdWindowWitness`、`HttpIdWindowWitness`、`IdNodeCommand`、`SnowflakeUnavailableException`、`server/bin/id-node.php` 及测试用 fake witness；严格落实 `acquire` / `renew` / `release` / `recover` 流程（先 witness `reserve` 再主库条件写再 witness `seal`，提交或 seal 结果不明立即熔断 token，释放/崩溃绝不降低上界）。
3. **测试与验证**：补齐契约 §3 必测单测与 fake witness 对抗测试（固定/动态互斥、窗口边界与序列耗尽、commit/seal 丢回复熔断、并发抢占与旧 token 零行、释放/崩溃上界不降、回档冻结、健康检查不泄露凭据或恢复点）；注意本 PR 不重复新增 `0008_create_id_node.sql`（该迁移草案已在 PR #167 中，如测试需要可在测试夹具中建表或基于接口解耦，避免与 #167 冲突）。
4. 跑 `tools/pre-merge.sh --fast`（可用仓库外临时 PHPRC 调高 PHP CLI memory_limit）并确保 GitHub CI 全绿。
5. 调用本目录 `reviewer` 逐条对照契约 §3 独立审查，直到 PASS。推送并开 ready PR，**不合并**。

## 结果要求
- 在 `RESULT.md` 首段用大白话写清 PR 链接、实现范围、测试结果与 `reviewer` 结论，并单列「待申请收费模型」说明哪些租约并发/witness 协议/故障恢复环节需后续 Sol 独立复核。
- 末行单独输出 `=== RUN COMPLETE ===`。
