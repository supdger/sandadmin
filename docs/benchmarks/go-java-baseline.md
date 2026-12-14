# SandAdmin 1.x 真实库性能基线与 Go/Java 对标

本文定义 1.x 真实库压测与故障演练的公开参照、目标红线、复跑命令和准出门禁。本文只把公开数据当参照系；SandAdmin 是否达标只看本仓脚本在同环境、同参数下的实测结果，不把公开数字换算成生产承诺。

## 公开参照系

以下来自 The Benchmarker `web-frameworks` 滚动数据集，抓取时间 2026-12-06，数据更新时间 2026-11-30 21:36:47 UTC；口径为 zrk 8 线程、每轮 15 秒、并发 64、Linux、16 核 AMD Ryzen 7 5700U。这里只列并发 64；该数据集会滚动，复核时必须重抓。

| 框架 | 版本 | c64 req/s | c64 P50 | c64 P99 | 来源 |
| --- | --- | ---: | ---: | ---: | --- |
| workerman | 5.2 / PHP 8.5 | 195616 | 0.302 ms | 0.755 ms | https://web-frameworks-benchmark.vercel.app/frameworks/php/workerman/ |
| webman | 2.2 / PHP 8.5 | 164525 | 0.356 ms | 0.778 ms | https://web-frameworks-benchmark.vercel.app/frameworks/php/webman/ |
| Vert.x | 5.2 / Java 27 | 159183 | 0.367 ms | 0.759 ms | https://web-frameworks-benchmark.vercel.app/frameworks/java/vertx/ |
| Quarkus | 3.39 / Java 27 | 122606 | 0.481 ms | 0.992 ms | https://web-frameworks-benchmark.vercel.app/frameworks/java/quarkus/ |
| Gin | 1.12 / Go 1.27 | 76829 | 0.662 ms | 2.897 ms | https://web-frameworks-benchmark.vercel.app/frameworks/go/gin/ |
| go-zero | 1.11 / Go 1.27 | 71481 | 0.702 ms | 3.276 ms | https://web-frameworks-benchmark.vercel.app/frameworks/go/go-zero/ |
| Spring Boot（条目标签 `spring`） | 4.2 / Java 27 | 46326 | 1.352 ms | 2.643 ms | https://web-frameworks-benchmark.vercel.app/frameworks/java/spring/ |
| Laravel（PHP FPM 底线参照） | 13.44 / PHP 8.5 | 1704 | 43.472 ms | 61.435 ms | https://web-frameworks-benchmark.vercel.app/frameworks/php/laravel/ |

Kratos 不在该数据集中。公开可复核的另一组数字来自 `zhufuyi/microservices_framework_benchmark`：Kratos 2.7.2、k6、50 并发、100 万请求，HTTP QPS 17085.13，中位延迟 2.01 ms，P95 8.68 ms，失败 0%；环境为 R7 6800H/16G 宿主机压 CentOS 8 虚拟机（8 核/4G）。来源：https://github.com/zhufuyi/microservices_framework_benchmark/blob/main/kratos/result.md 。这组测法与上表不同，不能横比。

这些数字都是最小 HTTP 工作负载。SandAdmin 本套件测的是真实数据库、鉴权/权限 SQL、雪花批量写、多组织分页和出箱消费，不能直接拿公开裸 HTTP 数字判优劣。

## 目标红线（准出门禁）

标准口径：4 核 4G 容器或更高、Workerman web worker 8、wrk 4 线程、64 连接、每场景连续 ≥30 秒、重复 3 轮取中位数、PostgreSQL 15/17 与 MySQL 8.4 分别建库、Redis 独立容器、应用与数据库同机回环。标准库造数：`sand_bench_item` 15000 行、12 个组织；`sand_bench_event_outbox` 3000000 行（快速冒烟 500000 行）。 出箱消费按 `shard_id` 把事件预先分区、worker 号取模认领，每次认领 10 条，模拟生产常见的分区消费者，而不是让全部 worker 抢同一批队首行。

| 场景 | 吞吐红线 | P95 红线 | 其他红线 |
| --- | ---: | ---: | --- |
| 常驻内存高频只读查询 `readonly_query`（Redis 缓存命中为主、miss 回库） | ≥5000 QPS | ≤50 ms | 总错误率 <0.1% |
| 高并发鉴权与权限校验 `authz_check` | ≥1000 QPS | ≤80 ms | 总错误率 <0.1% |
| 雪花 ID 高并发发号与批量写入 `snowflake_batch_write` | ≥500 QPS（即 ≥5000 行/秒） | ≤100 ms | 总错误率 <0.1%，无重复主键 |
| 多组织分页列表 `org_page_list` | ≥800 QPS | ≤300 ms | 总错误率 <0.1% |
| 事件出箱消费吞吐 `outbox_consume` | ≥300 QPS（每次批量 10，即 ≥3000 事件/秒） | ≤150 ms | 总错误率 <0.1% |

