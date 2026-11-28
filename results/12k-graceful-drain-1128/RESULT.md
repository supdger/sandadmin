# 12k HR6-b 优雅排空与发版序列交付报告

任务目录：`/Users/supdger/agent-work/assistant/12k-graceful-drain-1128/`  
仓库：`/Users/supdger/agent-work/assistant/12k-graceful-drain-1128/repo`  
收口时间口径：本报告只交付仓内代码、脚本、测试与证据；不部署、不合并、不发布。

## 一、交付标识

### 1. PR 与分支

- PR：<https://github.com/supdger/sandadmin/pull/133>
- 复核命令：`gh pr view 133 --repo supdger/sandadmin --json number,state,mergedAt,baseRefName,headRefName,headRefOid,url,isDraft,mergeable`，exit 0。
- 复核结果：`state=OPEN`、`mergedAt=null`、`base=main`、`head branch=feat/graceful-drain`、head SHA=`20155f0f25295c09338a1e2d34b40a94f7d345d3`、`isDraft=false`、`mergeable=MERGEABLE`。
- 远端复核：`git ls-remote origin refs/heads/main` 为 `3a5a8c738ce55602045017287e95f0b375cd4f89`；`git ls-remote origin refs/heads/feat/graceful-drain` 为 `20155f0f25295c09338a1e2d34b40a94f7d345d3`，exit 0。
- 本地 HEAD 与远端分支一致：`git rev-parse HEAD` 为 `20155f0f25295c09338a1e2d34b40a94f7d345d3`，exit 0。

### 2. 基线、主线前进与提交栈

- 开工基线 SHA：`1cd67b2a478c426346f1ac4bc55e5c5b32435717`；`git log -1` 复核其 subject 为 `Merge pull request #132 from supdger/feat/systemd-selfheal`，即当时 main 头、PR #132 merge commit。
- 中途主线前进到 `3a5a8c738ce55602045017287e95f0b375cd4f89`；`git log -1` 复核其 subject 为 `Merge pull request #113 from supdger/feat/route-permission-gate`。
- 分支已接到该主线后再推送：`git merge-base --is-ancestor 3a5a8c738ce55602045017287e95f0b375cd4f89 HEAD`，exit 0；`git merge-base origin/main HEAD` 为 `3a5a8c738ce55602045017287e95f0b375cd4f89`。
- 分支提交栈（`git log --format='%H %s' 3a5a8c738ce55602045017287e95f0b375cd4f89..HEAD --reverse`，exit 0）：
  1. `af9c4819cd58d99a2f51623b01a212fba4994da0`（`af9c481`）`feat(runtime): add graceful release drain`
  2. `fb85b7608edc9dffb1413a2ca57a4be8ba7d7b7e`（`fb85b76`）`refactor(runtime): isolate release command execution`
  3. `20155f0f25295c09338a1e2d34b40a94f7d345d3`（`20155f0`）`feat(runtime): adapt release drain to current mainline`

### 3. 模型记录

- 任务文件 `model.txt` 内容为 `swe-2-1-high`；任务派发要求主/子代理均使用 `swe-2-1-high` 档案。
- `sessions.db` 复核：本任务 session（`lead-button`，working directory 指向本任务目录）的 `sessions.model` 字段为空字符串。
- 重要校正：派发事实中“`message_nodes` 无 generation_model、精确 generation_model 记录不到、按规则写未记录”与本机复核结果不一致。只读查询 `message_nodes` 的结构化 metadata 后，非空 `generation_model` 唯一值为 `swe-2-1-high`（该计数随会话消息增长，不写死）；因此本报告按可核证据记录实际 generation model 为 `swe-2-1-high`，不写“未记录”。
- 未发现有使用 Fable、Fusion、Opus、Ultrafast 或旧 swe 模型的证据。

## 二、实现方式

### 1. web worker 优雅排空

