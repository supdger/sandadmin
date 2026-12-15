# 认证与会话威胁模型

范围：登录链、会话签发/校验/吊销、权限判定入口、CSRF/CORS/安全响应头、
机器身份（机器令牌）、sudo 再验证、TOTP 双因素、登录限流与锁定；含
Spring Security / go-zero / Kratos 鉴权中间件对标。共同口径见
`README.md`。

## 一、非目标

- 不分析 SandIAM（产品用户身份）与租户侧认证——那是插件与产品侧
  入口的范围；本文只管平台后台/内核身份链。
- 不重复 RBAC 数据范围（data_scope）的完整设计；与本链交叉处引用
  S2（HR4-b/M-07）。
- 不分析前端登录页自身的 XSS 面。

## 二、攻击者画像

| 攻击者 | 能力 | 目标 |
| --- | --- | --- |
| 外部凭证攻击者 | 口令爆破、凭证填充、钓鱼后的会话利用 | 拿到任何有效会话 |
| 会话窃取者 | XSS/旁路拿到 Cookie 或令牌、重放固定会话 | 冒充已登录用户 |
| 低权限已登录用户 | 合法会话 | 越权调用、水平访问他人数据、提权到超管 |
| 机器身份滥用者 | 盗取或滥用机器令牌 | 自动化批量操作、绕过 sudo 与人工审批 |
| 恶意内部管理员 | 合法高权限 | 掩盖操作痕迹、持久化后门账号 |

## 三、信任边界图

```mermaid
flowchart LR
    subgraph 公网客户端
        browser[浏览器]
        machine[机器调用方/自动化]
    end
    subgraph 内核[Webman 内核]
        hdr[SecurityHeaders/Cors/Csrf 全局中间件]
        authn[AuthMiddleware 存在但未全局挂载]
        ctx[RequestContext/PrincipalProvider]
        ctl[控制器 permit 判定]
        user[UserService 口令与会话写]
    end
    subgraph 数据[数据库与 Redis]
        sess[(sand_system_session 只存摘要)]
        usertbl[(sand_system_user)]
        audit[(审计/登录日志)]
        redis[(Redis 会话/限流计数 未落地)]
    end
    browser -->|Cookie sandadmin_session| hdr
    machine -->|Bearer 机器令牌 未实现| hdr
    hdr --> authn
    authn --> ctx
    ctx --> ctl
    ctl --> user
    user --> sess
    user --> usertbl
    ctl --> audit
```

如实标注：main 上 `AuthMiddleware` 未挂进全局中间件链，身份接缝在
生产为 fail-closed 占位；上图是设计意图与现状的叠合。

## 四、资产清单

| 资产 | 所有者 | 机密性 | 完整性 | 可用性 | 存放位置 | 泄露后果 | 篡改后果 | 不可用后果 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 口令哈希（Argon2id） | 内核 | 极高 | 高 | 中 | sand_system_user | 离线爆破面（有 Argon2id 缓解） | 口令被替换=账号接管 | 无法登录 |
| 会话令牌与摘要 | 内核 | 高 | 高 | 高 | 浏览器 Cookie + sand_system_session（只存摘要） | 会话被接管 | 会话伪造/吊销状态被改 | 全员掉线 |
| authz_version 与吊销状态 | 内核 | 低 | 极高 | 高 | sand_system_user/session | 无 | 旧会话复活、权限变更不生效 | 误判会话失效 |
| 机器令牌摘要与 scope | 内核 | 高 | 极高 | 中 | sand_system_api_token（表未建） | 机器身份被盗用 | scope 被放大 | 自动化停摆 |
| sudo 窗口（sudo_until_time） | 内核 | 中 | 极高 | 中 | 会话行（候选迁移草案；读写实现已进本分支） | 窗口被盗用 | 高危操作绕过二次验证 | 高危操作不可用 |
| TOTP 密钥与恢复码摘要 | 内核 | 极高 | 高 | 中 | 候选迁移草案：密钥存 AES-256-GCM 密文、恢复码只存 SHA-256 摘要 | 双因素被绕过/复制 | 恢复码被替换 | 用户被锁死 |
| 登录/审计日志 | 内核 | 中 | 高 | 中 | sand_system_audit_log/login_log | 攻击面情报泄露 | 抵赖与痕迹清除 | 无法取证 |

