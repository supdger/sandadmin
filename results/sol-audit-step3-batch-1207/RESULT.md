# 第三步云端 8 张绿灯单 Sol 集中深度审计结果

- Sol 推荐通过并可按序合入：NONE
- 本次仅调用 1 次 ChatGPT CLI Sol（gpt-6.2-sol，read-only），未自动合并，未动 Opus/Fable，未占 Devin Local 额度。

---

8 张 PR 审完，**0 张 APPROVE，8 张 REJECT，当前没有可直接合入的 PR**。  
这批实现覆盖了完整子系统，也有不少真正验证拒绝路径的测试。八张 CI 快照全绿，但生产入口、数据库结构和并发状态仍有断点。  
最紧急的是 #179 与 Step 2 抢占迁移号 `0008`、#178 先启用了 sudo 门禁却缺会话和表结构、#183 的新文件接口缺实际身份接线和上传表。

APPROVE_ORDER: NONE

## PR #176 · 多组织上下文隔离

VERDICT: REJECT

- **P1 必改｜组织解析早于身份建立。** `server/config/middleware.php` 把 `OrgContextMiddleware` 放在只建立请求编号的 `RequestContextMiddleware` 后面。`server/src/Http/Middleware/OrgContextMiddleware.php::process()` 此时读取的用户通常为空，真实鉴权还在下游。多组织 provider 无法据此校验成员资格。先建立可信主体，再绑定组织。公开路由依据统一路由元数据处理，补真实 HTTP 的双组织、双身份用例。
- **P1 必改｜检查了分片和键前缀，业务仍走默认连接和存储。** `OrgContextMiddleware::assertTrustworthy()` 只验证分片连接名非空。`server/src/Application/File/FileRuntime.php::fromWebman()` 和 `server/src/Module/Biz/BizKernel.php::fromWebman()` 的既有路径仍取默认存储或数据库。`server/src/Infra/File/LocalFileStorage.php::openScoped()` 和 `server/src/Infra/Tenancy/OrgScopedCache.php` 也未约束调用必须发生在仍有效的请求作用域。把组织业务接到统一连接及存储工厂，每次访问校验活动上下文，覆盖请求结束后仍持有旧对象的情况。
- **P1 必改｜裸 SQL 规则无法证明隔离。** `server/src/Domain/Tenancy/OrgSqlIsolation.php::hasOrgPredicate()` 找到一个组织条件便可能放行，无法证明它约束了顶层查询和所有组织表别名。`server/phpstan/OrgSqlRule.php::processNode()` 也无法证明执行时参数来自可信上下文。组织仓储应统一注入和绑定组织参数，静态规则拦截绕开入口的调用，并覆盖连接查询、子查询和参数不匹配。
- **P2 建议｜用真实缓存适配器验证键。** `OrgScopedCache::key()` 把含保留字符的键交给 PSR-16 接口，现有 `ArrayCache` 替身不会暴露兼容问题。测试已经覆盖异常清理、连续请求和 Fiber 交错，应保留这些用例，再加实际适配器和 HTTP 中间件链。 [差异](/Users/supdger/agent-work/assistant/sol-audit-step3-batch-1207/prs/pr-176.diff)

## PR #177 · 数据权限与权限版本

VERDICT: REJECT