- `server/config/server.php`：`stop_timeout` 从 2 改为 30；注释明确 graceful `-g` 下框架不强杀，30 秒硬上限由应用层 `WorkerDrain` timer 执行。
- `server/app/process/Http.php`：新增 `onWorkerReload()` 与 `onWorkerStop()`，二者都幂等进入同一个 `startDrainSafely()`；装配失败时记录日志并直接 `destroy()` 当前连接，避免 graceful 进程永不退出。
- `server/src/Infra/Runtime/WorkerDrain.php`：
  - `beginDrain()` 幂等；首次进入后调用 `$worker->pauseAccept()` 停收新连接；
  - 每 0.1 秒 sweep 一次，空闲 keep-alive 连接用 `end()` 温和关闭；
  - 在途普通请求连接与活跃 SSE 连接跳过 sweep；
  - 到达 `stop_timeout` 秒硬上限后统一 `destroy()` 强清并做 GC；
  - 周期性 `gc_collect_cycles()` 处理 ENDING 连接引用环，避免 worker 因引用残留不退出。
- `server/src/Http/Middleware/RuntimeGuardMiddleware.php`：普通请求在最外层中间件 `beginRequest()`，`finally` 内保证 `endRequest()`，异常路径也不会漏计数。
- `server/src/Application/Stream/StreamSession.php` 暴露 `writer()`；`server/src/Infra/Stream/SseStreamWriter.php` 暴露 `connectionId()`，使 drain 能按连接号保护活跃 SSE。
- `server/src/Infra/Runtime/ProcessRecycle.php`：进程自发回收由 SIGUSR1 改为 SIGUSR2；SIGUSR1 是非优雅 reload，会绕过应用层 drain，SIGUSR2 才进入 graceful reload 路径。

### 2. 发布 readiness 窄探针

- 新增窄语义 `GET /health/release`；它不是 `/health/ready`。
- `server/src/Http/ReleaseProbe.php` 是唯一应答入口：只返回固定形态的 200 `serving` 或 503 `draining`，带 `Cache-Control: no-store`，draining 时带 `Retry-After: 1`。
- `server/src/Http/HealthController.php::release()` 不查 DB、不查 Redis、不查迁移版本、不鉴权；200 只表示“本机未处于发布摘流门”，不声明依赖就绪。
- `server/src/Infra/Runtime/ReleaseDrain.php`：
  - 文件旗标只表达本机发布门；
  - 原子写：临时文件 + `rename`；
  - 目录权限收紧 0700、文件权限收紧 0600；
  - 有 TTL，过期后不再视为 active；
  - 清理必须精确匹配本次 `drain_id`；
  - 文件不可读或形状非法按 draining 处理，fail-closed；
  - `runtime.release_drain_file` 默认 `runtime/release/drain.json`，注释明确 runtime 不得跨实例共享。
- 文案走 zh-CN 语言包：`server/resource/translations/zh_CN/health.php` 增加 `release_serving` / `release_draining`。
- 契约 `contract/openapi.yaml` 明确 `/health/release` 是 public、非契约信封、不是 `/health/ready`。

### 3. 发版序列 canonical CLI

- canonical CLI：`php tools/release-sequence.php`；`php tools/release-sequence.php --help` 复核 exit 0。
- 序列顺序固定为：
  1. 激活本机 release drain 旗标（readiness 置 0）；
  2. 轮询验证 probe 变 503；
  3. 固定等待 `lb_wait_seconds`（模板值，不接真实 LB API）；
  4. 用数组 argv 执行 `php start.php reload -g`；
  5. 精确验证与 base-url 端口匹配的 web worker pid 已全部替换；
  6. 精确清理本次 `drain_id` 旗标；
  7. 轮询验证 probe 恢复 200。
