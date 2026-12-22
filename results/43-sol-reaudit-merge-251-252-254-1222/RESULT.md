# 核心地基 PR (#251/#254/#252) Sol 复审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

## #251 · N01 · REJECT · P1 · `cb81bb35`

本节内核文件路径相对于 `server/plugin/sandadmin/`。

- **历史回填已进入迁移，启停证据未闭环。** `src/Infra/Migration/MigrationRunner.php:682–701,752–755` 在收紧七态约束前执行回填。双库 `database/migrations/{,mysql/}backfill/legacy_plugin_state_to_enabled.sql:8–36` 依赖成功的启停申请，但旧 PG 基线 `database/migrations/0001_baseline_1_0_0.sql:927–929` 和 MySQL 基线 `database/migrations/mysql/0001_baseline_1_0_0.sql:967–969` 均禁止这两类申请。`tests/Integration/Infra/Migration/MigrationRunnerTest.php:581–620` 在扩容后补造事件，并在调用升级前手工转换停用样本。**修改要求**为使用可追溯的旧版运行证据，明确无证据时的映射规则，从真实旧版结构验证启用、停用、卸载及中断后的结案和重试。
- **运行读取一致，正常写入仍会启用停用插件。** `src/Module/Package/DbalPluginRegistry.php:53–65` 和 `src/Infra/Plugin/ScheduleClaim.php:28–40` 均只放行 `enabled`，双库约束已收紧为七态。`src/Module/Package/PackageOps.php:578–602` 的网页首装和升级直接写 `enabled`，`src/Module/Package/DbalPluginRegistry.php:68–99` 的共用登记也会重置启停状态。**修改要求**为网页首装落到 `disabled`，由独立启用步骤放行，升级及失败恢复保留原状态、期望状态和执行资格。契约见仓库根 `contract/api-conventions.md:220–221`。
- **对象 DDL 对齐，负例测试未提供有效断言。** 双库 `database/migrations/{,mysql/}0078_create_plugin_object.sql:9–31` 统一拒绝四个标识列的尾空格，`database/migrations/{,mysql/}0083_add_plugin_object_request_index.sql:5–6` 对齐 `created_request_id` 支撑索引。`tests/Integration/Infra/Migration/MigrationRunnerTest.php:643–654` 的 `catch (\Throwable)` 会吞掉 `self::fail()`。**修改要求**为分别断言唯一键冲突和 CHECK 违规，让数据库意外接受输入时测试失败。 [MySQL 8.4 排序规则](https://dev.mysql.com/doc/refman/8.4/en/charset-binary-collations.html)
- **D01 清单缺失或 JSON 损坏会失败，冻结范围仍由清单自报。** 根目录 `tools/check-db-schema.php:803–818,819–868,946–962` 能拒绝缺失和坏 JSON，但以清单声明的范围决定需校验的冻结项。**修改要求**为独立锚定 `0015–0040`、续编号 `0041` 及双库完整冻结文件集，增加范围与条目同时缩减时的拒绝测试。
- **冻结区通过。** PG、MySQL 各 52 份 up/down 文件，共 104 份，与 `origin/main` 逐字节相同，SHA-256 全部匹配 D01 清单。

## #254 · N04 · REJECT · P1 · `b4c2c40`

- **正式发包前 vendor 模式未锁死。** 当前 `server/composer.json:26–47` 未声明正式内核包。`server/plugin/sandadmin/src/Infra/ComposerKernelAdapter.php:123–160` 会检查三个 Composer 文件，但只要求依赖声明非空、锁定与安装版本相同、安装记录声明 ZIP。`server/plugin/sandadmin/tests/Unit/Infra/KernelPathsTest.php:384–413` 的通过样本没有正式发行来源。**修改要求**为正式发包前关闭 vendor 模式，发包后将指定包及发行引用绑定到批准来源，交叉核验锁定与安装记录。
- **真实路径检查已接入，实际类来源仍未核实。** `server/plugin/sandadmin/src/Infra/ComposerKernelAdapter.php:162–191,285–312,341–387` 检查包目录的 `realpath`，但缺 `install-path` 时仍推断路径，对实际加载来源只检查 `autoload_psr4.php` 文本。**修改要求**为缺失安装路径即拒启，以已注册的 Composer 加载器和已加载类为准，核对实际类文件及配置目录均属于获准包。
- **默认关闭与错误拒绝分支已存在，启动链仍未闭合。** `server/plugin/sandadmin/config/assembly.php:12–16` 默认关闭，`server/plugin/sandadmin/src/Infra/AssemblyIntegrityGuard.php:64–116,228–280` 会拒绝缺清单、损坏成员及验签失败。`server/plugin/sandadmin/src/Infra/KernelPaths.php:127–129,338–355,468–477` 却允许激活路径覆盖宿主 `enabled=false`。`server/support/bootstrap.php:68–88,125–171,172–209` 先加载配置和启动回调，再校验代次。路由阶段二次读取清单后把目录交给 Webman，实际递归加载的路由可超出已登记文件集合，清单在二次读取前消失时开发分支仍可回退扫描。**修改要求**为让显式关闭优先，在执行任何代次 PHP 或启动回调前完成校验，使用生产只读根，并让启用路径只消费同一份已验证的文件集合，任何错误均拒启。 [锁定版本的 Webman 路由加载](https://github.com/walkor/webman-framework/blob/263ef955d8ba6a0cb6fbc1bd0912589ed67c0c8d/src/Route.php#L575-L601)

## #252 · N03 · REJECT · P1 · `d641203b`

本节内核文件路径相对于 `server/plugin/sandadmin/`。

- **协调器终态事务持锁复核通过，生产路径仍可直接结案。** `src/Infra/Lock/DatabaseLeaseBackend.php:45–69` 和 `src/Infra/Lock/DatabaseLeaseLock.php:267–323` 在同一事务内持锁，写入前及提交前核对物理会话、owner、token、fence 和到期时间。`src/Module/Package/PackageOps.php:272–307` 仍在独立路径按申请 ID 写成功。**修改要求**为让实际终态入口统一经过该事务门禁，补测写入后、提交前失权时业务写入随事务回滚。
- **L4 已把数据库版本条件更新纳入 L2 事务，真实发布指针切换未接入。** `src/Infra/Lock/ReleaseSwitchLock.php:42–65` 在租约临界区调用 `src/Infra/Lock/DatabaseReleaseStore.php:45–95`，后者检查旧版本及 fence 并更新数据库。候选目录未参与实际发布，生产入口未调用这条链路。**修改要求**为把当前申请、发布目标、候选代次和 fence 绑定到真实发布入口，在同一发布临界区按预期旧代次执行同文件系统的原子指针切换，并定义失败后的恢复行为。
- **幂等重放已修，接管和崩溃恢复仍有缺口。** `src/Infra/Lock/LifecycleCoordinator.php:62–125` 的命中分支直接返回原申请；`:134–164` 在锁行比较旧 owner/fence，但 `src/Infra/Lock/DatabaseFlightGate.php:77–115` 更新申请时未比较该申请的旧 `executor_id` 和确切旧 fence。申请先落库再授租约，进程退出可遗留未绑定的 `queued`；`LifecycleCoordinator.php:316–371` 与 `DatabaseLeaseLock.php:230–245` 也可能留下租约已释放的 `running`。**修改要求**为原子比较申请行与租约行的旧执行权，并为两类遗留申请提供可验证的恢复路径。
- **MySQL DDL 未绑定到持有 L3 的物理会话。** `src/Infra/Lock/MigrationLockBridge.php:29–47` 接受独立目标标识，`src/Infra/Lock/LifecycleCoordinator.php:196–218,342–350` 在 L3 内复核 L2，但仍执行独立回调。`src/Infra/Lock/DatabaseFlightGate.php:119–151` 只核对业务申请行，未把开放迁移意图与实际目标库及执行 SQL 的会话绑定。**修改要求**为从持锁会话确定物理目标和方言，在该会话执行迁移，并在 L3 内核对绑定申请、目标、fence 的持久开放意图。 [MySQL 8.4 DDL 隐式提交](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html)
- **已补真库多进程测试，覆盖及叠加基线仍有缺口。** `tests/Integration/Infra/Lock/LifecycleConcurrencyIntegrationTest.php:234–293,466–544` 使用真实连接争抢并执行 `ALTER TABLE`。长 DDL 用例在 `ALTER` 完成后另行执行数据库休眠，DDL 与 L3 使用不同连接。`:187–201` 的 `installed` 夹具也会被当前 #251 的双库 `database/migrations/{,mysql/}0081_add_plugin_state_check.sql:5–7` 拒绝。`src/Infra/Lock/SingleFlightTicket.php:17–18,49–50` 拒绝当前 #251 双库 `0071_add_lifecycle_request_source_check.sql:5–6` 已允许的 `web`。**修改要求**为对齐夹具及来源枚举，补真实入口同会话长 DDL、并发接管和提交边界测试，并在实际 #251 合入基线上重跑 PG 15、PG 17 和 MySQL 8.4。

**验证范围**  
三张差异均通过 `git diff --check`，工作树干净。GitHub 已核实 #251、#254 的 PR 检查分别为 9/9，#252 的分支推送检查为 9/9。#252 当前目标 SHA 为 `e428249e`，早于本轮审查的 #251 `cb81bb35`。本轮只读，未重跑真库、修改文件或执行合入。 [#251 CI](https://github.com/supdger/sandadmin/actions/runs/51014247466) · [#254 CI](https://github.com/supdger/sandadmin/actions/runs/51006035742) · [#252 CI](https://github.com/supdger/sandadmin/actions/runs/51009620675)

**模型记录**  
主 Agent 实际为 `gpt-6.2-sol / high / openai`。子任务 `gpt62solhigh__n01`、`gpt62solhigh__n04`、`gpt62solhigh__n03` 各请求 `gpt-6.2-sol / high`，三者实际记录均为 `gpt-6.2-sol / high / openai`。
=== RUN COMPLETE ===
