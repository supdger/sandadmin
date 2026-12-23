# 本机 Sonnet 5.6 串行收口 PR #259/#261/#270 结果

- 使用模型：`claude-sonnet-5-6-medium`
- PR #259：PR #259 (feat/1x-n08-plugin-execution-runtime-stream-1221) rc=0 head=94a50be5
- PR #261：PR #261 (feat/1x-n12-production-stability-runtime-closeout-1221) rc=0 head=9832f323
- PR #270：PR #270 (feat/1x-perf-and-chaos-suite-1221) rc=0 head=828fc702
- 临时代码副本：已自动回收删除

## PR #259 尾部日志
The push went through, but the last PHPStan re-run after the guard edit reported an error. I'm checking it now.

PR #259 的 3 处 P1 都改好并推送了（未新开 PR，未 force-push），最新提交 `94a50be5`。CI 全部通过，包括 PostgreSQL 15/17 和 MySQL 8.4 的集成测试。本地 `bash tools/pre-merge.sh --fast` 通过，unit + contract 共 2286 个用例无失败（130 个标为 incomplete）。

| P1 | 处理 |
| --- | --- |
| 1. SSE 未进正式链路 | 新增 `GET /api/admin/v1/plugins/{plugin_code}/streams/{stream_key}`，身份取自当前会话，经 `openPlugin()` 签发。`migrate.php up` 成功后为存量库首次发布活动代次，已发布过的不覆盖。 |
| 2. 任务认领缺归属 | 默认装配从 `config/task.php` 的 `plugin_task_handlers` 取插件归属。无归属的类型和已停用插件的任务一律不认领。 |
| 3. 审计权限码无法授予 | 已登记进权限树，测试改为通过 `RoleService` 授权，并覆盖未授权负例。 |

**合并前请注意这几处行为变化：**
- **权限码改名：** `host.audit_summary.global_read` 改为 `system:audit:global-read`，因为权限树只能表达冒号分段的码。
- **未知任务类型：** 以前会认领后标记 `unknown_type` 失败，现在一直停在排队状态。原测试已相应改写。
- **插件 SSE 要显式开放：** `plugin_stream_operations` 里只有声明了 `permission` 的操作才能订阅。
- **插件自定义权限码：** `sand_*` 这类码还不在权限树里，用它做开流权限时只有超管能通过。普通角色要用，需要另行登记。
- **默认配置为空：** 目前没有登记任何实际的插件流或插件任务。

**CI 过程：** 前两轮集成测试失败，原因是我的测试夹具和那条旧的未知类型断言，已修正。最后一轮有一个 PG15 作业在 `RemainingMigrationTest` 的锁检查上报错。同一提交的另一个 PG15 作业通过，重跑失败作业后也通过，看起来是偶发。

真实部署和页面人工验收没有做。

## 模型记录
- 主 Agent：claude-sonnet-5-6-medium（取自 Devin 会话库）。全局规则默认主代理是 SWE-2.1 High，本次不是。
- 子 Agent：未使用

## 任务记录
- 已修改：`server/plugin/sandadmin` 下的流式入口、任务认领、装配代次初始化、权限树和测试；`contract/openapi.yaml` 及生成物。
- 已验证：`pre-merge.sh --fast` 通过；PR #259 的 CI 全部通过。
- 已提交/已部署：已提交并推送（带 DCO）；未部署。
- 未完成：生产部署与全站人工验收。

## PR #261 尾部日志
   - 写 `install.lock` 前会再确认锁还在，丢了就返回 503 中止。网页安装和命令行安装都改了。
   - 新增 `SetupLockLossTest`：旧安装者断开后另一实例接手装完，旧安装者必须失败。
3. **只读副本与回滚失败**
   - 副本和独立迁移账号不再继承主库的 `DB_URL`；端口和 TLS 参数没单独填时，沿用 URL 里的值。
   - 任何回滚失败都会丢弃这条连接，并记一次清理失败。

**顺带改的**
- 只配 `DB_URL` 时，主库的目标摘要原来是空的，会导致连接被拒，一并修了。
- 命令行安装里重复写 `install.lock` 的方法删掉了，它绕过了持锁检查。

