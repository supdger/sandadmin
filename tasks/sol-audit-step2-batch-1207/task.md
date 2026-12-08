# 批准任务：1 次 ChatGPT CLI Sol 集中审放第二步 8 张大块改动单（PR #167 到 #174）

老板 2026-12-07 已在 INBOX-12 正式批准本任务执行 **1 次** ChatGPT CLI Sol（`gpt-6.2-sol`，high reasoning，read-only sandbox）集中审放第二步数据库底座的 8 张开放 PR：`#167`、`#168`、`#169`、`#170`、`#171`、`#172`、`#173`、`#174`。

## 你要读取的材料（均已准备好在当前工作目录）
1. 两份已定稿的 Sol 施工契约：
   - `/Users/supdger/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md`
   - `/Users/supdger/agent-work/assistant/sol-step2-remaining-contract-1207/step2-remaining-contract.md`
2. 当前目录 `./prs/` 下 8 张 PR 的完整元数据、CI 检查状态和完整 diff：
   - `prs/pr-167.meta.txt` & `prs/pr-167.diff`（0008 节点表双库迁移与 B2 连接注册表草案）
   - `prs/pr-168.meta.txt` & `prs/pr-168.diff`（切片 1 迁移器一致性与 down 门禁）
   - `prs/pr-169.meta.txt` & `prs/pr-169.diff`（B2 统一连接入口运行时并删除旧连接类）
   - `prs/pr-170.meta.txt` & `prs/pr-170.diff`（切片 4 雪花节点租约与模拟水位校验）
   - `prs/pr-171.meta.txt` & `prs/pr-171.diff`（线路 4 宿主发号写点与存量兼容）
   - `prs/pr-172.meta.txt` & `prs/pr-172.diff`（线路 3 缓存与锁表分离、固定后端锁与预热读缓存）
   - `prs/pr-173.meta.txt` & `prs/pr-173.diff`（线路 1 数据库安全连接、会话与进程生命周期）
   - `prs/pr-174.meta.txt` & `prs/pr-174.diff`（线路 5 双库迁移内容、外键同型与在线预检门禁）

## 审查标准（逐张严审，绝不放水）
1. **红线检查**：不得触碰 `pet_retail`/进销存，不得触碰 `#95/#121/#147/#148/#149` 路径，不得修改已下线的 `sand-package`，不得对真实生产库执行迁移，不得关闭/跳过失败测试或安全门禁。
2. **契约符合度**：对照上述两份 Sol 契约核对关键不变量：
   - 迁移器先写独立执行意图、结构清单核验后才记 `applied/rolled_back`、非隔离测试禁 down；
   - 雪花节点行永久保留、fixed/lease 互斥、独立 witness 上界门禁（未接真实 witness 前生产禁启用）；
   - B2 连接注册表按名称/归属/用途隔离、无静默回落；
   - 缓存与锁表分离、固定权威后端 + fencing token、Redis 异常禁自动切 DB；
   - 安全连接生产默认 `verify-full` fail-closed、慢查询脱敏；
   - 双库迁移内容门禁、外键同型、在线变更预检门禁与阻断边界。
3. **CI 检查**：CI 有实质性失败（如 PG15/PG17/MySQL8.4 集成失败、phpunit/phpstan 失败）的 PR 必须给 `REJECT`，不得放行合并。
4. **分批合并安全性**：考虑到这 8 张 PR 是并行基于 `main` 开出的，如果多张都给 `APPROVE`，请按依赖和冲突最小顺序给出 `MERGE_ORDER`（例如先底座草案/门禁，再运行时与业务写点）。

## 输出格式要求（严格遵守，供自动化脚本解析）
请用简体中文输出完整审计报告，并**务必在报告最顶部**按以下固定格式输出摘要：

```text
## 总结（大白话，3-5句）
<用大白话说明 8 张单里几张通过、几张打回、主要风险与后续建议>

## 逐张结论
- PR #167: APPROVE|REJECT | <一句话理由>
- PR #168: APPROVE|REJECT | <一句话理由>
- PR #169: APPROVE|REJECT | <一句话理由>
- PR #170: APPROVE|REJECT | <一句话理由>
- PR #171: APPROVE|REJECT | <一句话理由>
- PR #172: APPROVE|REJECT | <一句话理由>
- PR #173: APPROVE|REJECT | <一句话理由>
- PR #174: APPROVE|REJECT | <一句话理由>

MERGE_ORDER: <空格分隔的 APPROVE PR 编号，如 174 167 169 173；若全部 REJECT 则写 NONE>
```

摘要之后再逐张列出详细审查发现、未解决阻断项（如有）和需要后续免费 SWE 整改的具体文件与点位。
