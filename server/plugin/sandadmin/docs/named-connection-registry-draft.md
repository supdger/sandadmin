# B2 命名连接注册表接口草案与旧连接入口退役清单

**状态：设计草案 + 纯接口草案；本批未接线、未改变运行行为、未删除任何旧类。**
依据：第二步数据库底座审计（2026-12-07，Sol 报告）对 B2 的有条件放行，以及 #139 已合入的进程内连接复用、断线懒重建、执行单元事务收尾能力。本文同时按 `.agents/skills/sandadmin1x-design-standard` 的 54 条清单逐项回答。

## 0. 范围与边界

本草案包含四件事：

1. 用不可变登记项描述一条命名连接的身份、归属、驱动、用途、配置引用、物理迁移目标摘要和每进程连接预算；
2. 运行期 `ConnectionRegistryInterface`、CLI 迁移专用 `MigrationConnectionProviderInterface`、执行单元清理 `ConnectionLifecycleInterface` 三个接口边界；
3. 配置映射草案，尤其是 CLI 迁移目标声明边界；
4. `FileConnection`、`TaskConnection`、`DbalConnection` 的全仓静态引用盘点与分步退役清单。

本草案不包含：真实注册表实现、配置加载器实现、调用点替换、真实数据库连接测试、SQL 观测中间件落地、生产迁移执行、旧类删除。接口文件只是合同草案，当前没有任何运行路径装配它们。

## 1. 规模口径

- 1.0 首期容量沿用 v4 I-2：设计 300 请求/秒、压测 750、高峰在线 2,000、约 1.5 万用户；连接预算按压测写死，当前草案不定性能数字。
- 目标规模档是几千万到上亿用户。连接注册表必须把「逻辑连接名」「驱动类型」「物理目标」「用途」分开，未来加只读副本、分片路由或配置中心时只换注册表实现和路由策略，不改业务调用签名。
- 数据库支持下限：PostgreSQL 15+、MySQL 8.4 LTS+。连接草案本身不依赖单库特性。

## 2. 当前事实与必须保留的行为

#139 已证明并必须保留的行为：

- webman worker 内复用同一物理连接，DBAL 与 PDO 接缝共享底层 PDO；
- 连接只在首次使用时建立，`/health/live` 不依赖数据库；
- 执行单元第一次取连接时探活；断线后当前操作失败，下一执行单元懒重建；
- 请求和任务收尾检查 DBAL/PDO、ThinkORM、Illuminate 残留事务，发现后先尽力回滚并让当前执行单元失败；
- `/health/ready` 检查数据库可写性、迁移账本与 Redis 状态，`/health/live` 不查数据库。

Sol 审计指出的当前缺陷：`ProcessDatabase::fromConfig()` 在容器存在时直接返回单一 `ProcessDatabase` 容器实例，传入另一份配置也可能拿到宿主默认连接。因此**不能把现有入口原样包一层称作命名注册表**；实现必须按逻辑连接名、归属和用途分别缓存。

## 3. 接口草案

本批新增的纯接口/值对象在 `server/plugin/sandadmin/src/Infra/Db/Connection/`：

| 文件 | 责任 | 关键边界 |
| --- | --- | --- |
| `ConnectionDefinition.php` | 不可变登记项 | 只存身份、用途、配置引用、无凭据目标摘要和预算；校验宿主/插件归属、保留名、驱动、必填配置引用和正整数预算 |
| `ConnectionOwnerType.php` | 归属枚举 | `host` / `plugin`；插件不能借注册表跨归属访问 |
| `ConnectionDriver.php` | 驱动枚举 | 只允许 `pdo_pgsql` / `pdo_mysql`；逻辑连接名不随方言改变 |
| `ConnectionUsage.php` | 用途枚举 | `runtime_write`、`runtime_read`、`migration`；用途未登记即报错，不静默回落 |
| `ConnectionRegistryInterface.php` | HTTP、任务、定时器等运行期取连接 | `host()`、`forPlugin()` 返回 DBAL `Connection`；不暴露迁移入口 |
| `MigrationConnectionProviderInterface.php` | CLI 迁移专用入口 | 只由迁移 CLI 装配持有；`forMigration()` 使用独立凭据和生命周期 |
| `ConnectionLifecycleInterface.php` | 执行单元边界 | `beginUse()` 不建连接；`assertNoTransactions()` 只清理实际触达的连接，单连接清理失败不阻断其余连接清理 |

