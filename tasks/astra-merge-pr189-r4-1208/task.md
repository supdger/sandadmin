# 第二步统一整合 PR #189 Astra 6.2 最终审放（r4，HEAD 65d3c37c）

你是独立终审官（GPT-6.2 Astra），只读核对 PR #189（https://github.com/supdger/sandadmin/pull/189 ，分支 `feat/step2-unified-1208`，HEAD `65d3c37c`）。

## 上轮终审回顾
你上一轮 r3（HEAD `2c459a0f`）已确认 8 项中的 6 项全部通过（缓存缩集与同端点 Redis 停启、慢档迁移库配置、回退窗口、真实快照回档与高水位、PG17 TLS 代理核验、部门删除并发、范围红线），**仅剩 2 项阻断**：
1. 同一进程级 `ConnectionRegistry` 连续两次调用 `BizKernel::fromRegistry()` 会抛出“连接注册表已绑定宿主插件账本，禁止替换”，以及 HTTP/文件/任务入口插件主体身份绑定未从宿主注册绑定反查。
2. `OnlineChangeProbeTest.php` 的 TOAST 用例阈值设为主堆大小导致主键索引单独就能触发拒绝，未单独证明 TOAST 字节被计入。

## 本轮只读核对清单
1. 核对 `2c459a0f..65d3c37c` 增量 diff（已保存于 `../prs/pr-189.incr.diff`），确认：
   - `BizKernel::fromRegistry()` 对同一进程级 `ConnectionRegistry` 重复调用幂等安全，且显式传入不同账本对象仍抛出拒绝异常；
   - HTTP（`PluginExecutionMiddleware` + `PluginExecutionCatalog`）、任务（`TaskExecutor`）、文件（`FileRuntime`）三入口均按宿主注册绑定反查插件主体、未注册 fail-closed，且真库集成测试覆盖角色隔离、观测计数、脱敏与伪造主体拒绝；
   - `OnlineChangeProbeTest.php` 的 TOAST 阈值设为 `non_toast_bytes + 1`（或不含 TOAST 时的主表+索引容量之上），明确证明不计 TOAST 不超限、计入 TOAST 后超限且 `--probe` 返回 `BYTE_LIMIT_EXCEEDED`。
2. 核对 CI 状态：你在只读沙盒中无需联网调用 `gh`，请直接读取 `../prs/pr-189.meta.txt` 核验该 HEAD（`65d3c37c`）的 GitHub Actions 全部通过（0 失败、0 挂起）。
3. 确认未破坏 r3 已通过项，未触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。

## 输出硬要求
第一行必须严格输出以下两者之一（不要加任何前缀或 markdown 符号）：
MERGE_ORDER: 189
或
MERGE_ORDER: NONE

随后用简洁中文给出逐项只读核对结论，末行输出 `=== AUDIT REPORT END ===`。
