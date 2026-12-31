# 本机自动巡检审合最新快照

- 更新时间：2026-12-31 01:51:34 EST
- 本轮合入主干：无
- 本轮退回/未合：#253(Sol_reject) #264(Sol_reject)

## Sol 批次 (253 264)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

两条 PR 均有已证实的 P1，未发现 P0。审查基线为本地 `origin/main` `c5e81994e631`，PR 提交分别为 #253 `d28ba77b2b93`、#264 `81dc59e9f67b`。以下后端源码路径相对于 `server/plugin/sandadmin/src/`，其余路径从仓库根目录起算。

## PR #253 · 未通过

1. **P1｜PostgreSQL 校验与执行的语句边界不同。** `Infra/Migration/SqlStatementSplitter.php:33–39` 和 `Infra/Migration/PluginMigrationSqlValidator.php:25–32,531–541` 只用 LF 结束行注释，`Infra/Migration/MigrationRunner.php:926,940–945,2325–2338` 却把原文件交给数据库。服务器可能执行校验阶段跳过的语句。**最低验收**：同一套方言词法处理并执行同一份字节，覆盖 LF、CR、CRLF、引号及嵌套注释，未获校验的语句无法进入数据库。
2. **P1｜插件 DDL 可越过对象和 schema 边界。** `Infra/Migration/PluginMigrationSqlValidator.php:103–113,148–153,311–336` 未完整检查索引、列注释及外键的限定名，`Infra/Migration/MigrationRunner.php:2611–2621` 的快照只观察登记 schema。验证器 `:64–81,186–242` 也允许带外部读取或副作用的 DDL 表达式。**最低验收**：完整校验对象名、语句尾部和表达式依赖，使用实际受限迁移角色证明跨 schema、外部数据读取及外部对象变更均被拒绝。 [PostgreSQL 建表查询](https://www.postgresql.org/docs/15/sql-createtableas.html) · [序列事务语义](https://www.postgresql.org/docs/15/functions-sequence.html)
3. **P1｜正常插件迁移 CLI 缺少可用登记路径。** `Infra/Migration/MigrationCommand.php:69–109` 强制使用命名连接，`server/config/database.php:232–260` 只生成宿主定义。`Infra/Db/Connection/ConnectionDefinitionLoader.php:70–81` 拒绝同物理目标的重复登记，`tools/sand-plugin-migration-contract.php:86,170` 又把 PostgreSQL 契约固定为 `public`。现有集成测试直接构造执行器，绕过了正式入口。**最低验收**：使用受支持的配置和正式 CLI，在双库完成宿主与两个插件的迁移，覆盖 PostgreSQL 非 `public` schema、最小权限角色和正确账本落点。
4. **P1｜退役账本接受缺行与版本错配。** `Infra/Migration/LedgerConsistency.php:127–141,178–208` 和 `Infra/Migration/RetiredVersionRange.php:69–74` 未绑定版本、原文件及摘要，也跳过退役区间的连续性检查。只读内存验证确认，历史缺行和冻结版本错配均从原来的报错变成通过。**最低验收**：双库拒绝错配、缺行和乱序，同时接受合法历史前缀、有效回退尾部及全新空账本。
5. **P1｜已有旧意图表会阻断非空账本接管。** `Infra/Migration/MigrationDialect.php:344–347,408–411` 只放宽新建表的约束，`Infra/Migration/MigrationJournal.php:45–50` 发现已有表即返回。`Infra/Migration/MigrationRunner.php:639–656` 插入 `0002+` 接管意图时仍会触发旧约束。**最低验收**：双库保留旧意图记录，完成多版本旧账本接管，并能在中断后结案。
6. **P1｜接管把 `0042+` 写入错误的物理命名空间。** `Infra/Migration/MigrationLedger.php:215–228,298–301` 与 `Infra/Migration/MigrationRunner.php:1991–2004` 的写入映射不一致。接管后回退可产生第二条同版本账本行。**最低验收**：接管、中断补齐、回退与再升级使用统一映射，双库每个归一化版本只保留一条记录。超出支持边界的接管须在写入前拒绝。
7. **P1｜按发行契约剔除历史 SQL 后，迁移和就绪检查会失败。** `Infra/Migration/MigrationCatalog.php:110–121` 要求冻结 SQL 全部随包存在，`contract/openapi.yaml:446` 要求核心发行包剔除这些历史建表 SQL。**最低验收**：独立保管历史接管材料，使用不携带旧 SQL 的实际发行物验证双库新装、续跑和就绪。

## PR #264 · 未通过

### 权限与请求入口

1. **P1｜网页卸载的 sudo 流程断开。** `admin-web/src/api/v1/plugins.ts:240–246`、`admin-web/src/components/layout/SudoPromptModal.tsx:53–62` 切到挑战接口，但 `contract/openapi.yaml:290–335` 仍只声明目标路由，实际入口 `server/plugin/sandadmin/config/route.generated.php:75,151` 和 `Module/Package/PackageOps.php:295` 使用旧会话 sudo。**最低验收**：真实 Webman HTTP 中，新超管会话能完成挑战、验证并提交一次卸载申请，页面验收经过真实路由。
2. **P1｜实际卸载路径缺管理网段和操作级授权。** `Module/Package/PackageOps.php:274–321,370–409` 使用可复用会话窗口，`Module/Package/PackageExecutor.php:652–669` 复核身份后即可执行。此路径在显式开启网页申请的开发构建可达。**最低验收**：按 `Application/Security/ClientIpResolver.php:22–59` 的受信代理规则取址，再校验独立配置的管理 CIDR。绑定主体、会话、授权版本、操作、目标、请求和有效期的凭据须与入队原子消费，越网、错绑及重复消费均不入队。
3. **P1｜网页队列没有随宿主装配的消费者。** `Module/Package/PackageOps.php:397–425` 返回 `queued`，`Http/LifecycleController.php:32–45` 只读。`tools/package-ops:253,574–588` 分别执行当前 CLI 自己的申请和手工单次认领。**最低验收**：开启网页通道后，正常卸载经已装配消费者到达终态并释放全局单飞锁，或关闭无法执行的入口。
4. **P1｜状态接口读取新增队列记录会返回 500。** `Module/Package/DbalLifecycleQueue.php:88–103,188–202` 写入 CLI 申请及 `recovering` 状态，`Module/Lifecycle/LifecycleRepository.php:88,95,102` 仍使用旧枚举和必填用户 ID。**最低验收**：双库真实 GET 可读取有权访问的恢复中、恢复后及 CLI 记录，未授权访问仍返回 404。
5. **P1｜卸载重试会丢失幂等键和预期目标代次。** `Http/PackageController.php:38–43`、`Module/Package/PackageOps.php:377,397–408` 未保留客户端键，`admin-web/src/lib/adminClient.ts:326–328,393–396` 重试也会生成新键。`Module/Package/PackageExecutor.php:837–848` 执行前未校验登记的版本。**最低验收**：同键同体返回原申请、异体返回 409，并在执行锁内复核预期代次。回包丢失、并发重试及重装后迟到的旧请求均不得重复卸载。

### 并发、崩溃恢复与运行代次

6. **P1｜失租后仍可认领申请、写运行目录和开始后续迁移。** `Module/Package/DbalLifecycleQueue.php:188–244,295–355` 的认领与写回没有完整验证权威租约。`Module/Package/PackageExecutor.php:205–214,870–883,1539–1585` 的本地锁按工作目录隔离，`Module/Package/LifecycleLockGuard.php:61–74` 只在进入迁移锁前复核。**最低验收**：在认领、状态写入、运行树变更及后续迁移的权威边界验证租约。双库覆盖两个工作目录、租约过期、新持有人已接管及两份迁移之间失租，旧执行器停止产生新副作用。
7. **P1｜心跳子进程可让崩溃后的执行器锁无法释放。** `Module/Package/LeaseHeartbeat.php:32–39,60–78` 继承主数据库连接和文件锁，`Infra/Lock/DatabaseLeaseLock.php:148,292–303` 的续租和发布会竞争同一行。心跳已阻塞时，执行器退出后仍可能由子进程维持主会话和文件锁。**最低验收**：隔离心跳进程的描述符并限制退出时间，双库验证发布持锁且心跳正在等待时终止执行器，后继能在限定时间内接管。 [Linux 文件锁](https://man7.org/linux/man-pages/man2/flock.2.html) · [PostgreSQL 等待超时](https://www.postgresql.org/docs/15/runtime-config-client.html#RUNTIME-CONFIG-CLIENT-STATEMENT)
8. **P1｜崩溃恢复成功后原申请仍永久卡在 `recovering`。** `Module/Package/DbalLifecycleQueue.php:188–202,295–331` 只能将旧申请转入恢复，`Module/Package/PackageExecutor.php:1032–1058,1129–1145` 恢复文件和账本后未按原申请结案。**最低验收**：以新租约按原申请 ID 持久记录已提交或已回滚的终态，结果未知才留待恢复。双库在认领、业务提交和清理回执前后中断，验证已结案申请退出活动队列。
9. **P1｜旧日志可破坏新代次，普通重试也可提前删除恢复证据。** `Module/Package/PackageJournal.php:155–164,253–255,416–438,479–487,745–751` 可先动目录再发现代次不符，也可能把另一执行器的写入归为旧操作。`Module/Package/PackageExecutor.php:739,900–906,1853–1855` 的普通重试可回滚文件和账本，却留下已切换的装配指针。**最低验收**：任何回滚前校验持久操作 ID 和目录归属。双工作目录接管与装配指针切换后掉电，均须恢复到一致代次或完整保留证据，新版目录和管理员后续停用决定均不得被旧日志覆盖。
10. **P1｜装配失败发现得太晚，旧式路由升级有冷启动窗口。** `Module/Package/FileAssemblyPort.php:43–54,75–80` 可忽略封存失败，`Module/Package/PackageExecutor.php:1540–1573,1605–1607` 在最终装配拒绝前已替换目录并迁移。`Contract/Build/ContractBuild.php:167–172,364–380` 未封存旧式路由字节，`Contract/GeneratedIntegrity.php:95–110` 可在冷启时拒绝整个宿主。**最低验收**：在产生副作用前核验实际插件根、宿主装配能力和完整旧代次。双库覆盖签名装配拒绝、相对路径与软链配置，以及旧式路由转契约路由时的中断冷启。
11. **P1｜权限收紧升级后，旧 Worker 继续按旧策略放行。** `Contract/HostGeneration.php:54–78,96–100` 和 `Application/Plugin/PluginExecutionCatalog.php:126–131` 固定旧权限表，`Module/Package/PackageExecutor.php:1605–1628` 重新启用插件，`Http/BizKernel.php:158–180,211–242` 未核对实际调用代次。**最低验收**：升级期间排空不兼容的旧调用，按同一已激活代次绑定代码、权限和 schema。验证新版收紧权限后，仍在运行的旧 Worker 立即停止旧策略放行。

### 双库迁移、账本与清理

12. **P1｜验签包与实际执行的迁移目录不一致。** `Module/Package/PackageArchive.php:145–186,239–245` 接受格式错误的迁移声明，且两种包布局的路径归一不同。`Module/Package/RunnerMigrationPort.php:113–118,399–435` 可空迁移成功，也未约束实际目录留在签名载荷内。**最低验收**：严格校验声明，两种布局归一到同一插件根，按方言绑定签名载荷内的规范路径和字节，拒绝目录越界，双库覆盖检查、安装和恢复。
13. **P1｜声明式 SQL 仍可越过宿主对象边界。** `Module/Package/PluginMigrationSqlValidator.php:122–153,203–254,301–328,383–388` 接受外部读取、表达式副作用及 PostgreSQL 级联删除，`tools/package-ops:503–518` 使用宿主迁移连接。**最低验收**：完整约束 SQL 和表达式范围，以受限角色核验实际归属，双库证明越界语句被拒且宿主及其他插件对象保持完整。 [PostgreSQL 依赖规则](https://www.postgresql.org/docs/15/ddl-depend.html)
14. **P1｜MySQL 校验器和执行会话可采用不同的引号规则。** `Infra/Migration/SqlStatementSplitter.php:102–129` 假定默认词法，`Infra/Migration/MigrationRunner.php:1660–1676` 接受改变词法的附加模式。**最低验收**：在实际执行会话固定或核实词法配置，按一致规则校验并逐句执行，不兼容模式在 SQL 发出前拒绝。 [MySQL SQL 模式](https://dev.mysql.com/doc/refman/8.4/en/sql-mode.html)
15. **P1｜恢复读取的账本可能在错误的 schema，也会把历史版本算成本次提交。** `Module/Package/RunnerMigrationPort.php:129–133,298–314` 按默认搜索路径读取账本，并用任意历史已应用行判断本次是否提交。`Infra/Migration/MigrationRunner.php:1639` 写入时固定 `public`，`Module/Package/PackageExecutor.php:1226–1237` 据此决定是否回滚文件。**最低验收**：前态、执行和恢复固定到同一物理目标及 schema，持久绑定本次迁移前边界和意图。覆盖同名账本、有旧版本但本次零写入、已提交但回执未落盘三种场景。 [PostgreSQL 搜索路径](https://www.postgresql.org/docs/15/runtime-config-client.html)
16. **P1｜MySQL 插件开放意图可锁死同库后续迁移。** `Infra/Migration/MigrationRunner.php:795–807,832–860,1086–1094` 保留中断意图并阻断后续迁移。`Module/Package/RunnerMigrationPort.php:234–241` 只处理 PostgreSQL，`Infra/Migration/MigrationCommand.php:85–103,121–132` 固定使用宿主清单。**最低验收**：提供绑定原签名包、计划、物理目标和迁移锁的诊断及结案入口，验证可证明的原态和终态均可结案，未知状态继续保全现场。 [MySQL DDL 提交语义](https://dev.mysql.com/doc/refman/8.4/en/atomic-ddl.html)
17. **P1｜已启用 leased 发号的宿主不能正常原地升级，CLI 也无法正常入队。** `server/plugin/sandadmin/database/id-strategy.json:120–123` 改变 writer 清单，`Infra/Id/LegacyIdPolicy.php:367–372,428–440` 拒绝与旧激活证据不匹配的清单。`tools/package-ops:144–169,240–253,502` 的新队列入口未装配许可发号器。**最低验收**：双库以 `origin/main` 已激活数据原地升级并成功重启，保留已签核水位，真实 CLI 使用获许可且高于原水位的 ID 入队。
18. **P1｜离线清理可能认错恢复点、物理库和对象。** `Module/Package/PackageExecutor.php:288–309` 在权威恢复点查询失败后仍可继续，`Module/Package/RunnerMigrationPort.php:328–369,493–509,573–596` 只检查同名对象，并把 MySQL 结构清单逻辑名当成实际库名。**最低验收**：离线执行器在首个 DDL 前核实审批、恢复点、物理库及对象身份。同名替代对象和其他 schema 的对象均保持完整。
19. **P1｜离线清理中断可误报恢复成功，重试也无法收尾。** `Module/Package/PackageExecutor.php:342–385,411–418` 先删对象再记账，`Module/Package/PackageJournal.php:253–255,272–276` 可删除未核对现场的日志，`Module/Package/RunnerMigrationPort.php:332–347` 又要求已记为删除的对象仍存在。独立处理 PostgreSQL 表与其自带序列也会遇到依赖或隐式删除。**最低验收**：逐对象持久记录意图并对账，双库覆盖首条 DDL 前后中断、部分删除、表与自带序列、最后一个对象删完后重试，全部核清后才归档。
20. **P1｜集成测试可删除本轮未创建的数据库。** `server/plugin/sandadmin/tests/Integration/Module/Package/PackageHostDatabaseTest.php:735–745` 在测试连接所在服务器直接删除固定名 `sand_package_scratch`。**最低验收**：每次使用唯一测试资源，清理只删除本轮证实拥有的库，并验证并行测试及已有库互不影响。

## 合并验证

两条 PR 各自都可从当前基线快进。只读 Git 三方预演在 **253 → 264** 和 **264 → 253** 两个方向均发现 **11 处冲突**：

- `Infra/Migration/MigrationRunner.php` 8 处，涉及目标、锁归属及执行会话。代表行号为 #253 `:43,146,260,944,1336,1411,2274` 和 #264 `:41,114,206,1106,1170,1639`。
- `Infra/Migration/MigrationSchema.php` 1 处，#253 `:829`、#264 `:591`。另需同步 `SqlStatementSplitter.php:34` 的新方言参数与 #253 验证器 `:25` 的调用。
- `server/plugin/sandadmin/tests/Integration/Infra/Migration/MigrationRunnerTest.php` 2 处，#253 `:493,1650`、#264 `:515,1656`，涉及生产迁移 `0103` 与测试探针编号。

最低验收是修复阻断后，在更新后的主干上验证第二条 PR 的三方合并零冲突，并以组合结果重跑 PostgreSQL 和 MySQL 迁移、权限及崩溃测试。

本轮覆盖 #253 的 47 个、#264 的 122 个变更文件。两条 `git diff --check` 均通过，PHP 8.4 语法检查分别通过 **26/26** 和 **102/102**。GitHub API 的网络权限申请失败，实时检查状态以用户提供的全绿信息为据。双库结论来自提交源码、测试路径和只读验证，本轮未重跑数据库集成测试。工作区干净，未修改仓库、合入或部署。

模型记录显示主 Agent 为 `gpt-6.2-sol` / `high` / `openai`。子任务 `audit253_migration`、`audit253_boundary`、`audit264_auth`、`audit264_lifecycle`、`audit264_leases`、`audit264_assembly`、`audit264_migration`、`audit_merge_order` 均请求继承配置，实际记录均为 `gpt-6.2-sol` / `high` / `openai`。

=== RUN COMPLETE ===