### 3.1 登记项不变量

1. `name` 是小写蛇形，宿主保留名为 `default`、`pgsql`、`mysql`；插件连接不得占用这些名字。
2. `default` 是宿主默认逻辑别名，不是驱动名；驱动只能是规范化后的 `pdo_pgsql` 或 `pdo_mysql`。
3. `ownerType=host` 时不得带插件名；`ownerType=plugin` 时必须有合法插件标识。
4. `runtime_write`、`runtime_read` 必须有运行配置引用；`migration` 必须有独立迁移配置引用。
5. `migrationTargetKey` 是不含用户名、密码、token 的物理目标摘要，至少包含驱动、主机/套接字、端口、库名；PostgreSQL 还包含 schema。它用于判断别名是否落到同一账本与迁移锁，不用于连接。
6. `connectionsPerProcess` 是连接预算输入，必须 ≥1；插件侧数值来自契约 `x-connections.connections_per_process`。
7. 注册表内部缓存键必须等价于 `owner:name:usage`；同名不同用途、不同归属不共享 `ProcessDatabase`。
8. 未知名称、同一 `owner:name:usage` 重复登记、插件跨归属访问、运行期请求 `migration` 用途都必须抛明确异常；同一逻辑名可按读/写用途登记不同物理目标。

### 3.2 调用语义

- 普通宿主写入、授权一致性读取：`host('default', ConnectionUsage::RuntimeWrite)`。
- 已登记只读副本的普通最终一致读：`host('default', ConnectionUsage::RuntimeRead)`。没有登记副本时必须报未知用途，不能偷偷回主库改变一致性语义。
- 插件连接：启动装配把调用方插件身份注入注册表，调用 `forPlugin($plugin, $name, $usage)` 时核对身份；插件不能取宿主专有连接或其他插件连接。
- CLI 迁移：只调用 `MigrationConnectionProviderInterface::forMigration($name)`。HTTP、任务、定时器进程不装配该接口。
- 执行单元生命周期由中间件、任务 worker、定时器或 CLI runner 调 `ConnectionLifecycleInterface`，业务调用方不直接管理连接。

## 4. 配置映射草案

以下是**目标形状示例**，不是本批启用的配置文件；密钥只允许以环境变量或密钥接口引用存在，示例不包含任何真实凭据。

```yaml
database:
  default: default
  connection_definitions:
    - name: default
      owner: host
      driver: pdo_pgsql        # 或 pdo_mysql；部署只选一种，逻辑名不随驱动改变
      usage: runtime_write
      runtime_config_key: database.connections.default.write
      migration_target_key: pgsql://db-primary.example:5432/sandadmin/public
      connections_per_process: 1
    - name: default
      owner: host
      driver: pdo_pgsql
      usage: runtime_read
      runtime_config_key: database.connections.default.read
      migration_target_key: pgsql://db-replica.example:5432/sandadmin/public
      connections_per_process: 1
    - name: default
      owner: host
      driver: pdo_pgsql
      usage: migration
      migration_config_key: database.migrations.default
      migration_target_key: pgsql://db-primary.example:5432/sandadmin/public
      connections_per_process: 1
plugins:
  sand-ai:
    connections:
      sandai:
        owner: plugin
        driver: pdo_mysql
        usage: runtime_write
        runtime_config_key: plugin.sand-ai.connections.sandai
        migration_target_key: mysql://plugin-db.example:3306/sandai
        connections_per_process: 2   # 与 x-connections 契约生成值一致
```

