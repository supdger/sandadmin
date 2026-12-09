# 第三步安全与多组织整合 PR #198 Astra 6.2 最终审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

PR #198 的本地 HEAD `9f30393a` 与指定快照一致。11 个不同检查名共 21 条状态记录，全部成功，失败 0，挂起 0。  
当前提交仍有可定位的安全阻断：一次 MFA 绑定会提升其他会话，重绑期间可能签发 `general` sudo，角色分配也可能扩大操作者自己的数据范围。  
本次为只读源码终审。双库运行结果取自 CI 快照，本地未重跑迁移或集成测试。下列问题须修复并在新 HEAD 上复验。

### 身份、MFA 与 sudo

| 阻断项 | 代码证据与必改要求 |
|---|---|
| 开发登录使用两套身份 | `server/src/Http/Middleware/AuthMiddleware.php:129` 只验会话 Cookie，合法开发登录却只返回 Bearer。另一方面，在开发开关开启且直连回环时，`server/src/Http/DevPrincipal.php:38` 仅凭 Bearer 非空就构造全权限管理员，优先于已认证的普通会话。须统一签发与验票，保证业务层沿用已验主体，并覆盖合法开发登录、无效凭据、普通会话混带 Bearer 三种情况。 |
| 一次绑定提升所有会话 | `server/src/Infra/Security/DbalMfaStore.php:240` 按 `user_id` 将该账号全部 `mfa_enroll` 会话改为 `general`。须只提升实际完成验证的会话，其他设备继续受限或重新认证。用两个同时有效的会话验收。 |
| 重绑短窗可演变为通用 sudo | `server/src/Infra/Security/DbalMfaStore.php:196` 在重绑开始时就清空原凭据的确认时间。`server/src/Http/SecurityController.php:125` 确认时未复核发起会话和短窗。对可选 MFA 账号，`server/src/Application/Security/SudoService.php:72` 随即可能按未绑定账号仅凭密码签发 `general`。须保留旧因子至确认成功，将候选密钥绑定会话及期限，确认时原子替换。 |
| 强制 MFA 在升级、角色变更后可失效 | `server/database/migrations/0021_add_mfa_sudo_policy.sql:9`、`server/database/migrations/mysql/0021_add_mfa_sudo_policy.sql:9` 将旧会话默认为 `general`，而 `server/src/Http/Middleware/MfaEnrollmentMiddleware.php:85` 只查会话范围。另在 `server/src/Module/Org/RoleService.php:382`，角色新增管理权限后只递增版本，MFA 判定仍读取持久化的 `is_admin`。须限制或撤销仍有效的未绑定管理员会话，并在角色变化时同步重算强制策略。 |

### 组织、数据范围与权限失效

| 阻断项 | 代码证据与必改要求 |
|---|---|
| 组织 SQL 检查无法证明每张表均受限 | `server/src/Domain/Tenancy/OrgSqlIsolation.php:70` 比较整条语句中组织等式与表引用的数量，未验证等式是否约束对应别名的结果行。`server/src/Infra/Tenancy/OrgScopedRepository.php:64` 据此放行实际读写。须逐表、逐分支施加可信组织条件，对无法判定的语句拒绝执行，用双组织真实数据验证读写隔离。 |
| 机器入口与配额未沿用已解析组织 | `server/src/Http/McpController.php:134` 固定创建默认组织。替换为多组织 provider 后，机器入口仍跳过其成员及停用校验。HTTP 侧 `server/src/Http/Middleware/AuthMiddleware.php:68` 写入默认组织，`server/src/Http/Middleware/QuotaMiddleware.php:174` 又用该值分桶。须让机器操作和组织配额均消费可信解析结果，无法绑定组织的机器凭据应拒绝执行。 |
| 可授角色的行级范围未校验 | `server/src/Module/Org/UserService.php:595` 调用的授权检查在同文件 `:932` 只比较功能权限码。具备角色分配权的受限用户可给自己授予功能相同、数据范围为 `all` 的角色。须在写事务中校验授予后的有效数据范围，覆盖自授和代授。 |
| 部门并发移动可遗漏权限版本递增 | `server/src/Module/Org/DeptService.php:127` 在事务外计算父链，`:157` 按旧集合更新权限版本，`:270` 又允许省略 `base_version`。并发移动时，实际失去子树的用户可能保留旧版本。须在同一串行化变更中重读父链、防环并更新实际受影响主体，用两个数据库连接验证。 |

### 找回、限流、熔断与出网

