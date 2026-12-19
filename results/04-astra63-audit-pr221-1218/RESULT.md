# Astra 6.3 独立核心代码深审报告（PR #221 + PR #223）

- 模型：gpt-6.3-astra (high, read-only) | RC=0 | 耗时=401s

# SandAdmin 1.x — PR #221 独立核心代码审计报告

## 一、审计结论

# 🔴 BLOCK — 暂不可合入 `main`

本次审计发现 **3 项 P0、6 项 P1、3 项 P2**。其中最严重的问题是，独立发布包按照当前最小安装流程完成安装后，仍然可能无法获取登录验证码，导致管理员无法进入系统。

另外，#216 与 #217 整合后保留了两套管理员初始化实现，存在明显的业务规则冲突。

宿主归位的主体工作已经完成，但安装、认证、数据库故障恢复和发布验收之间仍有断点。

### 审计基线

| 项目 | 实际核对结果 |
|---|---|
| 仓库 | `supdger/sandadmin` |
| PR | [#221](https://github.com/supdger/sandadmin/pull/221) |
| 目标分支 | `refactor/1x-webman-host-and-plugin-1218` |
| 审计 HEAD | `eda1e11f02355b8f8414728abd3c5cd87a4ca594` |
| main 基线 | `2cec24d311dfb9a70e5132e1f56e8566a0280721` |
| 变更规模 | 2,062 个文件，新增 41,569 行，删除 79,162 行 |
| #214–#218 | 已从 Git 合并历史确认全部整合 |
| 审计方式 | Git 对象只读审查、调用链追踪、迁移结构核对、内存归档模拟 |
| 工作区 | 审计结束后仍为干净状态 |

**版本限制**：GitHub 实时查询受到网络限制，提权请求未成功。本报告针对上述本地远端跟踪提交，不保证覆盖该提交之后的远端更新，也没有将 CI 状态计入通过证据。

以下插件内相对路径均以 `server/plugin/sandadmin/` 为根目录。

---

## 二、P0 — 必须返工

### P0-01　独立发布包最小安装后，验证码无法签发

**严重程度：阻断首次登录。**

这是本次审计中证据最完整的功能性硬伤。

#### 代码证据

| 文件及行号 | 实际行为 |
|---|---|
| [InstallEnvironment.php L95–125](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/app/command/InstallEnvironment.php#L95-L125) | 自动生成最小环境配置，未提供发号器配置 |
| [IdGeneratorGuard.php L58–68](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Bootstrap/IdGeneratorGuard.php#L58-L68) | 未配置发号模式时，只有开发构建可以使用本地兜底 |
| [tools/dev-only-paths.txt L21–28、92](https://github.com/supdger/sandadmin/blob/eda1e11f/tools/dev-only-paths.txt#L21-L28) | 发布时删除开发发号实现，并剔除开发装配代码 |
| [LoginService.php L86–96](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Module/Auth/LoginService.php#L86-L96) | 创建验证码必须调用 `SnowflakeRuntime::next()` |
| [SnowflakeRuntime.php L42–63](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Infra/Id/SnowflakeRuntime.php#L42-L63) | 未挂载发号器时直接抛出异常 |
| [AuthController.php L34–54](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Http/AuthController.php#L34-L54) | 发号不可用返回 HTTP 503 |
| [ReadinessReport.php L30–33](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Infra/Health/ReadinessReport.php#L30-L33) | 发号器未就绪时整个宿主判定为未就绪 |

#### 实际调用链

```text
正式发布包
  └─ sand:install 自动生成最小配置
       └─ 未配置 SAND_IDGEN_ALLOCATION_MODE
            └─ 开发发号兜底已被发布脚本剔除
                 └─ SnowflakeRuntime 未挂载
                      ├─ /health/ready → 503
                      └─ /auth/captcha → 503
                           └─ 无法完成账号密码登录
```

即使数据库、迁移、管理员账号和前端资源全部正常，这条依赖链仍然成立。

#### 为什么现有测试没有证明它可用

`tests/Integration/Module/Auth/AuthFlowTest.php:27–35` 在测试准备阶段主动执行：

```php
IntegrationSnowflakeFactory::ensureRuntime();
```

因此登录集成测试具备已经初始化的发号环境。

`tools/build-release.sh:201–215` 对安装命令的检查只覆盖缺少 `.env` 时的预检和 `sand:install --help`，没有验证安装完成后的真实验证码及登录流程。

#### 修复建议

- 明确支持正式发行包的单机最小发号方案，保持现有编号安全约束。
- 安装器、`sand:doctor`、启动守卫和 readiness 使用一致的依赖判定。
- 缺少必要能力时，安装器不得输出安装完成。
- 在发布制品上增加从空库安装到管理员登录的完整双库回归。

**判定：P0，必须修复。**

---

### P0-02　两套管理员初始化实现冲突，安装幂等性不成立

**严重程度：管理员初始化结果不可可靠预测。**

PR 整合后存在两套独立实现。

| 检查项 | `sand:install` | `sand:init-admin` |
|---|---|---|
| 实现 | `InstallAdmin` | `AdminInitializer` |
| 数据访问 | 原生 PDO | Doctrine DBAL |
| 判断已有管理员 | 根据手机号或用户名 | 根据有效超级管理员 |
| 检查账号状态 | 不完整 | 有 |
| 密码最低长度 | 8 | 10 |
| 弱密码表 | 未统一使用 | 使用 |
| 初始化超级角色 | 未执行 | 执行 |
| 建立用户角色关联 | 未执行 | 执行 |
| 保留首次完成时间 | 重写 | `COALESCE` 保留 |

#### 代码证据

- [SandInstallCommand.php L118–145](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/app/command/SandInstallCommand.php#L118-L145)
- [InstallAdmin.php L26–68](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/app/command/InstallAdmin.php#L26-L68)
- [InstallAdmin.php L99–149](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/app/command/InstallAdmin.php#L99-L149)
- [SandInitAdminCommand.php L39–58](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/app/command/SandInitAdminCommand.php#L39-L58)
- [AdminInitializer.php L27–60](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Module/Auth/AdminInitializer.php#L27-L60)

`InstallAdmin::existingUserId()` 只判断账号匹配，随后即可写入安装完成状态。它没有证明匹配到的是可用超级管理员。

另一边，`AdminInitializer` 会创建超级角色及用户角色关联，两条入口最终产生的数据库状态不同。

同时，两套实现都需要补充并发初始化的原子性保证。目前的事务内查询与后续创建分离，不能仅凭存在事务就认定并发幂等。

现有 `tests/Integration/App/Command/InstallAdminTest.php:35–50` 只覆盖同一账号连续执行两次、密码不被覆盖，覆盖面不足。

#### 修复建议

将两条命令收敛到同一套初始化领域服务，统一以下规则：

1. 有效管理员的判定。
2. 账号冲突处理。
3. 口令策略和弱密码检查。
4. 部门、角色及用户角色关联。
5. 安装完成状态和首次完成时间。
6. 双库并发初始化的原子性。

回归必须包含两个命令交叉执行、重复安装、已有账号冲突和并发初始化。

**判定：P0，必须修复。**

---

### P0-03　数据库恢复后，发号器与存量编号策略可能处于不一致状态

**严重程度：依赖恢复后，系统可能显示就绪但业务仍然失败。**

#### 代码证据

| 文件及行号 | 关键行为 |
|---|---|
| [IdGeneratorGuard.php L99–114](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Bootstrap/IdGeneratorGuard.php#L99-L114) | 数据库不可达时允许进程继续启动 |
| [IdGeneratorGuard.php L125–142](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Bootstrap/IdGeneratorGuard.php#L125-L142) | 定时重新领取发号许可 |
| [LegacyIdGuard.php L27–38](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Bootstrap/LegacyIdGuard.php#L27-L38) | 存量编号策略装配失败后直接返回 |
| [LegacyIdPolicy.php L125–150](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Infra/Id/LegacyIdPolicy.php#L125-L150) | `leased` 模式缺少托管策略时拒绝使用 |
| [UserService.php L832–843](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Module/Org/UserService.php#L832-L843) | 签发登录会话依赖存量编号策略 |
| [ReadinessChecker.php L45–50](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Infra/Health/ReadinessChecker.php#L45-L50) | 就绪检查读取发号器状态，未单独检查存量编号策略 |

#### 问题分析

启动时数据库不可达，发号器和存量编号策略可能都没有完成装配。

数据库恢复后，发号器有定时重试机制，但 `LegacyIdGuard` 没有对应的重新装配流程。

在 `DB_LEGACY_SNOWFLAKE_MODE=leased` 下，源码允许出现以下状态：

| 能力 | 状态 |
|---|---|
| 数据库连接 | 正常 |
| 发号租约 | 已恢复 |
| 迁移账本 | 正常 |
| Redis | 正常或未启用 |
| 存量编号策略 | 仍然缺失 |
| `/health/ready` | 可能返回 200 |
| 登录签发会话 | 仍然失败 |

这一问题还涉及文件、审计、幂等记录等其他使用 `LegacyIdPolicy::current()` 的模块。

#### 修复建议

- 将发号许可与必要编号策略作为同一组运行依赖进行恢复与校验。
- 恢复完成前保持 readiness 为不可用。
- 继续保留物理目标、租约及编号水位校验。
- 增加数据库离线启动、恢复、ready 转绿以及实际业务写入的连续回归。

**判定：P0，在支持的 `leased` 部署模式下必须修复。**

---

## 三、P1 — 高优先级问题

### P1-01　管理员认证与仓内强制安全规范尚未完全一致

仓内规范 `.agents/skills/sandadmin1x-backend/references/security-auth.md:47–48` 明确要求后台管理员双因素认证和统一密码策略。

当前登录、管理员初始化及密码管理实现尚未形成完整一致的验收证据。

相关文件：

- `src/Module/Auth/LoginService.php:164–241`
- `src/Module/Auth/AdminInitializer.php:83–115`
- `app/command/InstallAdmin.php:135–149`
- `src/Module/Org/UserService.php:256–263、279–332、497–515`
- `config/route.generated.php:65–71`

**建议**：统一密码策略与管理员认证状态管理，补齐规范要求的认证闭环及对应契约测试。正式生产发布前应作为强制验收项。

### P1-02　会话版本与凭据事件的一致性需要补齐

仓内规范要求凭据事件与权限版本联动，并在读取会话时进行版本校验。

需要统一核对：

- `src/Infra/Auth/SessionAuthenticator.php:43–75`
- `src/Module/Org/UserService.php:314–330、476–486、506–515、822–845`
- `database/migrations/0001_baseline_1_0_0.sql:820–845`
- `database/migrations/mysql/0001_baseline_1_0_0.sql:856–877`

现有代码已经具备会话吊销机制，但版本生命周期与规范之间仍然存在缺口。

**建议**：建立统一会话失效规则，并通过改密、重置密码、停用、恢复及角色变化的跨请求回归证明一致性。

### P1-03　数据库连接超时不等于业务请求总超时

已确认存在以下保护：

| 保护项 | 代码位置 | 当前值 |
|---|---|---|
| 默认连接超时 | `server/.env.example:12` | 2 秒 |
| 连接超时范围 | `src/Infra/Db/DatabaseTransport.php:392–402` | 1–5 秒 |
| PostgreSQL 运行期语句超时 | `src/Infra/Db/SqlDialect.php:355–365` | 5 秒 |
| MySQL 执行及锁等待配置 | `src/Infra/Db/SqlDialect.php:371–378` | 5 秒 |
| 复用连接探活 | `src/Infra/Db/ProcessDatabase.php:341–360` | `SELECT 1` |

但业务请求可能包含连接建立、已有连接探活、重连、会话初始化和多次数据库操作。

不能据此承诺所有业务 API 都会在两秒内返回，也无法静态证明数据库故障期间 `/health/live` 始终无延迟。

**建议**：为业务请求建立统一耗时预算，分别验证数据库拒绝连接、已有连接中断、慢查询及全部 HTTP Worker 繁忙时的行为。

### P1-04　发号租约运行期故障后的恢复机制不完整

相关代码：

- `src/Infra/Id/LeasedSnowflake.php:113–149`
- `src/Bootstrap/IdGeneratorGuard.php:137–165`
- `src/Infra/Id/SnowflakeRuntime.php:66–80`

续租失败时，发号器会停止发号，这符合编号安全要求。

但运行期停止的发号器仍然是已挂载对象，现有启动重试逻辑无法完整覆盖这种生命周期。

**建议**：明确运行期租约失效后的 Worker 回收或受控重新装配策略，保持旧许可永久失效，并验证数据库恢复后的业务可用性。

### P1-05　独立部署仍然受到上级契约文件影响

[GeneratedIntegrity.php L24–48](https://github.com/supdger/sandadmin/blob/eda1e11f/server/plugin/sandadmin/src/Contract/GeneratedIntegrity.php#L24-L48) 的契约选择逻辑为：

```php
$contractFile = is_file($repoContractFile)
    ? $repoContractFile
    : $embeddedContractFile;
```

**不存在必须提供 `../contract/` 才能启动的硬依赖。** 这一点已经确认。

但上级目录存在同名契约时，运行时会优先选择外部文件。独立部署的启动结果仍受到部署目录之外的内容影响。

此外，源码契约与内嵌契约都缺失时，会降低源码一致性检查强度。

**建议**：compiled 制品固定校验内嵌契约，开发构建保留源码契约校验。正式制品缺少必要契约时拒绝启动。

### P1-06　极简安装文档、环境模板与安装器要求冲突

以下文件需要一起修正：

- `docs/install.md:32–68`
- `server/.env.example:24–34、148–160`
- `app/command/InstallEnvironment.php:19–31、208–245`
- `app/command/SandInstallCommand.php:49–65`
- `tools/build-release.sh:109–112`

已确认三处不一致：

1. 安装文档要求复制 `.env.example`，但最少修改示例未包含安装器强制校验的两项密钥。
2. 环境模板默认 `production`，自动生成的最小配置使用 `local`，对应依赖和启动规则不同。
3. 文档要求检查 `admin-web/dist/`，发布脚本会将其内容并入 `server/public/`，随后删除原 `dist/`。

**建议**：明确区分源码开发、单机独立发行包和严格生产部署三种流程，使用实际发行包逐步验证安装文档。

---

## 四、P2 — 架构与发布卫生

### P2-01　Webman 宿主归位完成主体迁移，仍有宿主耦合

已确认：

- `server/src/` 在目标提交中不存在。
- 内核主体已经归位到 `server/plugin/sandadmin/src/`。
- 迁移、测试、资源、命令和契约副本均已进入插件目录。
- `server/config/route.php:18` 仅保留骨架说明。
- `server/composer.json:56–69` 已正确指向新命名空间目录。

仍然保留的 SandAdmin 专属装配包括：

| 文件 | 行号 | 内容 |
|---|---:|---|
| `server/config/container.php` | 25–59 等 | SandAdmin 服务容器装配 |
| `server/config/middleware.php` | 18–41 | SandAdmin 全局中间件 |
| `server/config/process.php` | 20–40 | 自有 HTTP Worker |
| `server/support/bootstrap.php` | 145–168 | 专属插件路由清单加载 |
| `server/webman` | 41–48 | 安装命令专属分流 |
| `server/config/translation.php` | 27 | 固定插件资源路径 |

因此可以认定为**业务内核已完成插件化归位，宿主仍保留专属装配逻辑**。

建议继续收敛宿主与插件的职责边界，并明确哪些装配必须由 Webman 宿主承担。

### P2-02　vendor 来源检查不足以证明全部来自 Packagist

本次实际解析目标提交的 `server/composer.lock`：

| 检查项 | 结果 |
|---|---:|
| 生产依赖包 | 93 |
| GitHub ZIP dist 元数据 | 93/93 |
| `supdger/sand-core` | 0 |
| `supdger/sand-package` | 0 |
| Git 跟踪的 `server/vendor/` 文件 | 0 |
| Composer 自定义 repositories | 未发现 |

**没有发现未发布自有代码混入 vendor 的直接证据。**

但 `tools/build-release.sh:155–186` 主要检查自定义仓库、旧包名和 `dist` 元数据，无法独立证明每一个实际 vendor 文件均属于已发布依赖。

建议增加锁文件、安装清单、正式包来源和最终目录之间的一致性检查。

### P2-03　旧前端清退通过，发布包仍携带非运行期内容

实际 Git 全树扫描结果：

- `sandadmin-artd/` 目录不存在。
- `admin-web/` 和 `server/.env.example` 中未发现旧前端名称。
- 全仓仅在 `tools/build-release.sh:144–145` 的禁止残留检查中出现旧名称。
- 该脚本自身已登记在发布剔除清单中。
- 未发现受 Git 跟踪的 `output/`、`node_modules/`、临时日志及常见临时文件。

内存归档模拟发现仍然保留以下非运行期内容：

```text
AGENTS.md
tools/bench/
tools/check-diff-coverage.php
tools/check-module-tests.php
tools/contract-盘点.md
tools/contract-设计.md
tools/typephp-盘点.md
tools/typephp_check.php
admin-web/src/
```

这些内容不等同于旧前端残留，但仍有发布包精简空间。

建议正式运行包采用明确的运行文件清单，开发源码和工程审计资料单独分发。

---

## 五、认证与登录安全专项核对

以下为防护机制及仓内安全契约的一致性审查，未进行攻击性测试或实际绕过验证。

| 检查项 | 结果 | 证据 |
|---|---|---|
| 密码使用 Argon2id | ✅ 已实现 | `AdminInitializer.php:168`、`UserService.php:1034` |
| 服务端验证码校验 | ✅ 已实现 | `LoginService.php:104–156` |
| 验证码核验后原子作废 | ✅ 已实现 | `LoginService.php:149–156` |
| 登录前消费一次性票据 | ✅ 已实现 | `LoginService.php:176–180、256–267` |
| 密码校验在事务锁外执行 | ✅ 已实现 | `LoginService.php:202–210` |
| 签发前重新核对账号状态 | ✅ 已实现 | `LoginService.php:211–223` |
| IP 与账号维度限流 | ✅ 已实现 | `RateLimitMiddleware.php:78–149` |
| 限流异常返回 503 | ✅ 已实现 | `RateLimitMiddleware.php:86–90、171–177` |
| 会话令牌随机生成 | ✅ 已实现 | `LoginService.php:208` |
| 数据库仅保存令牌摘要 | ✅ 已实现 | `UserService.php:826–843` |
| 登录响应正文移除令牌 | ✅ 已实现 | `AuthController.php:119–128` |
| Cookie HttpOnly、SameSite | ✅ 已实现 | `AuthController.php:217–224` |
| 管理员固定空闲超时 | ✅ 30 分钟 | `SessionPolicy.php:13–32` |
| 默认绝对有效期 | ✅ 12 小时 | `SessionPolicy.php:13–22` |
| 管理员初始化统一策略 | ❌ 未通过 | P0-02 |
| 管理员完整认证规范 | ⚠️ 未闭环 | P1-01 |
| 会话版本生命周期 | ⚠️ 未闭环 | P1-02 |

### 开发免登录与生产反向代理

确认存在多层防护：

- `config/route.php:33–52` 使用开发构建条件注册。
- `src/Infra/DevLoginGate.php:28–56` 实施本机访问限制。
- `src/Bootstrap/ProductionDebugGuard.php:48–84` 实施生产启动检查。
- `tools/dev-only-paths.txt:21–31、89–104` 登记物理剔除。
- `tools/build-release.sh:68–92、216–235` 执行剔除及发布检查。
- `tools/check-no-dev-login.php:68–106` 对生产载荷进行符号扫描。

本次内存模拟剔除后，开发登录相关引用仅在两份已登记说明文档中检出，未发现对应运行入口残留。

**审计结论：生产构建的防护设计具备明确的代码依据，但不能签署“任何生产反代环境下绝对不可绕过”的保证。** 还缺少最终制品、真实启动配置及反向代理环境的独立验收证据。

---

## 六、数据库降级与常驻内存专项核对

### 已确认具备的机制

| 检查项 | 判定 |
|---|---|
| `/health/live` 控制器不主动查询数据库 | ✅ |
| `/health/ready` 单独检查依赖状态 | ✅ |
| 数据库不可用异常统一映射机制 | ✅ |
| 请求开始时延迟建立数据库连接 | ✅ |
| 请求结束清理 RequestContext | ✅ |
| DBAL、ThinkORM、Illuminate 残留事务检查 | ✅ |
| Worker 内存及请求次数回收机制 | ✅ |
| 数据库恢复后的完整业务恢复 | ❌ |
| 高并发下无请求串号、无内存持续增长 | 未实测 |
| 数据库断连期间 API 响应时间上限 | 未实测 |

主要证据：

- `src/Http/HealthController.php:41–62`
- `src/Http/LivenessProbe.php:21–30`
- `src/Http/Middleware/RuntimeGuardMiddleware.php:51–82`
- `src/Http/RequestContextStore.php:63–92`
- `src/Infra/Db/ProcessDatabase.php:184–188、259–288、341–378`
- `src/Infra/Db/Connection/ConnectionRegistry.php:297–321`
- `src/Bootstrap/RuntimeConfigGuard.php:50–66、95–105`
- `src/Http/ApiOutcome.php:69–87`

本次未发现足以直接认定请求身份跨请求泄漏的证据。

但数据库连接复用、同步 I/O、租约生命周期与 Worker 回收，仍然需要真实故障及压力测试。尤其是 P0-03，已经存在可从代码确定的恢复状态不一致。

---

## 七、独立发布包检查结果

本次没有执行会写入仓库的发布构建脚本。使用 Git 归档数据在内存中模拟开发文件剔除，并重新计算契约源哈希。

| 检查项 | 结果 |
|---|---|
| `tools/build-release.sh` Bash 语法 | ✅ 通过 |
| Git 归档输入文件 | 1,635 个 |
| 模拟剔除后文件 | 1,004 个 |
| 旧前端名称残留 | 0 |
| 开发发号兜底残留 | 0 |
| 根契约与插件契约内容 | ✅ 完全一致 |
| 六份启动必检产物源哈希 | ✅ 6/6 一致 |
| 前端上级 `../contract` 引用 | 未发现 |
| 最终 Composer 安装产物 | 未验证 |
| 最终前端编译产物 | 未验证 |
| 正式 tar.gz 解压启动 | 未验证 |

重新计算的契约源 SHA-256：

```text
9f295e35f05b80c6debe5929c335d7ffe459ddb421098438f285791dd198479a
```

内嵌契约与生成物的一致性检查通过，独立部署仍受 P0-01 和 P1-05 影响。

---

## 八、建议合并门禁

建议 PR #221 完成以下返工后重新独立审计。

| 优先级 | 必须提交的验收证据 |
|---|---|
| P0-01 | 正式剔除后的独立发行包，完成安装、ready、验证码、登录、当前用户及退出 |
| P0-02 | 两条管理员初始化命令共享实现，重复执行与并发执行行为一致 |
| P0-03 | 数据库离线启动后恢复，发号许可、编号策略及真实业务写入全部恢复 |
| P1 | 管理员认证、统一密码策略、会话失效规则符合仓内规范 |
| P1 | PostgreSQL、MySQL 故障降级与恢复的实际耗时记录 |
| P1 | 独立 `server/` 目录启动，不受上级契约影响 |
| P2 | 最终发行包文件清单、依赖来源及非运行文件检查 |

**最终意见：维持 BLOCK。**

优先解决 #216、#217 合并后的初始化实现冲突，以及正式制品缺少可用发号能力的问题。这两项直接决定普通用户能否完成安装并进入后台。

---

本轮严格遵守纯只读限制，未修改仓库文件，未启动 Docker、MySQL、PostgreSQL 或 Webman 服务，未执行数据库迁移，未提交、推送或部署。实际审计约 4 分钟，静态核查及内存归档模拟完成，运行期验收未执行。

**模型记录**

- 主 Agent：`gpt-6.3-astra`
- 推理档位：`high`
- Provider：`openai`
- 子 Agent：未使用
=== RUN COMPLETE ===
