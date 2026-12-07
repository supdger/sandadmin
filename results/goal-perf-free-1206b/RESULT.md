# 1.x 无库性能压测基线结果

达成了。已经给 supdger/sandadmin 1.x 做出一套能重复跑的无数据库性能压测基线，并跑出本机正式数字。改动单在 <https://github.com/supdger/sandadmin/pull/163>，当前是 ready/open、mergeable，head `5de9c1c`，按规矩没有合并。reviewer 独立复核已经 PASS，GitHub 上 dependency-audit、merge-gates、phpunit、phpstan、security-regression、PostgreSQL/MySQL integration 等必需检查也全绿。剩下的就是等老板批准收费核验后再合并；框架内核和运行时的修法本轮没有碰。

## 交付与验收口径

- 产品/模块实现：1/1，100%（本任务只冻结“可复跑无库性能基线”这一项）。
- 三条交付门禁：3/3，100%——页面真点不适用、reviewer PASS、必需检查全绿。
- 当前助手负责票据：1/1，100%；剩余“合并”不是本助手被授权事项。
- PR 状态：OPEN、非 draft、mergeable；未合并原因是任务要求“待老板批准收费核验后合并”。

## 改了什么

- 新增 `tests/perf/`：压测编排、wrk 报告模板、逐响应状态统计模板、进程内微基准。
- 新增 `server/tests/Perf/`：无库 HTTP 夹具、固定插件路由、README、设计高标准适用性说明、正式基线文档。
- 新增 `server/tests/Unit/Perf/BenchFixtureTest.php`。
- 为通过 dependency-audit，只改锁定依赖：PHPMailer `7.1.1 -> 7.4.1`；退役 0.x 前端 `vue-i18n 11.4.18 -> 11.4.22`。vue-i18n 11.4.22 发布已超过 7 天；PHPMailer 7.4.1 是公开 advisories 要求的修复线，属于安全门禁修复。
- 没有改 `server/src`、`server/app`、登录、会话、权限、令牌、数据库、迁移、前端页面、框架内核或运行时。
- reviewer 初轮打回指出 `tools/dev-only-paths.txt` 属禁碰路径；最终净 diff 已完全不修改该文件。因不允许 force-push，分支历史里仍能看到中间改正过程，但最终 PR diff 不含 #95/#121/#147/#148/#149 的路径重叠。

## 正式实测数字

测量环境：macOS 27.2、Apple M4 10 核、16 GiB、PHP 8.4.18 CLI、`memory_limit=128M`、无 event 扩展所以 Workerman 用 Select、CLI OPcache 关闭、JIT disable、`ulimit -n 10240`、同机 loopback、无 TLS。正式命令：`ulimit -n 10240; php tests/perf/perf-baseline.php --duration=10 --repeat=3 --workers=4 --threads=4`，输出目录 `server/runtime/bench/20261207T032912Z-f1c5f2f/`，门禁 PASS。P50/P99 单位是微秒。

| 场景 | QPS 中位 | QPS 最小–最大 | P50 | P99 | 传输错误/10万请求 | 精确非预期状态率 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 30715.35 | 28106.45–31936.02 | 940 | 821281 | 580.58 | 0 |
| health | 29600.89 | 28391.15–29614.15 | 1137 | 465129 | 636.72 | 0 |
| json | 29761.87 | 28585.54–30446.94 | 1120 | 564650 | 634.24 | 0 |
| auth-pass | 29040.71 | 27870.5–29124.76 | 1234 | 512256 | 637.84 | 0 |
| auth-reject | 28540.96 | 28216.97–28957.04 | 1402 | 728982 | 506.6 | 0 |
| validate-valid | 28239.79 | 27248.96–28937 | 1442 | 339417 | 638.52 | 0 |
| validate-invalid | 29078.14 | 28790.5–29263.51 | 1621 | 237444 | 638.51 | 0 |
| item | 30729.53 | 30622.86–30985.97 | 1113 | 225581 | 635.61 | 0 |
| plugin | 10305.88 | 10305.18–10448.63 | 6039 | 46404 | 0 | 0 |

错误率口径已按 reviewer 要求改正：主测量不启用 wrk response hook，避免客户端回调污染 QPS/延迟；主测量后重启同参数实例，逐场景跑 3 秒精确状态校验。9 个场景各有 30618–118562 个完成响应，状态分布全部等于预期的 200/401/422，非预期数都是 0；不是从 “Non-2xx or 3xx” 聚合计数反推。

其他证据：

- 内存：4 个 web worker 主测量前 RSS 合计 104.3 MiB、单进程最大 27.5 MiB；主测量后、状态校验前合计 106.2 MiB、最大 27.7 MiB。worker 已按 `max_requests` 换代，只能说明短测后量级没有爆炸，不能当泄漏结论。
- SSE：50/50 路慢上游挂住，窗口后仍 50/50，见到 demo 事件；baseline ping P50/P95/max 为 0.3/0.5/0.5 ms，挂流期间 0.3/0.4/0.4 ms，脚本 PASS。n=3 只是 5 秒冒烟样本。
- 微基准：契约 JSON 编码 median 450.83ns/op；`OrgInput` valid 1098.72ns/op；内存鉴权命中 313.94ns/op。只用于归因，不是 HTTP QPS。
- wrk 8 线程对照已跑且 PASS：`empty/health/json/auth-pass` 略升，`validate-invalid/item/plugin` 下降，P99 多数变差；不能证明客户端完全不是瓶颈，但也不能把 4 线程客户端当成唯一瓶颈。

