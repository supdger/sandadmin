# 运行时观测与高可用治理 PR #194 Astra 6.2 最终审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

1. **运行时有真实实现，但内存回收可能失效。** 请求结束时会清理上下文并检查残留事务，平滑重载会停止接收新连接、等待在途请求和 SSE，并在超时后强制收尾。阻断点在内存回收顺序：先标记“已请求回收”，再写账本，最后发送 `SIGUSR2`。若磁盘写入抛错，信号不会发出，同一实例后续也会跳过重试。[回收逻辑](https://github.com/supdger/sandadmin/blob/b2be52fe/server/src/Infra/Runtime/ProcessRecycle.php#L133-L148) · [账本写入](https://github.com/supdger/sandadmin/blob/b2be52fe/server/src/Infra/Runtime/WorkerRecycleHistory.php#L44-L52)
2. **指标与追踪未发现直接泄露租户标识，但有两处缺口。** Prometheus 抓取要求 Bearer 令牌，已核对的标签未包含租户、用户、凭证或 SQL。角色授权等高危操作仍按各自路由导出，可见其调用次数和状态。后台任务恢复了日志中的 `trace_id`，但任务发起 HTTP 外呼时会生成新链路，无法端到端关联。[指标分类](https://github.com/supdger/sandadmin/blob/b2be52fe/server/src/Infra/Observability/HttpMetrics.php#L70-L82) · [链路解析](https://github.com/supdger/sandadmin/blob/b2be52fe/server/src/Infra/Http/RequestTraceResolver.php#L36-L45)
3. **演练调用真实依赖，但可能误停已有服务。** 新增三项集成测试使用真实数据库、Redis 和 Workerman，未见 Fake、Stub 或 `markTestIncomplete`。重载演练发现同一工作区已有服务时会拒绝启动，清理阶段却仍从共享 PID 文件取值，可能停掉原服务。Redis 演练也接受“断开 0 条连接”，且只覆盖测试直接构造的客户端。压测脚本实际调用 `wrk`，现有材料缺少本提交新增写入、缓存读取场景的实测结果；鉴权场景沿用固定内存夹具。[演练清理](https://github.com/supdger/sandadmin/blob/b2be52fe/tools/accept-graceful-drain.php#L808-L813) · [Redis 断言](https://github.com/supdger/sandadmin/blob/b2be52fe/server/tests/Integration/Infra/Resilience/RedisReconnectTest.php#L21-L39)
4. **变更范围通过。** 保存的完整 diff 与本地 `origin/main...HEAD` 的 SHA-256 一致。79 个变更文件均未触碰 `pet_retail`、进销存、旧 `sand-package` 或封存的 `0001–0007` SQL。
5. **PR 快照全绿。** 提交 `b2be52fe` 的 GitHub Actions 共 17 项成功，0 失败、0 挂起，含 `test-integrity`；另有 Devin Review 成功。合入 `main` 后运行的慢档会执行完整 PHPUnit，但未配置新增演练所需的 Redis 服务。本轮仅做只读核对，未重跑压测或演练。[CI 快照](/Users/supdger/agent-work/assistant/astra-merge-pr194-1208/prs/pr-194.meta.txt) · [慢档工作流](https://github.com/supdger/sandadmin/blob/b2be52fe/.github/workflows/merge-gates-slow.yml#L48-L76)

模型记录：主审 `gpt-6.2-astra / high / openai`。子任务 `astrahigh__runtime`、`astrahigh__metrics`、`astrahigh__drills` 各自请求与实录均为 `gpt-6.2-astra / high`，provider 均为 `openai`。

=== AUDIT REPORT END ===
=== RUN COMPLETE ===