### 4.1 兼容键处理

当前 `config/database.php` 的 `connections.pgsql` 在 MySQL 部署下也承载活动连接，这是历史兼容键，不是命名注册表契约。迁移顺序是：

1. 新配置加载器生成显式 `default` 逻辑连接；
2. 调用点全部离开 `connections.pgsql` 后，`pgsql`/`mysql` 只作为驱动适配层保留字，不再作为业务连接名；
3. 兼容键删除必须单独出迁移 PR，并先验证安装向导、裸 CLI、测试引导不会缺配置。

### 4.2 迁移目标与 CLI 边界

目标命令形状：

```bash
php plugin/sandadmin/bin/migrate.php up --connection=default --namespace=host --recovery-point=<位点>
php plugin/sandadmin/bin/migrate.php status --connection=default
```

边界规则：

1. `--connection` 必须显式给出；不得从 `database.default` 或 `connections.pgsql` 隐式猜目标。
2. `--connection` 解析到 `usage=migration` 的登记项，再取独立迁移凭据；运行连接不因为同名而获得 DDL 权限。
3. `--dsn` 只允许隔离测试、恢复演练等无注册表场景，与 `--connection` 互斥；正式宿主迁移必须走登记项，避免绕过账本/锁目标绑定。
4. 迁移命名空间仍按 `host` 或插件名区分；物理目标摘要相同的不同别名必须映射到同一本 `sand_system_schema_migration` 与同一个物理目标锁，或者启动登记时拒绝重复登记。锁键不得用任意连接别名拼接。
5. 生产环境禁止 `down`；执行前必须核验目标环境、恢复点和授权范围。当前 `ManualRecoveryPoint` 只证明字符串非空，不证明备份可恢复，恢复能力核验是后续迁移一致性切片的前置项。
6. 迁移会话的短生命周期与 HTTP 会话分离；迁移结束后显式关闭，不进入请求连接复用缓存。

## 5. 执行单元与故障语义

1. HTTP 请求、任务 tick、定时器执行、CLI 命令都是独立执行单元；开始调 `beginUse()`，结束调 `assertNoTransactions()`。
2. 只对本次实际使用过的连接做探活、事务和会话锁清理；未使用的连接不得因就绪检查或收尾被提前建立。
3. 一个连接清理失败时继续清理其他连接；业务异常和清理异常分别记录，禁止互相覆盖。
4. 普通读取或写入断线后，下一执行单元可懒重建；事务中、会话锁持有中不得偷偷换物理会话。
5. commit 结果不明的写入禁止自动重放；调用方只能按业务幂等键重新发起。
6. `/health/live` 继续不依赖数据库；`/health/ready` 按角色检查实际需要的连接，未知或权限不足的连接不得被 Web 运行账号探测出 DDL 能力。

## 6. 旧连接入口静态引用盘点

盘点方法：在最新 `origin/main` 上执行全仓跟踪文件搜索 `git grep -n -E "FileConnection|TaskConnection|DbalConnection"`，并复核容器、启动进程、CLI 入口和测试引用。结果如下；行号是本次分支基线行号。

### 6.1 `FileConnection`

| 位置 | 性质 | 处置 |
| --- | --- | --- |
| `server/plugin/sandadmin/src/Infra/File/FileConnection.php:19` | 类声明；`pdo()` 在 `:24` | 当前无生产调用点，候选删除 |
| `server/plugin/sandadmin/src/Application/File/FileRuntime.php:23-24` | 注释提到 CLI 可经本类建连接 | 注释已过时；删类同批清理 |

未发现动态注册、启动入口、CLI 入口或测试入口调用 `FileConnection::pdo()`；本 PR 仍不删除，等待注册表实现后按退役门禁删除。

### 6.2 `TaskConnection`

