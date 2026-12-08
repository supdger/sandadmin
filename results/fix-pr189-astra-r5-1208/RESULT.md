- 已修复并推送：PR #189 分支 `feat/step2-unified-1208` 远端已从 `65d3c37c` 快进到 `7a1f830ba6b09201fbb7e59b14f06d4de3c02e98`。
- 修复效果：插件 HTTP 路由先按 `(method,path)` 查宿主登记表，闭包/未知处理器/换绑处理器一律 fail-closed；HTTP 与文件入口均核验合法键和回调配对，文件入口实际执行宿主登记 trusted handler。
- 验证结论：独立验收通过；`tools/pre-merge.sh --fast`、PHPStan、命名检查、目标单测与 PG15 集成测试均真实通过，未触碰禁止范围。

## 提交与推送

- 仓库：`/Users/supdger/agent-work/assistant/fix-pr189-astra-r5-1208/repo`
- 分支：`feat/step2-unified-1208`
- base：`65d3c37c9e20abca0fface3e9eea7f3fd1477123`
- 提交：`7a1f830ba6b09201fbb7e59b14f06d4de3c02e98`（`fix(step2): 核验插件执行回调配对`）
- 推送：普通 `git push origin feat/step2-unified-1208`，非 force；推送后远端已验证指向 `7a1f830ba6b09201fbb7e59b14f06d4de3c02e98`
- 未新建 PR，未合并 PR

## 修改范围

仅以下 8 个文件：

- `server/config/file.php`
- `server/src/Application/File/FileRuntime.php`
- `server/src/Application/Plugin/PluginExecutionCatalog.php`
- `server/src/Http/BizKernel.php`
- `server/src/Http/Middleware/PluginExecutionMiddleware.php`
- `server/tests/Integration/Infra/Db/ConnectionRegistryIntegrationTest.php`
- `server/tests/Unit/Http/Middleware/PluginExecutionMiddlewareTest.php`
- `server/tests/Unit/Infra/Db/Connection/ConnectionRegistryTest.php`

未触碰 `pet_retail`、进销存、旧 `sand-package`、封存 `0001-0007` SQL、迁移 SQL 或无关前端/工作流文件。

## 关键实现

- `PluginExecutionMiddleware`：先按请求 `(method,path)` 查宿主插件路由登记；未登记路径维持原放行语义；已登记路径的当前路由回调不可识别（如 Closure）或与登记处理器不一致时，在执行下游前抛 `ConnectionAccessException`。
- `PluginExecutionCatalog`：HTTP 登记按 `(method,path)` 绑定受信任 `handler + plugin`；重复路由绑定直接拒绝；文件用途按 `usage => plugin + trusted handler` 登记；闭包按对象身份比对，对象/静态/字符串回调按可归一化身份严格比对。
- `BizKernel`：`dispatchPluginHttpRoute()` 接收路由对象真实回调，在进入插件执行域前核验当前回调与登记处理器完全一致。
- `FileRuntime`：文件用途调度先核验传入回调与登记 trusted handler 配对，实际执行登记 trusted handler；Webman 默认装配显式读取 `file.php` 的 `plugin_file_usages` 并注入 `PluginExecutionCatalog::fromDefaultFile(...)`。

## 负例覆盖

- 中间件负例：已登记 `/plugin/notes` 被换成未注册处理器或 Closure 时，真实经过 `PluginExecutionMiddleware::process()`，抛 `ConnectionAccessException`，且 downstream 标记保持 `false`。
- HTTP 负例：合法登记键 `inventory\Http\OrderController::ping` 配伪造回调 `inventory\Http\OrderController::forged` 时被拒绝，且未进入插件执行域；合法键 + 正确回调正例仍可执行，证明不是全量拒绝。
- 文件负例：`inventory.files` 合法用途键配另一个 Closure 时被拒绝，且未进入插件执行域；合法正例必须传入同一个登记 Closure，实际执行宿主登记 trusted handler。

## 验证证据

实现方与独立验收方均重跑关键测试，结果一致：

- `bash tools/pre-merge.sh --fast`：通过，exit 0；含契约一致性、路由权限、安全扫描、双库迁移内容门禁、TypePHP diff、strict types、PHPStan level max、deptrac、命名自查、前端 typecheck/lint/vitest、PHPUnit unit 全套。
- PHPUnit unit 全套：`1595 tests, 9910 assertions` 通过；仍有仓库既有 `PHPUnit Deprecations: 5`，门禁 exit 0。
- 目标单测：`cd server && vendor/bin/phpunit --testsuite unit --filter 'PluginExecutionMiddlewareTest|ConnectionRegistryTest'`：OK，`27 tests, 43 assertions`。
- PG15 集成：`ConnectionRegistryIntegrationTest`：OK，`4 tests, 130 assertions`（本机隔离容器 `sandadmin-pr189-pg15`）。
- PHPStan：`vendor/bin/phpstan analyse --memory-limit=512M --no-progress`：`[OK] No errors`。
- 命名检查：`python3 tools/naming_check.py code <改动文件>`：exit 0，无 FAIL/WARN。
- `git diff --check`：通过。
- 独立验收另用临时探针验证闭包、invokable、大小写变体、错误处理器、重复绑定等边界，14/14 符合预期；探针未写入仓库且已删除。

## 残余说明

- 未跑 MySQL 8.4 集成矩阵；本次指定 PG15，PG15 已真实通过。
- 未跑 `tools/pre-merge.sh --full`；本次指定 `--fast`，且已通过。
- 独立验收记录的 HTTP 入口结构性限制：`dispatchPluginHttpRoute` 因中间件管道模式仍执行传入 `$work`，核验是“合法键 + 当前路由回调身份一致”的严格校验；这是本轮需求允许的方案之一，不是本轮回归。文件入口已进一步只执行宿主登记 trusted handler。

=== RUN COMPLETE ===
