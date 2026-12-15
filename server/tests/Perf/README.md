# SandAdmin 1.x 无库性能基线压测

本目录保存无库性能基线的服务端夹具与说明；可复跑编排脚本在仓根 `tests/perf/`。两者一起用来给 1.x 框架本身定性能基线。它只测 HTTP 路由、全局中间件、鉴权中间件链、JSON 编码、输入校验、插件路由分发和 SSE 长连接；不建库、不迁移、不连接数据库或 Redis，也不把内存鉴权桩说成真实登录吞吐。

`server/tests` 与仓根 `tests` 都按既有发布剔除清单作为开发测试资产维护，不是生产运行入口；压测脚本放在仓根 `tests/perf/`，因此不需要新增或修改发布剔除清单。夹具不改登录、会话、权限、令牌、框架内核或运行时代码；`auth-pass` / `auth-reject` 只把 `Authenticator` 的会话存储查询替换为进程内固定映射，中间件本体仍是仓内真实 `AuthMiddleware`。

设计高标准 54 条逐项适用性见 [`design-applicability.md`](./design-applicability.md)；结论是不把数据库、多实例、迁移、混沌、发布和 24 小时浸泡偷偷塞进本任务。

## 快速运行

```bash
cd server
composer install
ulimit -n 10240
php ../tools/bench/run.php --quick
```

快速档默认：1 个 web worker、4 个 wrk 线程、64 连接、每场景 5 秒、每场景 1 次，并跑 SSE 长连接验证。跳过 SSE 可加 `--skip-sse`。

脚本启动前会拒绝占用目标端口的旧服务，避免把残留进程误当本轮服务。宿主若还没有 JWT 配置，脚本会从 tinywan 模板生成一份只供本轮启动护栏使用的随机配置到 `server/config/plugin/tinywan/jwt/app.php`，停止后删除；该路径被 gitignore。已有真实配置绝不覆盖或删除；若文件仍是公开占位符模板，会替换成本轮随机配置。任何情况下都不得提交或复述其中密钥。

更接近基线的一轮示例：

```bash
php ../tools/bench/run.php --duration=10 --repeat=3 --workers=4 --threads=4
```

可选参数：`--port=19101`、`--workers=4`、`--threads=4`、`--duration=10`、`--repeat=3`。输出在 `server/runtime/bench/<UTC时间>-<提交号>/`，包含：

- `env.json`：本机、PHP、worker 数、事件扩展、文件描述符上限等指纹；
- `<场景>-<轮次>.txt`：主测量 wrk 原始输出；
- `<场景>-status.txt`：启用 response 回调的逐响应状态校验原始输出；
- `micro.json`：进程内组件微基准，只用于归因，不是 HTTP QPS；
- `sse.txt`：长连接负载验证输出；
- `result.json` / `report.md`：汇总结果。

`runtime/` 不入库。正式交付时把当轮 `report.md` 的实测表摘入本目录带日期的基线文档，并保留本机条件与限制。SSE 阶段的单 worker 实例只用于流式验证；HTTP QPS 表仍按命令行 `--workers` 口径。

当前已记录的基线：[`baseline-2026-12-07.md`](./baseline-2026-12-07.md)。

## 场景范围