## 五、安全不变量清单

| 编号 | 不变量 | 违反后果 | 检验形式 | 检验位置/用例 | 现状 |
| --- | --- | --- | --- | --- | --- |
| AUTH-INV-1 | 身份只有一条链一个来源：代码取身份只走 IdentityProvider/RequestContext，禁止自解析 Cookie/令牌、禁止信客户端身份字段 | 认证旁路 | 静态门禁 + 测试 | 规范：`.agents/skills/sandadmin1x-backend/references/security-auth.md:5-10`；实现接缝 `server/src/Domain/Auth/Authenticator.php`、`server/src/Http/Middleware/AuthMiddleware.php` | 部分：接缝在 main，生产实现未落地 |
| AUTH-INV-2 | 口令只以 Argon2id 哈希落库，响应永不出口令；弱密码检查常开（最小长度+弱密码表命中拒绝） | 口令可逆泄露、弱口令被爆破 | 测试 | `server/src/Module/Org/UserService.php:939` password_hash PASSWORD_ARGON2ID；弱密码运行时 `UserService.php:959-966` 与 `server/src/Infra/Auth/WeakPasswordRuntime.php` | main 已落地 |
| AUTH-INV-3 | 会话表只存令牌摘要，校验 revoked_time 与 expire_time；凭据事件同事务吊销旧会话 | 令牌泄露即可用、吊销不生效 | 测试 | `server/src/Domain/Auth/Authenticator.php:13-17` 契约注释；吊销 `UserService.php:735-739`；会话行写 `UserService.php:749` | 部分：写/吊销在 main，生产校验链未落地 |
| AUTH-INV-4 | 响应体永不带会话令牌；Cookie 恒 HttpOnly+Secure+SameSite=Lax+Path=/ | XSS/中间人窃令牌 | 测试 + 静态检查 | 契约常量 `server/src/Domain/Auth/SessionCookie.php:14-21` | 设计已定但未落地（签发端未实现） |
| AUTH-INV-5 | 写操作过 CSRF→Error→Auth 链；安全响应头统一输出含短路响应 | CSRF 与嗅探/点击劫持 | 测试 + 启动断言 | `server/config/middleware.php` 全局仅三件（SecurityHeaders/Cors/Csrf）；`AuthMiddleware.php`、`ErrorMiddleware.php` 类文件在 main 但**未在任何配置或路由挂载**（`server/config/middleware.php`、`server/config/route.php` 均无引用）；`tools/assert-security-headers.sh` | 部分落地：CSRF 与安全头全局链 main 已落地；**Error→Auth 链设计已定未落地**（类在、未挂载，鉴权接缝本身见 AUTH-INV-1） |
| AUTH-INV-6 | 失败计数三维（account_ip/account/ip）原子计数；锁定只锁组合，IP 维度永不硬锁 | 爆破无成本或误锁良民 | 测试（设计） | 规范 `security-auth.md` 第二节第 5 条；main 无登录链实现 | 设计已定但未落地 |
| AUTH-INV-7 | 鉴权 fail-closed：存储/依赖故障返 503+Retry-After，不返 401、不放行 | 故障窗口变越权窗口 | 测试（设计） | 规范 `security-auth.md` 第六节；H2 六条件（design-standard SKILL.md H2 行） | 设计已定但未落地 |
| AUTH-INV-8 | 旧 JWT/Bearer 一律 401；不存在第三条免登录/内部令牌路；dev-login 链编译期剔除 | 遗留/旁路通道进生产 | 启动断言 + 构建门禁 | 规范 `security-auth.md` 3.1 节；哨兵剔除 `server/src/Http/BizKernel.php:83-94`；`tools/check-no-dev-login.php` | 部分：dev 面剔除机制在 main，机器令牌未实现 |
| AUTH-INV-9 | 授权不越级：目标权限集 ⊆ 操作人权限集，保存前必查 | 低权限自助提权 | 测试（设计） | 规范 `security-auth.md` 第三节；main 未见统一强制（未找到证据） | 设计已定但未落地 |
| AUTH-INV-10 | 审计与日志不落口令/Cookie/票据/验证码答案/密钥材料；actor 取 RequestContext | 日志成泄露源、审计不可信 | 测试 + 静态检查 | 规范 `security-auth.md` 第五节；脱敏器与 SensitiveString（#121，**PR 未合并**） | 部分：规范在，统一脱敏未落地 |
| AUTH-INV-11 | TOTP 密钥只存字段级密文，验证码时间步单调推进；恢复码只存摘要且单次原子核销 | 第二因子被复制或重放 | 单元/安全回归测试 | `server/src/Domain/Security/Totp.php`、`server/src/Application/Security/MfaService.php`、`server/tests/Unit/Application/Security/MfaServiceTest.php` | 本分支已落地；正式迁移仍未入库 |
| AUTH-INV-12 | sudo 窗口绑当前会话与用户，只读 `sudo_until_time`；过期、吊销、未认证均拒绝，进程内不保存窗口状态 | 高危操作绕过再验证或跨请求串权 | 单元/安全回归测试 | `server/src/Http/Middleware/SudoMiddleware.php`、`server/src/Application/Security/SudoService.php`、`server/tests/Unit/Http/Middleware/SudoMiddlewareTest.php` | 本分支已落地；生产认证链仍未接上 |

