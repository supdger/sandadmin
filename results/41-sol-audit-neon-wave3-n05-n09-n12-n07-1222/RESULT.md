# 第三波核心 PR (#258/#259/#260/#261/#264) Sol 只读预审结果

- Sol 退出码：0

---

MERGE_ORDER: NONE

## PR #258 · N05 · `179ff2a4`

**结论 REJECT｜风险分级 P1**

以下行号对应各 PR 的本地 ref。`src/`、`config/`、`database/` 和 `tests/` 均相对于 `server/plugin/sandadmin/`，明确写出的 `server/`、`contract/` 和 `tools/` 路径相对于仓库根。

**关键发现与精确修改要求**

1. **P1 · 发布和回退存在并发覆盖。** `src/Contract/Build/AssemblyPublisher.php:39–48,67–77,93–116,236–243` 先读指针并比较前置代次，再单独执行 `rename`。两个发布者可以通过同一前置代次检查并各自报告成功，回退也参与同一竞争。**修改**：让发布与回退共用受 fencing 保护的发布临界区，在区内比较前置代次并切换指针，覆盖首次发布、同前置代次双发布、发布与回退竞争、租约失效四种回归。
2. **P1 · 签名、指针和启动读取协议未对齐。** `src/Contract/Build/AssemblyManifest.php:41–46,150–162` 使用 HMAC 字符串，`tools/contract-build:130–149` 的正式构建入口未传生产构建形态或签名配置。N04 的 `src/Infra/AssemblyIntegrityGuard.php:254–279` 要求受信任的 Ed25519 签名，`src/Infra/KernelPaths.php:257–278` 读取 `current.json`。N05 启动门禁还将预期插件集合传为 `null`（`src/Bootstrap/ContractIntegrityGuard.php:25–37`）。**修改**：统一指针位置、清单格式、构建形态和受信签名校验入口。由权威安装状态提供插件集合，生产制品缺指针、缺信任配置、签名无效或插件集合不符时拒绝激活和启动。
3. **P1 · 指针切换与运行时消费脱节。** `tools/contract-build:144–151` 报告激活成功后，`server/support/bootstrap.php:145`、`config/route.php:60` 和 `src/Application/Plugin/PluginExecutionCatalog.php:121–123` 仍读取旧生成物。**修改**：将路由、权限、MCP、静态调用器、翻译及前端清单绑定到同一个已验证的代次。用实际请求核对发布和回退前后的行为及 Worker 上报的 `release_id`。
4. **P1 · 候选目录可被重建覆盖，完整性检查缺少成员语义。** `src/Contract/Build/AssemblyBuilder.php:157–160` 会删除现有同名候选。`src/Contract/Build/AssemblyManifest.php:116–131,266–290` 校验摘要和 handler 集合，但未完整核对路由归属、成员结构或连接预算。预算只在构建传入上限时检查单进程数量（`AssemblyBuilder.php:72–86`）。**修改**：独占创建候选，只清理本次构建自己的暂存目录。共享构建、激活和启动验证器，核对成员真实路径、路由登记和插件归属，并按实际进程数和数据库容量校验预算。
5. **P2 · 缺少包元数据时仍能生成成功候选。** `src/Contract/Build/AssemblyBuilder.php:294–299` 以契约片段摘要和 `0.0.0` 替代包清单及版本。**修改**：要求受管插件提供 N06 已核验的包清单、版本和摘要，并核对登记的入口存在。缺失时拒绝出包。

## PR #259 · N08 · `8b68094b`

**结论 REJECT｜风险分级 P1**

**关键发现与精确修改要求**