- `server/src/Infra/Runtime/ReleaseSequence.php` 通过构造注入 runner；真实 `proc_open` 只在运维工具 `tools/release-sequence.php`。
- `tools/release-sequence.php` 对子进程 argv 形状做固定白名单校验：只许两种 `ps` 形状和 `PHP_BINARY start.php reload -g`；数组形式 `proc_open`，不经过 shell 拼接。
- `base-url` 只允许 loopback（`localhost`、`::1` 或 `127.0.0.0/8`）；probe 使用主线 `CurlOutboundClient`，`max_attempts=1`、私有地址白名单仅限回环、`proxy` 显式为空，禁代理旁路。
- reload 超时默认为 `workerCount * stop_timeout + 15`；drain TTL 自动值不小于 `lb_wait + reload_timeout + ready_timeout`，避免序列未完成时旗标提前自然失效。

### 4. 路由权限门禁适配

- 为适配主线 #113，`tools/check-route-permission.php` 只把固定探针证据识别从 `LivenessProbe` 抽出为 token 级 `<Probe>::respond(` 形态识别，并增加 `ReleaseProbe`。
- 没有增加通用豁免；注释、字符串、裸类名、实例调用仍不算证据。

## 三、验证证据

说明：静态门禁与测试在本收口轮实际复跑；`accept-graceful-drain` 会启动/停止 webman 并写 `server/runtime`，受本轮“只允许写 RESULT.md”的收口约束未再次启动服务。该 acceptance 的 exit 0 与关键输出采用独立验收已实际复跑结果，并用仓内 `server/runtime/graceful-acceptance/`、`server/runtime/logs/graceful-*` 只读复核了计数、worker 替换和端口范围。

| 验证项 | 命令 | 退出码 | 关键输出 / 复核结果 |
| --- | --- | ---: | --- |
| 路由权限门禁 | `php tools/check-route-permission.php` | 0 | `契约 operation 103 条，生成路由 103 条`；全部路由已声明 `x-permission` 且 handler 有对应判定，无 dev 路由泄漏 |
| 契约一致性 | `php tools/contract-build --check` | 0 | `PASS 产物与契约源一致` |
| PHPUnit unit | `cd server && vendor/bin/phpunit --testsuite unit` | 0 | `OK (953 tests, 7590 assertions)` |
| PHPStan | `cd server && vendor/bin/phpstan analyse --no-progress` | 0 | `[OK] No errors` |
| 合并前快档门禁 | `tools/pre-merge.sh --fast` | 0 | 末尾输出 `全部门禁通过`；其中契约、路由权限、PHPStan、deptrac、命名、前端 typecheck/eslint/vitest、PHPUnit unit 均通过；vitest 为 125 files passed、536 passed / 2 skipped |
| naming code | `git diff -U0 origin/main...HEAD \| python3 tools/naming_check.py code --allow naming-allow.txt --diff -` | 0 | 无 FAIL/WARN 输出 |
| naming notes | `git diff -U0 origin/main...HEAD \| python3 tools/naming_check.py notes --allow naming-allow.txt --diff -` | 0 | 仅注释占比 INFO；无 FAIL/WARN |
| naming terms | `git diff -U0 origin/main...HEAD \| python3 tools/naming_check.py terms tools/naming-terms.tsv --allow naming-allow.txt --diff -` | 0 | 无 FAIL/WARN 输出 |
| graceful acceptance | `php tools/accept-graceful-drain.php` | 0 | 关键输出：`PASS graceful_reload finite_streams=3 stream_events=18 normal_ok=1390 normal_retried=14 normal_failed=0 normal_5xx=0`、`PASS hard_cutoff eof_after_reload_ms=31012 normal_failed=0`、`INFO ports_released=19100,19101` |

补充复核细节：