- **P1 必改｜权限版本会递增，旧凭证仍无法可靠识别。** `server/src/Domain/Auth/VersionedAuthenticator.php::authenticate()` 未接入实际会话和机器令牌入口。叠加 #179 后，`server/src/Infra/Auth/DatabaseSessionAuthenticator.php::authenticate()` 返回的是用户当前版本，校验器会拿当前值和当前值比较。签发时须持久化独立的凭证版本，鉴权读主库核对，并在两个真实入口验证旧凭证、存储故障和版本回退都会被拒绝。
- **P1 必改｜写操作的授权有竞态。** `server/src/Module/Org/UserService.php::update()/remove()/setStatus()/resetPassword()/assignRoles()` 在事务外判断目标可见，写入时只按用户 ID 等条件更新。并发变更目标部门或操作者权限后，先前判定仍可能被用于写入。把最终授权和目标条件放进写事务，同时验证目标权限等级、可授予权限集合及超管 sudo 约束。能看见一个用户不足以获得给他授权的资格。
- **P1 必改｜版本数字前进时，旧权限仍可能被写回。** `server/src/Module/Org/RoleService.php::savePermissions()` 在事务外检查 `base_version`，事务内替换授权时没有以期望版本限制写入。并发修改可同时通过，后提交者覆盖前一份授权。先锁行重验或原子认领版本，再变更授权，并在同事务按实际受影响用户递增版本。`remove()` 也要解决读取持有人与并发分配之间的差异。
- **测试证据。** `DataScopeFlowTest` 真库覆盖五种范围、多角色并集和顺序递增。仍缺旧凭证经过实际入口，以及角色编辑、授权撤销与目标写入交错的双连接验收。 [差异](/Users/supdger/agent-work/assistant/sol-audit-step3-batch-1207/prs/pr-177.diff:1692)

## PR #178 · MFA 与 sudo

VERDICT: REJECT

- **P0 阻断｜既有高危路由已挂门禁，门禁所需条件尚未交付。** `server/config/route.generated.php` 已给用户、角色和插件等既有动作挂载 `SudoMiddleware`。`server/src/Http/Middleware/SudoMiddleware.php::process()` 需要可信 `sessionId`，`server/src/Infra/Security/DbalSudoStore.php::isSudoActive()` 需要 `sudo_until_time`。候选只有 `server/docs/security/mfa-sudo-schema-draft.md`，#179 的认证器也没有传出会话号。先落双库迁移和真实会话接线，再启用路由门禁，实测正常、过期及已吊销会话。
- **P1 必改｜TOTP 校验与凭据变更未绑定到同一版本。** `server/src/Application/Security/MfaService.php::confirmEnrollment()/verifyTotp()` 用读取到的密钥校验，`server/src/Infra/Security/DbalMfaStore.php::confirmCredential()/consumeTotpCounter()` 更新时未匹配被校验的凭据版本。并发换绑时，旧校验结果可能推进新凭据状态。用凭据版本做条件更新，双库验证换绑、TOTP 和恢复码并发核销。
- **P1 必改｜恢复和强制策略尚未闭环。** `server/src/Http/SecurityController.php::buildResetOutcome()` 缺目标账号等级与范围检查，`DbalMfaStore::resetMfa()` 没有同时吊销旧会话和 sudo 窗口。`server/src/Application/Security/SudoService.php::verify()` 又允许用恢复码开通用 sudo 窗口。恢复应进入短时受限的重新绑定状态，代人重置走统一目标授权和同事务撤销。管理员强制绑定由服务端签发受限会话并守住业务路由，撤除 `web/src/routes/guards.tsx:59` 把 MFA 401 当兼容状态放行的逻辑。
- **P1 必改｜敏感解析与门禁豁免。** `SecurityController::readBody()` 沿用进程级请求体缓存路径，应统一到 #179 的请求局部解析。`tools/typephp-allow.txt:2` 新增豁免并删除原人审、到期说明，恢复原门禁并消除豁免。测试已有 TOTP 标准向量、过期和串行防重放，存储大多用替身。Devin Review 快照仍有 1 项待判定。 [差异](/Users/supdger/agent-work/assistant/sol-audit-step3-batch-1207/prs/pr-178.diff) · [CI](/Users/supdger/agent-work/assistant/sol-audit-step3-batch-1207/prs/pr-178.meta.txt)

## PR #179 · 找回密码与密码策略

VERDICT: REJECT

