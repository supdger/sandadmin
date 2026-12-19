# Antigravity Carbon 独立安全深审报告（PR #223 + PR #233）

- 模型：gemini-4-carbon-medium | RC=0 | 耗时=1178s

# SandAdmin 1.x 独立安全审计报告

审计基线（只读核查自 `.git/FETCH_HEAD`，共同分叉基线 `eda1e11f`）：
- **PR #223**（`feat/sandai-core-engine-1218`，提交 `7dcd433a`）：SandAI 核心引擎
- **PR #233**（`feat/1x-web-install-wizard-1219`，提交 `fe85c106`）：网页可视化安装向导 `/api/setup/*`

---

## 1. 总结结论

- **PR #223（`feat/sandai-core-engine-1218`）**：**BLOCK**（检出 **3 项 P1 安全阻断项**；API Key 信封加密 + `'ai-org-' . $orgId` GCM AAD 绑定、`AiToolSandbox` 逐次校验与输入输出 Schema、常驻容器只读单例及 `AiRuntime` 请求作用域 `finally` 清理整体设计扎实，但在知识库 HTTP 接口跨作用域越权、统一身份链与强制改密门禁旁路、NAT64/SIIT IPv6 SSRF 与明文协议判定上存在阻断级缺陷）。
- **PR #233（`feat/1x-web-install-wizard-1219`）**：**BLOCK**（检出 **2 项 P0 + 2 项 P1 安全阻断项**；已安装判定存在严重 fail-open 重装接管链路，公开接口 `/api/setup/test-db` 与 `/api/setup/install` 存在未认证 SSRF + 服务器任意绝对路径文件可读性探测，且直接信任请求 `Origin` 头写入 `.env` 的 `SAND_SITE_ORIGIN`）。

---

## 2. P0/P1 安全阻断项

### 一、PR #223（`feat/sandai-core-engine-1218`）阻断项