| 位置 | 性质 | 处置 |
| --- | --- | --- |
| `server/plugin/sandadmin/src/Task/TaskConnection.php:20` | 类声明；`pdo()` 在 `:25` | 活跃过渡接缝 |
| `server/plugin/sandadmin/src/Task/TaskCli.php:39` | **唯一生产调用点**：`TaskRuntime::fromPdo(TaskConnection::pdo(...))` | 先切到 CLI 作用域命名连接工厂，再删类 |
| `server/plugin/sandadmin/src/Task/TaskRuntime.php:17`、`:32` | 注释说明 CLI 走一次性连接 | 切换后更新注释 |
| `server/plugin/sandadmin/bin/task-dispatch.php:21`、`server/plugin/sandadmin/bin/task-run-once.php:15`、`server/plugin/sandadmin/bin/task-show.php:22` | CLI 启动入口经 `TaskCli::boot()` 间接受影响 | 需回归投递、手动执行、查询和错误退出码 |
| `server/config/process.php:70` | webman `task_worker` 启动入口；运行时不直接用 `TaskConnection` | 需验证 webman 任务进程仍走命名连接生命周期 |

### 6.3 `DbalConnection`

| 位置 | 性质 | 处置 |
| --- | --- | --- |
| `server/plugin/sandadmin/src/Infra/Db/DbalConnection.php:13` | facade 类声明；`connection()` 委托 `ProcessDatabase::fromConfig()` | 退役对象 |
| `server/plugin/sandadmin/src/Http/BizKernel.php:11`、`:51` | 宿主业务内核 DBAL 装配 | 迁到 `ConnectionRegistryInterface::host()` |
| `server/plugin/sandadmin/src/Http/Middleware/RateLimitMiddleware.php:17`、`:332` | 数据库限流存储装配 | 迁到宿主写连接；回归限流和 Redis 异常语义 |
| `server/plugin/sandadmin/src/Http/TaskController.php:13`、`:148` | 任务 HTTP 控制器连接装配 | 迁到宿主写连接；回归鉴权、错误响应和事务收尾 |
| `server/plugin/sandadmin/src/Module/Announcement/AnnouncementRuntime.php:11`、`:33` | 公告模块装配 | 迁到宿主写连接 |
| `server/plugin/sandadmin/src/Module/Lifecycle/LifecycleRuntime.php:11`、`:32` | 生命周期模块装配 | 迁到宿主写连接 |
| `server/plugin/sandadmin/src/Module/Notification/NotificationRuntime.php:11`、`:37` | 通知模块装配 | 迁到宿主写连接 |
| `server/plugin/sandadmin/tests/Unit/Infra/Db/DbalConnectionTest.php:11`、`:17`、`:37`、`:52`、`:66`、`:79`、`:97` | 单元测试直接覆盖 facade 的配置解析行为 | 分解到注册表/配置解析测试后删除 |
| `server/plugin/sandadmin/tests/Integration/Infra/Db/ProcessDatabaseMysqlTest.php:15`、`:54` | MySQL 集成测试经 facade 验证平台 | 改为经注册表或显式 `ProcessDatabase` 验证 |

未发现以字符串拼类名、`class_exists` 或容器别名动态注册这三个类。当前容器只注册 `ProcessDatabase`（`server/config/container.php:23`、`:37`），它正是需要保留并扩展为按命名隔离的能力载体。

## 7. 分步退役清单

每一步单独可回退；未通过验收不得进入下一步。本 PR 只交付草案，不执行删除。