- **P0 阻断｜双库迁移号撞车。** `server/database/migrations/0008_add_password_recovery_policy.sql` 及其 down、MySQL 对应文件占用 Step 2 #167 节点表保留的 `0008`，同一命名空间内重复版本会让迁移目录拒绝加载。Step 2 #172 还占用了 `0009–0011`。等 Step 2 迁移序列固定后，从下一可用编号追加，更新结构清单和组合就绪断言，并在隔离双库跑升级、回退、再升级。 [本 PR 迁移](/Users/supdger/agent-work/assistant/sol-audit-step3-batch-1207/prs/pr-179.diff:243) · [Step 2 定稿](/Users/supdger/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md:233)
- **P1 必改｜联系方式变更与签发票据不一致。** `server/src/Module/Auth/PasswordRecoveryService.php::processProof()/storeTicket()` 先读联系人，加锁后只重核用户 ID。联系人变更并作废旧票后，仍可能给旧联系人发出新票。签发和核销都须校验已验证联系人的版本。同文件 `verifySmsCode()/registerCodeFailure()` 也须给失败累计补上未换票、未过期条件，避免在途失败使已换出的票据作废。
- **P1 必改｜密码历史和强制改密缺服务端闭环。** `PasswordRecoveryService::resetPassword()` 未把升级前未入历史的旧密码摘要带入记录。`server/src/Module/Org/UserService.php::changePassword()/resetPassword()` 与找回路径的历史校验、密码写入和票据撤销也未统一串行化。锁住同一用户后重验版本和历史，同事务写入历史、撤掉旧票及旧会话。`DatabaseSessionAuthenticator::authenticate()` 刷新过期标记后仍返回普通身份，应在业务路由限制过期会话。
- **P1 必改｜恢复因子和投递装配。** `server/src/Http/AuthRecoveryController.php::run()` 固定使用 `NoopSecondFactor`，合入 #178 后也不会执行账户恢复策略。`server/src/Module/Auth/QueuedResetDelivery.php::sendResetProof()` 在替换旧票后走无持久确认的投递，`RecoveryWorkScheduler::defer()` 每请求增加一个无总量限制的计时器。按账户策略接真实第二因子或受控人工恢复，票据与有界持久出箱同事务，生产邮件强制 TLS，验证重启后的重试。
- **P1 必改｜成功路径契约门禁留空。** 新增的 `server/tests/Contract/Generated/RecoveryContractTest.php::testSuccessPath()` 用 `markTestIncomplete()` 占位。服务集成测试确实覆盖统一响应、过期、串行单次核销和旧会话吊销。补真实 HTTP 成功夹具、双连接争用与防枚举时序，另给过期或已用票据加有界清理。 [差异](/Users/supdger/agent-work/assistant/sol-audit-step3-batch-1207/prs/pr-179.diff:2812)

## PR #180 · 限流、锁定与熔断

VERDICT: REJECT

- **P1 必改｜默认防爆破选错数据库。** `server/src/Http/Middleware/LoginGuardMiddleware.php::defaultGuard()` 硬读 `database.connections.pgsql`。MySQL 部署可能认证返回 503，或把计数写到非活动库。复用活动 `ProcessDatabase` 和 Step 2 的主库连接策略，补两库真实 HTTP 回归。
- **P1 必改｜并发失败会少计，锁定结果也可能被无关请求改变。** `server/src/Domain/Security/LoginGuard.php::recordFailure()` 先读后写，`server/src/Infra/Security/RedisGuardStore.php` 合并绝对计数时取最大值，不能累计多个读取同一旧值的失败。`LoginGuardMiddleware::isFailure()` 又把泛化 403 当认证失败、把任意 2xx 当成功，并漏接 #178 实际 sudo 路由和部分 MFA、找回错误。用原子增量推进状态，按真实路由、操作和明确的认证结果分桶。
- **P1 必改｜可信限流维度未接齐。** `server/src/Http/Middleware/QuotaMiddleware.php::subject()` 默认拿不到组织，账号和 API Key 部分依赖请求正文与尚未认证的 Bearer。两套中间件还调用 `$request->post()` 读取敏感认证正文。用统一认证主体、活动组织、已核实的凭证 ID 和请求局部解析，按生产默认装配验证各维度及存储故障。
- **P1 必改｜半开探针缺代次与唯一许可。** `server/src/Infra/Resilience/RedisCircuitBackend.php::acquire()/complete()` 和 `MemoryCircuitBackend` 只传探针布尔值，迟到的完成可能改变新一轮探针状态。用带代次和时限的唯一许可原子核销，并接到一个真实下游。现有 DB 计数测试是顺序写入，Redis 测试主要模拟调用。补真实 Redis 多实例并发、超时和迟到结果用例。 [差异](/Users/supdger/agent-work/assistant/sol-audit-step3-batch-1207/prs/pr-180.diff)

