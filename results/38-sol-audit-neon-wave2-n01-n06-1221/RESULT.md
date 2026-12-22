# 第二波 Neon 核心地基 PR (#251-#255) Sol 独立终审与放行结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 未合入/异常：无
- 跳过项：无

---

MERGE_ORDER: NONE

## #251 · N01 · `e428249e`

**结论 REJECT｜风险 P1**

- **历史插件启停状态会被错误回填。** `backfill/legacy_plugin_state_to_enabled.sql:7–13` 将全部 `installed` 记录置为 `enabled`，正常迁移入口未调用该脚本。双库 `0042_add_plugin_state_check.sql:5–7` 仍允许 `installed`，`DbalPluginRegistry.php:27–42,53–73` 仍按该值查询和写入，`ScheduleClaim.php:28–40` 仍据此认领任务。**修改要求**：根据实际启用关系回填 `enabled` 或 `disabled`，将回填纳入可恢复升级流程，同步切换登记和调度读写，再收紧默认值及七态约束。双库回归须覆盖已启用、已停用、已卸载和中断重试。
- **对象所有权的唯一键和索引语义不等价。** PG 与 MySQL 的 `0078_create_plugin_object.sql:20–33` 声明了相同的唯一键，但 MySQL `utf8mb4_bin` 比较忽略尾空格，PG `varchar` 保留该差异。InnoDB 还会为 `created_request_id` 外键自动创建索引，PG 侧缺少对应索引。**修改要求**：明确并强制两库共同的对象标识比较规则，显式对齐外键支撑索引，更新结构清单并验证唯一键边界。 [MySQL 排序规则](https://dev.mysql.com/doc/refman/8.4/en/charset-binary-collations.html) · [MySQL 外键](https://dev.mysql.com/doc/refman/8.4/en/create-table-foreign-keys.html) · [PG 字符类型](https://www.postgresql.org/docs/17/datatype-character.html) · [PG 外键](https://www.postgresql.org/docs/17/ddl-constraints.html)
- **迁移编号符合 D01。** 新迁移从 `0041` 续编到 `0079`，两库各有 39 对 up/down。`0015–0040` 共 104 份历史文件与主干逐字节相同，冻结清单 SHA-256 全部匹配。`tools/check-db-schema.php:791–797,891–911` 在退役清单缺失或损坏时会省略这项检查。**修改要求**：让宿主门禁对缺失、损坏或不完整的退役清单直接失败。

## #252 · N03 · `a2777a37`

**结论 REJECT｜风险 P1**

- **失权执行器仍可能提交终态或切换发布。** `DatabaseLeaseBackend.php:43–56` 在独立核验结束时释放锁行，`LifecycleCoordinator.php:250–281` 随后才激活或结案。`ReleaseSwitchLock.php:46–69` 检查的是已发布代次的 fence，无法证明当前租约仍有效。**修改要求**：在实际业务写事务中锁行核验 owner、token、fence 和到期时间，并在提交前复核。L4 必须在同一发布临界区验证当前执行权并原子完成版本条件切换。
- **幂等重放和 MySQL DDL 保护未闭合。** `LifecycleCoordinator.php:67–84,103–131` 忽略 `SingleFlightTicket.php:16–21` 的幂等命中，正常入口可再次领取租约，绑定失败也只退出本地守卫。`:154–193` 接收调用方提供的方言和意图 ID，取得 L3 后没有再从主库复核 L2。**修改要求**：重放直接返回原申请，接管按旧 owner、申请和 fence 原子认领，失败按已完成步骤补偿。由固定物理会话确定方言，在 L3 内复核 L2 和绑定申请、目标、fence 的持久开放意图。用 PG 15/17 和 MySQL 8.4 验证真实入口的争抢、长 DDL、失权和接管。现有多进程测试使用 JSON/flock 替身。`LifecycleConcurrencyTest.php:47–107` [MySQL DDL 隐式提交](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html)

## #253 · N02 · `24310365`

**结论 REJECT｜风险 P0**

- **插件迁移可能删除宿主或其他插件的对象。** `PluginMigrationSqlValidator.php:69–88,175–197` 只校验多对象删除中的首个目标，索引也只按名称判断。`MigrationCommand.php:71–86,318–359` 允许插件迁移使用宿主连接配置。迁移账号具备宿主 DDL 权限时，`MigrationRunner.php:828–850,1259–1273` 会执行原生 SQL，执行后仅比对过滤过的命名空间结构。**修改要求**：完整校验每个 DDL 目标和依赖，按实际对象登记核实归属，拒绝无法完整解析的语句，并禁止插件迁移回落宿主凭据。数据库角色必须独立限制 DDL 权限。 [PG DROP TABLE](https://www.postgresql.org/docs/17/sql-droptable.html) · [PG DROP INDEX](https://www.postgresql.org/docs/17/sql-dropindex.html)
- **已登记目标与实际执行目标可分离。** `MigrationCommand.php:91–123,417–441` 预检命名连接后仍接受独立 schema 参数。`MigrationRunner.php:1695–1721,1759–1765,1912–1918` 保证会话目标前后一致，却未在锁内对照权威登记。**修改要求**：以登记为唯一预期，在执行业务 SQL 前核对驱动、服务端身份、物理库、schema、账号及迁移目录，任一不符即停止。
- **D01 历史接管未接入实际迁移入口。** `MigrationCatalog.php:29–53,164–177` 仅在调用方传入退役区间时执行限制，而 `MigrationCommand.php:117–123` 未传入。叠加 #251 后，普通宿主目录仍会把历史 AI SQL 纳入迁移序列。**修改要求**：接入可信退役清单，区分空库、待接管旧库与完成接管后的 `0041` 续编。PG 核验并移交原始历史，MySQL 登记并保留历史数据。保留原始账本和 checksum。

## #254 · N04 · `3c69ea0d`

**结论 REJECT｜风险 P1**

- **D04 的 vendor 来源鉴定允许未登记内核。** `ComposerKernelAdapter.php:52–69,101–122,133–172` 接受未登记的实体目录和非指定包的 `Sandadmin\` 映射。`KernelPaths.php:63–105` 最终只要求 `src/` 和 `config/` 存在。`server/composer.json:26–47,56–62` 尚未声明正式内核包。**修改要求**：正式 Packagist 发包、宿主声明与锁定生效前，vendor 模式拒启。正式接入后核验指定包的依赖声明、锁文件、安装记录、真实路径各级链接及实际类加载来源。
- **生产启动可消费未验证的装配代次。** `server/support/bootstrap.php:168–204` 在激活代次缺路由清单时回落旧清单，损坏 JSON 可变为空路由继续启动。`KernelPaths.php:235–269,404–416` 的校验未保证真实路径留在装配根内。**修改要求**：启用前验证固定只读根、代次签名、成员摘要和路由登记，任一错误拒启。完整验证接入前保持代次加载关闭。

## #255 · N06 · `5e069f80`

**结论 REJECT｜风险 P1**

- **真实安装入口未执行新版门禁。** `PackageExecutor.php:319–335,423–443` 仍走旧归档检查和驱动名比较，`tools/package-ops:290–308,336–338` 将实际连接与独立 `--db` 参数分开传入。新版严格发行包检查和兼容判定未接入，`PluginCompatibility.php:101–120` 本身还会跳过未知数据库版本。另有直接回归，`PluginPackageManifest.php:299–305` 接受单下限依赖，旧执行器仍将空上限交给版本比较。**修改要求**：在真实检包、安装、升级入口对同一隔离副本执行可信预期摘要、现有验签和严格 D02 校验。解包或记账前，从实际目标连接取得驱动、版本和扩展，统一执行依赖、降级及保留所有权检查。关键事实缺失即拒绝。
- **归档准入和 N02 执行契约不一致。** `PackageArchive.php:409–466,549–555,599–621` 的严格模式仍接受未登记载荷，迁移结构清单只要求是 JSON 对象。`PackageArchiveTest.php:715–729` 的通过样本会被 #253 `MigrationSchema.php:37–43,109–150` 拒绝。#255 `PluginNamingGuard.php:77–90,143–166` 与 #253 `MigrationOwnershipScope.php:59–89` 对同一合法插件名也可导出不同表前缀。**修改要求**：共用载荷布局、方言清单、表前缀和对象所有权规则，用同一签名包验证双库完整准入路径。
- **归档链接条目仍需显式拒收。** `PackageArchive.php:94–108,272–306` 与 `SafeFs.php:66–78,121–136` 提供路径规范化、既有链接检查和普通文件流式写入。条目准入还缺少文件类型及规范化路径唯一性检查。**修改要求**：验包阶段拒绝链接、非普通条目和规范化路径冲突，解包只消费同一份已验证条目集合。现有验签对吊销、未知和无效签名有拒绝分支。`PackageSignature.php:46–76,127–141`

## 合入关系与核验范围

十组两两只读三方合并均无文本冲突。唯一同改文件是 #251 与 #253 的 `tests/Integration/Infra/Migration/MigrationRunnerTest.php`。语义上还须统一 #251 双库 `0071_add_lifecycle_request_source_check.sql:6` 的 `official`/`upload` 与 #252 `SingleFlightTicket.php:26` 的 `web`。**返修后的建议复审顺序为 #251 → #253 → #252 → #254 → #255**。#254 可独立复审。每张以实际合入基线重跑受影响门禁，#255 最后核对安装到迁移的完整链路。

五张差异未发现新增硬编码私钥、`vendor/` 文件、pet_retail 或进销存改动。叠加后宿主仍保留现有内置 AI 路由和上述历史迁移执行路径，零 SandAI 运行耦合未通过。`server/plugin/sandadmin/config/route.generated.php:39–46`

审查基线为 `origin/main@f362146d`。72 个变更 PHP 文件语法检查及五张 `git diff --check` 通过，工作树干净。本轮未执行真库迁移、安装、启动、提交、合并或部署。远端 CI 查询遇到网络错误，平台未能发起提权请求，CI 全绿沿用任务提供的状态。

主 Agent 实际记录为 `gpt-6.2-sol / high / openai`。三个子任务均请求继承父配置。`sql_lease_audit`、`package_gate_audit` 的实际记录均为 `gpt-6.2-sol / high / openai`，`migrator_kernel_audit` 的子线程实际配置未核实。


=== RUN COMPLETE ===