## 公开对标与解释边界

README 里只引公开基准并写来源：The Benchmarker `web-frameworks` 2026-11-30 数据中，c64 最小负载 workerman 195616 req/s、webman 164525、Vert.x 159183、Quarkus 122606、Gin 76829、go-zero 71481、Spring 条目 46326、Laravel 1704；Kratos 只有另一套 k6/50 并发公开数据 17085.13 QPS，口径不同。文档没有计算“达到某框架百分之几”，也没有把本机数字包装成生产容量。

本机局限已经写明：无 event 扩展、Select 事件循环、CLI OPcache 关闭、同机压测、loopback、无 TLS、无真实会话存储、无数据库/Redis、无业务写入、无多实例、无 24 小时浸泡。`plugin` 慢包含旧插件控制器链和 `DevLoginGuard`，不能直接等同于 1.x 内核插件分发成本。

## 发现的瓶颈候选（只列，不修）

1. `max_requests=10000` 回收是最明显的尾延迟/连接层瓶颈候选：非 plugin 场景传输错误约 506.60–638.52/10万请求，P99 可达数百 ms；日志有大量 `worker recycle triggered: max_requests`。未做禁用回收对照，所以不写成定论。
2. `plugin` 明显慢于普通夹具路由：QPS 10305.88、P50 6039μs；需要最小插件控制器和分段计时才能归因。
3. 生产环境调优缺证据：Linux、event 扩展、CLI OPcache/JIT、独立压测机、TLS/非 TLS、多实例都没测。

## 验证记录

- reviewer 子代理独立复核：PASS；确认最终净 diff 不碰禁路径、精确状态计数真实、dependency-audit 修复、数字与原始 `result.json` 一致。
- `tools/pre-merge.sh --fast`：最终 head 本地通过，末行“全部门禁通过”。
- `bash tools/build-release.sh --self-check`：PASS，发布剔除链无 dev-only 残留。
- `cd server && vendor/bin/phpunit --testsuite unit`：1306 tests / 9450 assertions，OK。
- `cd server && vendor/bin/phpstan analyse --no-progress`：OK。
- `php tools/contract-build --check`：PASS。
- `composer audit --locked`：无 advisories，exit 0。
- `cd sandadmin-artd && pnpm audit --prod`：exit 0；输出中仍有仓库既有显式 ignore 的 1 条 moderate，不是本 PR 新增隐藏项。
- GitHub PR #163 最新 head `5de9c1c`：dependency-audit、pre-merge fast、phpunit、phpstan、security-regression、PostgreSQL 15/17、MySQL 8.4 全部 pass（push 与 pull_request 两套均绿）。
- 收尾核验：19101 无监听、`server/config/plugin/sandbench` 无残留、gitignored JWT 本机配置无残留、工作树干净。

## 页面、截图、Semi MCP

- 页面改动：无。
- UX 真点、点测表、全屏截图：不适用，因此没有 `shots/` 图片。
- Semi MCP 调用记录：无调用；本任务没有前端 UI 改动。

## 模型与规矩记录

- 全任务只使用免费 `swe-2-1-high`；开工前已用 `devin models list` 核对 Free。
- 唯一子代理是本目录允许的 reviewer，同样按免费 `swe-2-1-high` 配置；没有派其他子代理。
- 没有使用 Cursor、云端环境、Antigravity、ChatGPT CLI 或收费模型；没有遇到 rate limit/quota。
- 没有建库、建表、迁移，没有写核心功能或框架内核/运行时代码。
- 没有输出、提交或复述密码、token、Key；压测用 JWT 配置只在本机临时生成并清理。
- 《老板已定事项总表》未发现与本交付冲突的做法；无需要老板另行裁量的冲突项。

## 待申请收费模型

1. **回收策略内核专项**：审查并 rework `ProcessRecycle`/`RuntimeGuardMiddleware` 的 `max_requests` 策略，评估 drain/keep-alive/阈值可调。原因：这是框架内核和运行时改动，本任务禁止直接写。建议 Opus 级执行 2 次（设计 1 次、实现与验证 1 次），必要时再加 1 次发版前安全审计。
2. **生产调优对照基准**：Linux、event 扩展、OPcache/JIT 明确配置、独立压测机、TLS/非 TLS、多实例。原因：涉及运行时性能设计和高成本环境验证。建议 Opus 级 1–2 次。
3. **插件分发归因专项**：最小插件控制器对照、分段计时，区分内核分发、旧控制器继承链、`DevLoginGuard` 和业务插件成本。原因：可能触及内核插件装配/分发。建议 Opus 级 1 次设计加 1 次实现验证。
4. **长连接加强验收**：300 路、30 分钟或 24 小时浸泡，并配上内存/句柄曲线。原因：本机 5 秒 50 路只是冒烟，不足以做生产验收。建议收费执行 1 次，若涉及运行时修复再另算。

=== RUN COMPLETE ===
