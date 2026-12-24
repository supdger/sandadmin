你现在对 `supdger/sandadmin` 的三张刚完成返修并无冲突的 PR 做最终只读安全与工程复审，并给出可合入 `main` 的精确顺序。

本地仓库已克隆在 `./repo`，分支如下：
- `origin/main`：当前主干基线
- `pr-251`：PR #251（N01 插件生命周期与对象所有权双库表结构，根部 PR）
- `pr-268`：PR #268（S07 清退宿主内置 AI 与角色权限并发保护，根部 PR）
- `pr-270`：PR #270（1.x 压测与故障演练自动化套件）

## 严格规则
1. 只读审查，绝不修改 `./repo` 内任何文件。
2. 必须基于 `git -C ./repo diff origin/main...pr-251`、`pr-268`、`pr-270` 与实际源码核对最新 commit，不得只看 PR 描述。
3. 重点逐条核验上轮退回的 P1 是否已彻底闭环且无新 P0/P1：
   - **PR #251**：`PackageJournal` 不再误判旧 `unregistered` 日志为回滚；`PackageExecutor` 卸载与恢复有互斥保护；`DbalPluginRegistry` 首装/重装 `disabled` 后存在可达的启用入口；`0015–0040` 104 份历史迁移未改动。
   - **PR #268**：`RoleService` 显式树外权限提交校验与操作者越权检查无绕过；事务内版本 CAS 与并发锁闭环；旧 `11-ai-stream-optional.spec.ts` 已对齐清理。
   - **PR #270**：所有实际使用的数据库连接与容器操作在首次动作前经隔离核验并全程绑定容器 ID，`HttpClient` 显式禁代理直连；`LoadRunner` 收割后即撤销回收资格且发信号前验进程身份，reload PID 绑定核验过的 Master；`ReportGenerator` 强制恢复标记并复算 Redis 故障期原始样本。
4. 只有确认**零 P0/P1 阻断**的 PR 才能放进 `MERGE_ORDER`，并验证入选 PR 互相合入 `origin/main` 无语义/文本冲突。

## 输出格式（严格遵守）
第一行必须是且仅是以下格式之一：
- `MERGE_ORDER: 251 268 270`（只列通过的编号，按依赖顺序）
- `MERGE_ORDER: NONE`

随后分 PR 用简体中文给出简明逐条核验结论；若有未通过项，写明精确文件、行号与最低验收标准。
