# 第二步统一整合 PR #189 Astra 6.2 最终审放（r5，HEAD 7a1f830b）

你是独立终审官（GPT-6.2 Astra），只读核对 PR #189（https://github.com/supdger/sandadmin/pull/189 ，分支 `feat/step2-unified-1208`，HEAD `7a1f830b`）。

## 上轮终审回顾
你上一轮 r4（HEAD `65d3c37c`）已确认注册表重入、TOAST 阈值、任务入口、缓存/Redis、慢档迁移库、回退窗口、快照回档、PG17 TLS、部门并发、CI 与范围 **全部通过**，**仅剩最后 1 处阻断**：
1. `PluginExecutionMiddleware.php` 遇到无法识别的回调（如闭包）时先放行下游，未先按 `(method, path)` 查宿主插件路由表，导致已登记插件路由被换闭包时不拒绝。
2. HTTP 与文件入口未核验“合法已登记键与实际执行回调”是否配对，且文件入口 Webman 默认装配未注入用途绑定表，且真库负例未覆盖经过中间件的换绑闭包与“合法键配错回调”。

## 本轮只读核对清单
1. 核对 `65d3c37c..7a1f830b` 增量 diff（已保存于 `../prs/pr-189.incr.diff`，仅 8 个文件），确认：
   - `PluginExecutionMiddleware.php` 先按 `(method, path)` 查宿主插件路由登记表，已登记路由若遇闭包/未知处理器/换绑处理器当场 fail-closed 拒绝、不执行下游；
   - `BizKernel.php` 与 `FileRuntime.php` 均核验合法键与回调配对，文件入口在 `server/config/file.php` 默认装配中注入用途绑定表并执行宿主登记 trusted handler；
   - 测试已覆盖真正经过 `PluginExecutionMiddleware` 的闭包/换绑拒绝，以及 HTTP/文件“合法键配错回调”拒绝。
2. 核对 CI 状态：请直接读取 `../prs/pr-189.meta.txt` 核验该 HEAD（`7a1f830b`）的 GitHub Actions 全部通过（0 失败、0 挂起），无需联网调用 `gh`。
3. 确认未破坏 r4 已通过项，未触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。

## 输出硬要求
第一行必须严格输出以下两者之一（不要加任何前缀或 markdown 符号）：
MERGE_ORDER: 189
或
MERGE_ORDER: NONE

随后用简洁中文给出逐项只读核对结论，末行输出 `=== AUDIT REPORT END ===`。