稳定性红线：

| 演练 | 准出 |
| --- | --- |
| 数据库写入背压与恢复 | 锁定窗口出现超时/连接层错误或 P95 ≥500 ms；解锁后窗口零 5xx、零连接层丢失且有完成请求 |
| Redis 临时断连 | 断连探针观察到 `cache_state=fallback`；断连窗口零 5xx、零连接层丢失；恢复后第二轮观察到 `cache_state=hit` |
| Workerman 平滑 reload | 严格计数负载下零 5xx、零客户端异常、零未完成请求 |
| 5 分钟长跑内存 | 混合流量 300 秒；web worker 合计 RSS 在 20% 暖机后前段窗口中位数与末段窗口中位数相比增长 ≤10%；零 5xx（连接层丢失单列报告，门禁归 reload 演练） |

门禁判定：

```bash
php tools/perf/gate.php <压测driver目录>/result.json
php tools/perf/gate.php <故障演练目录>/result.json
```

任一红线不达标即输出 `FAIL` 并退出 1。脚本不重算、不估算 wrk 之外的数据；缺失文件或缺失字段也失败。

## 一键复跑

前置：Linux（采样器依赖 `/proc`）、PHP 8.4+、Composer 依赖已安装、Docker、wrk、lsof、Python 3（含 aiohttp）。必须使用没有 `server/.env` 的干净检出，且同一检出不能已有 Workerman 在跑；否则脚本拒绝启动，避免误测宿主机服务或误停现有进程。本套件会自己拉取并启动一次性容器，结束时删除容器；不会修改 `server/src`、宿主迁移或 `.env`。

```bash
# PostgreSQL 15 快速冒烟（每场景 5 秒、1 轮）
php tools/perf/real-db-run.php --driver=pgsql15 --quick --workers=8

# PostgreSQL 15 标准口径
php tools/perf/real-db-run.php --driver=pgsql15 --duration=30 --repeat=3 --workers=8 --connections=64

# PostgreSQL 17 与 MySQL 8.4
php tools/perf/real-db-run.php --driver=pgsql17 --duration=30 --repeat=3 --workers=8
php tools/perf/real-db-run.php --driver=mysql84 --duration=30 --repeat=3 --workers=8

# 三库顺序矩阵
php tools/perf/real-db-run.php --driver=all --duration=30 --repeat=3 --workers=8

# 四类故障演练（memory-soak 默认 300 秒）
php tools/perf/chaos/run-all.php --driver=pgsql15 --memory-seconds=300
```

输出位置：

- 压测：`server/runtime/real-db-bench/<运行号>/<driver>/result.json`、`report.md`、`sampler.csv`、wrk 原始输出。
- 演练：`server/runtime/real-db-chaos/<运行号>-<套件>/result.json`、原始负载输出、`sampler.csv`（适用时）。

`runtime/` 不入库；PR 只能摘真实运行后的数字，并必须同时写明硬件、worker 数、时长、轮次、数据库版本和受限项。

## 指标口径

- QPS/RPS：wrk 完成请求数 ÷ 测量时长；多轮取中位数。
- 延迟：wrk 单轮 P50/P95/P99/P99.9，多轮取各轮分位中位数；报告同时保留原始 JSON。
- 错误率：门禁使用 `tools/perf/strict_load.py` 的 10 秒严格计数（HTTP 5xx + 客户端异常）÷ 完成请求数；它每笔请求等待结果后才发下一笔，并关闭 aiohttp 对幂等请求的自动重试。客户端无法百分之百区分“在途请求被丢”和“keep-alive 空闲关闭竞态”，所以 reload 红线的零客户端异常是故意从严口径。wrk connect/read/write/timeout 仍保留在报告中作连接层抖动证据。
- Worker 内存曲线：`tools/perf/sampler.php` 每秒记录 web worker 数量、合计 RSS、单进程最大 RSS；不统计 master、monitor、任务进程。
- CPU：采样器按 `/proc/<pid>/stat` 差分估算 web worker CPU 百分比。
- 数据库/Redis 连接占用：采样器统计 web worker 到数据库、Redis 端口的 TCP 连接数。PHP 同步驱动模型下不是跨进程共享连接池；这里的“池占用”是每个 worker 自有连接的占用水位。

## 环境受限时的记录规则

- 容器或 CI 小于 4 核 4G、同机客户端抢 CPU、事件循环不是 `event` 扩展、Docker 网络走用户态代理时，必须在 PR 摘要明确写“环境受限”。
- 不达标不得改数字；可以附失败项和下一步归因，但不能把冒烟结果写成标准口径达标。
- 如果需要 24 小时浸泡、多实例滚动或跨机客户端，应另开专项；本套件的红线只覆盖本文列出的 30 秒级真实库场景、四类故障演练和 5 分钟内存长跑。