- 在途普通请求：失败数 `normal_failed=0`，5xx 个数 `normal_5xx=0`；`normal_ok=1390`。
- `server/runtime/graceful-acceptance/load-*.json` 只读复核聚合为 `ok=1390`、`retried=14`、`failed=0`、`status_5xx=0`，与 acceptance 输出一致。
- 三路有限 SSE 每路 `demo_events=6`、`error_events=0`、`eof=true`，合计 `stream_events=18`。
- release 日志复核两轮 worker 精确替换：第一轮 `69465,69466 -> 71251,71929`；第二轮 `71251,71929 -> 72702,85091`。release 日志同时记录 `PASS drain_probe_503`、`PASS reload_signaled`、`PASS reload_completed`、`PASS readiness_restored`。
- probe 经历初始 200、release drain 期间 503、清理后 200。
- acceptance 使用端口 `19100/19101`，在允许范围 19100-19199 内；当前 `lsof -nP -iTCP:19100-19199 -sTCP:LISTEN` 无监听者（lsof 对“无结果”返回 1，属预期），`server/runtime/release` 当前无残留旗标文件。
- `pre-merge.sh --fast` 内 TypePHP diff 扫描为 `FAIL=0 WARN=2`，两条 WARN 是既有闭包重绑定模式，不是本切片新增 FAIL；门禁最终 exit 0。
- `server/vendor/autoload.php` 存在；composer install 曾执行用于 vendor。
- `server/composer.lock` 与主线 sha256 相同，均为 `48e1db194f0b58eb58bb55be4e076377f7127c5598bc42814708b0c0c33a7342`；`git diff 3a5a8c738ce55602045017287e95f0b375cd4f89...HEAD -- server/composer.lock` 为 0 字节。
- 当前工作树复核：`git status --short --branch` 只显示分支跟踪信息，tracked diff 文件数 0，未跟踪且未忽略文件数 0。

## 四、10g / #109 逐项回答

| 编号 / 问题 | 本任务回答 | 证据与去向 |
| --- | --- | --- |
| H5 优雅停机 | 已答本任务切片：停收新请求、在途请求限期完成、超时强退。 | `pauseAccept()` 停收；普通请求 finally 计数；空闲 keep-alive `end()`；活跃 SSE 保护；30 秒 `destroy()` 强清；acceptance `normal_failed=0 normal_5xx=0`、hard cutoff `31012ms`。 |
| P4 发版不停服 ① 单机 reload 零失败 | 已答，但口径是本机、单机、dev SSE 端点压测。 | acceptance exit 0；普通请求 1390 次成功、0 失败、0 个 5xx；worker pid 精确替换。 |
| P4 发版不停服 ② 长连接进程 `reloadable=false` 分组 | 不在本任务，未做。 | SSE 游标补发也明确裁剪，不归本切片。 |
| P4 发版不停服 ③ 多实例滚动新旧并存期不丢请求 | 部分/不在本任务。 | 脚本不接真实 LB；多实例验收归 1.1/2-13。文件旗标只是单机事实，runtime 不得跨实例共享。 |
| 对标“优雅停机与不停服发版” | 已按 Quarkus `shutdown.delay` 思路落地信号和模板：先 readiness 失败、继续服务、给 LB 摘流时间，再 `reload -g`。 | `/health/release` 先变 503；固定 `lb_wait_seconds` 后执行 reload；真实 LB 摘除/回挂动作属部署侧，本任务只交信号和脚本模板。 |
| H4 健康检查 / readiness | 窄口径已答。`/health/release` 不冒充 `/health/ready`。 | 它不查 DB/Redis/迁移、不鉴权；完整 DB/迁移 ready 归 3I-5b，未来可把 `/health/ready` 作为更强 AND 条件。 |
| M3 升级回滚 | 不在本任务。 | 脚本不同步制品、不执行迁移、不回滚；与“生产只切制品回滚”的方向无冲突。 |
| Q1 / §2.3-H4：浸泡 24h、发版窗口 5xx=0 带库门禁 | 不在本任务。 | 归 HR6-c / 2-7；本任务只记录本机 reload 压测 5xx=0，未建库、未启库、未做 24h 浸泡。 |
| H1 多实例无状态 | 不在本任务验收。 | 文件旗标是单机事实；多实例四件事验收归 2-13。 |
| SSE 游标补发 | 明确不在本任务，未做。 | 10g 中 SSE 断开后 ≤15s 带游标补发仍留后续；本切片只在 drain 期间保护活跃 SSE 到 hard cutoff。 |
| M-13 总项 | 本切片完成 web `stop_timeout` / `onWorkerStop` 排空 / 发版序列模板。 | 任务组 drain 跟随 3I-1；SSE 补发与带库门禁留后续，不能把本切片表述成 M-13 全部完成。 |

