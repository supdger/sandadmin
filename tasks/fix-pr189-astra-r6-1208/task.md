在仓库 supdger/sandadmin 上，目标分支 `feat/step2-unified-1208`（PR #189，当前 HEAD `7a1f830b`）。

Astra 6.2 r5 终审已确认 **中间件、文件入口、任务入口、注册表重入、TOAST 阈值、缓存/Redis、慢档迁移库、回退窗口、快照回档、PG17 TLS、部门并发、范围与 CI 全部通过**，**仅剩最后 1 处精准阻断**，请只修此处，不要破坏其他已通过项：

### 最后 1 处阻断（`BizKernel.php:137`）
- 问题：`BizKernel::runInPluginHttpRoute(...)`（或对应方法）校验的是 `$handlerCallback`，但实际在插件身份域内执行并获得插件连接的却是调用方单独传入的任意闭包 `$work`（真库正例 `ConnectionRegistryIntegrationTest.php:224` 里就用字符串通过校验、却让另一个闭包拿插件连接完成写入）。
- 修复要求：
  1. 在 `server/src/Http/BizKernel.php` 中，让宿主把“已登记并核验通过的 HTTP 处理器”与实际执行强绑定：
     - 参照刚通过 r5 终审的 `FileRuntime.php`（第 125 行附近）的做法，由宿主在插件身份域内直接调用宿主登记表里绑定好的受信任处理器（trusted handler），而不是放行调用方单独塞进来的任意闭包 `$work`；
     - `PluginExecutionMiddleware` 链路也要保持完整打通（经过中间件时把宿主登记的处理器绑定执行，或把中间件的 `$next` 与宿主登记的路由处理器安全衔接，确保无法由外部伪造 `$work` 绕过）。
  2. 更新 `server/tests/Integration/Infra/Db/ConnectionRegistryIntegrationTest.php`（第 224 行附近）及相关单测：
     - 真库正例通过宿主登记的真实受信任处理器获得插件连接并完成写入（不再传另一个任意闭包拿插件连接）；
     - 覆盖“校验键与实际执行处理器不一致 / 非登记处理器试图拿插件身份”的拒绝负例。

### 纪律
- 只改上述 `BizKernel.php`、必要联动类（如有）及对应测试，严禁触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。
- 跑通 `bash tools/pre-merge.sh --fast`、相关单测与 PG15 `ConnectionRegistryIntegrationTest`、`python3 tools/naming_check.py code`。
- 普通 `git push origin feat/step2-unified-1208`（严禁 force push），不新建 PR，不合并 PR。
- 结果写入 `RESULT.md`，首段写 3 行要点，末行输出 `=== RUN COMPLETE ===`。
