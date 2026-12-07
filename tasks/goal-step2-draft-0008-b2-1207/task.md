# 目标任务：起草第二步 0008 节点表双库迁移候选与 B2 连接注册表接口草案（纯免费 SWE）

先读取本机已生成的 Sol 审计报告：
`/Users/supdger/agent-work/assistant/audit-step1-neon-step2-sol-1207/step2-sol-audit.md`

同时核对 `~/agent-work/assistant/models.txt` 确认 `swe-2-1-high` 为 Free。本任务全程只用免费 `swe-2-1-high` 和本目录 `reviewer`，严禁调用任何收费模型、ChatGPT CLI 或 Antigravity。

## 目标与交付（在最新 `origin/main` 上开 1 张 ready PR，不合并）
1. **起草 `0008` 雪花节点登记表 `sand_system_id_node` 双库迁移候选（成对 up/down）**：
   - 严格落实 Sol 审计的放行条件：`id` 用 int 自增，`node_id` 在发号域唯一，节点行永久保留（不可物理删除重用），固定配置与动态租用互斥字段/约束，雪花时间窗口上界持久化字段。
   - 同时给出 PostgreSQL 15+ 与 MySQL 8.4 LTS+ 兼容 DDL 与对应 down 脚本及迁移配对校验测试。
   - **严禁执行到任何真实数据库**（Sol 已明确 MySQL 迁移器一致性修复前不得执行真实库迁移）。
2. **起草 B2 命名连接注册表接口草案与旧连接类清理清单**：
   - 保留 #139 的进程内连接复用和断线恢复能力，新增按名称隔离的连接注册表接口与配置映射草案（含 CLI 迁移目标声明边界）。
   - 对 `FileConnection`、`TaskConnection`、`DbalConnection` 做全仓静态引用盘点（含动态注册/启动/测试入口），把精确调用点与分步退役清单写入设计说明文档，本 PR 不强删仍在使用的旧类。
3. **验证与独立审查**：
   - 跑 `tools/pre-merge.sh --fast`（如本机 PHP CLI 默认 128M 内存不足，可用仓库外临时 PHPRC 调高 memory_limit，不改仓库配置）及新增单测。
   - 调用本目录 `reviewer` 做独立审查，有 REJECT 就返工直到 PASS。
   - 推送分支并开 ready PR，**不合并**。

## 结果要求
- 在 `RESULT.md` 首段用大白话写清 PR 链接、交付内容、测试结果和 `reviewer` 结论，并单列「待申请收费模型」一节（说明哪些核心不变量需下一步 Sol 锁定）。
- 末行单独输出 `=== RUN COMPLETE ===`。