| 顺序 | 工作包 | 完成判据 | 主要回归 |
| --- | --- | --- | --- |
| 0 | 冻结本接口与配置映射；确认 owner/name/usage、物理目标摘要、迁移 CLI 边界 | 独立审查通过，无凭据入配置 | 纯静态契约测试 |
| 1 | 实现定义加载器与注册表，保留 #139 懒连接/探活/重建 | 同进程两个不同逻辑连接不共享 `ProcessDatabase`；同名不同用途隔离；未知名/重名/越权明确失败 | 双库单元测试；不连真实库的连接参数测试 |
| 2 | 把 `RuntimeGuardMiddleware`、`TaskWorker`、定时器收尾改为 lifecycle 聚合清理 | 两个连接同请求使用时，一个清理失败另一个仍清理；业务异常不被覆盖 | 事务残留、断线、live/ready 测试 |
| 3 | 迁移宿主运行调用点：BizKernel、任务控制器、限流、公告、生命周期、通知 | `DbalConnection` 生产引用为零；安装前配置缺位行为不变 | HTTP、任务、限流、模块集成测试 |
| 4 | 实现 CLI `--connection`、迁移目标摘要绑定、独立迁移凭据和生产 down 门禁 | 同物理目标别名同账本/锁或拒登记；`--dsn` 与 `--connection` 互斥；无恢复点拒绝 | 空库、旧账本、双库迁移 CLI 测试（待迁移一致性修复后） |
| 5 | `TaskCli` 切到 CLI 作用域连接工厂 | `TaskConnection::pdo` 生产引用为零；三个 CLI 入口行为与退出码不变 | task dispatch/run/show、异常配置、事务收尾 |
| 6 | 删除 `TaskConnection`；并行可删除已零引用的 `FileConnection` 和过期注释 | 全仓静态引用为零，自动加载无残留 | 编译、PHPStan、任务和文件模块测试 |
| 7 | 删除 `DbalConnection` facade | 生产与测试引用均为零；兼容说明写入升级文档 | 全量单元/集成测试与一万次请求验收 |

## 8. SQL 观测边界（后续实现约束）

业务 SQL 计时点应放在 DBAL 驱动中间件，覆盖直接 `query`、`exec` 和预编译语句实际 `execute`，异常也记录且单次执行只记一次。HTTP 中间件建立并清理请求上下文，日志从既有 `RequestScope` 取 `request_id`；任务使用 `task_id` 和 `attempt`。日志只允许连接名、受控路由模板、耗时、结果和脱敏 SQL 指纹；绑定值、DSN、凭据、原始 SQL 字面量和原始异常文本禁止进入日志。遗留直接 PDO 调用迁入同一观测边界后，才能声明全量收口。

## 9. 验收计划（未执行项不得宣称完成）

1. 静态契约：登记项校验、接口隔离、配置文件形状和旧类引用扫描测试。
2. 双库进程语义：宿主默认连接与插件独立连接分别验证同进程复用、跨连接隔离、断线懒重建、事务/锁零残留。
3. CLI 迁移：双库分别核对 `--connection` 目标、账本落点、迁移锁落点、无恢复点拒绝、生产 down 拒绝；执行验证必须先完成 Sol 指出的 MySQL 迁移记账一致性修复。
4. 压测与故障：至少一万次请求，交替覆盖正常、异常、短路、两个连接同时使用及预编译 SQL，核对请求号零串号、事务与锁零残留、连接数和文件描述符无持续增长；另做事务内外数据库重启、连接失败隔离、未知提交不重放和 `/health/live` 无数据库依赖回归。该口径来自 Sol 第二步审计，当前未执行。

## 10. 54 条设计清单逐项回答