| 场景 | 路径 | 测什么 | 明确不测什么 |
| --- | --- | --- | --- |
| `empty` | `GET /api/dev/bench/empty` | Webman 路由、全局中间件链、固定最小响应 | 不是裸 workerman TCP/HTTP 上限 |
| `health` | `GET /health/live` | 仓内真实无库存活探针 | 不代表 readiness 或业务依赖 |
| `json` | `GET /api/dev/bench/json` | v1 成功契约壳、Unicode JSON 编码、固定嵌套 payload | 不代表大对象或流式序列化 |
| `auth-pass` | `GET /api/dev/bench/auth` | 真实 `AuthMiddleware` Cookie 读取、上下文写入、版本头；内存桩命中 | 不含会话表/Redis 查询，不代表真实登录 |
| `auth-reject` | 同上但无 Cookie | 鉴权拒绝与契约错误壳成本 | 不含暴力破解、限流或审计写入 |
| `validate-valid` | `POST /api/dev/bench/validate` | JSON body 解码、`OrgInput` 输入收敛、成功契约壳 | 不代表全框架统一 validator 已存在 |
| `validate-invalid` | 同上但字段非法 | 校验失败、422 契约错误壳 | 不代表表单渲染或前端交互 |
| `write-state` | `POST /api/dev/bench/write` | 高频写接口：flock 保护的固定长度 JSON 状态覆盖写入本地运行目录 | 不是数据库写吞吐，也不代表持久化队列或对象存储 |
| `cache-read` | `GET /api/dev/bench/cache-read` | 并发读取 web worker 进程内缓存命中路径 | 不是 Redis/Memcached 网络缓存吞吐 |
| `item` | `GET /api/dev/bench/items/42` | 带路径参数的显式路由分发 | 不含业务查询 |
| `plugin` | `GET /core/dev-login/available` | 已安装插件路由分发到旧插件控制器的真实成本 | 不把旧插件实现当成 1.x 内核成本 |
| SSE | `GET /api/dev/stream/sse` + `ping` | HTTP 场景结束后改用独立单 web worker 实例，验证 50 路慢上游长连接挂住时普通快请求是否退化 | 不是 300 路、30 分钟或 24 小时浸泡验收；多 worker 总数不是这个开发探针的口径 |

## 指标口径

- QPS：wrk 完成请求数 ÷ 测量时长；多轮时报告中位数，同时保留最小/最大。
- P50/P99：wrk 单轮延迟分位，多轮取各轮分位的中位数；这不是跨轮重新合并后的精确全局分位。
- 非预期状态率：全部主测量结束后，先记录内存并重启一套同参数新实例，再逐场景另跑一轮短时长精确状态校验（quick 1 秒、正式 3 秒），避免主测量累计请求数让校验轮正好撞上 worker 回收窗口。该校验轮启用 wrk `response` 回调逐响应统计状态码，分母是校验轮完成响应数；QPS/P50/P99 仍取未启用 `response` 回调的主测量轮，避免 Lua 回调及其额外请求影响性能测量。
- 传输错误/10万请求：wrk connect/read/write/timeout 错误数折算到已完成请求数，便于不同轮次比较；这些错误不进入 wrk 完成请求分母，所以它不是服务端返回失败率。
- 内存：本轮 web worker 在压测前、后的 RSS（MiB），同时记录进程数、合计与单进程最大值。任务进程、monitor、master 不计入这张表。
- SSE：`tests/stream-load-test.php` 输出已挂路数、慢上游窗口内 ping P50/P95/max、是否见到 demo 事件及退出码。

当前硬门禁只保证测量有效：测前/测后响应形状正确、独立校验轮逐响应统计的非预期 HTTP 状态为 0、web worker 没有数据库/Redis TCP 连接、SSE 负载脚本退出码为 0。吞吐、P99、RSS 与传输错误先作为实测基线记录，不在本夹具里设跨机器统一合格线。

## 无库与运行时的边界

脚本把数据库和 Redis 指到本机关闭端口，并断言 web worker 没有出现数据库/Redis TCP 连接。后台 task worker 仍会按宿主配置启动并尝试连接该关闭端口，这属于本无库夹具的已知后台噪声；它不计入 web worker 内存表，也不代表业务任务性能。

web 进程按 `server/config/stream.php` 的框架默认值 `max_requests=10000` 运行。夹具不改运行时配置；若平滑回收在本机造成连接层抖动，会如实进入传输错误列。需要研究回收策略时另开运行时专项，不在本夹具里偷偷改内核。

## 公开对标数据（只作参照系，不与本机数字直接等价）

