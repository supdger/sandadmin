# 全绿返修 PR (#270/#259/#261) Sol 复审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

### PR #270 `6ddfec2` — REJECT · P1

- **隔离目标仍可能错指。** 双栈夹具中，只有 IPv4 监听属于目标容器，`localhost` 仍通过归属检查。数据库断连虽已按 Worker socket 缩小范围，故障注入时重新取得的 Worker 快照仍未绑定开场核验的 master。`tools/perf/lib/IsolationGuard.php:179–192,380–402,450–467` · `tools/perf/chaos-orchestrator.php:367–372`
- **中断和报告仍未闭环。** PHP 信号探针确认，屏蔽窗口内到达的信号在重新开启异步处理后仍可留在队列中。报告内存复算中，数据库连续恢复次数为 0、Redis 未观测到降级、Worker 缺新 PID 且状态不一致，三项仍全部判为 `PASS`。`tools/perf/lib/LoadRunner.php:79–115` · `tools/perf/lib/ReportGenerator.php:122–123,444–479`

### PR #259 `809a9ab` — REJECT · P1

以下路径相对于 `server/plugin/sandadmin/`。

- **可信 SSE 仍未进入正式链路。** `openPlugin()` 已从认证上下文取会话，唯一调用仍在单测。存量升级后的活动代次也缺少首次发布入口，迁移初值为空会被开流检查拒绝。`src/Application/Stream/StreamSupervisor.php:127–184` · `tests/Unit/Application/Stream/PluginStreamSessionTest.php:411` · `database/migrations/0045_create_plugin_runtime_state.sql:4–13` · `src/Application/Plugin/PluginStateWriter.php:131–139`
- **正式任务认领仍缺插件归属。** 默认工厂只装配 `noop`，两道认领过滤在绑定为空时均不生效。双库回归直接向存储层注入绑定。`src/Task/TaskRuntime.php:103–106,167–172` · `src/Task/TaskHandlerCatalog.php:24–28` · `src/Task/PdoTaskStore.php:228–232,261–271` · `tests/Integration/Task/TaskStorePgTest.php:100–122`
- **全局审计已查询主库权限，普通角色仍无法正式获授。** 权限树未登记该权限码，角色保存会拒绝，成功用例依赖直接写入权限关系。`src/Application/Plugin/HostAuditQueryService.php:37–52` · `src/Module/Org/RoleService.php:411–418,510–540` · `tests/Unit/Application/Plugin/PluginSdkTest.php:188–191`

### PR #261 `25f7411` — REJECT · P1

- **只读部署仍有路径分裂。** `id-node` CLI 只加载宿主根 `.env`，仅使用外置配置时会缺少数据库参数。矩阵用例直接写 `.env` 和 `install.lock`，因此未验证从只读源码执行正式安装后再启动。`server/plugin/sandadmin/bin/id-node.php:13–28` · `server/config/database.php:10–31` · `server/plugin/sandadmin/tests/Integration/Deployment/ReadOnlyDeploymentTest.php:49–81,95–137`
- **持锁连接断开后，旧安装者仍可继续写入。** 外层只在进入和退出时操作锁连接，迁移及建管理员使用独立连接。锁释放后另一实例可以进入，旧实例仍可写完成标记。`server/plugin/sandadmin/src/Module/Setup/SetupCoordinator.php:126–142` · `server/plugin/sandadmin/src/Module/Setup/SetupService.php:349–356,378–405`
- **副本配置和事务失败收尾仍有阻断。** 副本继承主库 `DB_URL`，与不同的 `DB_READ_*` 冲突时，默认连接也会获取失败。原生回滚遇到非连接型异常时仍可能保留物理会话，且未计入清理失败。`server/config/database.php:73–75,107–131` · `server/plugin/sandadmin/src/Infra/Db/Connection/ConnectionRegistry.php:414–429,507–513` · `server/plugin/sandadmin/src/Infra/Db/ProcessDatabase.php:306–335,379–385`

三张分支相对 `origin/main` 的 `git diff --check` 均通过，159 个变更 PHP/Shell 文件通过语法检查，本地文本冲突检查未发现冲突。工作树保持干净。未执行合入或部署，未重跑 CI、真实演练或数据库并发测试。

主 Agent 实际记录为 `gpt-6.2-sol / high / openai`。子 Agent `pr270`、`pr259`、`pr261` 均请求继承父配置，三者实际记录均为 `gpt-6.2-sol / high / openai`。
=== RUN COMPLETE ===
