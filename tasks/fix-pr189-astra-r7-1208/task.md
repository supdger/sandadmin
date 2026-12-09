在仓库 supdger/sandadmin 上，目标分支 `feat/step2-unified-1208`（PR #189，当前 HEAD `17b09156`）。

Astra 6.2 r6 终审已确认 **HTTP 入口、真库用例、文件入口、任务入口、注册表重入、TOAST 阈值、缓存/Redis、慢档迁移库、回退窗口、快照回档、PG17 TLS、部门并发、CI 与范围全部通过**，**仅剩最后 1 处精准阻断**，请只修此处，不要破坏其他已通过项：

### 最后 1 处阻断（`BizKernel.php:73` 与 `PluginExecutionScope.php:56`）
1. **固定宿主 `PluginExecutionCatalog`，禁止替换整份登记表**：
   - 问题：`BizKernel::fromRegistry()` 和 `BizKernel::fromConnection()` 仍允许调用方传入另一份 `PluginExecutionCatalog`；已有 `ConnectionRegistry` 固定了插件账本，却没有固定 HTTP 处理器登记表，导致调用方可以通过传入假登记表让任意控制器通过校验并获得已安装插件的身份。
   - 修复：在 `ConnectionRegistry`（以及 `BizKernel::fromRegistry()` / `fromConnection()`）中，像绑定宿主插件账本一样把宿主 `PluginExecutionCatalog` 也做“首次绑定冻结（bind-once）”——同一 `ConnectionRegistry` 一旦绑定过 `PluginExecutionCatalog`（或由宿主默认装配绑定），后续任何调用传入另一份不同实例/内容的 `PluginExecutionCatalog` 必须当场 fail-closed 抛错拒绝；`fromConnection()` 也遵循同样防整表替换约束。
2. **收紧 `PluginExecutionScope.php:56` 身份签发与负例**：
   - 审视 `PluginExecutionScope.php:56`：不要仅依赖可被 `Closure::bind` 绕过的调用栈类名判断；改用进程内不可伪造的包内凭证/私有宿主句柄（或仅允许宿主冻结装配期颁发的受信任入口调用）收紧签发边界，并把 `ConnectionRegistryTest.php:224` 的负例升级为真正验证“替换整份 `PluginExecutionCatalog` 被拒”和“绕过宿主装配直接向 `PluginExecutionScope` 申请身份被拒”。
3. **补齐测试**：
   - 在 `ConnectionRegistryTest.php` 与 `ConnectionRegistryIntegrationTest.php` 中补齐“替换整份 `PluginExecutionCatalog` 试图让未登记控制器拿插件连接 -> 拒绝且不进入插件执行域”的单测与真库集成负例。

### 纪律
- 只改上述相关代码与测试，严禁触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。
- 跑通 `bash tools/pre-merge.sh --fast`、相关单测与 PG15 `ConnectionRegistryIntegrationTest`、`python3 tools/naming_check.py code`。
- 普通 `git push origin feat/step2-unified-1208`（严禁 force push），不新建 PR，不合并 PR。
- 结果写入 `RESULT.md`，首段写 3 行要点，末行输出 `=== RUN COMPLETE ===`。
