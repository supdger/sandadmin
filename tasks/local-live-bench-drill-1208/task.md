# 本机真实环境执行 1.x 主干压测基准与高可用故障演练验收

仓库：`supdger/sandadmin`，分支：`main`（PR #194 已合入，commit `fc085b52`）。

## 为什么放在本机
本机具备真实 Redis / PostgreSQL / MySQL（OrbStack / 本机服务）与 Workerman 多进程常驻环境，可直接产出 1.x 四道关要求的真实压测数字与故障演练实测证据。

## 任务内容
1. 基于最新 `main` 分支，在本机启动真实 Workerman/Webman 服务及本机可用数据服务（Redis、PostgreSQL/MySQL，如使用容器一律通过轻量命令行后端，不启动 Docker Desktop）。
2. 逐项执行 PR #194 落地的真实演练与基准脚本：
   - 平滑重载与优雅停机演练（`tools/accept-graceful-drain.php`）；
   - Redis 断连恢复实测（`server/tests/Integration/Infra/Resilience/RedisReconnectTest.php`）；
   - 性能压测基准脚本（查仓库中 PR #194 落地的基准脚本并实跑，记录 QPS、P50/P95/P99 延迟、错误率与内存常驻变化）；
   - 确认高危路由指标脱敏（`route="high-risk"`）和任务 `trace_id` 透传在真实运行态正常。
3. 本任务以实测验收与出数为主，**不要修改或推送 `main`**；若发现真实环境下的代码缺陷，记录完整复现步骤与堆栈并在报告中标出，以便单独开分支修复。

## 强约束
- 不触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。
- 在任务目录写 `RESULT.md`，首段写 3 行要点（含平滑重载结论、Redis 演练结论、实测 QPS 与 P95/P99 数字），末行输出 `=== RUN COMPLETE ===`。