## PR #181 · 全链路审计

VERDICT: REJECT

- **P1 必改｜只有候选表和记录器，实际业务尚未进链。** `server/docs/security/audit-event-store-contract.md` 明确新表仅为草案，`server/src/Infra/Audit/DbalAuditStore.php::appendBatch()` 已依赖两张表。#178、#179 仍写原审计入口。交付正式双库迁移和分角色权限，用统一入口接通认证、权限、组织切换、高危操作、配置及敏感导出六类事件。
- **P1 必改｜缓冲可能提前确认落盘，停机也可能丢事件。** `server/src/Infra/Audit/AuditRuntimeFactory.php::createLazy()` 共用业务连接，`DbalAuditStore::appendBatch()` 在外层事务中只能释放保存点，`server/src/Domain/Audit/AuditEventBuffer.php::flush()` 已弹出记录。外层回滚会丢失这些记录。`server/src/Infra/Audit/AuditFlushWorker.php::beginShutdown()` 也未把排空纳入退出条件。用独立持久提交或同事务出箱，持久确认后才移除内存记录，关键审计补数据库故障和真实停机验证。
- **P1 必改｜链校验有并发误报、完整性和内存缺口。** `server/src/Domain/Audit/AuditChainVerifier.php::verify()` 分开读取全量记录与链头，正常并发提交就能造成误报。校验只覆盖标准化 payload，展示或查询使用的副本列未核对，链和链头也没有独立可信检查点。固定快照或高水位后按游标验证，校验查询所用记录，并保存独立检查点。缓冲同时限制事件条数和总字节，避免数据库长时间不可写时耗尽 worker 内存。
- **P1 必改｜脱敏有字段盲区。** `server/src/Domain/Audit/AuditEventFactory.php::create()` 原样传入部分 actor、resource、trace 字段，`SensitiveKeyRedactor::redactSecretValue()` 还保留敏感差异中 `before/after` 以外的值。按事件类型准入字段、限制可信来源并封闭差异形状。现有 SQLite 内存库和假计时器测试有价值，仍需真实 PG/MySQL 多 worker 写链、脱敏和停机验证。 [差异](/Users/supdger/agent-work/assistant/sol-audit-step3-batch-1207/prs/pr-181.diff)

## PR #182 · 任务、调度与死信

VERDICT: REJECT