以下来自 The Benchmarker `web-frameworks` 滚动数据集 [`data.json`](https://raw.githubusercontent.com/the-benchmarker/web-frameworks/master/data.json)，抓取时间 2026-12-06，数据更新时间 2026-11-30 21:36:47 UTC；口径为 zrk 8 线程、每轮 15 秒、并发 64/256/512，Linux，16 核 AMD Ryzen 7 5700U。这里只列并发 64。该数据集是滚动数据，复核时应重抓：

| 框架 | 版本 | c64 req/s | c64 P50 | c64 P99 | c64 错误数 | 来源 |
| --- | --- | ---: | ---: | ---: | ---: | --- |
| workerman | 5.2 / PHP 8.5 | 195616 | 0.302 ms | 0.755 ms | 0 | https://web-frameworks-benchmark.vercel.app/frameworks/php/workerman/ |
| webman | 2.2 / PHP 8.5 | 164525 | 0.356 ms | 0.778 ms | 0 | https://web-frameworks-benchmark.vercel.app/frameworks/php/webman/ |
| Vert.x | 5.2 / Java 27 | 159183 | 0.367 ms | 0.759 ms | 0 | https://web-frameworks-benchmark.vercel.app/frameworks/java/vertx/ |
| Quarkus | 3.39 / Java 27 | 122606 | 0.481 ms | 0.992 ms | 0 | https://web-frameworks-benchmark.vercel.app/frameworks/java/quarkus/ |
| Gin | 1.12 / Go 1.27 | 76829 | 0.662 ms | 2.897 ms | 0 | https://web-frameworks-benchmark.vercel.app/frameworks/go/gin/ |
| go-zero | 1.11 / Go 1.27 | 71481 | 0.702 ms | 3.276 ms | 0 | https://web-frameworks-benchmark.vercel.app/frameworks/go/go-zero/ |
| Spring Boot（条目标签 `spring`） | 4.2 / Java 27 | 46326 | 1.352 ms | 2.643 ms | 0 | https://web-frameworks-benchmark.vercel.app/frameworks/java/spring/ |
| Laravel（PHP FPM 底线参照） | 13.44 / PHP 8.5 | 1704 | 43.472 ms | 61.435 ms | 0 | https://web-frameworks-benchmark.vercel.app/frameworks/php/laravel/ |

Kratos 未出现在上述 The Benchmarker 数据集中。公开可复核的另一组数字是 `zhufuyi/microservices_framework_benchmark`：Kratos 2.7.2，k6，50 并发，100 万请求，HTTP QPS 17085.13，中位延迟 2.01 ms，P95 8.68 ms，失败 0%；环境为 R7 6800H/16G 宿主机压 CentOS 8 虚拟机（8 核/4G）。来源：https://github.com/zhufuyi/microservices_framework_benchmark/blob/main/kratos/result.md 。这组测法、机器和并发模型与 The Benchmarker 不同，不能与上表直接横比；其原文输出未给 P99。

这些公开数字都是最小 HTTP 工作负载参照，不是 SandAdmin 业务容量承诺。本机回环实测只能用于同机、同版本、同参数下的回归对比，不能换算生产容量、用户数或云主机规格。

## 结果解读规则

- 数字只写实测；缺失就写未测，不用估算补齐。
- 不把多场景结果包装成一个整体百分比或“达到某某框架几成”的结论；不同场景分别列数字。
- `plugin` 场景低不代表插件机制本身一定低：它包含旧插件控制器、插件中间件和该端点自身逻辑。归因要用空路由、item、plugin 与微基准对照。
- `auth-pass` 与 `empty` 的差值只说明内存桩下鉴权链成本下限；真实会话存储接入后必须另测。
- 若 wrk 线程数翻倍后 QPS 明显上升而服务端 CPU 未饱和，说明客户端同机先成为瓶颈，应把本轮标注为客户端受限。
