# 前端统一整合 PR #197 Astra 6.3 r7 复审与审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

**绑定 HEAD** `17d1efb577bdda750d657ab80b00851d2ffaf78f`

1. **sudo 重放：通过。** 普通请求、上传、下载均在审批前后校验会话代数、令牌、组织及组织代数，切号、登出、切组织后阻止旧请求重放。
2. **迟到 401：驳回（P1）。** `adminClient.ts:224–227`、`ai.ts:103–104` 仅校验本页代数。跨页已换号但 `storage` 通知尚未到达时，旧 401 仍会删除新令牌。AI 当前会话统一清理已通过。
3. **跨页同步：驳回（P1）。** 缓存、组织、工作标签及代数清理已实现。但 `sessionState.ts:27–29` 换号先删再写，`globalEvents.ts:43` 收到滞后的删除事件后再次清除共享令牌，导致两页同时退出。
4. **范围通过，回归覆盖不足。** 169 个文件中 168 个位于 `web/`，另一个为既有 `tools/dev-only-paths.txt`。测试遗漏上述两种跨页竞态。

**终审结论：两处 P1 均已通过候选源码内存模拟复现，修复并补齐回归前禁止合并。** 未修改文件，未运行完整 Vitest 或真实浏览器验收。

模型记录（provider 均为 openai）：主 Agent `gpt-6.3-astra/high`。子任务请求与实际一致，`astra_medium__sudo`、`astra_medium__401`、`astra_medium__storage` 均为 `gpt-6-astra/medium`，`sol_high__scope` 为 `gpt-6.1-sol/high`。
=== RUN COMPLETE ===
