你现在对 `supdger/sandadmin` 的两张 MCP P0 核心 PR 做最终只读安全与工程复审，并给出可合入 `main` 的精确顺序。

本地仓库已克隆在 `./repo`，分支如下：
- `origin/main`：当前主干基线
- `pr-279`：PR #279（MCP P0-A 共享模块契约与确定性预检引擎，已针对第 73 批 Sol 唯一的 1 处冷启动可信历史基线 P1 推上新提交）
- `pr-280`：PR #280（MCP P0-B 本地开发 stdio MCP 与安全写闸，已针对第 73 批 Sol 的 3 处 P1 推上新提交）

## 严格规则
1. 只读审查，绝不修改 `./repo` 内任何文件。
2. 必须基于 `git -C ./repo diff origin/main...pr-279`、`git -C ./repo diff origin/main...pr-280` 以及实际源码核对最新 commit，不得只看 PR 描述。
3. 重点逐条核验第 73 批退回的 P1 是否已彻底闭环、且未引入新 P0/P1 安全或逻辑漏洞：
   - **PR #279**：`ContractRegistry` 冷启动是否强制从可信发布历史（`PublishedContractHistoryInterface` / `SignedContractHistory`）加载最新基线，绝不信任调用方传入的 `$publishedBaseline`；缺失、过期、伪造、损坏或断档历史是否严格拒绝；既有跨版本字段 ID、墓碑、`secret_never` 单调锁、63 字节标识符、数值溢出与 PHPUnit/CI 收录是否仍保持完整。
   - **PR #280**：同目录同四位迁移版本号在锁内是否严格唯一；复核后人工保存/删除或父目录替换/逃逸是否绝不覆盖；登记与提交是否统一受公开生成区允许清单（`GeneratedZonePolicy`）约束；生产发行标记与畸形 `.env` 同在时退出码回归是否覆盖；无写工具经 MCP 暴露，无凭据泄漏，与 `#279` 合并无冲突。
4. 只有确认**零 P0/P1 阻断**的 PR 才能放进 `MERGE_ORDER`。某张通过、另一张未通过时，只列出通过的那张编号。

## 输出格式（严格遵守）
第一行必须是且仅是以下格式之一：
- `MERGE_ORDER: 279 280`（或 `MERGE_ORDER: 279` / `MERGE_ORDER: 280`）
- `MERGE_ORDER: NONE`

随后分 PR 用简体中文给出简明逐条核验结论；若有未通过项，写明精确文件、行号与最低验收标准。
