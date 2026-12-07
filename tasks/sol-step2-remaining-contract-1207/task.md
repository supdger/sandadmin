# 批准任务：1 次 ChatGPT CLI Sol 打包定稿第二步剩余全部施工契约（约 24–34 人天）

老板 2026-12-07 已正式批准本任务执行 1 次 ChatGPT CLI Sol。主协调会话用免费 `swe-2-1-high`，仅调用 1 次本机 ChatGPT CLI（`/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex`，使用 `--skip-git-repo-check`，`gpt-6.2-sol`，high reasoning effort，read-only sandbox），严禁调用 Opus、Fable、Fusion 或 Antigravity Neon。

## 背景材料
先读取本机已有的两份 Sol 产物，避免重复劳动并保持契约一致：
1. `/Users/supdger/agent-work/assistant/audit-step1-neon-step2-sol-1207/step2-sol-audit.md`
2. `/Users/supdger/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md`

## 本次 Sol 打包定稿目标（输出到本任务目录 `step2-remaining-contract.md`）
一次性把第二步数据库底座**除已定稿的迁移器一致性与雪花节点租约外**的全部剩余大头定稿为可直接交给免费 `swe-2-1-high` 按 2–6 人天大块施工的精确契约，涵盖以下 4 大施工包：

1. **包 A：主从读写分离与插件覆盖（B3 + AC-9，约 7.5–9 人天）**：
   - PG 15+ 与 MySQL 8.4 LTS+ 一主一从路由策略、写后读粘滞（read-your-writes）、心跳表与复制延迟判定、从库异常降级回主库规则、事务内/授权判定强制读主库不变量，以及插件统一接入读写分离的边界与接口。
2. **包 B：缓存与锁完整施工契约（B10，约 2 人天）**：
   - 基于上次 Sol 审计放行条件（缓存表与锁表分开、DB 缓存只接已声明预热且限额读流量、同一把锁始终用同一权威后端、严禁 Redis 异常自动切 DB），锁定双库 `0009–0011` 表结构、严格写入路径 fencing token 校验、TTL 清理、降级熔断与单测/双库夹具清单。
3. **包 C：MySQL 老代码补齐与双库边界（B20 + B21 + AC-4，约 9–12 人天）**：
   - 扫描仓库现有老代码与 `sand-core` 的 PG 专属写法、旧主键插入与未接 `IdGenerator` 处，给出精确的文件清单、改写规则、外键同型静态检查门禁，以及哪些属宿主范围、哪些属上游 `sand-core`（注意 `sand-package` 已下线，绝不跨仓修补旧包）。
4. **包 D：连接安全、在线变更与数据访问约定（N-l + N-m + AC-5 + AC-10 + A17 + A18 + A21，约 5.8–11 人天）**：
   - 数据库连接 TLS 配置与生产 fail-closed、连接代理/事务池（PgBouncer/ProxySQL）兼容约束（禁会话级状态依赖）、滚动升级迁移 Expand-Contract 规则与大表在线变更规范、乐观锁 `version` 列与游标分页统一组件契约、存量迁移压基线口径。

## 执行步骤
1. 先整理仓库相关源码/迁移现状到 `sol-remaining-input.md`。
2. **只调用 1 次** `codex`（`gpt-6.2-sol`，`--skip-git-repo-check`，read-only sandbox）生成完整契约 `step2-remaining-contract.md`，保存运行日志到 `sol-remaining-run.log`。
3. 在契约末节必须明确列出「可直接拆出的 4–6 条免费 SWE-2.1 大块施工线（每条 2–6 人天）」，写清每条线的文件落点、验收测试、互不冲突边界，以及哪些核心实现需在凑齐整批 PR 后由 Sol 集中复核。
4. 核对本任务未修改任何业务仓库文件、未建真实数据库。

## 结果要求
- 在 `RESULT.md` 首段用 3–5 句大白话汇总 4 大施工包的定稿要点和推荐立即排出的大块免费 SWE 施工线。
- 末行单独输出 `=== RUN COMPLETE ===`。