## 六、STRIDE 逐项分析

### Spoofing 仿冒

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | AUTH-S1 |
| STRIDE | Spoofing |
| 场景 | 口令爆破/凭证填充登录；验证码与 login_ticket 被重放或绕过 |
| 攻击者/前置条件 | 外部攻击者，无账号 |
| 受影响资产/边界 | 会话资产；公网→内核边界 |
| #109 编号 | X1、T1 |
| 3k 高危编号 | S1（HR4-a/M-06）、R5（HR7/M-17） |
| 现有防护 | 设计：验证码原子核销→一次性 login_ticket→密码校验前消费票据（`security-auth.md:16`）；三维失败计数与锁定（同文件 `:20`）；登录限流阈值表（design-standard T1：每 IP 每分钟 10 次、每账号每小时 20 次）。main：登录链**未实现**（未找到证据）；生产 API 无限流（3k R5） |
| 缺口 | 现状缺口：整条登录链（验证码、票据、锁定、限流）在 main 无实现证据，规范只在 skill 文档层；限流器只有 dev MCP 用进程内实现（`server/src/Infra/Mcp/WindowRateLimiter.php`，多 worker 不共享计数）。规模化后新增缺口：多实例下进程内计数彻底失效，必须 Redis 共享计数（T1 禁进程内近似）；credential stuffing 量级随用户规模上升，需要按账号+IP 组合的更细阈值与告警 |
| 归属 | 1.0（HR4-c 认证契约测试 + HR7/M-17 限流） |
| 验证/门禁 | 爆破/重放/锁定/票据单次有效逐条 ASVS 用例进 phpunit-db；登录超限 429 且两实例共享计数准确 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | AUTH-S2 |
| STRIDE | Spoofing |
| 场景 | 会话令牌被窃取后重放；会话固定（攻击者预置令牌诱使用户登录）；会话吊销后复活 |
| 攻击者/前置条件 | XSS/旁路窃取者、能植入 Cookie 的攻击者 |
| 受影响资产/边界 | 会话资产 |
| #109 编号 | X1、H2、X4 |
| 3k 高危编号 | S1（HR4-a/M-06） |
| 现有防护 | 设计：服务端不透明令牌、只存摘要、绝对 12h+空闲分档超时、登录后轮换、吊销不留复活口（`security-auth.md:18-19`）；Cookie 契约常量 `server/src/Domain/Auth/SessionCookie.php:14-21`；改密/停用/删除同事务吊销在 main（`UserService.php:173,284,401,422,453`） |
| 缺口 | 现状缺口：会话签发端（登录成功发会话）未实现，轮换/固定防护无法用测试证明；Redis 会话六条件（H2）未落地，main 的 v1 会话在库表；`Authenticator` 只有接口（`server/src/Domain/Auth/Authenticator.php`），生产实现缺失（3k S1：登录锁定与 2FA 在仓外不可证）。规模化后新增缺口：H2 会话共享是多实例前提——单实例内存或单库会话在横向扩容时要么踢人要么成单点，须按 H2 Redis+六条件升档 |
| 归属 | 1.0（HR4-a/c） |
| 验证/门禁 | 会话固定/重放/吊销复活逐条用例；停 Redis 主演练：503 不返 401（H2 验收口径） |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | AUTH-S3 |
| STRIDE | Spoofing |
| 场景 | 机器令牌被盗用后冒充服务账号；或伪造非本表 Bearer/旧 tinywan JWT 混入 |
| 攻击者/前置条件 | 拿到令牌明文的攻击者 |
| 受影响资产/边界 | 机器身份资产；公网→内核边界 |
| #109 编号 | X1、X3 |
| 3k 高危编号 | S1（HR4-a/M-06） |
| 现有防护 | 设计：机器令牌只存 sha256 摘要、明文只显示一次、scope 白名单、必填过期、authz_version 联动失效（`security-auth.md` 3.1 节） |
| 缺口 | 现状缺口：`sand_system_api_token` 表与校验链**未实现**；「旧 JWT 一律 401」的启动断言在 main 未见实现证据（规范 `security-auth.md:65` 为设计要求）。规模化后新增缺口：多调用方后令牌分发/轮换/最小 scope 的运营管理面缺失 |
| 归属 | 1.0（机器令牌进 1.0，MCP 文档 M-01 同口径） |
| 验证/门禁 | 非本表 Bearer 401 用例；停用账号令牌立即失效用例；scope 放大拒绝用例 |