| 编号 | 本方案回答 | 减法/理由 | 以后补的代价 |
| --- | --- | --- | --- |
| D1 | 用 `runtime_write`/`runtime_read` 显式区分主写与只读副本用途；未登记读副本不许静默回主 | 本批不接流量、不实现副本选择 | 实现加载器和路由策略，业务签名不变 |
| D2 | `connectionsPerProcess` 进入定义，插件预算沿用契约生成值 | 具体进程数和峰值须 1.0 压测定基线 | 改配置与容量评审，不改接口 |
| D3 | 逻辑名、物理目标摘要分离，给未来分片路由留接口 | 1.0 不实现分库分片 | 实现路由层和搬迁工具；表结构不因本草案受阻 |
| D4 | 连接注册表给节点租约实现提供权威主库连接；0008 节点表另批迁移 | 本批不实现发号租约 | 按已冻结注册表取连接，小改 |
| D5 | lifecycle 断言事务零残留；跨连接一致仍走 outbox，不用注册表做分布式事务 | 本批不改 outbox | outbox relay 按命名连接登记，小改 |
| D6 | 观测边界写入第 8 节；慢查询计时归后续 DBAL 中间件 | 本批不实现观测 | 在驱动层补中间件，调用方零改 |
| H1 | 多实例共享权威状态仍落数据库/Redis，连接名只是解析入口 | 不把状态放进程内存 | 无新增债务 |
| H2 | 会话存储故障语义不因此改变；ready 按角色检查依赖 | 本批不改会话 | 无新增债务 |
| H3 | 断线只懒重建普通执行单元；事务/会话锁中不换物理会话 | 主从切换演练未做 | 按 db-failover 文档演练，补运维流程 |
| H4 | live 无数据库依赖、ready 按角色检查实际依赖 | 本批不改健康接口 | 注册表接入后更新 checker，小改 |
| H5 | 停发/排空先停业务写，再释放会话和锁；lifecycle 不自动重放未知提交 | 优雅停机序列不在本批 | 与发布编排合并验收 |
| A1 | 任务 worker 是独立执行单元，任务连接走同一注册表 | 队列协议不变 | 无新增债务 |
| A2 | 断线不重放未知提交；有界重试仍归业务幂等层 | 本批不写重试策略 | 无新增债务 |
| A3 | 不涉及死信结构 | 无队列协议变更 | 无 |
| A4 | commit 不明禁止自动重放，只能按业务幂等键重新发起 | 需要业务已有幂等键配合 | 无新增债务 |
| A5 | 会话锁清理属于 lifecycle；数据库租约锁权威后端另由 B10 锁定 | 本批不实现锁表 | B10 按同一注册表取权威连接 |
| A6 | 容量数字不在草案中虚构，压测后写死 | 须 1.0 压测定基线 | 补测只改配置清单 |
| A7 | 进程角色显式区分 HTTP、任务、定时器、CLI；连接预算按角色核算 | 不新增进程 | 无新增债务 |
| A8 | 背压和拒绝策略不由连接注册表决定；连接失败按依赖故障上报 | 本批不实现兜底 | 无新增债务 |
| C1 | 缓存分级与连接注册表无直接交叉；DB 缓存连接后续走注册表 | B10 未施工 | 接入时小改 |
| C2 | 提交后失效语义不变；连接切换不允许改变事务可见性 | 不涉及 | 无 |
| C3 | TTL/互斥/抖动不涉及 | 无缓存实现变更 | 无 |
| T1 | 数据库限流存储是明确迁移调用点 | 限流规则不变 | 迁移后回归即可 |
| T2 | 熔断/降级不自动把锁或缓存切到另一后端 | 遵循 Sol 对 Redis 自动切换的否定 | B10 单独锁定策略 |
| T3 | 连接、查询、锁等待预算分开；连接超时沿用现有配置并由 schema 管理 | 数值未定，须压测 | 改配置，不改接口 |
| S1 | 文件模块访问入口迁移到注册表；存储驱动不变 | `FileConnection` 本批不删 | 后续删除遗留接缝 |
| S2 | CDN/外链不涉及 | 无 | 无 |
| X1 | 插件跨归属访问必须拒绝；宿主连接权限不因注册表下放 | 鉴权规则不变 | 无新增债务 |
| X2 | 迁移目标和连接变更应写审计；本批只定边界 | 审计实现后续做 | 接现有审计接口，小改 |
| X3 | 定义和文档只存配置引用与无凭据目标摘要，不存密码/DSN/令牌 | 密钥接口不在本批实现 | 无新增泄露面 |
| X4 | TLS/不安全传输开关沿用数据库规范，不由注册表放宽 | 本批不改传输加密 | 无 |
| X5 | 日志只写脱敏指纹和连接名，不写绑定值、凭据、原始 SQL | 观测未落地 | 后续中间件按此验收 |
| O1 | 请求号/任务号进入 SQL 日志上下文，事务与锁清理后再释放上下文 | 观测未落地 | DBAL 中间件统一收口 |
| O2 | 指标标签不用 request_id，连接名必须有界 | 指标管线未接 | 接 OTel/Prometheus 时沿用 |
| O3 | 预留追踪注入点但不实现 OTel | 1.1 计划 | 接 SDK，中改 |
| O4 | 告警覆盖连接失败、失租、锁失败等后续运行事件 | 本批无运行改动 | 接观测后配置告警 |
| M1 | 迁移执行前恢复点必须存在；当前字符串非空不等于可恢复 | 一致性切片先修 | 恢复演练和核验前置 |
| M2 | 物理目标摘要帮助识别恢复后是否同一目标；发号窗口恢复归 B19 | 本批不处理回档水位 | B19 核心不变量另审 |
| M3 | 旧入口分步退役，允许新旧并存但每步有引用归零门禁 | 本批不切换 | 回退只恢复上一版制品 |
| M4 | 新旧并存期不因连接别名共享错误物理会话 | 需滚动验证 | 压测和滚动发布演练 |
| M5 | 本批无大表在线变更；0008 是新增表 | 迁移执行另批 | 无 |
| E1 | 框架单租户不变，不把租户状态塞进连接注册表 | 多租户是未来版本 | 未来用独立路由层，不推翻接口 |
| E2 | 插件连接按 owner/name/usage 隔离，预算来自 `x-connections` | 插件实现未接线 | 按契约装配，小改 |
| E3 | 无用户界面和语言包变更 | 不涉及 | 无 |
| Q1 | 双库压测口径写入第 9 节 | 当前未执行 | 实施后拿证据 |
| Q2 | 数据库重启、连接失败、未知提交不重放列为后续故障演练 | 当前未执行 | 实施后拿证据 |
| Q3 | 本批新增纯静态契约测试；双库 SQL/连接行为契约后续补 | 不连真实库 | CI 双库矩阵扩展 |
| P1 | 常驻进程复用连接保留 #139 能力，避免每请求重建 | 一万次请求压测未做 | 完成后定吞吐基线 |
| P2 | 懒连接减少无库请求延迟；具体 P95/P99 不在本批宣称 | 未压测 | 按 P 组口径实测 |
| P3 | AI 流式连接隔离可由命名连接表达 | 本批不接 AI 网关 | 配置新增连接，不改接口 |
| P4 | 注册表不改变 workerman reload 机制；长连接进程分组不变 | 发布编排不在本批 | 滚动演练时验证 |
| P5 | 进程崩溃后下一进程按命名连接重新懒建，不继承父进程连接 | 崩溃恢复演练未做 | kill 演练验证 |
| P6 | lifecycle 只保存连接资源，不保存请求态；执行单元结束清理事务和上下文 | 实现未完成 | 状态残留断言与浸泡测试 |
| G1 | 配置引用与密钥分离，未来可接 `ConfigProviderInterface` | 配置中心不实现 | 换实现不改调用方 |

## 11. 高风险未决项

1. MySQL 迁移记账一致性必须先修复，否则 `0008` 双库迁移不得执行到任何真实库。
2. `reserved_until_time` 丢失后的冻结、恢复可信上界和换号段流程属于 B19 核心防重不变量，需下一步收费模型审计锁定。
3. 固定号段与动态号段的全局分配清单、旧版按进程槽位发号的隔离窗口，也必须由 B19 设计锁定；0008 只提供登记结构。
4. 多个连接别名指向同一物理目标时，账本/锁绑定与插件命名空间隔离的矩阵需要独立审查，避免「同库同表被两把锁并发迁移」。
