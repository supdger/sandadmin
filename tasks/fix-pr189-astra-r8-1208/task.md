# 精准收尾 PR #189 最后 2 处 Astra r7 阻断

仓库：`supdger/sandadmin`，分支：`feat/step2-unified-1208`（PR #189，当前 HEAD `76124ca6`）。

## 任务背景
Astra 6.2 r7 终审已确认 `DeferredPluginRegistry` 实现、CI 8/8 与范围均通过，仅剩最后 2 处精准安全与测试缺口：

1. **宿主冻结完成前一律拒绝签发插件身份，并调整启动顺序与补真库冻结测试**
   - 检查 `server/support/bootstrap.php`（第 62-76 行）：确保在加载任何可执行插件配置/文件**之前**先完成 `ConnectionRegistry::freezeHostExecutionAssembly()`（保留 `DeferredPluginRegistry` 延迟解析写连接，保证无库 worker 仍可正常启动、`bash tools/assert-security-headers.sh` 通过）。
   - 检查 `server/src/Infra/Db/Connection/ConnectionRegistry.php`（第 174-193 行）以及 HTTP、File、Task 三个调度入口：在签发任何插件执行身份前必须强制校验宿主装配**已完成冻结**；未完成冻结时一律 fail-closed 抛异常拒绝执行（即使手工绑定了目录和账本，也绝不允许在冻结前完成写入）。
   - 更新 `server/tests/Integration/Infra/Db/ConnectionRegistryIntegrationTest.php`（第 411-435 行）：
     - 验证未冻结前尝试签发插件身份并写入会被 fail-closed 拒绝（零写入）；
     - 新增真库集成测试，验证**同一个已冻结的 `ConnectionRegistry` 实例**在首次真实调度时通过 `DeferredPluginRegistry` 读取真实 PostgreSQL 宿主账本（不再仅用内存账本），并按宿主登记正确放行/拒绝。

2. **收紧 `PluginExecutionScope` 宿主调度来源校验，不再仅依赖可伪装调用栈类名**
   - 检查 `server/src/Infra/Db/Connection/PluginExecutionScope.php`（第 207-229 行）及调用方（`BizKernel` / 宿主 HTTP、File、Task 调度入口）。
   - 用不可伪造的宿主内部能力对象/私有句柄（例如仅在宿主冻结或 `ConnectionRegistry` 内部生成、仅持有在宿主调度器实例私有属性中的 `final` 能力令牌对象，外部代码无法 `new` 或伪造）校验调用来源，替代/加固易被伪装的 `debug_backtrace` 类名校验；确保没有宿主能力令牌的调用方，**即使传入已登记路由也会被拒绝**。
   - 同步更新 `server/tests/Unit/Infra/Db/Connection/ConnectionRegistryTest.php`（第 415-439 行），断言未持有宿主能力令牌的伪装调用方在**已登记路由和未登记路由上都会被拒绝**。

## 强约束
- 只改上述 2 处涉及的文件及测试，保留 `76124ca6` 已通过的 `DeferredPluginRegistry` 与冻结防换表语义；不触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。
- 完成后必须运行并记录全部通过证据：
  - `bash tools/assert-security-headers.sh`（确认 live Webman `127.0.0.1:19107` 正常监听并通过）
  - `bash tools/pre-merge.sh --fast`
  - `python3 tools/naming_check.py code`
  - `ConnectionRegistryTest` 与 PG15 真库 `ConnectionRegistryIntegrationTest`
- 普通 push 到 `feat/step2-unified-1208`，严禁 force push、新建 PR 或合并 PR。
- 在任务目录写 `RESULT.md`，首段写 3 行要点，末行输出 `=== RUN COMPLETE ===`。