- **P1 必改｜租约过期后仍可能回写，同类型并发上限可被突破。** `server/src/Task/PdoTaskStore.php::reportProgress()/markRetry()/markDead()/releaseLease()` 依赖 `running + locked_by`，没有逐次认领的令牌及到期条件。`claimInTransaction()/runningCountsByType()` 锁的是候选任务行，同类型不同任务的工作进程仍可能同时看到剩余配额。用每次认领唯一令牌和库时间条件约束续租、终结与回收，原子认领类型配额。保留幂等键并验证外部副作用重复执行的边界。这包含既有队列缺口，也影响本 PR 新增的重试和归还路径。
- **P1 必改｜调度持锁执行处理器，异常路径漏清理。** `server/src/Schedule/ScheduleEngine.php::runEntry()` 在数据库认领事务内执行处理器，只有正常返回才调用 `sweep()`。长任务占锁，异常可能把上下文带到后续任务，进程中断时数据库回滚也无法撤回外部副作用。改成短事务认领和有条件完成，按计划触发实例幂等，清理及残留检查放入 `finally`。
- **P1 必改｜空目录和无界扫描使实际调度器不可依赖。** `server/src/Schedule/ScheduleCatalog.php::hostDefinitions()/hostHandlers()` 都返回空。`PdoScheduleStore::dueEntries()` 读取并解析全部到期项，`ScheduleEngine::tick()` 才限批，一条坏配置可让整批失败。接实际处理器目录，在 SQL 层限批，隔离坏记录，统一 worker drain 与 Workerman 退出条件。
- **测试证据。** 已有 PG 集成和单测覆盖回滚、Cron、补跑及死信。调度测试手工注入处理器，Redis 锁测试模拟 Lua。缺双 worker 过期接管、旧持有人回写、同类型配额及真实 stop/reload。Devin Review 快照仍有 1 项待判定。 [差异](/Users/supdger/agent-work/assistant/sol-audit-step3-batch-1207/prs/pr-182.diff) · [CI](/Users/supdger/agent-work/assistant/sol-audit-step3-batch-1207/prs/pr-182.meta.txt)

## PR #183 · 文件、分片上传与站内通知

VERDICT: REJECT

- **P0 阻断｜新 HTTP 入口缺真实身份和存储表。** `server/src/Application/File/FileRuntime.php::fromWebman()` 仍装配 `UnavailableFileActorProvider`，新分片和签名入口无法取得登录主体。同一入口装配的 `server/src/Infra/File/DbalUploadLedger.php` 又依赖基线没有的上传会话和分片表，PR 只交付 SQL 草案。接统一身份和请求组织，补正式双库迁移与就绪门禁，保留旧文件可读性，从真实 HTTP 完成上传、合并及下载验收。
- **P1 必改｜分片状态和磁盘回收不可靠。** `DbalUploadLedger::save()` 按会话键写回快照，`server/src/Application/File/Chunk/ChunkUploadService.php::writeChunk()/complete()/abort()` 可并发覆盖终态。`copyAndHash()` 也未检查短写，`sweepExpired()` 仅见测试调用，现有配额只限制单个会话。加入条件状态转换、实际落盘长度核验、按人和组织计算的在途配额，以及可重试的有界回收。
- **P1 必改｜组织键和接收人契约互不兼容。** `server/src/Domain/File/ObjectKey.php::forPath()` 生成 `<id>/`，#176 使用 `org/<id>/`。`FileRuntime::fromWebman()`、`server/src/Application/File/Chunk/ChunkUploadHttp.php` 固定组织 1，`server/src/Module/Notification/DbalRecipientResolver.php::resolve()` 同样按宿主全体用户或角色取收件人，无法证明多组织边界。以可信上下文统一键规则、文件元数据与收件人过滤，旧扁平键仅在验证归属后迁移。当前身份接线未完成，材料未证明跨组织访问已在线可达。
- **P1 必改｜公共下载验收须证明每次都过签名校验。** `tools/check-route-permission.php` 给公共路由通用扫描增加 `$signer->verify()` 文本模式，测试只确认源码命中，不能证明所有返回文件的路径都经过校验。把证据限定到签名下载入口，补真实路由的过期、篡改、软删和组织不匹配拒绝用例。`server/src/Infra/File/LocalFileStorage.php::read()/localPath()` 先检查路径、后重新打开，在存储树可被并发修改的部署下还有符号链接竞态，应使用经安全打开的文件句柄。
- **P2 建议｜补通知完整路径。** `server/src/Module/Notification/NotificationTemplateRenderer.php::renderLink()` 需拒绝浏览器归一化后可能离开站内路径的反斜杠。现有模板来自受信任注册，变量已转义，材料未证明有可达 XSS。补实际前端文本与链接渲染、业务投递调用和跨接收人回归。上传测试已有魔数、哈希和既存符号链接用例，仍缺双连接分片竞态。 [差异](/Users/supdger/agent-work/assistant/sol-audit-step3-batch-1207/prs/pr-183.diff)

