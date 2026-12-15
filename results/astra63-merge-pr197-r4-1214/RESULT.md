# 前端统一整合 PR #197 Astra 6.3 复审与审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

**HEAD** `4c4890245eb6ef4e4c2a36318e5397e1fb7f2579`

1. **会话隔离：驳回。** 单窗口正常登出、401、换号清理及权限等待已修复，但仍有阻断问题。
   - **新增 P1**：`adminClient.ts:309–320` 的 sudo 自动重放未绑定原会话和组织，可能将 A 的旧操作以 B 的身份重新提交。
   - `authToken.ts:5–46` 跨窗口共享令牌，但会话代数、缓存、组织和标签未同步清理。
   - `adminClient.ts:196–198` 旧请求迟到的 401 可注销新账号。`api/v1/ai.ts:99–102` 的流式请求收到 401 仅提示错误，未清理会话。
2. **A2UI：通过。** `validation.ts` 使用 `Map.has/get`，回归测试覆盖 `toString`、`constructor`、`__proto__` 等。
3. **改动范围：通过。** 167 个文件，166 个位于 `web/`，其余仅为合规门禁名单。未触碰后端、封存 SQL、composer.lock 或旧业务。
4. **生产剔除：通过静态核验。** SAND-DEV、MSW、dev-login 剥离链完整，CI 发行自检成功。本轮只读，未重新构建生产包。

**结论：r3 会话隔离尚未彻底关闭，且新增跨身份操作重放风险，禁止合并。**

全程只读，无文件修改。主 Agent `gpt-6.3-astra / high / openai`。子任务 `session`、`scope`、`production` 各请求并实际使用 `gpt-6-astra / medium / openai`。
=== RUN COMPLETE ===