### Tampering 篡改

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | AUTH-T1 |
| STRIDE | Tampering |
| 场景 | 篡改权限判定输入：客户端伪造身份字段（check_admin、uid 头）或篡改角色/权限数据；改请求参数越权改他人账号 |
| 攻击者/前置条件 | 低权限已登录用户 |
| 受影响资产/边界 | RBAC 数据、用户表 |
| #109 编号 | X1、C2 |
| 3k 高危编号 | S2（HR4-b/M-07） |
| 现有防护 | 规范：客户端身份字段一律丢弃由服务端注入（`security-auth.md:7`）；`is_super` 布尔列判定禁字面特判（同文件 `:8`）；授权不越级保存前必查（同文件 `:26`） |
| 缺口 | 现状缺口：`permit` 靠控制器自觉调用、中间件未挂载（3k S2 原文）；`data_scope` 建模但查询侧不过滤（同前）；权限变更后的缓存失效广播（C2）未实现证据。规模化后新增缺口：无额外，首期即高危 |
| 归属 | 1.0（HR4-a 静态门禁 + HR4-b DBAL 作用域） |
| 验证/门禁 | 每路由 x-permission 声明+控制器入口 permit 的 PHPStan 规则；无 scope 上下文拒查的集成测试 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | AUTH-T2 |
| STRIDE | Tampering |
| 场景 | CSRF：借浏览器登录态跨站提交写操作；或经 CORS 误配读取响应 |
| 攻击者/前置条件 | 外部攻击者诱使管理员访问恶意页面 |
| 受影响资产/边界 | 全部写操作面 |
| #109 编号 | X1 |
| 3k 高危编号 | 无直接对应（3k S3 为中危输入面，非原子高危项） |
| 现有防护 | main 已落地：CsrfMiddleware 全局挂载按 v1 前缀自限（`server/config/middleware.php`、`server/src/Http/Middleware/CsrfMiddleware.php` 头注）；本站源只认部署配置 security.site_origin，禁读 Host/转发头推导；CorsMiddleware 预检独立应答（`server/src/Http/Middleware/CorsMiddleware.php:24-43`）；SameSite=Lax 契约（AUTH-INV-4） |
| 缺口 | 现状缺口：CSRF 中间件「全局挂载+前缀自限」形态被代码自注「待架构复审」，v1 外的写面若出现不在保护内；SameSite 依赖签发端实现（未落地）。规模化后新增缺口：无额外 |
| 归属 | 1.0（随路由权限门禁 #113 收口作用域形态） |
| 验证/门禁 | 跨源写操作拒绝用例；新写面不在保护内的静态检查 |

