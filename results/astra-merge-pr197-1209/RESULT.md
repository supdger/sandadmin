# 前端统一整合 PR #197 Astra 6.2 最终审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

**首要阻断是角色成员页可能恢复已经撤销的权限。** PR #197 的 154 个变更文件全部位于 `web/`，未改动 `server/` 或封存迁移。指定元数据确认分支为 `feat/web-unified-1208`，HEAD 为 `541e407f230a64e9f743fb15cda50aaae293c140`，18 个 CI 检查和 1 个评审状态均成功。[PR 元数据](../prs/pr-197.meta.txt)

1. **移除一个角色可能重新授予另一个角色。** 成员页从列表快照取出用户的全部角色，删掉目标角色，再用 `PUT` 覆盖完整集合。若另一位管理员已撤销该用户的敏感角色，旧页面随后移除一个普通角色，就会把敏感角色一并写回。读写按钮的权限分离正确，问题发生在有写权限的正常操作中。修复应采用原子增删或带版本校验的条件写，并覆盖两位管理员并发撤权的回归场景。若本单现有接口仅支持无条件覆盖，可先交付只读成员页。[RoleMembersPage.tsx:61](./web/src/pages/rbac/members/RoleMembersPage.tsx:61) · [users.ts:120](./web/src/api/v1/users.ts:120)

2. **一张流式 A2UI 卡片可能冻结整个工作台标签页。** 渲染器同步展开每个子组件引用，环检测只记录当前路径。多个分支共享子树时，同一子树会被反复展开，渲染量可随层数指数增长。流解析还只检查顶层消息键，错误类型的 `components` 可直接进入状态更新。修复应在入状态前验证消息结构，对每张卡限制总展开节点数和深度，超限或畸形时只拒绝该卡，并验证后续消息仍可显示。文本渲染和外链协议检查未发现可定位的 XSS。[A2uiRenderer.tsx:131](./web/src/components/a2ui/A2uiRenderer.tsx:131) · [streamParser.ts:34](./web/src/components/a2ui/streamParser.ts:34) · [surface.ts:71](./web/src/components/a2ui/surface.ts:71)

3. **生产包仍可携带 MSW worker。** 构建插件在 `VITE_ENABLE_MOCKS=true` 或 `1` 时保留 `mockServiceWorker.js`。使用绝对 `outDir` 时，清理路径也会指错目录。生产入口会裁掉 mock 注册代码，未发现该残留能直接触发假登录。要满足本单的产物剔除要求，应无条件从实际生产输出目录排除该文件，并对上述配置扫描最终产物。[vite.config.ts:65](./web/vite.config.ts:65) · [vite.config.ts:68](./web/vite.config.ts:68)

组织头已覆盖普通请求、上传、下载和 AI 流；主动登出和会话失效均清理查询缓存。开发入口不会新注册离线 worker。测试差异未见新增跳过、未完成标记或用替身代替被测行为。用户提供的 Semi MCP 55 次核验、Playwright 48 项走查及 9/9 E2E 沿用为既有证据。本轮只读，未重新构建或运行 E2E；仓内 Playwright 配置使用开发服务器和 MSW，无法证明生产包内容。[main.tsx:30](./web/src/main.tsx:30) · [playwright.config.ts:23](./web/playwright.config.ts:23)

模型记录：主审为 `gpt-6.2-astra / high / openai`。子任务 `build_tests`、`auth_cache`、`a2ui` 均请求继承父配置，三个任务线程记录均为 `gpt-6.2-astra / high / openai`。
=== RUN COMPLETE ===
