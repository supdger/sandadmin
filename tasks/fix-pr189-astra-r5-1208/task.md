# 修复 PR #189 最后 1 处精准阻断（PluginExecutionMiddleware 与合法键配错回调）

目标仓库：`supdger/sandadmin`，目标分支：`feat/step2-unified-1208`（PR #189，当前 HEAD `65d3c37c`）。
Astra 6.2 r4 终审已确认注册表重入、TOAST 阈值、任务入口、缓存/Redis、慢档迁移库、回退窗口、快照回档、PG17 TLS、部门并发、范围与 CI **全部通过**，**仅剩最后 1 处精准阻断，请只修此处，不要破坏其他已通过项**：

## 唯一必改项（收死插件主体与回调配对）
1. **`server/src/Http/Middleware/PluginExecutionMiddleware.php`（约第 39 行）**：
   - 问题：当遇到无法识别的回调（如闭包 Closure）时，当前先直接放行执行下游，不再检查 `(method, path)` 是否已在宿主插件路由表登记；导致已登记插件路由的处理器被换成闭包时不会触发拒绝。
   - 修复：先按请求 `(method, path)` 查询宿主插件路由登记表；只要该路径已登记为插件路由，而当前路由处理器无法识别（如闭包）或与宿主登记的处理器不匹配，**必须立即 fail-closed 拒绝（抛错/返回拒绝响应）**，绝不放行。
2. **`server/src/Http/BizKernel.php`（约第 122 行）与 `server/src/Application/File/FileRuntime.php`（约第 115 行）**：
   - 问题：HTTP 和文件入口的“已登记键”与“实际执行的回调”仍由调用方分别传入，未核验二者是否配对；且文件入口的 Webman 默认装配未注入用途绑定表。
   - 修复：
     - 将 HTTP 路由绑定和文件用途绑定的“受信任处理器/回调”本身纳入宿主登记表（或在 `PluginExecutionCatalog` / 宿主装配中绑定合法键与受信任处理器的对应关系，调度时只执行宿主登记绑定的处理器或严格校验传入回调身份与登记项完全一致，不配对即 fail-closed 拒绝）。
     - 在文件入口的 Webman 默认装配中显式注入宿主文件用途绑定表（与 `PluginExecutionCatalog` 对齐）。
3. **补齐真库/中间件集成负例测试（`ConnectionRegistryIntegrationTest.php` 及对应中间件单测）**：
   - 必须有一条真正经过 `PluginExecutionMiddleware` 的负例测试：已登记插件路由的处理器被换成闭包或未登记处理器时，中间件当场拒绝且不执行下游。
   - 必须有 HTTP 入口与文件入口“合法已登记键 + 配错回调”的负例测试，证明配错回调被拒绝且不进入插件执行域。

## 交付纪律
1. 只改上述 1 项相关代码与测试，严禁触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。
2. 本地跑通 `bash tools/pre-merge.sh --fast`、相关单测与 PG15 集成测试、`tools/naming_check.py code`。
3. 普通推送到 `origin feat/step2-unified-1208`（不新建 PR、不合并 PR），结果写入 `RESULT.md` 首段 3 行要点，末行输出 `=== RUN COMPLETE ===`。
