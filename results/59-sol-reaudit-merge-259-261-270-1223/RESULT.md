# 全绿返修 PR (#270/#259/#261) Sol 复审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

## PR #259 — 退回返修

1. **可信 SSE 正式入口已接通，活动代次发布仍有 P1。** `config/route.generated.php:51` 进入 `PluginStreamController.php:37–75`。`StreamSupervisor.php:127–183` 核验宿主签发的会话、插件状态和活动代次。`bin/migrate.php:17–24` 会首次发布存量代次，但网页和命令行安装直接调用迁移，漏掉发布回调（`SetupService.php:67–78`、`SandInstallCommand.php:129–140`）。`tools/package-ops:29,290–306` 未加载 Worker 使用的宿主配置，`PackageExecutor.php:391–397` 可能发布缺少流式、任务和文件绑定的代次。**返修验收**：统一正式入口的装配与发布逻辑。用同一制品在不同目录启动，代次必须一致。存量升级、全新安装和包操作后，当前代次可开流，旧代次被拒绝。
2. **默认工厂已接入真实归属过滤，消费链仍有 P1。** `TaskRuntime.php:96–119,177–194` 把宿主绑定交给 `PdoTaskStore.php:145–225,233–286`，无归属和已停用插件的任务会被过滤。但正式 CLI 仍可能经 `PluginExecutionScope.php:389–413` 的旧注册表分支跳过权威状态和代次检查。Web 的旧代次 Worker 则能先认领，随后把代次不匹配的任务写成终态 `handler_failed`（`TaskExecutor.php:82–109`）。**返修验收**：CLI、Web 共用权威状态，认领时核对活动代次。旧 Worker 不改变任务行，当前 Worker 能完成任务，认领后停用的插件处理器不再执行。
3. **权限码登记已闭环，全局权限授予仍有 P1。** `contract/openapi.yaml:541–546` 和 `PermissionRegistry.php:249–261` 已登记 `system:audit:global-read`，`HostAuditQueryService.php:37–52,114–118` 复核内核身份和真实角色权限。直接保存权限检查授予者是否持有该码，但既有角色复制、删除替换和分配入口没有同等检查（`RoleService.php:172–210,229–256,343–363`、`UserService.php:519–542`），新增的全局审计权限也受影响。**返修验收**：所有能转授该权限的入口执行同一授权判断。缺少该权限的角色管理员无法转授，合法授权仍能经权限树完成。

## PR #261 — 退回返修

**此前三项 P1**

1. **外置配置部分闭环。** 源码的 `server/start.php:7–17`、`server/webman:19–29` 和 `server/support/bootstrap.php:45–55` 已读取外置配置。发行流程仍有 P1：Composer 的 Webman 安装器会覆盖 `start.php`，`tools/build-release.sh:71–80` 只恢复 `webman`。制品因此可能在 Worker 启动前就因缺少外置文件里的数据库参数失败。独立迁移入口也未加载该文件（`bin/migrate.php:15–17`、`MigrationCommand.php:65–82`）。**返修验收**：用实际发布包，在代码目录只读、只有外置 `.env` 的条件下跑通启动、业务请求及独立迁移入口。
2. **失锁后禁止原安装者继续写库，源码链已闭环。** `LockedSessionProvider.php:28–40` 固定原 PDO，`ProcessDatabase.php:369–388` 禁止迁移会话断线后自动重连，网页和 CLI 落完成锁前再次验锁（`SetupService.php:383–409`、`SandInstallCommand.php:175–189`）。回归证据有缺口：`SetupLockLossTest.php:89–94` 的 `catch (\Exception)` 会吞掉测试自身的失败断言。**返修验收**：修正断言并用 PostgreSQL、MySQL 验证旧安装者失锁后写库失败、无法落完成锁，接手者可以完成安装。
3. **副本 URL 已闭环，回滚失败会话的彻底释放仍有 P1。** `server/config/database.php:107–148` 清除继承的主库 URL，再写入副本参数。`ProcessDatabase.php:282–295,447–465` 会隔离连接并释放账本额度，但 `ProcessPdoStatement.php:21–24,41–64` 和 `ProcessPdoConnection.php:43–52` 的语句或结果对象仍可能持有原 PDO，使物理会话继续存活。**返修验收**：在调用方仍持有 Statement 或 Result 时注入回滚失败，从另一连接确认旧会话及事务锁已消失，且预算额度按实际释放时点归还。

**Devin Review 五条定性**