## 红线、质量与复审顺序

- **红线。** 八份 diff 的 498 个文件变更记录与元数据一致，涉及 422 个不同路径。未发现改动 `pet_retail`、进销存或旧 `sand-package` 源码，材料也未显示执行过真实生产建库或迁移。#176 给 SandIAM 留的是组织 provider 接口，其余相关账号操作落在宿主 `sand_system_*`，未发现把平台后台账号与 SandIAM 产品用户直接混用。#178 新增 TypePHP 豁免，#179 新成功路径仍是占位，#183 放宽公共路由静态证据。#181 保留原安全测试并新增审计用例，但修改了上轮冻结清单里的工作流路径。 [冻结工作流证据](/Users/supdger/agent-work/assistant/goal-stale-prs-1202/evidence/pr95.diff:1)
- **跨 PR 冲突。** 33 个路径被至少两张 PR 修改。重点是 #178/#179 改写同一限流条件，#177/#179 共改账号控制器和服务，#176/#183 共改本地文件存储，#176/#181 共改容器，#176/#180 共改中间件，#179/#182 在同一位置注册进程。#176/#178/#179/#183 同改 OpenAPI 和生成件。先合成权威 OpenAPI，再一次性生成路由、权限、SDK 和测试。Step 2 的直接冲突包括 #179 的 `0008` 和迁移断言、#182 的任务运行时与存储、#183 的文件和通知运行时与仓储，以及 #181 的工作流。 [Step 2 批审](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/sol-audit-report.md)
- **质量判断。** 云端 SWE-2.1 这批产出确实把契约、实现和大量测试一起交了出来，适合并行形成子系统候选。可靠性欠账集中在真实入口、双库迁移、并发核销、故障恢复和模块组合。这些问题会把返工推到集成阶段。现有材料没有同口径的本地零碎任务耗时、缺陷密度或返工数据，无法判定哪种方式总体更快或更可靠。
- **排程。** 八张全部先打回。**#180** 与可见 Step 2 候选没有直接同名文件交集，修复后可最先单独复审，但先与 #178/#179 定好认证端点和失败分类。**#176 → #177 → #178** 在 Step 2 的连接、迁移和发号底座固定后，沿同一条真实身份与会话链复审。**#181、#182** 可并行整改，分别收口审计持久化、任务租约与调度。**#179** 在 Step 2 迁移序列、MFA 与持久投递契约固定后复审。**#183** 等文件组织键和数据库接线固定后复审。审计接入应在对应安全路由启用前一起验证。
- **证据范围。** 每张本地元数据有 17 项 `SUCCESS`，含两组快档、PHPUnit、PHPStan、安全回归、依赖检查、PG 15/17 和 MySQL 8.4，以及 Devin Review。快照未记录 head SHA，未取得原始执行日志或叠加后的测试证据。本轮只读核对本地 diff、元数据与匹配基线，无文件修改、提交、合并、部署或数据库操作。最终复审应固定组合候选 SHA，关联三库 CI 与实际入口、并发、故障退出的证据。

主 Agent 实际记录为 `gpt-6.2-sol / high / openai`。子任务均请求继承主任务配置，无显式覆盖。`gpt62sol__tenancy_permissions`、`gpt62sol__cross_pr` 实际记录为 `gpt-6.2-sol / high / openai`。`gpt62sol__account_security`、`gpt62sol__resilience_audit`、`gpt62sol__jobs_files` 未取得各自的独立运行记录。
=== RUN COMPLETE ===
