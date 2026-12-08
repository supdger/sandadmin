# 第二步统一整合 PR #189 Astra 6.2 最终审放结果（r4）

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

1. **插件主体绑定仍阻断合并。** HTTP 中间件遇到无法识别的回调时，会先执行下游，再也不会检查该路径是否已登记。因此，即使已登记插件路由的处理器被换成闭包，也不会触发拒绝。现有真库负例直接调用 `BizKernel`，没有经过这段中间件。[中间件第 39 行](server/src/Http/Middleware/PluginExecutionMiddleware.php#L39) · [真库用例第 179 行](server/tests/Integration/Infra/Db/ConnectionRegistryIntegrationTest.php#L179)
2. **三入口核对结果。** 任务入口按宿主登记的任务类型反查主体，缺少绑定即拒绝。HTTP 和文件入口能拒绝未知键，但已登记键与实际执行的回调仍由调用方分别传入，未核验二者是否配对。文件入口的 Webman 默认装配也未注入用途绑定表。真库测试覆盖了三入口的数据库角色隔离、每入口 3 条观测记录和脱敏，但未覆盖“合法键配错回调”。[HTTP 调度](server/src/Http/BizKernel.php#L122) · [文件调度](server/src/Application/File/FileRuntime.php#L115) · [任务调度](server/src/Task/TaskExecutor.php#L86)
3. **注册表重入通过。** 同一 `ConnectionRegistry` 连续两次调用 `BizKernel::fromRegistry()` 会复用已绑定的执行域。显式传入不同账本对象仍抛出拒绝异常，两种行为均有回归测试。
4. **TOAST 阻断已解除。** 阈值为 `non_toast_bytes + 1`。测试断言主表连同索引仍低于阈值，计入 TOAST 后超过阈值，且 `--probe` 实测分支返回 `BYTE_LIMIT_EXCEEDED`。[阈值与断言](server/tests/Integration/Infra/Migration/OnlineChangeProbeTest.php#L304)
5. **CI 与范围通过。** 本地快照对应 PR #189、分支 `feat/step2-unified-1208`、HEAD `65d3c37c`，8 项成功、0 失败、0 挂起。保存的增量与 Git 差异逐字节一致。18 个变更文件未触碰 `pet_retail`、进销存、旧 `sand-package` 或封存的 `0001–0007` SQL。其余 r3 已通过项未见增量回归，本轮按要求只读核对，未在本地重跑。

主审实际记录为 `gpt-6.2-astra / high / openai`。子任务 `astra__entry_bindings`、`astra__toast_scope` 均请求 `gpt-6.2-astra / medium`，实际记录均为 `gpt-6.2-astra / medium / openai`。

=== AUDIT REPORT END ===
=== RUN COMPLETE ===
