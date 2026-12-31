# 本机自动巡检审合最新快照

- 更新时间：2026-12-31 06:08:50 EST
- 本轮合入主干：无
- 本轮退回/未合：#264(Sol_reject)

## Sol 批次 (264)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR #264 未通过。** 复核了 `81dc59e9f67b..03803ee83a2d` 的 18 个变更文件，并从巡检快照 `8be2e0a3` 找回上轮同基线的 20 条 P1。**1 条已修复，4 条降为 P2，15 条仍为 P1；增量未发现新增 P0/P1。**

本地 `origin/main` `c5e81994e631` 是 `03803ee83a2d` 的直接祖先链成员，可快进合入，无 Git 冲突。阻断来自下列代码问题。行号对应 PR 最新提交，后端路径相对于 `server/plugin/sandadmin/src/`，另标路径除外。

| 上轮编号 | 仍存在的 P1 | 最低验收 |
|---|---|---|
| 1 | 网页卸载调用挑战和验证接口，实际路由仍只有旧会话 sudo。`admin-web/src/api/v1/security.ts:31,49`、`server/plugin/sandadmin/config/route.generated.php:75,151`、`Module/Package/PackageOps.php:297` | 新超管会话通过真实 Webman 路由完成挑战、验证和一次卸载申请。 |
| 2 | 正式卸载入口仍未校验管理网段，也未消费操作级授权。`Module/Package/PackageGate.php:64`、`Module/Package/PackageOps.php:276–323,399–411` | 按受信代理规则取址并校验管理 CIDR。授权绑定主体、会话、权限版本、操作、目标和请求，与入队原子消费。越网、错绑、撤权和重复消费均拒绝。 |
| 3 | 网页卸载返回 `queued`，宿主未装配消费者。`Module/Package/PackageOps.php:399–427`、`tools/package-ops:574–588` | 正常启动后，网页申请由已装配消费者推进到终态并释放队列，或关闭该网页入口。 |
| 4 | 状态查询先按旧枚举和必填申请人解析，CLI 或恢复中记录会在权限判断前返回 500。`Module/Lifecycle/LifecycleRepository.php:88,95,102`、`Module/Lifecycle/LifecycleHttp.php:31–33` | 双库真实 GET 能读取有权查看的 CLI、恢复中及恢复后记录，无权访问仍返回 404。 |
| 5 | 卸载重试重新生成幂等键，执行时未复核请求对应的目标代次。`Http/PackageController.php:38–43`、`Module/Package/PackageOps.php:379–410`、`Module/Package/PackageExecutor.php:837–848` | 同键同体返回原申请，异体返回 409。执行锁内核对代次，覆盖丢包重试、并发重试和重装后的迟到请求。 |
| 7 | 心跳继承主连接及文件锁。发布持锁期间一次执行器崩溃，即可能让正在等待续租的心跳阻止接管。`Module/Package/LeaseHeartbeat.php:32–37,64–74`、`Infra/Lock/DatabaseLeaseLock.php:148,292–303` | 隔离继承描述符并限制等待和退出时间。双库验证发布途中终止父进程后，后继能在限定时间接管。 |
| 8 | 日志恢复完成后，原申请仍停在 `recovering`。`Module/Package/DbalLifecycleQueue.php:184–199`、`Module/Package/PackageExecutor.php:1032–1058,1129–1145` | 按原申请 ID 持久化已提交或已回滚终态，只有结果未知时保留 `recovering`。 |
| 9 | 单工作目录下，卸载发布后中断，常规启用重试可恢复目录和账本、删除日志，却留下卸载后的装配指针。`Module/Package/PackageExecutor.php:739,900–902,1853–1855`、`Module/Package/PackageJournal.php:163–164,253–255` | 自动恢复同时核对并收敛目录、账本和装配指针，三者一致后才清理日志。 |
| 10 | 旧式路由升级时先换目录，旧路由字节未封存。此时中断并冷启可阻止宿主启动。`Contract/Build/ContractBuild.php:167–172,377–380`、`Module/Package/PackageExecutor.php:1540–1547,1605–1607`、`Contract/GeneratedIntegrity.php:106–110` | 换目录前核验并封存完整旧代次，验证旧式路由升级在目录换入后中断仍能冷启。 |
| 11 | 新代次收紧权限后，旧 Worker 仍可按旧规则受理请求。`Contract/HostGeneration.php:54–78,96–100`、`Http/BizKernel.php:158–180,216–230`、`Module/Package/PackageExecutor.php:1615–1628` | 新代次激活后，旧 Worker 立即停止按旧策略放行。代码、权限和 schema 绑定同一代次。 |
| 12 | 标准布局的签名包携带迁移文件时，格式错误的迁移声明可通过检查，正式安装随后跳过迁移并继续发布。`Module/Package/PackageArchive.php:146–186`、`Module/Package/PackageCompatGate.php:108–117`、`Module/Package/RunnerMigrationPort.php:115–117,399–427` | 检查和安装均拒绝非法迁移声明。双库按方言绑定签名载荷内的规范路径和字节，声明了迁移就不能静默跳过。 |
| 13 | 插件迁移使用宿主连接，DDL 表达式依赖和级联影响仍可越过插件对象边界。`Module/Package/PluginMigrationSqlValidator.php:122–155,203–254,301–332`、`tools/package-ops:503–518` | 约束表达式和对象依赖，并用实际受限迁移角色验证宿主及其他插件对象保持完整。 |
| 15 | 恢复把历史已应用版本算成本次提交，导致本次事务回滚后拒绝恢复旧文件。`Module/Package/RunnerMigrationPort.php:298–314`、`Module/Package/PackageExecutor.php:1226–1237` | 将恢复绑定到同一物理库、schema、本次意图和迁移前边界，只用本次增量判定是否提交。 |
| 16 | MySQL 插件迁移一次中断即可留下开放意图，持续阻断同库迁移，正式入口无法按插件计划结案。`Infra/Migration/MigrationRunner.php:795–807,832–860,1086–1094`、`Module/Package/RunnerMigrationPort.php:234–241`、`Infra/Migration/MigrationCommand.php:85–103` | 提供绑定原签名包、插件命名空间、物理目标和锁的结案入口。可证明的原态和终态均能结案，未知状态保留。 |
| 17 | 已激活 leased 发号的宿主升级时，旧激活证据与新 writer 清单不匹配，正式 CLI 也未装配许可发号器。`server/plugin/sandadmin/database/id-strategy.json:120–123`、`Infra/Id/LegacyIdPolicy.php:125–147,367–368,428–439`、`tools/package-ops:144–169` | 双库从主干已激活状态原地升级并重启，保留原水位，正式 CLI 使用获许可且高于原水位的 ID 入队。 |

**已修复**　#20 使用随机库名，创建成功后才登记，清理仅删除本用例已登记的库。`server/plugin/sandadmin/tests/Integration/Module/Package/PackageHostDatabaseTest.php:746–775`

**P2**　#6 的已确认风险依赖多工作目录并发，#14 依赖非默认 MySQL 词法模式，#18、#19 涉及尚未装配到正式入口的离线清理。

`git diff --check` 通过，工作树干净。结论基于只读 Git 与源码核验，CI 全绿沿用本批输入，双库集成测试未重跑。未修改仓库、提交、合入或部署。

主 Agent 实录为 `gpt-6.2-sol / high / openai`。四个子任务 `solhigh__incremental_php_review`、`solhigh__queue_review`、`solhigh__prior_recovery_review`、`solhigh__prior_database_review` 均请求 `gpt-6.1-sol / high`，实录均为 `gpt-6.1-sol / high / openai`。

=== RUN COMPLETE ===