| 阻断项 | 代码证据与必改要求 |
|---|---|
| 找回的第二因子既有放行缺口，也有合法路径断点 | `server/src/Module/Auth/DatabaseRecoveryFactor.php:34` 在 MFA 表不齐时直接返回，重置继续执行。表齐备时，同文件 `:54` 要求已绑定用户提供第二因子，但 `web/src/api/v1/recovery.ts:50` 的邮件和短信共用请求只发送票据与新密码。须在无法判定策略时拒绝改密，并在两条前端路径提交和处理 TOTP 或恢复码。 |
| 找回成功会清除错误账号的防爆破计数 | `server/src/Http/Middleware/LoginGuardMiddleware.php:108`、`:140`、`:376` 使用请求体选账号并在成功后清零，下游实际按票据确定身份。该中间件 `:49` 登记的 MFA/sudo 路径也与实际路由不一致。须按已验证的票据或会话主体计数，区分登录与找回，按实际路由及错误码验证失败累积和跨账号互不影响。 |
| 找回出箱容量存在并发竞态 | `server/src/Module/Auth/PasswordRecoveryService.php:295` 先计数，`:302` 再独立插入。多个请求可同时占用最后一个名额。须原子预留容量，并在 PostgreSQL、MySQL 的容量边界做双连接测试。 |
| 熔断器可丢失失败结果，也可触发重复发送 | `server/src/Infra/Resilience/RedisCircuitBackend.php:65` 与 `server/src/Infra/Resilience/MemoryCircuitBackend.php:62` 只限制在途探测，提前关闭后可丢弃同代仍在途的失败。另在 `server/src/Domain/Resilience/CircuitBreaker.php:61`，成功后的记账异常会覆盖下游成功结果，`server/src/Module/Auth/RecoveryDeliveryWorker.php:118` 因此重投已受理短信。须修正半开额度与关闭条件，单独处理记账故障，验证乱序探测及实际发送次数。 |
| IPv6 非公网边界仍有遗漏 | `server/src/Infra/Http/OutboundAddressGate.php:300` 将未列举的特殊用途地址当作公网，基准测试专用段和丢弃专用段均可通过。须统一判定全球可达性，对 IP 字面量及 DNS 返回值应用相同规则。统一客户端已启用证书链和主机名校验、禁用跳转和环境代理，并使用 `CURLOPT_RESOLVE` 固定已检查的 DNS 结果。 |

### 防篡改审计、迁移与测试完整性

| 阻断项 | 代码证据与必改要求 |
|---|---|
| 审计出箱可误确认，校验器可误报回滚 | `server/src/Infra/Audit/DbalAuditOutbox.php:118` 按载荷 ID 写事件、按行 ID 确认，`:190` 又只按主键判断已投递。须核对行 ID、事件 ID 与规范化载荷，内容冲突时保留并告警。`server/src/Domain/Audit/AuditChainVerifier.php:30` 先读链头再读检查点，并发推进可使旧链头落后于新检查点。须使用一致读序或快照，补交错回归。 |
| 不可落库事件可堵住整批审计，恢复码字段漏脱敏 | `server/src/Domain/Audit/AuditCanonicalJson.php:32` 接受含 NUL 的字符串，文本出箱可受理，`server/database/migrations/0023_create_audit_event.sql:24` 的 PostgreSQL `jsonb` 副本无法存储，导致固定头批反复失败。须在入队前校验双库可表示性。`server/src/Domain/Audit/SensitiveKeyRedactor.php:46` 只列单数恢复码，未覆盖 `server/src/Application/Security/MfaService.php:115` 实际返回的 `recovery_codes`。须验证同步事件和出箱的落盘内容均已脱敏。 |
| `0021` 带业务数据回退失败 | `server/src/Infra/Security/DbalMfaStore.php:341` 会写入吊销原因 `mfa_reset`。`server/database/migrations/0021_add_mfa_sudo_policy.down.sql:10`、`server/database/migrations/mysql/0021_add_mfa_sudo_policy.down.sql:10` 直接恢复排除该值的旧约束。MySQL 此时已隐式提交前面的删表。须先将原因映射为旧结构可表示的值并保留吊销状态，用含真实重置记录的双库夹具验证升级、回退、再升级。 |
| CI 全绿时仍可跳过新增安全契约 | `server/tests/Contract/ContractSuccessFixtures.php:235` 新增 `markTestSkipped`。六个新增 MFA/sudo 操作和一个代重置操作进入 `server/tests/Contract/Generated/MeContractTest.php:74`、`server/tests/Contract/Generated/OrgContractTest.php:126` 的无条件 `markTestIncomplete`。`server/tests/Integration/Module/Auth/PasswordRecoveryTest.php:93` 和 `server/tests/Integration/Infra/Audit/AuditRuntimeIntegrationTest.php:488` 另有手写故障替身。须补齐真实 HTTP 成功路径，将替身场景移至单测，在必跑双库作业中让缺依赖或未执行直接失败。 |

**范围核对。** `0020–0027` 两库正向和回退共 32 份文件齐全。差异未触碰封存的 `0001–0007`、`pet_retail`、进销存或旧 `sand-package`，未发现新增 PHPStan 忽略项。找回申请已把账号查找移出同步响应路径，重置票据也在用户行锁下按有效状态单次核销。以上结论来自静态审查和[指定 CI 快照](../prs/pr-198.meta.txt)。

**模型记录。** 主审为 `gpt-6.2-astra / high / openai`。子任务 `astramedium__egress`、`astramedium__org`、`astramedium__mfa`、`astramedium__password`、`astramedium__audit`、`astramedium__gates`、`astramedium__client` 均请求继承父配置。记录脚本只证实根线程，七个子线程的实际配置未能分别核实。
=== RUN COMPLETE ===