1. **P1 · 插件 SSE 可缺省停用检查，正式装配也无法登记流式操作。** `src/Application/Stream/StreamSupervisor.php:55–66` 允许省略上下文和探针，`src/Application/Stream/StreamSession.php:107–116,357–375` 缺探针时跳过周期检查。`src/Application/Plugin/PluginExecutionCatalog.php:88–123` 的生成物加载路径未传流式操作绑定，正式注册表仍走该路径（`src/Infra/Db/Connection/ConnectionRegistry.php:200–206`）。**修改**：由宿主签发插件流上下文，强制注入权威探针，从已验证装配加载并冻结操作表。验证停用提交后新 HTTP、任务认领和 SSE 立即拒绝，存量 SSE 在 5 秒内关闭，探针故障触发关流和资源释放。
2. **P1 · 流式身份缺少一致性约束。** `src/Application/Plugin/DbalPluginStore.php:26–47` 未读取活动代次。`src/Infra/Db/Connection/PluginExecutionScope.php:197–234` 将调用方提供的 `releaseId` 带入新授权；`src/Application/Stream/StreamSession.php:166–189` 按 `subject` 复核授权，`src/Domain/Stream/StreamExecutionContext.php:17–35` 又单独接受 `actorId` 和 `authzVersion`。**修改**：使用同一内核身份绑定会话、操作者、组织、授权版本、插件状态版本和活动装配。每次短期授权检查冻结代次与当前权威快照，拒绝身份混配、未知代次及旧代次，并把可信上下文传给登记操作。
3. **P1 · 公开 SDK 符号与冻结契约不一致。** `server/config/container.php:84–114` 注册的组织、任务、审计、健康接口名，与 `server/plugin/sandadmin/contract/kernel-api-surface.json:348–375` 的 `HostOrgStatsQueryInterface`、`HostTaskSummaryQueryInterface`、`HostAuditSummaryQueryInterface`、`HostHealthSummaryQueryInterface` 不同。**修改**：按冻结契约实现并注册接口，通过正式容器验证下游按契约类型取得服务。
4. **P2 · SDK 和扩展位缺少实际调用边界。** `src/Application/Plugin/HostOrgQueryService.php:29–59` 仅回显 `orgId`，并按调用者给出的 `actorId` 查询角色。审计摘要读取宿主全局样本（`src/Application/Plugin/HostAuditQueryService.php:34–50`）。既有扩展查询仍走未接入新过滤器的 `src/Infra/Plugin/ExtensionRegistry.php:232–234`。**修改**：单组织宿主拒绝外部组织标识，从可信身份取得操作者，为全局摘要加显式能力授权，并在实际扩展查询入口过滤停用插件。现有证据止于 SDK 和注册路径。
5. **P2 · 版本与缓存不能证明失效。** `src/Application/Plugin/DbalPluginStore.php:45–72` 以固定值、`COUNT` 或 `SUM` 派生版本，无法覆盖状态往返或删除重装。启用共享总线时，`src/Application/Plugin/PluginRuntimeStatusService.php:104–109,129–156` 可在广播延迟或失败期间继续使用缓存。默认接线直接查库。**修改**：建立与状态提交一致的持久单调代次。授权判断在无法证明缓存新鲜时查主库，主库不可用时拒绝。

## PR #260 · N09 · `5f093075`

**结论 REJECT｜风险分级 P1**

**关键发现与精确修改要求**

