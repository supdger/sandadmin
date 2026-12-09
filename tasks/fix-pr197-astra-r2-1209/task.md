仓库：supdger/sandadmin
分支：feat/web-unified-1208（PR #197）

任务目标：精准修复本轮 Astra 6.2 终审查出的 3 项前端阻断，推普通 commit 到 `feat/web-unified-1208`（严禁 force push、新建 PR 或合并 PR），跑通前端全量校验与构建。

必须全部修复的 3 项阻断：
1. **角色成员页防并发覆盖恢复已撤销角色**（`web/src/pages/rbac/members/RoleMembersPage.tsx:61`、`web/src/api/v1/users.ts:120`）
   - 若现有后端接口不支持原子增删或带版本条件写，按 Astra 建议在本前端单先交付安全只读成员页（或严格按最新用户详情 + 版本冲突拒绝覆盖，禁止从陈旧列表快照直接全量 PUT 覆盖把另一管理员已撤销的敏感角色写回）；补两位管理员并发撤权回归测试。
2. **流式 A2UI 卡片防 DAG 指数展开冻结与畸形消息校验**（`web/src/components/a2ui/A2uiRenderer.tsx:131`、`web/src/components/a2ui/streamParser.ts:34`、`web/src/components/a2ui/surface.ts:71`）
   - 在消息进入状态更新前严格校验 `components` 等字段类型；渲染器对每张卡限制总展开节点数上限与最大深度（防共享子树指数展开），超限或畸形时只拒绝该卡并保证后续正常消息仍可显示；补对应回归测试。
3. **生产构建无条件排除 `mockServiceWorker.js`**（`web/vite.config.ts:65`、`:68`）
   - 无论 `VITE_ENABLE_MOCKS` 是否为 `true`/`1`，生产构建都必须从实际解析后的 `outDir`（兼容绝对路径与相对路径）无条件移除 `mockServiceWorker.js`，并补测试在 `VITE_ENABLE_MOCKS=true` 生产构建下扫描产物确认零残留。

约束与验收：
- 仅改动 `web/`，不触碰 `server/` 或封存迁移，不新增 skip/incomplete/作弊替身。
- 跑通 `cd web && pnpm typecheck && pnpm lint && pnpm test && pnpm build` 及 `VITE_ENABLE_MOCKS=true pnpm build` 产物扫描。
- 普通 `git push origin HEAD:feat/web-unified-1208`，在 `RESULT.md` 首段用 3 行要点写清修复提交 SHA、3 项验证结果与测试计数，末行输出 `=== RUN COMPLETE ===`。
