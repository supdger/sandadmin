# 修复 PR #189 最后 2 项精准缺口（Astra r3 已通过 6/8，仅剩 2 项）

目标仓库：`supdger/sandadmin`，目标分支：`feat/step2-unified-1208`（PR #189，当前 HEAD `2c459a0f`）。
Astra 6.2 r3 终审已确认以下 6 项全部通过：缓存缩集与同端点 Redis 停启、慢档迁移库配置、回退窗口、真实快照回档与高水位、PG17 TLS 代理核验、部门删除并发、范围红线与 16/16 CI。
**仅剩 2 项精准缺口，请只修这 2 项，不要破坏其他已通过项：**

## 缺口 1：宿主 `BizKernel::fromRegistry()` 重复装配故障与三入口插件主体绑定
- 问题 1a（已复现的宿主故障）：在 `server/src/Http/BizKernel.php`（约第 68 行），同一进程级 `ConnectionRegistry` 连续两次调用 `BizKernel::fromRegistry($registry)`（不传自定义 `$pluginRegistry`）时，第一次成功，第二次因为每次默认 `new MemoryPluginRegistry()` 会触发 `"连接注册表已绑定宿主插件账本，禁止替换"` 抛错！
  - 修复：当未传入自定义插件账本且 `$registry` 已绑定宿主插件账本时，复用 `$registry` 已绑定的宿主账本（或在 `ConnectionRegistry` 提供安全的内部读取/幂等获取宿主账本方法），确保同一进程级 `ConnectionRegistry` 重复调用 `BizKernel::fromRegistry($registry)` 幂等成功，同时仍禁止外部用不同账本对象恶意替换！补一条集成/单元测试显式验证同一 `ConnectionRegistry` 连续两次调用 `BizKernel::fromRegistry($registry)` 均成功，而传入不同新账本对象时仍抛出拒绝异常。
- 问题 1b（三入口主体绑定）：
  - 在 HTTP（`BizKernel.php`）、文件（`FileRuntime.php`）和任务（`TaskExecutor.php` / `TaskRuntime.php`）入口，插件主体身份必须来自宿主已注册的路由/任务定义/插件清单绑定，而不是由外部调用方或任务处理器任意自报插件名和回调；同时把宿主 HTTP 生产路由分派接入到 `BizKernel` 的插件受控执行上下文（确保仓内生产路由确实经过该入口）。
  - 保持三入口真库集成测试（角色隔离、观测计数、日志脱敏）全部通过，并新增断言证明未在宿主注册的伪造插件名/越权自报主体被直接拒绝。

## 缺口 2：`OnlineChangeProbeTest.php`（约第 282 行）TOAST 容量阈值断言
- 问题：当前 TOAST 用例把 `OC_BYTE_LIMIT` 仅设为主堆大小（`pg_relation_size`），但 `tools/check-db-change.php:607` 比较的是表与索引加 TOAST 的总大小，导致主键索引单独就超过了主堆大小，无法证明漏算 TOAST 时测试会失败。
- 修复：在 `OnlineChangeProbeTest.php` 的 TOAST 用例中，从 PG 实测当前表的“主表 + 所有非 TOAST 索引”大小（即 `pg_table_size(oid) - COALESCE(pg_total_relation_size(reltoastrelid), 0) + pg_indexes_size(oid)`，或更直接 `pg_total_relation_size(oid) - pg_total_relation_size(reltoastrelid)`，确认 `toast_bytes > 0`），将 `OC_BYTE_LIMIT` 设为 `non_toast_bytes + 1`（或 `non_toast_bytes + floor(toast_bytes / 2)`），并明确断言：
  1. `non_toast_bytes < OC_BYTE_LIMIT`（不含 TOAST 时不会触发超限）；
  2. `total_bytes > OC_BYTE_LIMIT`（计入 TOAST 后才超过阈值）；
  3. 实际执行 `--probe` 返回 `BYTE_LIMIT_EXCEEDED`。

## 交付纪律
1. 只改上述 2 项相关代码与测试，不触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。
2. 本地跑通 `bash tools/pre-merge.sh --fast`、相关单元测试与 PG 集成测试、`tools/naming_check.py code`。
3. 普通推送到 `origin feat/step2-unified-1208`（不新建 PR、不合并 PR），结果写入 `RESULT.md` 首段 3 行要点，末行输出 `=== RUN COMPLETE ===`。
