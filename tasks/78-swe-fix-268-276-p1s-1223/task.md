# 本地免费 SWE 任务：定点修复根部 PR #268 与 #276 的 Sol P1

- 仓库：`supdger/sandadmin`（在临时目录克隆，绝不碰 `/Users/code`；完结后清理临时克隆目录）
- 规则：分别在各自原分支追加 `git commit -s` DCO 提交并推送，禁止新建 PR，禁止 force-push，禁止改动无关文件。

## 1. PR #268（分支 `feat/1x-s07-host-frontend-ai-cleanup-and-generic-workbench-1221`）

清零 Sol 查出的 2 处 P1：
1. **`server/plugin/sandadmin/src/Module/Org/RoleService.php:343-395,568-579`**：
   - 显式提交时若携带已有的树外宿主权限码，不能跳过操作者权限校验（未授权操作者提交任何非授权/树外宿主权限码一律拒绝）。
   - 将版本与旧授权读取移入同一事务，并在事务内加版本条件（乐观锁 CAS / `FOR UPDATE`），防止并发保存恢复刚被撤销的权限。
   - 补齐对应并发与越权回归单测。
2. **`admin-web/e2e/acceptance/specs/11-ai-stream-optional.spec.ts:12-30`**：
   - 宿主已剥离内置 SandAI，调整该可选冒烟用例：未安装 SandAI 插件时不再断言内置 `/ai/workbench` 页面存在（可按可选插件条件跳过或改为验证宿主不暴露已删除内置 `/ai/workbench`），避免合入 `main` 后默认冒烟失败。

## 2. PR #276（分支 `feat/1x-n10-host-backend-sandai-strip-1222`）

清零 Sol 查出的唯一 1 处 P1：
1. **`server/plugin/sandadmin/src/Infra/Migration/MigrationRunner.php:1273-1275,1320`**：
   - 在匹配历史计划前，不要先用新结构清单摘要去验证旧意图；当 PostgreSQL 或 MySQL 升级前存在开放意图且结构清单摘要因退役规则变化时，应允许按历史计划识别并安全结案旧意图，避免被第 101 行永久挡住升级。
   - 严格保持两库 104 份历史 SQL 逐字节不变，补充双库旧意图恢复结案回归测试。

## 验收与交付

1. 分别运行对应 PHPUnit / Vitest / PHPStan 与 `git diff --check`，确保通过。
2. 分别使用 `git commit -s` 追加提交并推送到各自原分支。
3. 清理临时目录，在 `RESULT.md` 中汇报两张 PR 的最新 commit SHA 与实测结果。