1. **P1 · 正式 Worker 会认领申请，却没有执行器。** `config/process.php:25–30` 未注入 handler，`src/Module/Lifecycle/LifecycleWorker.php:30–33,75–103` 会将通过资格复核的申请写为 `DEPENDENCY_UNAVAILABLE`。`:135–158,195–237` 仅认领 `queued`，终态更新缺少 fencing，进程中断可留下永久阻塞单飞的 `running`。**修改**：将 N09 接到 N07 唯一认领、执行和恢复入口。执行器不可用时停止认领，终态更新校验有效租约和认领版本，过期申请走持久恢复协议。
2. **P1 · sudo 消费、幂等和申请登记分离。** `src/Module/Package/PackageOps.php:236–264,821–831,840–952` 在查询幂等结果和入队前消费凭据。同键同体重试可能先收到 `consumed`，入队冲突也会烧掉凭据。两库已有单飞唯一约束（`database/migrations/0001_baseline_1_0_0.sql:956–958`、`database/migrations/mysql/0001_baseline_1_0_0.sql:997–998`）。**修改**：在统一事务协议内绑定主体、规范化 `request_hash`、`approval_id` 和申请记录。已授权的同键同体请求返回原结果，异体或单飞竞争返回约定的 `409`，失败回滚消费。统一 API 与数据库的幂等键长度。
3. **P1 · 获批操作的状态前提和会话信息未贯穿到执行。** `src/Module/Package/PackageOps.php:364–417,441–491,938–947` 将 `expected_state_version` 和 `reason` 放进 sudo 摘要后丢弃。`src/Http/SudoController.php:163–182` 和 `src/Http/PackageController.php:200–215` 在会话材料缺失时回退到用户标识。Worker 只查用户、超管和可选授权版本（`src/Module/Lifecycle/LifecycleWorker.php:80–89,170–191`）。**修改**：从已认证上下文取得真实会话和授权版本，缺项拒绝。持久化完整申请和审批绑定，执行前复核会话撤销及权限变化，并以预期状态版本约束写入。
4. **P1 · 二次验证防重放和凭据保护不完整。** `src/Module/Lifecycle/DatabaseSudoVerifier.php:74–89,108–125` 未持久化已接受的 TOTP 时间步，并从普通 setting 读取明文 JSON 密钥。`src/Module/Lifecycle/SudoService.php:117–121,182–189` 未限制失败尝试，并在取消费锁前判断过期。`src/Module/Lifecycle/DatabaseSudoStore.php:121–141` 锁内未重查有效期。**修改**：接入权威 MFA 存储，原子拒绝同一凭据已使用的时间步，设置账号、会话和来源维度的尝试上限，并在消费锁内用权威时间复核有效期。存储故障时拒绝验证。 [RFC 6238 §5.2](https://www.rfc-editor.org/rfc/rfc6238#section-5.2)
5. **P2 · 管理网络配置和上传额度会失守。** `src/Module/Package/PackageGate.php:80–96` 将显式空网段回退为宽泛内网默认值。`src/Module/Lifecycle/PackageQuarantine.php:79–108` 先测余量后写文件，无并发预留。`src/Module/Package/PackageOps.php:695–715` 独立登记文件与申请，异常可遗留文件和元数据。**修改**：显式空网段拒绝全部，非法项报配置错。并发上传原子预留额度，将文件关联与申请提交纳入一致协议，失败可补偿或恢复。
6. **P1 · 地基合龙存在明确冲突。** 本 PR 的 `database/migrations/0041_add_lifecycle_request_authz_version.sql:1–8` 起连续使用 `0041–0045`，N01 同一序号段已有迁移，两边也改写双库 schema contract。**修改**：以 N01 最终 schema 为基础重排增量，统一状态和申请 kind 约束，重生成两库契约并验证中断恢复。N11 的正式路由注册由 `contract/openapi.yaml:187–191` 明确承接，合龙时须从真实 HTTP 入口验证 sudo、启停和运行清单。

D03 静态核对通过的部分是卸载申请拒绝 `purge_data=true`，生命周期 GET 仅查询详情。证据见 `src/Module/Package/PackageOps.php:500–519`、`src/Http/LifecycleController.php:32–49`。

## PR #261 · N12 · `f1859a50`

**结论 REJECT｜风险分级 P1**

**关键发现与精确修改要求**

1. **P1 · 只读部署安装与正式启动使用不同路径。** `src/Module/Setup/SetupService.php:360–361,864–867` 将配置写入外置路径，`server/support/bootstrap.php:45–50` 和 `server/webman:19–23` 仍读取宿主根 `.env`。`src/Module/Setup/SetupLayout.php:52–61,93–105` 只迁移安装文件，`server/config/app.php:27` 和 `server/config/server.php:22–25` 仍使用旧 runtime 路径。**修改**：让安装、Webman、CLI、PID、日志、会话、reload 和排空使用统一路径解析。以只读源码目录和独立可写卷，从新进程验证安装后启动及业务请求。
2. **P1 · 多实例初始化锁没有接入。** `src/Module/Setup/SetupCoordinator.php:68–85` 无正式调用者，`src/Module/Setup/SetupService.php:322–351` 仅持有本地文件锁，探测完数据库即释放连接。**修改**：正式入口持有目标库会话锁，在锁内重查已安装状态，覆盖配置、迁移、管理员创建和完成记录。三库分别用独立 runtime 的两个实例验证唯一执行者、断线和恢复。
3. **P1 · 连接预算、副本与事务护栏未进入正式执行链。** `src/Infra/Db/ConnectionBudget.php:48–83,125–158`、`src/Infra/Db/ReplicaRouter.php:60–120`、`src/Infra/Db/TransactionGuard.php:47–76` 无正式调用者。`src/Infra/Db/Connection/ConnectionRegistry.php:375` 恒用 `PURPOSE_RUNTIME`，`src/Infra/Health/ReadinessChecker.php:88–103` 未传预算检查。**修改**：把预算接入启动、就绪与物理连接生命周期，按实际角色创建副本连接。将写后读、事务清理和失败回主接到 HTTP/任务边界，事务回滚失败时隔离连接并明确计入清理失败（`TransactionGuard.php:64–67,87–95`）。
4. **P2 · 正式指标会失真。** `src/Http/MetricsController.php:38–39` 每次抓取新建 `WorkerMonitor`，使启动时间和基线反复重置。`src/Infra/Db/ProcessDatabase.php:431,442` 以同一 `driver + worker_pid` 指标覆写多个命名连接的状态。**修改**：复用真实 Worker 的监控实例，接入请求计数、排空和回收状态，按逻辑连接键或注册表准确统计连接。通过正式抓取入口验证连续变化和多连接开关。
5. **P2 · 现有证据缺少真实三库与故障链。** `tests/Unit/Infra/Db/DatabaseGovernanceTest.php:33` 和 `tests/Unit/Module/Setup/ReadOnlySetupTest.php:74–81` 使用 SQLite 或注入替身。`.github/workflows/merge-gates.yml:196–205,335–342` 声明了数据库矩阵，实际 PR 检查和分支保护未核实。**修改**：让正式入口的首次安装竞争、只读重启、副本故障、超预算和事务清理用例进入 PG 15、PG 17、MySQL 8.4 矩阵，提供实际运行记录。

## PR #264 · N07 · `41177bb2`

**结论 REJECT｜风险分级 P1**

**关键发现与精确修改要求**

1. **P1 · 正式 CLI 缺少真实租约、迁移和持久发布。** `tools/package-ops:289–310,361–385` 连接数据库后仍直接执行生命周期动作。`src/Module/Package/PackageExecutor.php:38–56,1290–1335` 默认使用进程内租约、空迁移端口和内存装配端口。`src/Module/Package/ContractAssemblyPort.php:19–32,45,72–108` 的激活和回退结果随进程消失。**修改**：CLI 和网页统一登记同一种申请，记录真实 `actor_type/actor_ref`，在正式执行入口注入 N02/N03/N05 适配器。真实数据库模式缺任一必要端口时拒绝执行。
2. **P1 · DB 队列丢执行输入，首次安装缺必需摘要。** `src/Module/Package/DbalLifecycleQueue.php:60–109,288–331` 不持久化 `payload`，也未读取申请已有的隔离包关联。`src/Module/Package/PackageExecutor.php:666–676,1196–1204` 因此取不到可靠的已批准包。`:1255–1265` 首次登记遗漏 `manifest_sha256`，仓储回填空串（`src/Module/Package/DbalPluginRegistry.php:306–316`），违反真实库约束。**修改**：持久化受控包引用，认领后复核申请目标、版本、包摘要和签名，先写实际清单摘要再进入 `installing`。以真实迁移 schema 验证跨进程认领和首次安装。
3. **P1 · fence 检查未保护副作用，失租后仍可能回写。** `src/Module/Package/DbalLeasePort.php:76–89` 仅续租，`src/Module/Package/DbalPluginRegistry.php:212–266,299–326` 的账本写入未绑定同事务 fencing。`src/Module/Package/DbalLifecycleQueue.php:245–259` 接受空 fence 或旧认领行上的相同 fence。`src/Module/Package/PackageExecutor.php:1400–1407,1544–1550` 在异常回滚中仍可能动共享状态。**修改**：在受保护 DB 写入的同一事务调用 N03 `guard()`，同时比较原状态和认领版本。文件与指针使用受保护的单一发布者。失租执行器立即停止共享写入，包括回滚，由持有效新 fence 的执行器接管。
4. **P1 · 恢复可能撤销已提交的安装，也能误报迁移已回滚。** `src/Module/Package/PackageExecutor.php:883–902,1011–1023,1384–1390` 在核对终态前就回放 journal。`src/Module/Package/PackageJournal.php:311–346` 看到 `placed` 即删除当前插件目录，即使已记 `registered`。成功迁移后发布失败时，执行器仍可能写 `rolled_back=true`（`PackageExecutor.php:496–506,1298–1329,1400–1407`）。认领只选 `queued`（`DbalLifecycleQueue.php:156–167`），恢复也未结算旧 `running`。**修改**：先核对申请、插件版本、迁移账本、装配指针和回执，再决定前滚或回滚。无法证明已提交 DDL 得到安全处置时保留证据并标 `recovery_required`。验证终态提交前后、journal 清理失败和迁移后发布失败。MySQL 8.4 多类 DDL 会隐式提交，恢复必须以实际账本为准。 [MySQL 8.4 隐式提交说明](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html)
5. **P1 · CLI 与队列使用不同门禁。** `src/Module/Package/PackageExecutor.php:266–270,677–707,741–747` 的队列卸载绕过编译形态检查，队列启用也跳过公开方法的清单和依赖检查。`:465–494` 认领后直接执行，未区分网页申请的撤权复核与 CLI 身份。**修改**：把构建形态、主体资格、审批、清单、依赖版本、数据库能力及 D03 检查放到共同执行入口。只认领本执行器支持的 kind。数据库驱动、版本和扩展取自真实连接，修正 `tools/package-ops:295–310` 的默认驱动和 `src/Module/Package/PackageCompatGate.php:145–164` 的未知版本放行。
6. **P1 · 离线清理的证明可由调用方自报。** `src/Module/Package/PackageExecutor.php:329–371,391–415,1588–1608` 以布尔值及非空引用接受排空、恢复点和审批，依赖扫描遗漏已安装但停用的依赖方。**修改**：普通卸载继续保留业务数据和迁移历史，生产宿主禁止启用对象删除入口。独立离线维护从权威来源验证维护态、恢复点、审批及全量已安装依赖，逐对象核对数据库、schema、类型和名称，并持久记录删除进度。D03 普通卸载路径的静态检查未发现删除业务表调用。
7. **P2 · 逐插件代次判定和测试夹具掩盖真实故障。** `src/Module/Package/PackageExecutor.php:655–656,1368–1374` 发布 B 时仅更新 B 的代次，A 可被误判为装配不匹配。`tests/Unit/Module/Package/LifecycleExecutorFaultTest.php:523–608` 使用替身端口和 SQLite，缺少真实锁、DDL 和 CHECK 证据。**修改**：按活动装配中的插件成员及内容身份判断，补 A/B 顺序发布回归和三库真实进程故障测试。

## 本轮证据与复审边界

- **五张均为 REJECT，最高风险 P1。** 已对照本地 `origin/main=f362146d`，五张 PR 的 `git diff --check` 均通过，**144/144** 个变更 PHP 文件及入口脚本通过 PHP 8.4.18 语法检查。变更路径和新增内容静态筛查未发现 `pet_retail` 或进销存改动，也未发现新增生产硬编码凭据。
- 本轮完成本地只读审查，工作树干净。数据库集成、并发故障、CI 实际结果和生产运行均未验证。没有修改、提交、推送、合并或部署。
- **复审用 #251–#255 合入后的固定候选。** 本地只读三方比较已确认 #260 与 #264 在 `src/Module/Package/PackageExecutor.php` 产生实际冲突。合龙时按同一条链验收 **网页审批或 CLI 申请 → 唯一认领与 fencing → 迁移与恢复 → 不可变发布 → HTTP、任务和 SSE 失效**，并在三库验证卸载保留数据与迁移历史。

主 Agent 实际记录为 `gpt-6.2-sol / high / openai`。以下子任务均请求 `gpt-6.1-sol / high`，实际记录均为 `gpt-6.1-sol / high / openai`：

- `solhigh__n05_assembly`
- `solhigh__n08_runtime`
- `solhigh__n09_request`
- `solhigh__n12_production`
- `solhigh__n07_executor`


=== RUN COMPLETE ===