### Repudiation 抵赖

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | AUTH-R1 |
| STRIDE | Repudiation |
| 场景 | 高危操作（改超管、角色权限变更、签发/吊销机器令牌、安全设置）事后无法证明操作人；共享账号或 actor 从参数取值导致审计失真 |
| 攻击者/前置条件 | 恶意内部管理员 |
| 受影响资产/边界 | 审计与登录日志 |
| #109 编号 | X2、X5 |
| 3k 高危编号 | 无直接对应（S7 为中危） |
| 现有防护 | 设计：sudo 再验证清单+窗口 10 分钟绑会话（`security-auth.md:28`）；本分支已将 `x-sudo` 高危路由接入 `SudoMiddleware` 并补测试；成功的 MFA 绑定、关闭、恢复码轮换与代人重置和业务变更同事务写安全审计；审计 actor 一律取 RequestContext（同文件 `:9`）；两张安全日志表只 INSERT+SELECT（同文件 `:55`）；安全日志留存 ≥183 天（X5/#122，**PR 未合并**） |
| 缺口 | 现状缺口：登录日志未实现，sudo/TOTP 依赖的生产认证链与正式迁移未落地，sudo 成败与登录安全事件审计仍未成链；`sand_system_audit_log` 写面与库账号分离的落实未找到证据；安全日志留存在 #122 未合并。规模化后新增缺口：无额外 |
| 归属 | 1.0（sudo/审计随 HR4 与 X2 落地） |
| 验证/门禁 | 高危动作无 sudo 拒绝用例；审计行 actor 与 RequestContext 一致的契约测试；审计表无删改入口检查 |

### Information Disclosure 信息泄露

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | AUTH-I1 |
| STRIDE | Information Disclosure |
| 场景 | 认证错误回显泄露账号存在性（用户枚举）；异常输出带堆栈/口令/DSN；日志记录令牌或验证码答案 |
| 攻击者/前置条件 | 外部攻击者 |
| 受影响资产/边界 | 账号信息、密钥材料 |
| #109 编号 | X3、O1 |
| 3k 高危编号 | S5（M-04） |
| 现有防护 | 规范：禁进日志清单（`security-auth.md:60`）；ProductionDebugGuard 生产开 debug 拒启（3k S5 已确认 main 有）；SensitiveString（#121 **PR 未合并**） |
| 缺口 | 现状缺口：统一脱敏器未落地、错误面一致性（登录失败不区分「用户不存在/口令错」）因登录链未实现而无从验证；主密钥轮换周期未定（3k S5 ②）。规模化后新增缺口：无额外 |
| 归属 | 1.0（M-04） |
| 验证/门禁 | 用户枚举无差异响应用例；日志/响应对密钥 fixture 零命中回归 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | AUTH-I2 |
| STRIDE | Information Disclosure |
| 场景 | 水平越权读取他人数据（IDOR/缺数据范围过滤） |
| 攻击者/前置条件 | 低权限已登录用户 |
| 受影响资产/边界 | 业务数据全量 |
| #109 编号 | X1、E1 |
| 3k 高危编号 | S2（HR4-b/M-07） |
| 现有防护 | 设计：返回他人数据的接口必须登记范围规则，漏登记 CI 门禁失败（`security-auth.md:27`）；`OrgActor` 权限码判定在 MCP 业务面已有内闸实例（`server/src/Infra/Mcp/Biz/KernelBizGateway.php` 注释） |
| 缺口 | 现状缺口：同 AUTH-T1——统一强制缺失，靠控制器自觉；受限路由表与范围规则登记的实现未找到证据。规模化后新增缺口：无额外 |
| 归属 | 1.0（HR4-a/b） |
| 验证/门禁 | IDOR 用例模板全过；漏登记路由 CI 失败 |