**需要你留意**
- **Devin Review 另提了 5 条新意见，我没有处理，也没核实是否成立。** 它们不在这次 3 项范围内：
  - 副本故障导致无法登录
  - 连接超预算时 worker 反复重启
  - 运行目录外置后 Windows 启动失败
  - `--reconfigure` 无法更换数据库账号
  - 副本延迟时已吊销的会话仍被接受（安全类，建议优先看）
- **提交署名**用的是本机 git 配置 `supdger <supdger@163.com>`，分支上之前的提交是 `xu wang <supdger@gmail.com>`。
- **本地没跑真库安装**：本机没有空测试库，我没有清空或新建任何库；完整安装用例由 CI 执行。
- **没按全局规则派子代理**：这次由我直接完成，因此也没有独立验收。

## 模型记录
- 主 Agent：Claude Sonnet 5.6 / Medium
- 子 Agent：未使用

## 任务记录
- 已修改：`server/config/database.php`、安装相关模块与 `sand:install`、数据库连接清理、`id-node` 和任务命令行，以及对应测试
- 已验证：本地 `bash tools/pre-merge.sh --fast` 通过（单测 1976 条）；本机跑断连用例 2 条通过（迁移和建管理员用替身）；PR #261 的 CI 检查全部通过
- 已提交/已部署：已提交并推送 `9832f323`；未部署，也未做线上页面人工验收
- 未完成：上述 5 条 Devin Review 意见待你决定是否处理

## PR #270 尾部日志
**P1-1 隔离目标错指**
- 用 `localhost` 时，IPv4 和 IPv6 上匹配到的监听进程必须全部属于目标容器；读不到进程归属也会拒绝。
- Worker 快照现在也纳入 `::1`，另一地址上的实例不会被漏掉。
- 故障注入前和恢复轮询中的快照，都要求属于开场核验的 master。

**P1-2 中断和报告**
- 恢复异步信号后立即补派屏蔽期间收到的信号。
- 报告按演练类型逐项复算，不再只看 `pass` 标记。旧的 `chaos-result.json` 如果缺少这些字段，现在会判 FAIL。

**验证**
- **perf 测试：** 在 Colima 的临时 Linux 容器里跑，76 个全过。换回旧的实现代码后，新增用例报 23 个失败和 2 个错误。容器已删除。
- **本地门禁：** `bash tools/pre-merge.sh --fast` 全部通过。命名检查有 10 条 WARN：两处 `$newPid` 是新旧进程的成对含义，可以保留；其余是本次没改动的既有命名。

**你需要知道：我碰到了本机另一个实例**
- 我先在 macOS 上直接跑了 perf 测试，当时 8791 端口上是你的 `sh-demo/sandadmin` 开发实例。
- 旧测试的清理代码会按进程名结束所有 8791 Worker，它的 Worker 很可能因此被结束过一次（时间吻合），之后由 master 自动拉起。测试期间也有探测请求打到它。
- 该实例的 `/health/live` 现在返回 200。23:48:34 它的 Worker 又换过一次，日志里没查到原因。
- 我已修掉这个隐患：测试只回收自己启动的 Worker，发现 8791 被占用就直接失败。

另外，仓库里同时跟踪了 `tests/Perf` 和 `tests/perf` 两个目录。macOS 不区分大小写，会把它们混成一个；Linux 上是两个。这次没有改，建议另开任务处理。

## 模型记录
- 主 Agent：Claude Sonnet 5.6 / Medium（依据系统提示，未查会话记录）
- 子 Agent：未使用

## 任务记录
- 已修改：`tools/perf/` 下的 `IsolationGuard.php`、`WorkerProcess.php`、`LoadRunner.php`、`ReportGenerator.php`、`chaos-orchestrator.php`，以及 `tests/Perf/` 下 4 个测试文件
- 已验证：Linux perf 测试 76 个通过、本地快档门禁通过、PR CI 通过
- 已提交/已部署：已提交并推送；未部署，也没有做生产环境人工验收
- 未完成：独立验收、GPT Sol 复审、两个大小写目录的整理

=== RUN COMPLETE ===