#### [PR223-P1-01] 知识库 HTTP 检索与集合列表接口未绑定 Agent / 插件作用域，导致跨业务域横向越权读取与脱敏旁路（P1）
- **精确位置**：
  - [AiAdminController.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Ai/AiAdminController.php#L67-L75)、[AiAdminController.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Ai/AiAdminController.php#L260-L314)
  - 对照宿主工具定义：[AiBuiltinTools.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Ai/AiBuiltinTools.php#L82-L93)、[KnowledgeSearchTool.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Ai/Tool/KnowledgeSearchTool.php#L30-L49)
- **攻击路径**：
  1. 在对话链路中，内置工具 `knowledge_search` 绑定的权限码为 `ai:knowledge:search`（`AiBuiltinTools.php:86`）。任何需要使用某个低敏领域 Agent（例如仅被授予 `lvxu:assistant:chat`、作用域限定为 `['lvxu:statute']`）做 RAG 检索的后台账号，都必须同时被授予 `ai:knowledge:search` 权限（`AiModuleFactory.php:133`、`AiToolSandbox.php:51`）。
  2. 对话工具 `KnowledgeSearchTool` 在沙箱内严格限制模型传入的 `scope` 必须落在当前 Agent 的 `$context->knowledgeScopes` 白名单内（`KnowledgeSearchTool.php:30-41`），且输出经过 `AiRedactor` 脱敏与 `DatabaseToolAudit` 审计。
  3. 但 `POST /api/admin/v1/ai/knowledge/search`（`AiAdminController.php:72-75, 281-314`）复用**同一个权限码** `ai:knowledge:search`，却直接信任客户端 HTTP Body 传入的任意 `scope`（如其他高敏插件的 `hr:payroll`、`lvxu:internal`、`finance:contract`），既不校验操作人是否拥有对应作用域所属 Agent/插件的权限码，也不经过 `AiRedactor` 脱敏或工具审计表落账，直接返回同组织内任意其他业务域的知识切片原文。同理，`GET /api/admin/v1/ai/knowledge/collections`（`ai:knowledge:index`）不传 `scope` 时枚举全组织所有业务域集合。
- **最小修复方案**：
  1. 将后台全局检索调试接口拆分为独立高权限码（如 `ai:knowledge:debug`），禁止与普通对话用户的 `KnowledgeSearchTool` 共用 `ai:knowledge:search`；**或者**在 `AiAdminController::searchKnowledge()` / `collections()` 中先取 `$factory->usableAgents(self::ORG_ID, $actorId)` 汇总当前操作人获准访问的 `knowledgeScopes` 集合，仅允许在交集作用域内检索与列举（无任何获准作用域则直接 `403 PERMISSION_DENIED`）。
  2. `searchKnowledge()` 返回前统一经过 `AiRedactor::redactArray()` 脱敏，保证与对话 `citation` 帧脱敏口径一致。

---

#### [PR223-P1-02] `AiAdminController` 脱离内核统一 `PrincipalProvider` 鉴权链：绕过 `must_change_password` 强制改密隔离门禁，且在当前真实 Webman 中间件链下恒定无身份（P1）
- **精确位置**：
  - [AiAdminController.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Ai/AiAdminController.php#L102-L113)、[AiAdminController.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Ai/AiAdminController.php#L176-L187)
  - [DatabasePermissionProbe.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Infra/Ai/DatabasePermissionProbe.php#L55-L71)
  - 对照宿主基线：[SessionPrincipalProvider.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Http/SessionPrincipalProvider.php#L53-L66)、[middleware.php](file:///Users/supdger/agent-work/pub-sandadmin/server/config/middleware.php#L32-L42)
- **攻击路径**：
  1. 宿主当前全局中间件链 `server/config/middleware.php:32-42` 并未挂载 `AuthMiddleware`；全站其他控制器（`OrgController`、`MeController`、`FileController`、`TaskController`、`AnnouncementController` 等）统一经 `$kernel->principal->resolve($request)`（`SessionPrincipalProvider`）完成会话 Cookie 认证、回填 `RequestContext` 并执行 `MustChangePasswordPolicy` 门禁。`AiAdminController` 直接读取 `$contexts->ensure($request)->user`，导致真实 HTTP 请求下 `$context->user` 恒为 `null`（测试 `AiRealtimeIntegrationTest.php:237,243` 通过手工调用 `$contexts->set(...)` 掩盖了真实链路断裂）。
  2. 更关键的安全旁路在于：即便挂载 `AuthMiddleware`（由 `SessionAuthenticator` 填充 `RequestContext`），`SessionAuthenticator` 并不检查 `must_change_password`，该强制改密门禁由 `SessionPrincipalProvider.php:63-66` 独占执行。而 `AiAdminController` + `DatabasePermissionProbe::activeActor()`（`SELECT is_super, status FROM sand_system_user`）完全漏检 `must_change_password`。持有初始临时口令或被管理员重置口令（`must_change_password = true`）的受限会话本应被 `MustChangePasswordPolicy` 拦截在改密页，却可直接调用全部 `/api/admin/v1/ai/*` 接口（读取审计摘要、检索知识库、配置/探测供应商、发起流式对话）。
- **最小修复方案**：
  1. `AiAdminController` 统一接入 `BizKernel::fromWebman()->principal->resolve($request)` 取当前 `OrgActor`（自动执行会话校验、回填 `RequestContext` 的 `authzVersion` 并强制执行 `MustChangePasswordPolicy`，捕获 `OrgException` 按原状态码与错误码 `PASSWORD_CHANGE_REQUIRED` 返回）。
  2. 在 `DatabasePermissionProbe::activeActor()` 的 SQL 中同步增加 `AND must_change_password = FALSE`（双库布尔兼容判断），确保非 HTTP 入口调用 `AiToolSandbox` 时同样遵守强制改密隔离。

---

#### [PR223-P1-03] `OutboundAddressGate` 漏拦 NAT64 / SIIT IPv6 内网映射段，且与 `AiProviderService` 的 `http://` 明文校验口径分裂，可触发内网/元数据 SSRF 及 API Key 明文泄露（P1）
- **精确位置**：
  - [OutboundAddressGate.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Infra/Http/OutboundAddressGate.php#L209-L235)
  - [AiProviderService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Ai/AiProviderService.php#L204-L216)
  - [SseUpstreamConnection.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Infra/Http/SseUpstreamConnection.php#L50-L76)
- **攻击路径**：
  1. **NAT64 / SIIT IPv6 SSRF 绕过 + 明文 HTTP 双重放行**：`OutboundAddressGate::isNonPublicV6()` 手写 IPv6 黑名单，仅拦截 `::/96`、`::ffff:0:0/96`、`ff00::/8`、`fc00::/7`、`fe80::/10`、`2001:db8::/32`，漏掉了 **NAT64 前缀 `64:ff9b::/96`（RFC 6052）与本地 NAT64 `64:ff9b:1::/48`（RFC 8215）**、**SIIT IPv4-translated `::ffff:0:a.b.c.d`（`::ffff:0:0:0/96`，RFC 2765）**、**6to4 `2002::/16`（如 `2002:a9fe:a9fe::1` / `2002:7f00:0001::1`）**、**`100::/64`**、**`2001::/23`（含 Teredo）** 及 **`fec0::/10`**。
  2. 更危险的是 `AiProviderService::endpoint()` 第 211 行改用 PHP 原生 `filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)` 判定是否禁止 `http://` 明文协议。对于 `http://[64:ff9b::169.254.169.254]` 或 AAAA 解析到 `64:ff9b::10.0.0.1` / `64:ff9b:1::10.0.0.1` 的恶意域名：`OutboundAddressGate` 误判其为**公网地址**而放行 SSRF 闸门；`filter_var` 又正确识别其为**保留地址**（返回 `false`）导致 `AiProviderService:211` 误判为“已加白内网地址允许明文 HTTP”而放行 `http://`。在启用 NAT64 的云 VPC / K8s IPv6 集群中，拥有 `ai:provider:create` + `ai:provider:test`（或 `ai:conversation:chat`）的账号可直接向云元数据 `169.254.169.254` 或内网服务发起 HTTP 请求并携带明文 `Authorization: Bearer <api_key>`。
  3. **运行期 DNS 漂移明文泄密**：`scheme === 'http'` 的非公网校验只在保存供应商时（`AiProviderService.php:209-215`）执行一次，`AiProviderService::test()` 与 `SseUpstreamConnection` 运行期发包前未复核“非 HTTPS 严禁流向公网 IP”；若 `allow_private_hosts` 中的内网域名后续解析漂移到公网 IP，API Key 将以明文 HTTP 发往公网。
- **最小修复方案**：
  1. 在 `OutboundAddressGate::isNonPublicIp()` 中先以 `filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false` 作为基线拒绝条件，再叠加 `isNonPublicV4()` / `isNonPublicV6()`（补充 `64:ff9b::/96` 按末 4 字节或整段拒绝、`64:ff9b:1::/48`、`::ffff:0:0:0/96`、`2002::/16` 按第 3~6 字节解出 IPv4 校验、`2001::/23`、`100::/64`、`fec0::/10`）。
  2. `AiProviderService::endpoint()` 第 211 行统一调用 `!OutboundAddressGate::isNonPublicIp($ip)` 消除双口径，并在 `AiProviderService::test()` 与 `SseUpstreamConnection::__construct()` 中增加运行期断言：当 `$scheme === 'http'` 时，钉住的 `$ips` 若含任何 `!OutboundAddressGate::isNonPublicIp($ip)` 公网地址立即按 SSRF/协议违规阻断。

---

### 二、PR #233（`feat/1x-web-install-wizard-1219`）阻断项

#### [PR233-P0-01] 已安装态判定存在严重 Fail-Open 绕过，可在无 `install.lock`（CLI 安装 / 容器环境变量部署 / 数据库瞬时连接饱和）时被未认证远程重装并接管整站（P0）
- **精确位置**：
  - [SetupService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/SetupService.php#L103-L123)、[SetupService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/SetupService.php#L226-L295)、[SetupService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/SetupService.php#L324-L356)
  - [SpaFallback.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Http/SpaFallback.php#L29-L56)
  - 关联宿主文件：[SandInstallCommand.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/app/command/SandInstallCommand.php#L42-L148)、[bootstrap.php](file:///Users/supdger/agent-work/pub-sandadmin/server/support/bootstrap.php#L45-L50)
- **攻击路径**：
  1. **场景 A（容器 / K8s / systemd 纯环境变量部署，100% 必现未认证接管）**：生产环境通过系统环境变量注入 `DB_*` 与 `SAND_CRYPTO_KEY`，磁盘上既无 `server/runtime/install.lock` 也无 `server/.env`。`SetupService::adminExists()` 第 338-340 行一见 `!is_file($envPath)` 立即返回 `false`（完全不检查进程当前环境变量与已连接的生产数据库）。此时 `status()['installed']` 恒为 `false`：一方面 `SpaFallback` 将全站入口 `302` 劫持到 `/install`；另一方面任何未认证远程攻击者只需带 `X-Requested-With: XMLHttpRequest` 调用 `POST /api/setup/install`，即可在 `server/.env` 写入攻击者自控的远程 `DB_HOST` 与新 `SAND_CRYPTO_KEY`，并触发 `posix_kill($pid, SIGUSR2)`（`SetupService.php:89,287`）。由于 `server/support/bootstrap.php:47` 使用 `Dotenv::createUnsafeMutable(...)->load()`，worker 重载后攻击者写入的 `.env` 会**强行覆盖容器原有系统环境变量**，整站后台认证库即刻切换到攻击者数据库，攻击者直接以 `is_super = true` 超管登录接管宿主。
  2. **场景 B（官方 CLI `php webman sand:install` 部署或 `runtime/` 临时目录重启清空，可主动打崩 DB 连接池触发 Fail-Open 重装）**：官方 CLI 安装命令 `SandInstallCommand.php` 从不创建 `runtime/install.lock`。在无 `install.lock` 时，**每一次**未认证 `GET /任意前端路径`（触发 `SpaFallback::respond()` → `SetupService::isInstalled()`）及 `GET /api/setup/status`（无任何限流）都会每次新建裸 PDO 连接执行 `SELECT COUNT(*) FROM sand_system_user`（`SetupService.php:344-347`，且硬编码 `DB_CONNECT_TIMEOUT=1`）。远程攻击者只需并发请求不存在的前端路由打满数据库 `max_connections`（或趁数据库 1 秒抖动/重启），`adminExists()` 第 353-355 行 `catch (\Throwable)` 就会返回 `null`，而 `status()` 第 109 行 `'installed' => $lockExists || $adminExists === true` 将 `null` **按未安装（fail-open = `false`）放行**！攻击者随即调用 `POST /api/setup/install` 指向攻击者自己的外部数据库，覆盖 `server/.env`（同时销毁原库主密钥 `SAND_CRYPTO_KEY`，见 `SetupEnvironment.php:99-104` 未保留既有密钥）并 `SIGUSR2` 重载接管系统。
- **最小修复方案**：
  1. **严禁 Fail-Open**：`adminExists()` 一旦发现 `server/.env` 已存在或进程环境已配置 `DB_HOST`/`DB_URL`/`SAND_CRYPTO_KEY`，若数据库连接异常返回 `null`（未知状态），`assertNotInstalled()` **必须 fail-closed 拒绝安装（返回 503/409）**，绝不能将 `null` 当作未安装；同时查询条件应包含 `sand_system_installation.setup_state = 'completed'` 或任意 `is_super` 账号记录（不因管理员临时停用而解锁重装）。
  2. **统一落锁与一次性安装口令门禁**：`SandInstallCommand` 完成安装时同步写入 `runtime/install.lock`；网页安装向导默认关闭，仅当管理员在服务器终端显式生成一次性安装令牌文件（如 `runtime/setup.token`，`0600`、带短 TTL，请求必须提交匹配令牌，安装成功立即销毁）且 `APP_ENV` 非 `production`、无既有 `SAND_CRYPTO_KEY` 时才允许调用 `/api/setup/test-db` 与 `/api/setup/install`。
  3. **`SpaFallback` 禁止无缓存裸连数据库**：未持有 `install.lock` 时不得在每个匿名 SPA `GET` 请求上每次新建裸 PDO 连接，防止未认证连接耗尽 DoS。

---

#### [PR233-P0-02] 公开接口 `/api/setup/test-db` 与 `/api/setup/install` 无速率限制，存在未认证全端口 SSRF 与服务器任意绝对路径文件可读性探测（Local File Oracle）（P0）
- **精确位置**：
  - [SetupController.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Http/SetupController.php#L62-L96)
  - [SetupService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/SetupService.php#L202-L220)、[SetupService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/SetupService.php#L361-L379)、[SetupService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/SetupService.php#L439-L496)
  - [DatabaseTransport.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Infra/Db/DatabaseTransport.php#L336-L349)、[DatabaseTransport.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Infra/Db/DatabaseTransport.php#L424-L429)
  - [RateLimitMiddleware.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Http/Middleware/RateLimitMiddleware.php#L34-L48)
- **攻击路径**：
  1. `/api/setup/*` 为 `x-permission: public`，不在 `/api/admin/v1/` 前缀下（不走全局 `CsrfMiddleware` 的 `Origin` 校验），也不在 `RateLimitMiddleware` 的限流路径列表中；攻击者仅需固定请求头 `X-Requested-With: XMLHttpRequest` 即可无限速并发调用。
  2. **任意绝对路径文件存在性与可读性探测 + 客户端证书外带**：`SetupService::databaseInput()`（第 469-478 行）允许未认证调用方提交任意以 `/` 开头的服务器绝对路径 `db_tls_ca`、`db_tls_cert`、`db_tls_key`。随后 `DatabaseTransport::assertTlsPolicy()`（第 339-345 行）调用 `is_file($path) && is_readable($path)`，且 `SetupService::connectChecked()`（第 373 行）将底层异常消息原样拼入响应 `数据库连接失败：{{reason}}`。攻击者传入 `/etc/shadow`、`/app/server/.env`、`/root/.ssh/id_rsa` 等路径时，可通过返回 `数据库 TLS CA文件不可读` 与 OpenSSL PEM 解析报错的差异，精确枚举宿主机任意文件是否存在且对 PHP 进程可读；若指定服务器上真实可读的客户端证书与私钥并连向攻击者恶意 TLS 服务端，TLS 握手还会把服务器上的客户端证书内容直接发送给攻击者。
  3. **内网全端口 SSRF 与证书域名探测**：`db_host` 与 `db_port`（`1..65535`）无网段限制，且回显底层 PDO/OpenSSL 错误原文，攻击者可扫描内网任意 IP:Port 开放状态、爆破内网 MySQL/PostgreSQL 弱口令，或利用 `verify-full` 连接内网任意 TLS 端口从证书不匹配报错中套取内网真实主机名（CN/SAN），乃至连接恶意 MySQL/PG 服务端触发客户端驱动攻击面。
- **最小修复方案**：
  1. 按 `[PR233-P0-01]` 为 `/api/setup/*` 强制引入服务端一次性安装令牌（未持有效安装令牌一律 `403`），并纳入基于内存/文件的严格 IP 速率限制。
  2. **移除或严格白名单化网页端 TLS 路径参数**：网页安装向导禁止直接接收任意文件系统路径 `db_tls_ca` / `db_tls_cert` / `db_tls_key`（远程自定义证书要求走 CLI `php webman sand:install` 或限定在 `server/config/certs/` 固定白名单目录内并做 `realpath` 前缀校验、禁止软链越界）。
  3. **对外错误脱敏**：`connectChecked()` 与 `install()` 严禁向 HTTP 响应回显原始 `$error->getMessage()`，只返回归一化错误码/固定中文分类提示（如认证失败、连接超时、TLS 校验失败、版本过低），详细驱动诊断仅脱敏后写服务端错误日志。

---

#### [PR233-P1-01] `SetupController::install` 直接信任不可信请求头 `Origin` 写入 `.env` 的 `SAND_SITE_ORIGIN`，导致 CSRF 源校验被投毒或合法后台写操作永久 403（P1）
- **精确位置**：
  - [SetupController.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Http/SetupController.php#L84-L86)、[SetupController.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Http/SetupController.php#L125-L133)
  - [SetupEnvironment.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/SetupEnvironment.php#L123-L127)
  - 对照安全基线：[CsrfMiddleware.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Http/Middleware/CsrfMiddleware.php#L20-L24)
- **攻击路径**：
  1. 宿主安全基线（`CsrfMiddleware.php:23`）明确规定：“本站源只认部署配置 `security.site_origin`，禁止读 `Host`/转发头推导”。
  2. 但 `SetupController::install()` 将客户端请求头 `Origin`（经 `CsrfConfig::parseStrictOrigin` 格式校验后）作为 `$siteOrigin` 直接传给 `SetupEnvironment::defaultEnv()`，在首次安装无既有 `SAND_SITE_ORIGIN` 时永久写入 `server/.env` 的 `SAND_SITE_ORIGIN`。
  3. 攻击者（或非浏览器调用、反向代理后被篡改 `Origin: https://evil.example` 的安装请求）一旦写入伪造 `SAND_SITE_ORIGIN`：其一，`CsrfMiddleware` 将把攻击者域名 `https://evil.example` 认定为唯一合法本站源；其二，真实管理员通过正式域名访问后台时，包括登录接口 `POST /api/admin/v1/auth/captcha/verify` 与 `POST /api/admin/v1/auth/login` 在内的所有 `/api/admin/v1/*` 写请求全部因 `Origin !== site_origin` 被 `CsrfMiddleware` 永久拦截（`403 CSRF_REJECTED`），造成整站后台锁死。
- **最小修复方案**：
  - 删除 `SetupController::requestOrigin()` 从 HTTP `Origin` 请求头自动推导 `SAND_SITE_ORIGIN` 的逻辑；改为在安装表单中由管理员显式填写并确认“后台访问源地址（`site_origin`）”（默认值可在前端用 `window.location.origin` 预填供人工核对），后端严格按 `CsrfConfig::parseStrictOrigin()` 校验表单字段后落盘。

---

#### [PR233-P1-02] `.env` 生成逻辑覆盖既有 `SAND_CRYPTO_KEY` / `REDIS_*` 等关键配置，且初始超管创建绕过内核 `WeakPasswordList` 弱口令字典与手机号账号一致性约束（P1）
- **精确位置**：
  - [SetupEnvironment.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/SetupEnvironment.php#L74-L129)
  - [SetupService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/SetupService.php#L245-L283)、[SetupService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/SetupService.php#L502-L530)
  - [InitialAdmin.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/InitialAdmin.php#L45-L70)、[InitialAdmin.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/InitialAdmin.php#L128-L142)
  - 对照宿主权威实现：[AdminInitializer.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Auth/AdminInitializer.php#L53-L58)、[AdminInitializer.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Auth/AdminInitializer.php#L83-L119)
- **攻击路径**：
  1. **密钥与部署配置丢失/自锁**：`SetupEnvironment::defaultEnv()` 第 105-122 行仅从已有 `.env` 保留了 12 个白名单键（含 `APP_ENV`、`CACHE_MODE`、`SESSION_DRIVER`、`SAND_RATE_LIMIT_DRIVER`），却**强制重新随机生成并覆盖 `SAND_CRYPTO_KEY`、`DB_CURSOR_HMAC_KEY`**，且**直接丢弃 `SAND_CRYPTO_PREVIOUS_KEYS`、`REDIS_*`、`SAND_TRUSTED_PROXIES` 等其余所有预置部署键**。此外，若已有 `.env` 预置了 `APP_ENV=production`：第 241 行 `connectChecked($database)` 连接校验时未传入 `APP_ENV`（默认按 `'local'` 放行回环明文连接 `tls=disable`），但第 246 行落盘的 `.env` 却保留了 `APP_ENV=production` 且 `DB_TLS_MODE=""`，worker 重载后 `DatabaseTransport` 触发 `生产环境禁止关闭数据库传输加密` 直接拒启。且若迁移成功后 `InitialAdmin::create()` 失败（第 270-277 行 `if (!$migrationDone)`），已覆盖的新 `.env` 不会回滚。
  2. **超管弱口令门禁旁路**：宿主已有权威初始化器 `AdminInitializer.php`（强制校验 `WeakPasswordList` 弱口令表、11 位纯数字用户名必须等于手机号防登录歧义、创建并绑定 `super` 系统角色，且按 `security-auth.md` 弱密码最小长度要求为 12 位），但 PR #233 另起炉灶重写了 `InitialAdmin.php` 与 `SetupService::adminInput()`，丢弃了 `WeakPasswordList` 检查、`numeric_username_must_equal_phone` 校验以及 `sand_system_user_role` 超管角色绑定，使暴露在公网的初始 `is_super` 账号可设置 `Password123`、`Admin12345` 等高频弱口令。
- **最小修复方案**：
  1. `SetupEnvironment::defaultEnv()` 改为在 `$existing` 完整键值基础上仅覆盖本次向导管理的 `DB_*`（及缺失时才补齐默认键）；若 `$existing['SAND_CRYPTO_KEY']` 与 `$existing['DB_CURSOR_HMAC_KEY']` 已合法存在则原样保留，严禁静默轮换覆盖；`connectChecked()` 必须使用合并后的最终 `APP_ENV` 校验 `DatabaseTransport` TLS 策略。
  2. 删除重复造轮子的 `InitialAdmin` 口令与建号逻辑，直接复用内核 `Sandadmin\Module\Auth\AdminInitializer`（含 `WeakPasswordList` 校验、12 位最小口令强度、纯数字用户名一致性与 `super` 角色绑定）。

---

## 3. P2 建议改进项

### PR #223（`feat/sandai-core-engine-1218`）
1. **流式建连同步失败的 HTTP 响应顺序缺陷**：[AiStreamService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Ai/AiStreamService.php#L59-L62) 与 [AiStreamService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Ai/AiStreamService.php#L207-L211) 在 `AiAdminController::conversationsStream()` 返回 `Response(200, ['Content-Type' => 'text/event-stream'])` **之前**同步调用了 `$send('error', ...)` 与 `$session->close()`（底层 `TcpConnection::send(..., raw: true)` 直接向 socket 写裸 SSE 帧并关连接，导致字节流先于 HTTP 状态行写出）。应让建连前异常向上抛出交由控制器返回标准 JSON 错误信封，或先发出 HTTP 响应头再进入异步 tick。
2. **SSE 背压 `pause` 策略未暂停上游读取**：[stream.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/config/stream.php#L37) 配置 `'ai_stream'` 为 `backpressure => 'pause'`，但 [AiStreamService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Ai/AiStreamService.php#L212-L214) 的 50ms 定时器未检查 `if ($session->isPaused()) { return; }`，慢速客户端下仍会持续抽干上游 1MB 缓冲。
3. **上游 SSE TLS 协议下限、CA 配置与 IPv6 SNI 方括号处理**：[SseUpstreamConnection.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Infra/Http/SseUpstreamConnection.php#L56-L68) 与 [SseUpstreamConnection.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Infra/Http/SseUpstreamConnection.php#L114) 使用 `STREAM_CRYPTO_METHOD_TLS_CLIENT`（PHP 8.4 位掩码 `0x79` 仍含 TLS 1.0/1.1），建议收紧为 `STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT`；同时 `peer_name` 需去掉 IPv6 字面量方括号与域名尾点，并对齐 `CurlOutboundClient` 读取 `outbound.tls_ca_file`，`close()` 时清零 `$this->writeBuffer = ''` 及时擦除内存中的请求头密钥。
4. **供应商管理写操作缺少系统安全审计日志**：[AiProviderService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Ai/AiProviderService.php#L35-L99) 新增、修改（含端点变更与密钥轮换）、删除模型供应商未写入 `sand_system_audit_log`，建议对齐 `OrgAudit` 落审计日志（密钥字段脱敏，仅记 `key_last4` 与 `endpoint` 变更）。
5. **`AiInput::text()` 控制字符正则放行了 `\r` / `\n` / `\t` 且 URL 路径允许空格**：[AiInput.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Ai/AiInput.php#L29) 建议对单行字段（`name`、`endpoint`、`model`、`api_key`）显式拒绝 `\r`、`\n`、`\t` 与空白符，`SseUpstreamConnection.php:83-87` 对 `$path` 拒绝空格与控制字符防请求行损坏。

### PR #233（`feat/1x-web-install-wizard-1219`）
1. **HTTP Worker 内直接调用 CLI `MigrationCommand::execute()` 污染标准输出**：[SetupService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/SetupService.php#L59-L77) 在 Webman 常驻进程内直接执行 CLI 入口，`MigrationCommand` 内部使用 `echo` 与 `fwrite(STDERR, ...)` 输出文本；应改为直接调用 `MigrationRunner::upgrade()` 服务层接口，避免向 HTTP worker 标准输出直写。
2. **敏感参数堆栈脱敏标注与临时文件独占创建**：在 `SetupEnvironment::connectDatabase()`、`SetupService::connectChecked()`、`InitialAdmin::create()` 等接收明文口令/配置数组的方法参数上补充 `#[\SensitiveParameter]`，防止未捕获异常处理器开启堆栈打印时泄露口令；`SetupService::writePrivateFile()` 写临时文件建议改用 `fopen($temporary, 'xb')`（`O_CREAT | O_EXCL`）防同名符号链接预占。
3. **数据库账号与口令输入未过滤 NUL 字节**：[SetupService.php](file:///Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin/src/Module/Setup/SetupService.php#L460-L464) 对 `db_user` 与 `db_password` 未像 `db_host` / `db_name` 一样拦截 `\x00`（NUL 字节）及 `db_user` 中的控制字符/分号，建议补齐校验并设定合理长度上限（如 ≤256 字符）。

=== RUN COMPLETE ===
