# SandAdmin 真实库压测夹具

本目录只放真实库性能压测资产，不放生产业务代码：

- `fixture/`：经环境变量 `SANDADMIN_REAL_BENCH_ROUTES=1` 才挂载的压测路由与控制器；
- `schema/`：一次性压测库使用的 `sand_bench_*` 表结构，不属于宿主迁移；
- `wrk/`：wrk JSON 报告模板。

编排入口在仓根 `tools/perf/`：

```bash
php tools/perf/real-db-run.php --driver=pgsql15 --quick
php tools/perf/chaos/run-all.php --driver=pgsql15 --memory-seconds=300
```

目标红线、公开 Go/Java 对标与结果记录规则见 `docs/benchmarks/go-java-baseline.md`。

必须在干净检出中运行：不能存在 `server/.env`，也不能已有从同一检出启动的 Workerman。原因是 Workerman 使用共享 PID 文件，且宿主 `.env` 会覆盖压测注入的一次性数据库和 Redis 地址；脚本检测到这两种状态会拒绝启动，避免误停现有服务或误测宿主机服务。

边界：压测夹具通过 `server/config/plugin/sandrealbench` 临时符号链接挂入 Webman 插件路由扫描链，脚本结束即删除；不修改 `server/src`、宿主迁移、封存 SQL、`pet_retail`、进销存或旧 `sand-package`。
