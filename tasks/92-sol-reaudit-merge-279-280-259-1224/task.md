你现在对 `supdger/sandadmin` 刚推完最新修复的三张 PR 做最终只读安全与工程复审，并给出可合入 `main` 的精确顺序。

本地仓库已克隆在 `./repo`，分支如下：
- `origin/main`：当前主干基线
- `pr-279`：PR #279（MCP P0-A 共享模块契约与确定性预检引擎，刚由 Astra 清掉第 83 批最后 2 处 P1）
- `pr-280`：PR #280（MCP P0-B 本地开发 stdio MCP 与安全写闸，刚由 Astra 清掉第 83 批最后 3 处 P1）
- `pr-259`：PR #259（N08 插件执行权限、运行状态与流式身份隔离，刚推完最新修复）

## 严格规则
1. 只读审查，绝不修改 `./repo` 内任何文件。
2. 必须基于 `git -C ./repo diff origin/main...pr-279`、`pr-280`、`pr-259` 与实际源码核对最新 commit，并验证合入 `origin/main` 是否无冲突。
3. 重点核验上轮 P1 闭环：
   - **PR #279**：`TrustedHistoryCheckpointInterface` 独立检查点防旧快照/空快照回滚；签名历史逐份逐对校验相邻版本演进（覆盖换 ID、清墓碑、降级 `secret_never`）。
   - **PR #280**：`DevWriteGuard` 消除复核与落盘 TOCTOU 竞态（新建严格独占发布、已有目标锁内目录句柄+目标状态约束）；`scandir()` 替换 `glob()` 防方括号路径漏扫；`ProjectInspector` `DB_TYPE` 白名单枚举、`ResourceRegistry` 拒符号链接/越界/读取中变身。
   - **PR #259**：活动代次装配发布统一；CLI/Web 消费链共核权威状态与活动代次；`system:audit:global-read` 全转授入口防越权。
4. 只有确认**零 P0/P1 阻断**且可无冲突合入 `origin/main` 的 PR 才放进 `MERGE_ORDER`（若 `#279` 与 `#280` 在 `phpunit.xml.dist`/`merge-gates.yml` 有文本冲突，先放 `#279`，让 `#279` 先落袋，再单独解 `#280` 冲突）。

## 输出格式（严格遵守）
第一行必须是且仅是以下格式之一：
- `MERGE_ORDER: 279 259`（或 `MERGE_ORDER: 279 280 259` / 仅列能无冲突合入且零 P0/P1 的编号）
- `MERGE_ORDER: NONE`

随后分 PR 用简体中文给出简明逐条核验结论；若有未通过项，写明精确文件、行号与最低验收标准。