| 意见 | 判定与最小验收 |
|---|---|
| 副本延迟时接受已吊销会话 | **P1 安全阻断。** `SessionAuthenticator.php:31–59` 的校验查询能被路由到副本，`:69–75` 的主库心跳更新忽略受影响行数。会话、用户状态及影响授权的读取须使用权威主库。验收覆盖主库已撤销、副本仍滞后时，请求立即被拒绝。 |
| 副本故障导致无法登录 | **P1 可用性阻断。** `LoginService.php:44–48` 获取验证码时先解析数据库方言，`SqlDialect.php:381–420` 的平台和版本查询可以先触发副本连接，绕过 `RoutedProcessConnection.php:66–84` 的查询回主逻辑。验收覆盖主库正常、副本不可达时，从全新 Worker 获取验证码并完成登录。 |
| 连接超预算时 Worker 反复重启 | **P1 启动阻断。** `RuntimeConfigGuard.php:42–53,97–129` 把预算拒绝抛出 Worker 启动回调，没有进入停止 Master 的配置拒启路径。验收要求超预算时启动一次性退出并给出明确诊断，符合预算时正常启动。 |
| 外置运行目录后 Windows 启动失败 | **P1 平台回归。** `server/windows.php:38–48` 把子脚本写入外置目录，生成脚本却在 `:76–78` 从自身目录相对查找 `vendor`，`:122–126` 也未正确传递含空格的脚本路径。验收覆盖 Windows 跨盘、含空格的外置路径，Web 和后台 Worker 均能启动。 |
| `--reconfigure` 无法更换数据库账号 | **P1 运维回归。** 主干在验证新连接后可写入配置，新分支在 `SandInstallCommand.php:102–118` 一律拒绝已安装库，走不到 `:135–142` 的写入。验收要求同库有效新账号可原子更新配置，原密钥及业务数据保留，迁移和管理员初始化不执行，无效凭据时原配置保留。 |

## PR #270 — 退回返修

1. **隔离与精准断连部分闭环，仍有 P1。** `DbProbe.php:103–130,175–238` 已按 Worker 持有的 TCP socket、远端地址和端口收窄数据库会话。但仅执行 Worker 演练并走账号登录时，`chaos-orchestrator.php:158–175,281–301` 会把未经隔离核验的数据库 URL 传给登录探针。容器核验后也仍按名称执行故障及恢复动作（`IsolationGuard.php:133–149,325–345`、`chaos-orchestrator.php:363–367,440–477`）。此外，`HttpClient.php:23–36` 未禁用继承的代理配置。**返修验收**：所有实际使用的连接都在首次请求前核验，HTTP 直连已确认的监听者，容器操作全程绑定同一 ID。错误数据库、同名容器替换及代理环境均不能把动作送至未核验目标，同库无关会话必须保留。 [libcurl 代理选项](https://curl.se/libcurl/c/CURLOPT_PROXY.html)
2. **子进程回收部分闭环，仍有 P1。** `LoadRunner.php:79–101` 已处理常规 fork 登记窗口，但 `:103–121,172–190` 收割后仍保留 PID，清理时先发信号再确认归属，PID 复用时可能误伤其他进程。`bench-orchestrator.php:375–428` 的外层 fork 仍有登记窗口，reload 实际使用的 PID 文件也未与核验过的 Master 绑定（`WhitelistCommand.php:46–53`）。**返修验收**：收割后立即撤销回收资格，发信号前核对进程身份。覆盖 fork 和收割边界的中断，确认已有 8791 服务未收到信号且本轮子进程全部收尾。
3. **恢复证据部分闭环，仍有 P1。** `ReportGenerator.php:444–484,527–534` 已核验前后探测、隔离身份及数据库和 Worker 的连续恢复样本。但 `:495–507` 允许恢复标记字段缺失，Redis 仍只核对汇总布尔值，没有复算 `chaos-orchestrator.php:457–469,528–537` 的故障期原始样本。**返修验收**：真实演练必须提供恢复标记和故障期样本，由报告复算结果。证据缺失、标记仍保留、样本与汇总冲突时，门禁均须失败。
4. **`tests/Perf` 与 `tests/perf` 共存定为 P2，单独不阻断。** 候选 Git 树中路径按大小写折叠后没有同名文件，Ubuntu 门禁明确使用 `tests/Perf`（`.github/workflows/merge-gates.yml:108–135`）。两种目录拼写在大小写不敏感的工作区会合到同一目录，属于维护缺口。 [Git `core.ignoreCase` 文档](https://git-scm.com/docs/git-config#Documentation/git-config.txt-coreignoreCase)

本轮按 `origin/main` `f362146` 核对三个候选 `94a50be`、`9832f32`、`828fc70`。三份 `git diff --check` 及变更 PHP、Bash 文件的语法检查通过。工作区保持干净，本轮未重跑 PHPUnit、真实故障演练或部署验收，也未执行合入。

主 Agent 实际记录为 `gpt-6.2-sol / high / openai`。子任务 `review_259`、`review_261`、`review_270` 均请求继承父配置，各自实际记录均为 `gpt-6.2-sol / high / openai`。
=== RUN COMPLETE ===
