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

边界：压测夹具通过 `server/config/plugin/sandrealbench` 临时符号链接挂入 Webman 插件路由扫描链，脚本结束即删除；不修改 `server/src`、宿主迁移、封存 SQL、`pet_retail`、进销存或旧 `sand-package`。
