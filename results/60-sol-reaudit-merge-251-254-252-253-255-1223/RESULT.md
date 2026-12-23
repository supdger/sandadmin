# 地基第 1 批 PR (#251/#254/#252/#253/#255) Sol 终审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

## #251 `5b6c604d` · 退回返修

- **已闭环。** 旧 `installed` 在双库升级时回填为 `enabled`，旧 `uninstalled` 保持原态，菜单和定时任务开关不再被当作整插件停用的证据。网页首装落 `disabled`，升级保留实际状态和期望状态。对象标识尾空格、唯一键、外键支撑索引和 D01 冻结门禁已对齐。104 份冻结 SQL 与主干逐字节一致。见 `Infra/Migration/MigrationRunner.php:682–685,752–755`、`MigrationRunnerTest.php:587–738`、双库 `0078_create_plugin_object.sql:9–31` 和 `0083_add_plugin_object_request_index.sql:5–6`、`tools/check-db-schema.php:935–950,1014–1025`。[MySQL 8.4 排序规则](https://dev.mysql.com/doc/refman/8.4/en/charset-binary-collations.html)
- **P1 仍阻断 · 卸载恢复方向可能丢失。** `PackageExecutor.php:105–152` 在契约收集前写入 `unregistered`，失败后先恢复目录和账本，再尝试撤销标记。若目录已恢复、账本仍是 `uninstalled` 时进程中断，`PackageJournal.php:122–159,174–177` 下次恢复会按卸载完成结案。`PackageExecutor.php:167–219` 还可能在日志仍待恢复时返回成功。**返修与验收**：在首次恢复动作前持久化回滚方向，契约收集通过后才持久化卸载提交决定并清理备份。覆盖标记写入失败、目录恢复后进程退出、重复恢复。未结案时 CLI 返回失败，结案后目录、`state` 和 `desired_state` 一致。
- **新增 P1 · 有历史插件的库降不到 `0040`。** 双库 `backfill/legacy_plugin_state_to_enabled.sql:9–15` 只在升级时转换状态，`0041_drop_plugin_state_check.down.sql:5–6` 恢复的旧 CHECK 拒绝 `enabled`。**返修与验收**：对可逆记录做有依据的逆向转换，对旧结构无法表示的状态在任何回退步骤前拒绝。用有历史插件数据的库验证 `0040 → 0104 → 0040 → 0104`。

## #254 `9263c639` · 退回返修

- **已闭环。** 正式发包前 vendor 模式硬关闭，安装路径和实际类加载来源已纳入检查，宿主显式关闭优先。POSIX 启动使用已验证的配置和路由字节，Worker 继承主进程快照，生产装配根也已有只读检查。见 `KernelPaths.php:23–24,90–96,137–138`、`ComposerKernelAdapter.php:157–218,235–270`、`KernelApp.php:28–46,73–96`、`AssemblyIntegrityGuard.php:75–104,510–539`。真实启动用例见 `tests/Unit/Bootstrap/AssemblyStartTest.php:108–169`。
- **P1 仍阻断 · 代次冻结未覆盖 Windows 和 reload。** `server/windows.php:28,47–101` 由父进程读取进程配置，独立子进程又通过 `KernelApp.php:55–64` 读取当时的激活代次。`KernelApp.php:117–128` 的 master reload 仅刷新 OPcache，替换 Worker 继续继承旧快照。**返修与验收**：让 Windows 子进程绑定父进程选定的代次。纯 Worker 路由更新按 `contract/api-conventions.md:323–325` reload，核验所有新 Worker 上报预期 `release_id`。分别验证子进程启动期间切换代次和纯路由 reload。
- **新增 P1 · 装配路由、预算及启动入口有回归。** `AssemblyIntegrityGuard.php:325–329` 要求登记所有嵌套路由，`AssemblyRoute.php:20–29` 随后无条件加载，丢失 Webman 对嵌套插件 `app.enable` 的判定。`AssemblyIntegrityGuard.php:86–104,196–205` 读取预算文件却未对照实际进程数拒绝超限。`server/composer.json:71–77` 启用的依赖安装钩子还会覆盖装配启动入口，覆盖后会触发 `server/config/app.php:21–22` 的拒启。**返修与验收**：保留插件启用语义，启动前校验实际连接预算，并保证普通 Composer 安装或更新后仍走装配入口。验收停用路由缺席、超预算拒启和全新依赖安装后正常启动。[锁定的 Webman 路由实现](https://github.com/walkor/webman-framework/blob/263ef955d8ba6a0cb6fbc1bd0912589ed67c0c8d/src/Route.php#L575-L601) · [锁定的 Console 安装器](https://github.com/webman-php/console/blob/df5fffe07efd61d99dacacde9dd41a899ae923c4/src/Install.php#L19-L29)

## #252 `ee291ee` · 退回返修

- **部分闭环 · 幂等与终态。** 重放直接返回原申请，Web 业务写入与终态已处于同一租约事务。实际 CLI 仍走独立执行器。`resume()` 也未经过接管存活核验，申请行更新缺少对旧 `executor_id` 和精确旧 fence 的比较。见 `LifecycleCoordinator.php:71–105,137–160,188–217,368–388`、`DatabaseFlightGate.php:96–111`、`PackageOps.php:399–430`、`tools/package-ops:298,326,334–335`。**返修与验收**：真实入口统一使用受保护终态事务，恢复时原子比较旧申请与旧租约。覆盖业务已写入但提交前失权、未绑定 `queued`、正常释放后的 `running`，以及旧执行器仍活跃或状态未知的情况。
- **P1 仍阻断 · L3 与 L4。** L3 回调已取得持锁连接，但持久意图只核对业务申请，未与实测目标库绑定，`runMigration()` 无生产调用。L4 当前只更新数据库中的代次记录，实际装配指针未切换。见 `LifecycleCoordinator.php:250–269,397–406`、`DatabaseFlightGate.php:121–153`、`PackageOps.php:879–924`、`DatabaseReleaseStore.php:53–95`。**返修与验收**：在实际迁移入口绑定申请、目标、物理会话及 fence，将已验候选接入同文件系统原子发布与恢复。覆盖 MySQL 真实长 DDL、断线失权及发布切换前后中断。当前用例是 `ALTER` 完成后再休眠，见 `LifecycleConcurrencyIntegrationTest.php:518–548`。[MySQL 8.4 DDL 隐式提交](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html)
- **组合阻断。** 与当前 #251 的共同祖先是 `e428249e`，`PackageOps.php:821–888` 存在三方冲突。其中 `:862–875` 和集成夹具第 200 行仍写 `installed`，与 #251 双库 `0081_add_plugin_state_check.sql:5–7` 冲突。`SingleFlightTicket.php:18,51–53` 也仍拒绝 #251 双库 `0071` 允许的 `web`。**返修与验收**：基于最终 #251 接入七态账本、统一来源枚举和夹具，再在实际组合提交上重跑三套数据库。当前绿色结果来自分支推送。

## #253 `dfeb5a32` · 退回返修

- **此前 P0 部分闭环 · 多目标 DDL 和凭据回落已补，对象所有权仍未闭环。** 多对象删除已逐项检查，CLI 禁止回落宿主凭据。运行期仍通过插件目标连接查询未限定的 `sand_system_plugin_object`，而 #251 在宿主库创建权威登记表。独立目标缺表会拒绝首迁，迁移成功路径也未登记新建对象，后续修改该对象会被拒绝。见 `PluginMigrationSqlValidator.php:94–139`、`MigrationCommand.php:65–84,302–312`、`MigrationRunner.php:930–945,1044–1058,2044–2108`。**返修与验收**：以宿主权威登记预留并确认实际对象，完整核对 DDL 对象及依赖，使用独立最小权限迁移账号。三套数据库均验证首次建表、后续修改、回退和非本插件对象保持原样。
- **目标绑定部分闭环。** 命名目标已有物理库、schema 和账号的前置核对，但 `MigrationCommand.php:96–129,302–312,476–501` 禁止覆写迁移目录，又固定读取 `plugin/<namespace>/migrations`，普通入口无法采用 D02 清单声明的 `database/migrations` 方言目录。**返修与验收**：从已验插件清单及独立连接登记取得预期目标和目录，在锁内复核。用同一发行包验证两种方言的正常迁移以及目标漂移时 DDL 前拒绝。
- **D01 仍阻断。** 真实入口已加载退役清单并跳过冻结编号，但旧账本仅凭文件名和摘要即可越过接管检查。PG 所有权移交、MySQL 历史保留登记均缺少可核验的完成凭据。接管中断后，恢复路径只从活动目录找迁移文件。就绪检查又会把保留的历史行判成缺文件。新装还保留依赖旧 AI 表的路由，CI 在安装后另外补建了这些表。见 `LedgerConsistency.php:122–136,168–185`、`MigrationRunner.php:551–562,645–682,1596–1616,1752–1759`、`ReadinessChecker.php:178–208`、`config/route.generated.php:39–53`、`.github/workflows/merge-gates.yml:314–317,455–458`。**返修与验收**：完成分库接管、恢复和就绪判定，原样保留历史摘要。覆盖真实旧库、中断后恢复及不补建旧 AI 表的空库安装。
- **组合阻断。** 当前 #251 未进入此候选，共同祖先是 `cb81bb35`。三方检查在 `tests/Integration/Infra/Migration/MigrationRunnerTest.php:27–34` 对应的导入区确认冲突。解决后须对最终组合提交重跑矩阵。

## #255 `b591a61e` · 退回返修

- **真实安装门禁部分闭环。** 隔离副本已接入现有验签、严格 D02 检查及实际连接的版本和扩展探测。未知版本拒绝，单下限依赖已进入兼容判定。可信预期 SHA-256 仍可缺省。`check` 启动数据库装配时，在 leased 编号模式下可能写入激活状态，之后才拒绝包。PDO `mysql` 也未区分 MySQL 与 MariaDB。见 `tools/package-ops:112,283–334`、`PackageExecutor.php:314–336,424–443`、`PluginCompatibility.php:101–126`、`PluginDatabaseFacts.php:38–60`、`LegacyIdPolicy.php:108–123`。**返修与验收**：普通发行入口要求可信预期摘要，复用数据库家族核验，检包走纯读连接。验证摘要缺失或错误、驱动族不符、必要扩展缺失均拒绝，任一检包结果均不改目标库。
- **P1 仍阻断 · 包准入与 N02、N01 没有接通。** `PackageArchiveTest.php:708–761` 的双库通过样本没有 `.down.sql`，#253 `MigrationCatalog.php:213–239` 会拒绝。两端常规词干的前缀推导已对齐，合法 app 的取值范围仍不同，见 #255 `PluginNamingGuard.php:77–84,139–146` 和 #253 `MigrationOwnershipScope.php:59–89`。`PackageExecutor.php:339–380` 未执行迁移或登记实际对象便返回安装成功。`DbalPluginRegistry.php:27–41,67–96` 又继续读写 #251 已淘汰的 `installed`，同名保留数据重装未核对历史快照，见 `PluginNamingGuard.php:275–277`、`PluginCompatibility.php:366–372`。**返修与验收**：统一清单、方言目录、版本序列和对象所有权规则，迁移及登记完成后才结案。用同一签名包在三套数据库走全新安装、升级、保留数据重装和缺迁移文件拒绝，并在最终 #251 状态模型上验证依赖查询。
- **归档链接项已闭环，PHP 载荷检查仍有缺口。** 文件类型、归一化路径冲突和已验条目集合已用于解包，严格载荷白名单已接入。`PackageArchive.php:1165–1175` 仍跳过超限或读取失败的 PHP 文件。**返修与验收**：在 `PackageArchive.php:275–303,440–640,1165–1175` 保留已闭环的归档约束，并让无法完成命名空间检查的载荷在登记和解包前被拒绝。现有链接和路径冲突负例见 `PackageArchiveTest.php:941–1008`。

**核验范围。** 基线为 `origin/main@f362146d`。七组指定三点差异均通过 `git diff --check`，五个候选分别通过 43、37、45、52、28 个 PHP 文件或入口的语法检查。已向 GitHub 核对五个候选 SHA 及 PostgreSQL 15、17、MySQL 8.4 检查结果。真库结果来自对应 CI，本轮在只读工作树完成源码与合并预检，未执行合入或部署。上述故障边界和依赖组合仍需在返修候选上验收。[#251 CI](https://github.com/supdger/sandadmin/actions/runs/51230930960) · [#254 CI](https://github.com/supdger/sandadmin/actions/runs/51238606266) · [#252 推送 CI](https://github.com/supdger/sandadmin/actions/runs/51239985188) · [#253 CI](https://github.com/supdger/sandadmin/actions/runs/51021772192) · [#255 CI](https://github.com/supdger/sandadmin/actions/runs/51029810226)

**模型记录。** 主 Agent 实际为 `gpt-6.2-sol / high / openai`。子任务 `gpt62solhigh__n01_schema`、`gpt62solhigh__n04_kernel`、`gpt62solhigh__n03_lock`、`gpt62solhigh__n02_migrate`、`gpt62solhigh__n06_package` 均请求 `gpt-6.2-sol / high`，实际记录均为 `gpt-6.2-sol / high / openai`。
=== RUN COMPLETE ===