## 五、边界声明

- 未部署、未合并、未发布；PR 保持 OPEN 且 `mergedAt=null`。
- 未建库、未启库、未启隔离测试库。
- 未修改 `server/composer.lock`；与主线同 sha256、零 diff。
- 未改并行分支 `feat/outbound-http`、`feat/route-permission-gate`。
- 未往豁免、白名单或 baseline 新增条目：
  - `naming-allow.txt` 与主线 diff 0 字节；
  - `server/tests/security/dangerous-functions-allowlist.txt` 与主线 diff 0 字节；
  - `server/phpstan-baseline.neon` 与主线 diff 0 字节；
  - `tools/strict-types-baseline.txt` 与主线 diff 0 字节。
- `server/.env` 不存在，也未读取或写入秘密。
- `tools/dev-only-paths.txt` 只新增 `rm tools/accept-graceful-drain.php`：含义是生产包排除验收工具，不是任何检查豁免。

## 六、前端口径与生成物披露

- `web/src/api/v1/contract.generated.ts` 有 diff，必须如实披露：按最严格字面它仍是 `web/` 内文件变更。
- 独立复核确认该 diff 只是 `tools/contract-build` 的机械生成物：
  1. 源哈希随 `contract/openapi.yaml` 更新；
  2. 新增 `/health/release` 的 `healthRelease` operation；
  3. 文件头明确“由 tools/contract-build 生成，请勿手改”；
  4. `php tools/contract-build --check` exit 0。
- 没有手写前端业务代码、组件、样式或页面。

## 七、风险、限制与卡点

1. `normal_retried=14`：压测客户端的空闲 keep-alive 连接被 drain 温和关闭后会重连；最终失败数与 5xx 都是 0，但严格意义上的“首次尝试零传输错误”未被证明，必须披露。
2. Linux 生产环境的 `ps` 输出、进程标题兼容和真实 LB 联动未验证；首次预发布应先 dry-run，再做一次真实环境验证。
3. `lb_wait_seconds` 是固定秒数模板，不接具体 LB API；真实摘流/回挂仍是部署侧责任。
4. 主线中途从开工基线 `1cd67b2` 前进到 `3a5a8c7`，本分支已 rebase/适配到当前主线后再推送；这也是第三提交 `adapt release drain to current mainline` 的来源。
5. 契约生成物牵涉 `web/`：虽然无手写前端代码且 contract check 通过，但按最严格口径仍是前端目录内文件变更，已在上节单独披露。
6. PHP 事件循环不能抢占正在阻塞的 syscall；本切片依靠既有超时和 30 秒 hard cutoff，没有新增独立看门狗线程/进程。
7. 本机 macOS 验收不代表 Linux 生产完全一致；尤其进程标题、`ps` 形态、信号语义和部署 systemd 环境需要在预发布复验。
8. readiness 当前只是 release drain 窄语义，不包含 DB/Redis/迁移版本；把它当完整 ready 使用是错误用法。
9. release drain 旗标依赖本机文件系统；多实例共享 runtime 或把旗标当全局开关都是错误部署形态。
10. 本轮收口未再次执行会启动/停止服务的 acceptance；acceptance 结论来自独立验收实际复跑，并已用 runtime 产物只读复核关键计数。

## 八、与派发事实的偏离

- 模型记录口径有证据修正：派发事实称 `message_nodes` 无 `generation_model`、应写“未记录”；实际只读复核发现结构化 metadata 中唯一 `generation_model` 为 `swe-2-1-high`。本报告按证据写实，不写“未记录”。
- 除该口径修正外，未发现与任务契约的实现性偏离。

最终判定：完成本任务切片；PR 保持 OPEN 未合并
