# 精准收尾 PR #194 最后 2 处 Astra r2 阻断

仓库：`supdger/sandadmin`，分支：`feat/perf-observability-resilience-1208`（PR #194，当前 HEAD `56b9ffa0`）。

## 任务背景
Astra 6.2 r2 终审已通过 `ProcessRecycle`、任务 `trace_id` 续传、Redis 重连测试与慢档 Redis 配置，仅剩最后 2 处精准小缺口：

1. **高危后台路由指标归组与标签对齐契约**
   - 检查 `server/src/Infra/Mcp/Biz/BusinessCatalog.php`（第 87 行附近）中列出的全部高危操作与 `contract/openapi.yaml`（第 288 行附近）规定的指标契约标签（`high-risk`）。
   - 修复 `server/src/Infra/Observability/HttpMetrics.php`（第 74 行附近）：
     - 将 `POST /api/admin/v1/users/export` 以及 `BusinessCatalog` 中列出的所有高危后台操作路由统一纳入高危归组，绝不按完整路由单列导出调用量；
     - 将归组后的导出标签与 `contract/openapi.yaml` 对齐为 `high-risk`（同步检查测试与文档引用，保持全仓一致）；
     - 在对应单元测试中新增对 `POST /api/admin/v1/users/export` 及归组标签 `high-risk` 的断言，确认原始路径不出现在 Prometheus 输出中。

2. **补齐平滑重载拒绝启动不误停已有服务的回归测试**
   - 检查 `tools/accept-graceful-drain.php`（第 812 行附近）的清理分支。
   - 补写一条真实回归测试：先启动一个占位/存活子进程并写入/模拟已有服务运行状态，再触发 `accept-graceful-drain.php` 遇到已有服务拒绝启动的路径，明确断言：
     - 脚本按预期拒绝启动并返回非零退出码；
     - 拒绝退出后，原有的存活进程**依然存活**（未被误杀），测试结束后再由测试自身清理占位进程。

## 强约束
- 只改上述 2 处涉及的文件及测试，不要改动已通过的其他逻辑，不触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。
- 完成后运行并记录通过证据：
  - `php tools/check-test-integrity.php`
  - `bash tools/pre-merge.sh --fast`
  - `python3 tools/naming_check.py code`
  - `HttpMetrics` 与 `accept-graceful-drain` 相关 PHPUnit 定向测试
- 普通 push 到 `feat/perf-observability-resilience-1208`，严禁 force push、新建 PR 或合并 PR。
- 在任务目录写 `RESULT.md`，首段写 3 行要点，末行输出 `=== RUN COMPLETE ===`。