### Denial of Service 拒绝服务

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | AUTH-D1 |
| STRIDE | Denial of Service |
| 场景 | 账号锁定被武器化：攻击者故意失败输错把他人/全站账号锁定（锁定 DoS）；Argon2id 校验成本被用于 CPU 消耗攻击 |
| 攻击者/前置条件 | 外部攻击者 |
| 受影响资产/边界 | 登录可用性、CPU 容量 |
| #109 编号 | T1、A8、X4 |
| 3k 高危编号 | R5（HR7/M-17） |
| 现有防护 | 设计：锁定只锁组合不锁其他来源、IP 维度永不硬锁（`security-auth.md:20`）；Argon2id 单次约 40-80ms 核时计入登录并发预算（design-standard X4）；登录限流阈值（T1） |
| 缺口 | 现状缺口：全部依赖未实现的登录链与限流；验证码-first 流程（先过验证码才到口令校验）未实现时，无验证码成本门槛的口令校验端点是纯 CPU 靶子。规模化后新增缺口：分布式爆破下 IP 维度分散，需要账号维度与全局失败速率告警联动（O4） |
| 归属 | 1.0（随登录链与 HR7 落地） |
| 验证/门禁 | 锁定不扩散用例（同账号其他 IP 不受影响）；无验证码到达口令校验的拒绝用例；登录端点 429 用例 |

### Elevation of Privilege 提权

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | AUTH-E1 |
| STRIDE | Elevation of Privilege |
| 场景 | 普通管理员把自己或同伙提为超管/扩大角色权限；sudo 窗口被盗用或伪造；`id===1` 之类字面特判旁路 |
| 攻击者/前置条件 | 低权限已登录用户、窃取会话者 |
| 受影响资产/边界 | RBAC 全量、超管身份 |
| #109 编号 | X1 |
| 3k 高危编号 | S1（HR4-a/M-06）、S2（HR4-b/M-07） |
| 现有防护 | 设计：授权不越级保存前必查、is_super 只有超管能授予且走 sudo（`security-auth.md:26`）；禁字面特判（同文件 `:8`）；高危清单+SUDO_REQUIRED 契约（同文件 `:28`）；本分支已为清单路由生成 `SudoMiddleware` 挂载并补未认证/缺窗口/过期窗口测试 |
| 缺口 | 现状缺口：sudo 依赖的生产认证链与正式迁移未落地，越级检查的统一强制未找到证据（`UserService` 内有 ADMIN_CODES 常量，但是否覆盖全部写面需逐处复核）；启动断言「id===1 旁路不存在」未实现证据（规范 `security-auth.md:65`）。规模化后新增缺口：无额外 |
| 归属 | 1.0（HR4-a/b + sudo 实装） |
| 验证/门禁 | 越级分配 403+审计用例；无 sudo 调高危接口返回 SUDO_REQUIRED 用例 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | AUTH-E2 |
| STRIDE | Elevation of Privilege |
| 场景 | 机器身份越权：机器令牌 scope 被放大、机器令牌直执高危、或机器身份调批准接口自己批自己的待确认请求 |
| 攻击者/前置条件 | 持有机器令牌的攻击者或失控自动化 |
| 受影响资产/边界 | 机器身份资产、高危操作面 |
| #109 编号 | X1 |
| 3k 高危编号 | S1（HR4-a/M-06） |
| 现有防护 | 设计：实际权限=账号权限∩scope、scope 只缩不放、机器令牌不持 sudo、批准接口只认人工会话+sudo、Bearer 直接 403（`security-auth.md` 3.1/3.2 节）；MCP 侧实现：scope 收窄落地 `server/src/Infra/Mcp/Biz/OrgActorSource.php:41-49`、高危永不直执 `server/src/Application/Mcp/McpKernel.php:70-76` |
| 缺口 | 现状缺口：机器令牌表未建，上述只有 MCP dev 面部分实例；批准接口（人工会话+sudo）整体未实现。规模化后新增缺口：无额外 |
| 归属 | 1.0 |
| 验证/门禁 | scope 放大拒绝、Bearer 调批准 403、机器直执高危拒绝三类用例 |

