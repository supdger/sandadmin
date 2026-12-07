# 目标任务：施工 B2 统一连接入口运行时与旧连接类替换（第二步大块，纯免费 SWE）

先读取本机已生成的两份参考：
1. `/Users/supdger/agent-work/assistant/audit-step1-neon-step2-sol-1207/step2-sol-audit.md`（重点 B2 统一连接入口放行条件）
2. PR #167 分支 `feat/step2-idnode-b2-draft-1207` 中的 `server/docs/named-connection-registry-draft.md` 与 `server/src/Infra/Db/Connection/`（只读参考或基于最新 `origin/main` 独立实现，注意不要复制 `0008_create_id_node` 迁移文件以免与 PR #167 冲突）。

核对 `~/agent-work/assistant/models.txt` 确认 `swe-2-1-high` 为 Free。本任务全程只用免费 `swe-2-1-high` 和本目录 `reviewer`，严禁调用任何收费模型、ChatGPT CLI 或 Antigravity。

## 目标与交付（基于最新 `origin/main` 开 1 张 ready PR，不合并）
1. **命名连接注册表运行时实现**：
   - 保留 #139 的进程内连接复用、断线懒重建、残留事务断言与 ready 探针。
   - 实现真正按连接名称隔离的运行期连接注册表、配置映射、CLI 迁移连接独立提供者，禁止未知/跨归属静默回落。
   - 为慢查询与 SQL 观测补齐请求号绑定，确保跨请求不串号、日志脱敏不泄露凭据。
2. **旧连接入口收口与清理**：
   - 核实 `FileConnection` 零引用后清理；把 `TaskCli` 对 `TaskConnection` 的调用迁至统一工厂的 CLI 作用域并清理 `TaskConnection`；按实际引用安全推进 `DbalConnection` 调用点迁移（若某处依赖未合入的后续表或超出单次安全边界，在 PR 与 RESULT 中如实列明剩余调用点）。
3. **验证与独立审查**：
   - 补齐双连接交替、断线重连、事务零残留、请求号不串号、SQL 脱敏与多轮请求无泄漏单测/夹具测试。
   - 跑 `tools/pre-merge.sh --fast`（可用仓库外临时 PHPRC 调高 PHP CLI memory_limit）并确保 GitHub CI 全绿。
   - 调用本目录 `reviewer` 独立审查，直到 PASS。推送并开 ready PR，**不合并**。

## 结果要求
- 在 `RESULT.md` 首段用大白话写清 PR 链接、完成项、旧连接类清理情况、测试结果与 `reviewer` 结论。
- 末行单独输出 `=== RUN COMPLETE ===`。