## 七、对标：Spring Security / go-zero / Kratos 鉴权中间件

对标目的：校准「默认该有什么、我们在哪」。不是照抄——三者技术栈
与部署形态不同；结论是 SandAdmin 自己需要满足的清单，见本节末。

### Spring Security / Spring Boot

来源：`https://docs.spring.io/spring-boot/reference/web/spring-security.html`、
`https://docs.spring.io/spring-security/reference/features/exploits/csrf.html`、
`https://docs.spring.io/spring-security/reference/features/exploits/headers.html`、
`https://docs.spring.io/spring-security/reference/servlet/authentication/session-management.html`。

默认做了什么（classpath 有 spring-security 时的开发引导式
secure-by-default）：

- Boot 自动配置默认安全过滤器链，未定制的端点默认要求认证；
- 典型过滤器链含 CSRF 防护（浏览器形态默认开）、认证、授权；
- 默认安全响应头（X-Content-Type-Options、X-Frame-Options 等）；
- 会话固定防护（认证后迁移会话）内建；
- 密码编码能力（BCrypt 等 PasswordEncoder）内建。

不默认做什么：生产用用户源（UserDetailsService 接库）、逐端点授权
规则、MFA、审计、密钥管理都要应用自己配置；「默认安全」只是兜底，
不是生产方案。

与我们对比：SandAdmin 在 main 已有 CSRF/CORS/安全头全局中间件
（相当于 Spring 默认面的一部分），但缺最关键的一条——**deny-by-default
的统一认证链**：Spring 是默认全锁、逐个放开，我们目前相反（中间件
存在但未挂载、身份靠控制器自觉），这正是 HR4-a 要收的口子。

### go-zero

来源：`https://go-zero.dev/guides/http/server/middleware/`、
`https://go-zero.dev/guides/http/jwt-auth/`。

默认做了什么：timeout、maxconns、breaker、shedding、log、metrics、
tracing、recover、maxbytes 等**可靠性**中间件默认全开（MiddlewaresConf
各项 default=true）。

不默认做什么：

- JWT 必须在 `.api` 的 `@server(jwt: Auth)` 按路由组**显式声明**才
  开启，没声明的组是公开的——认证不是默认面；
- `Authorize` 更准确地说是验签并把 claims 注入 context，**不是**
  RBAC/授权判定；权限、refresh、黑名单全部业务自控。

与我们对比：go-zero 的教训是「显式开启」模型下，漏声明就是公开
端点，所以它把可靠性中间件默认开、把认证留给显式声明。SandAdmin
的契约生成路由表（Q3）有机会做得比它好：x-permission 是构建期
必填字段，漏声明即门禁失败——但前提是 HR4-a 静态门禁落地，否则
我们连 go-zero 的显式声明面都没有。

### Kratos（go-kratos v3）

来源：`https://go-kratos.dev/docs/component/middleware/overview/`、
`https://go-kratos.dev/docs/component/middleware/auth/`、
`https://go-kratos.dev/docs/component/middleware/ratelimit/`。

默认做了什么：核心**不默认鉴权**；recovery/logging/validate/
ratelimit/metadata 等中间件也要显式挂载（文档示例显式 Chain）。

不默认做什么：

- JWT 在 contrib（`contrib/middleware/jwt`），显式挂载、自配密钥
  函数与 claims；官方文档明确「JWT verifies a credential; application
  authorization remains application code」；
- selector 中间件按 operation 选择性套用，灵活但容易误配（漏选即
  裸奔）；ratelimit 默认 BBR 实现也需显式挂载；
- 授权归应用。

与我们对比：Kratos 代表「全显式」流派——自由度最高、默认面最小。
SandAdmin 是常驻进程 PHP，中间件错配的成本比 Go 更高（无编译期
类型网兜底），所以更不能走全显式路线：必须靠契约生成+静态门禁
把「漏挂」变成构建期失败，而不是靠人审。

### 对标结论：SandAdmin 需要的清单

综合三家，SandAdmin 1.x 认证与会话面必须做到（与 X1/T1/X2 行一致）：

1. **deny-by-default 路由**：没声明公开的全部要认证，漏声明权限码
   = 构建期/静态门禁失败（学 Spring 默认锁，用契约生成实现）；
2. **统一身份链**：身份只有浏览器会话与机器令牌两种、一个
   RequestContext 来源，任何旁路（自解析、客户端字段、第三条通道）
   为安全漏洞；
3. **服务端授权**：permit 不是自觉动作而是强制面；数据范围登记
   缺失即拒查；
4. CSRF/CORS/安全头保持 main 已有全局面并收口作用域形态；
5. **会话生命周期**：不透明令牌+摘要存储+绝对/空闲超时+轮换+
   authz_version 联动吊销+fail-closed 存储故障口径；
6. **登录限流与锁定**：共享计数限流先于其他接口上线，锁定只锁
   组合；
7. **sudo/MFA**：高危操作 sudo 窗口、TOTP 与恢复码、等保部署强制；
8. **机器身份分离**：机器令牌摘要+scope 收窄+过期+联动失效+独立
   限流桶+审计三元组，机器永不直执高危；
9. **审计与测试门禁**：高危动作审计行、登录日志、ASVS 逐条契约
   测试进 CI（HR4-c）。

## 八、现状缺口与规模化后新增缺口汇总

现状缺口（首期即存在，均为高危）：

1. 生产认证链未进主仓：Authenticator 只有接口、PrincipalProvider
   fail-closed、登录链/锁定/机器令牌未实现；本分支的 2FA/sudo
   实现因此仍是待接入能力，不能算作生产可用闭环（3k S1）；
2. 授权与数据范围无统一强制（3k S2）；
3. 登录与公开端点无限流，限流器只有进程内 dev 实现（3k R5）；
4. 统一脱敏与 SensitiveString 未合并（#121）、安全日志留存在
   #122——两条均**PR 未合并，不计入 main 已落地**；
5. sudo/TOTP 与找回密码链已落地；多实例会话共享、机器令牌运营面等规模化能力仍是后续缺口。

规模化后新增缺口：

1. 多实例会话共享（H2 Redis 六条件）是横向扩容前提；单库表会话
   在几千万用户规模下成为热点，需按 H2 升档并评估会话存储分片；
2. 分布式爆破与凭证填充量级上升，需要账号维度+全局速率告警
   联动（O4）；
3. 机器令牌运营面（分发/轮换/最小 scope 审查）随调用方增多成为
   刚需。

均为「留了接口以后能补」：Authenticator/PrincipalProvider/IdentityProvider
接缝已在 main；但 HR4 四条（静态门禁、DBAL 作用域、契约测试、换号
冷却）不落地，接口只是空壳——上线前必须关闭，不属于可接受的减法。
