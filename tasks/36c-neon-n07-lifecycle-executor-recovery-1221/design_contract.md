# SandAdmin 1.x 冲刺 100% 收口设计：Astra 6.3 独立深审与最终拆包定案

- 模型：gpt-6.3-astra (high, read-only) | RC=0 | 耗时=1263s
- 审计对象：Fable 5.2 模块一设计稿（23-fable52-1x-sprint-plugin-lifecycle-and-4gates-design-1220）

---

# SandAdmin 1.x 冲刺 100% 收口设计
## 独立架构与安全深审、四道关验收标尺及最终施工契约

| 项目 | 结论 |
|---|---|
| 审计对象 | Fable 5.2 主设计稿第 0–6.6 节 |
| 审计基线 | `supdger/sandadmin`，`4a74ab775e8c5c20749a21e171534d797069f81e` |
| 基线核验 | 本地 HEAD 与 `origin/main` 引用一致，当前为分离 HEAD |
| 技术基线 | PHP ≥8.4、Webman Framework v2.2.5、Workerman v5.2.3、Doctrine DBAL |
| 数据库矩阵 | PostgreSQL 15、PostgreSQL 17、MySQL 8.4 |
| 审计方式 | 独立、纯只读、源码与设计交叉核验 |
| 审核结论 | **有条件通过，P0 修改完成前禁止按原稿整体施工及宣告收口** |
| 文档性质 | 架构修订意见、施工拆包依据、验收契约 |
| 验证状态 | 已完成静态审计，未执行安装、迁移、构建、测试、压测或部署 |

> 本文与 Fable 主设计稿组成完整设计。两份文件存在冲突时，以老板硬约束为最高依据，以本文明确修订的条款覆盖原稿对应内容。
>
> 本文所有性能数字均为验收目标。仓内已有指标沿用其原有口径，新增指标明确标为建议值，尚无本轮实测成绩。

---

# 第一部分　独立审核结论

## 1. 总体判断

Fable 的核心方向成立。

SandAI 应整体迁出宿主，插件安装能力必须补齐，网页与 CLI 必须收敛到同一个执行器，前端采用构建期集成、运行期控制可见性的路线也符合 Webman 常驻进程特点。

但当前设计存在几项足以引发数据损失、权限越界、生产部署失败或迁移账本失真的问题。

**最需要纠正的五个判断如下。**

1. 现有迁移器已经具备较完整的迁移意图、物理连接锁、结构核验和人工结案能力，但仍无法直接支持多插件命名空间。仅修改 `MigrationCommand` 的目录加载方式不足以完成插件迁移。
2. 两种数据库已经通过唯一索引实现生命周期申请单飞。原稿建议新增 `active_key` 属于重复建设。
3. 数据库租约不能单独保护 MySQL DDL、文件系统切换和跨库操作。声明 `fenceToken` 并不能让这些副作用自动获得事务一致性。
4. Webman 多 Worker 的启停安全不能依赖五秒 TTL。停用后的新请求、任务认领和授权判断必须立即失效。
5. 旧实例的 AI 迁移历史不能直接改号、覆盖校验和或者删除。必须先建立可验证的历史接管机制，再执行核心剥离。

另有一项必须直接否决。

**Fable 第 6.6 节提出的未发布内核通过 Composer 本地 artifact 仓进入 `vendor/` 的测试方案，违反老板明确规定的目录铁律。测试环境同样不能例外。**

---

## 2. 实地核验与原稿纠偏

以下路径中，`K/` 统一代表：

```text
server/plugin/sandadmin/
```

`S/` 统一代表：

```text
server/plugin/sandadmin/src/
```

### 2.1 源码事实核验表

| 核验项 | 实际情况 | 原稿判定 |
|---|---|---|
| SandAI 后端文件 | `Domain/Ai`、`Module/Ai`、`Infra/Ai` 合计 101 个 PHP 文件 | 正确 |
| AI 接口 | 生成路由中 15 个 `AiAdminController` 映射 | 正确 |
| AI 权限 | 7 组、16 个完整权限码 | 正确 |
| AI 迁移 | `0015`–`0040`，PG/MySQL 各 26 份正向迁移 | 正确 |
| AI 业务表 | 12 张 | 正确 |
| AI 错误明细 | `error_detail.php` 中 73 条 | 正确 |
| 包迁移拦截 | `PackageArchive.php:124–128,307–310` 拒绝迁移声明及迁移目录段 | 正确 |
| 宿主迁移入口 | `MigrationCommand.php:97` 只加载 `host` | 正确 |
| 生命周期并发 | PG 与 MySQL 均已有单飞唯一索引 | **原稿遗漏** |
| 网页上传 | `PackageOps.php:386–400` 按 JSON 内容检查，当前不是真实签名 ZIP 安装通道 | **原稿描述不足** |
| 申请进度 | `LifecycleController.php:42–46` 在读取结果前调用 `advance()` | **比原稿描述更严重** |
| 文件恢复 | CLI `recover` 使用 `MemoryPluginRegistry`，不与真实数据库账本对账 | **原稿遗漏** |
| 插件迁移结构核验 | `MigrationRunner.php:1052–1107` 存在单结构清单及宿主空库假设 | **原稿遗漏** |
| 契约完整性 | `GeneratedIntegrity` 校验源哈希头，默认六项产物 | **原稿低估完整性缺口** |
| 插件调用 | `PluginExecutionScope` 已有实际执行身份签发和撤销 | 需深入适配 |
| 前端收集 | 递归覆盖复制，不清理已卸载页面 | 正确 |
| 生产 CLI | `tools/dev-only-paths.txt:68` 明确剔除 `tools/package-ops` | **与原稿生产 purge 命令冲突** |
| 开发期 MCP | 已有开发控制器、开发工具和业务工具映射，生产剔除链已部分建立 | 需补完整性验收 |
| Packagist 双模 | 当前仍以 `plugin/sandadmin` 为实际加载路径 | 正确 |

### 2.2 现有资产必须复用

本轮收口禁止另起一套平行执行框架。

| 已有资产 | 本轮处理 |
|---|---|
| `PackageExecutor` | 扩展为唯一生命周期执行器 |
| `PackageArchive` | 保留隔离、解包限制和路径验证，新增受控迁移载荷 |
| `PackageSignature`、`PackageTrustStore` | 继续作为供应链验签基础 |
| `PackageJournal` | 升级为与数据库申请关联的持久恢复日志 |
| `MigrationRunner` | 扩展多命名空间、目标库和结构边界 |
| `MigrationJournal`、`MigrationLedger` | 保留现有意图协议和迁移账本 |
| `MigrationLock` | 保留固定物理连接、非阻塞锁与持有权复核 |
| `DatabaseLeaseLock` | 复用租约、续租和 fencing 能力 |
| `PluginExecutionScope` | 统一执行身份及运行状态检查 |
| `ContractBuild`、`ConflictCheck` | 扩展候选构建、严格装配及完整性校验 |
| `SafeFs` | 继续用于受限目录和文件操作 |
| `tools/bench/` | 扩展现有压测入口与报告 |
| `tools/build-release.sh` | 扩展发行包检查，禁止另造发布流程 |

---

# 第二部分　模块一深审与强制修订

# 3. P0 必须修改

以下各项均属于发布阻断条件。

## P0-01　插件迁移不能只在入口增加命名空间

### 源码证据

涉及文件：

```text
S/Infra/Migration/MigrationCommand.php
S/Infra/Migration/MigrationRunner.php
S/Infra/Migration/MigrationSchema.php
S/Infra/Migration/LedgerConsistency.php
S/Infra/Migration/MigrationCatalog.php
```

现有实现存在以下耦合。

- `MigrationCommand.php:97` 只登记 `host`。
- `MigrationRunner::loadSchema()` 只读取第一个迁移文件目录里的 `schema-contract.json`。
- `LedgerConsistency::problems()` 用当前目录文件集合检查全部账本记录。
- `MigrationRunner::pendingUpgrades()` 遍历整个目录集合，未提供插件专属目标过滤。
- `MigrationRunner::assertStructureAt()` 在 `0000` 边界调用宿主对象检查。
- `MigrationSchema` 的 PostgreSQL 对象探测多处固定在 `public`。
- `MigrationRunner.php:1556` 固定设置 `search_path TO public`。
- `0004`、`0007` 等历史特例存在按版本号判断的逻辑，需要补命名空间限制。

如果直接把 `sand-ai` 加进现有目录集合，首次安装可能把已有宿主表误判为空库边界异常。只加载插件目录又可能把正常宿主账本判成文件丢失。

### 强制修订

引入明确的迁移目标与计划，保持现有执行器职责。

```text
MigrationTarget
├── connection_name
├── driver
├── database_identity
├── schema_name
├── namespace
├── migration_directory
├── schema_contract
└── ownership_scope
```

每次迁移限定：

```text
一个实际数据库目标
一个迁移命名空间
一份经过验证的迁移计划
一个明确的版本边界
```

执行器必须完成以下约束。

1. 按连接及命名空间加载结构清单。
2. 账本一致性分别核对各命名空间。
3. 未知命名空间进入诊断，禁止静默忽略。
4. `host/0000` 保留现有宿主初装检查。
5. `sand-xxx/0000` 只检查该插件拥有或准备创建的对象。
6. 插件迁移不能顺便执行宿主任意待升级版本。
7. 宿主迁移不能顺便执行其他插件升级。
8. 所有历史特殊版本逻辑必须同时匹配 `namespace` 和 `version`。
9. 插件卸载保留数据后，仍必须保存可验证的迁移历史与结构快照。
10. 插件对象清单不得包含宿主对象。

### 验收

在同一个数据库中依次执行：

```text
宿主初始化
→ 安装插件 A
→ 安装插件 B
→ 升级宿主
→ 升级 A
→ 卸载 B 并保留数据
→ 再次升级宿主
→ 重装 B
```

三种数据库环境分别通过，任何阶段不得误执行其他命名空间的迁移。

---

## P0-02　明确 PostgreSQL 与 MySQL 的失败边界

### 原稿必须删除的承诺

> 首次安装失败后自动执行 down，把空表删除，恢复为无任何残留。

该承诺不成立。

数据库结构变更、文件切换、插件账本、迁移账本和跨连接操作之间没有统一的原子事务。MySQL 单条原子 DDL 也无法提供多条 DDL 的整批回滚。

这一点与 [MySQL 8.4 隐式提交规则](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html) 和 [原子 DDL 说明](https://dev.mysql.com/doc/refman/8.4/en/atomic-ddl.html) 一致。

### PostgreSQL 处理契约

保留现有 `MigrationRunner::applyPostgres()` 的单份迁移事务边界。

单份迁移内：

```text
开启事务
→ 执行该份迁移
→ 检验目标结构
→ 写迁移账本
→ 关闭迁移意图
→ 提交事务
```

执行要求：

- 只允许已证明可以纳入事务的语句。
- 禁止插件通过迁移文件自行控制事务。
- 特殊非事务 DDL 进入独立维护流程。
- 前面已经提交的迁移不因后续失败被虚假标记为回滚。
- 提交结果未知时保留恢复证据，重新连接后先查验。

例如，普通索引创建与 `CREATE INDEX CONCURRENTLY` 的事务边界不同，必须单独分类。[PostgreSQL 官方索引文档](https://www.postgresql.org/docs/15/sql-createindex.html)

### MySQL 8.4 处理契约

保留并扩展现有 `MigrationJournal`。

执行一份迁移前，持久化以下信息：

| 字段 | 用途 |
|---|---|
| `attempt_id` | 唯一迁移尝试 |
| `batch_id` | 本次迁移批次 |
| `lifecycle_request_id` | 关联生命周期申请 |
| `namespace` | 插件标识 |
| `version` | 当前迁移版本 |
| `target_hash` | 实际目标库身份 |
| `manifest_hash` | 已验证清单摘要 |
| `plan_hash` | 执行计划摘要 |
| `step_count` | 计划步骤总数 |
| `completed_steps` | 已确认步骤数 |
| `recovery_ref` | 恢复点 |
| `state` | 执行状态 |
| `last_error_code` | 最近错误分类 |

现有字段直接复用，缺失字段通过增量迁移补充。

MySQL 迁移执行规则：

- 每份迁移最多一条结构变更。
- DDL 与数据回填分离。
- 单条执行后复核实际结构、警告和物理会话。
- 步骤完成后写持久回执。
- 记录步骤成功与 DDL 实际成功之间的中断窗口必须纳入恢复设计。
- 任意不确定结果均禁止自动重放。
- 数据回填必须具备独立幂等依据和批次回执。

### 第 N 条 SQL 失败处理表

| 实际情况 | 自动处理 | 最终状态 |
|---|---|---|
| 迁移尚未开始 | 清理本次受管暂存，恢复原状态 | 原稳定态 |
| PG 当前迁移事务确认回滚，且前序无已提交变更 | 核对原始结构与账本 | 原稳定态 |
| PG 前序已有成功迁移 | 保留成功账本，停止发布 | `broken` 或经验证后 `disabled` |
| MySQL 第 N 条明确失败 | 保留前 N−1 条实际成果及开放意图 | `broken` |
| MySQL DDL 成功但回执未写入 | 保留未知状态，重新探测目标结构 | `broken` |
| 数据库连接中断且提交结果未知 | 禁止继续执行 | `broken` |
| 迁移完成但候选构建失败 | 保留迁移成果，恢复可用旧制品 | `disabled` 或 `broken` |
| 已完成升级，最后清理失败 | 保留成功版本并记录清理待办 | 原成功状态 |

### 人工结案条件

继续使用现有 `diagnose`、`reconcile` 体系。

- **abort** 只允许在原始结构、原始账本和必要的数据证据全部吻合时结案。
- **finalize** 只允许目标终态已经存在，且提交证据足够时补记账。
- 中间结构必须先通过经过审查的修复方案恢复到可识别边界。
- 普通 PostgreSQL 开放意图不得绕过当前事务证据限制强行补账。
- 无法确认数据变化时使用恢复点。

`ManualRecoveryPoint` 当前主要承担引用登记。生产维护必须另行核实备份存在、目标对应关系和恢复可用性。

**禁止把一个非空备份编号当成已经具备恢复能力。**

---

## P0-03　修正生命周期锁、迁移锁与租约的关系

### 现有单飞机制

原稿第 4.3 节建议增加 `active_key`，应删除该提议。

实际已有：

| 数据库 | 实现位置 | 机制 |
|---|---|---|
| PostgreSQL | `database/migrations/0001_baseline_1_0_0.sql:957–958` | `queued/running` 部分唯一索引 |
| MySQL | `database/migrations/mysql/0001_baseline_1_0_0.sql:997–998` | 表达式唯一索引，活动申请映射为同一个值 |

两者名称均为：

```text
uk_sand_system_lifecycle_request_single_flight
```

真实缺口是 CLI 未进入统一申请体系，网页端仍采用预查询，执行阶段缺少完整互斥和恢复接管。

### 最终锁顺序

| 顺序 | 资源 | 机制 | 持有范围 |
|---|---|---|---|
| L0 | 幂等请求 | `request_id` 唯一约束及请求摘要 | 申请生命周期 |
| L1 | 全局活动申请 | 现有 `single_flight` 唯一索引 | `queued/running` |
| L2 | 生命周期执行权 | 数据库租约与递增 fencing token | 执行全过程 |
| L3 | 目标数据库迁移权 | 现有 `MigrationLock` | 目标库迁移及结构核验 |
| L4 | 发布切换权 | 单一部署发布者与版本条件切换 | 制品激活阶段 |

统一顺序：

```text
申请登记并提交
→ 获取生命周期租约
→ 获取目标数据库迁移锁
→ 执行迁移并核验
→ 释放迁移锁
→ 完成候选装配及受控发布
→ 核验执行权并提交最终状态
→ 释放生命周期租约
```

其中 L1 是持久化的单飞约束，无需长时间持有数据库行锁。

### 必须禁止的行为

- 持有宿主业务事务时等待迁移锁。
- 持有迁移锁后反向申请生命周期租约。
- 宿主迁移执行中回调插件安装逻辑。
- 多个插件命名连接以任意顺序交叉加锁。
- 通过自动重连继续使用已经丢失的迁移会话。
- 仅凭心跳过期判定旧执行器已经死亡。
- 多个执行器同时写同一套公开装配产物。

PostgreSQL 会话级 advisory lock 的生命周期及死锁规避应遵循[官方显式锁文档](https://www.postgresql.org/docs/17/explicit-locking.html)。

### 租约细节

当前 `DatabaseLeaseLock` 已要求：

- 已登记资源。
- 同一物理主库连接。
- 活跃受保护事务。
- owner、token、fence 和会话代次一致。
- TTL 在 5–60 秒内。

因此需要在 `K/config/locks.php` 登记：

```text
host.plugin.lifecycle
```

推荐默认值：

| 参数 | 默认值 |
|---|---:|
| 生命周期 TTL | 30 秒 |
| 续租周期 | 5 秒 |
| 心跳周期 | 5 秒 |
| 心跳异常告警 | 15 秒 |
| 迁移元数据锁等待上限 | 5 秒 |
| 单飞竞争 | 不排队 |

以上为建议值，必须通过长 DDL 故障演练复核。

长任务期间必须保持独立且可靠的租约维护机制。现场 DDL 可能阻塞当前 PHP 执行线程，普通同步代码里的定时器无法提供充分保证。

### fencing 的能力边界

以下内容可以通过同库事务 fencing 保护：

- 生命周期申请更新。
- 插件状态更新。
- 发布意图登记。
- 同库审计记录。

以下操作必须另加保护：

| 操作 | 额外保护 |
|---|---|
| MySQL DDL | 固定物理会话迁移锁、开放意图、结构回执 |
| 命名连接迁移 | 目标库独立锁、目标身份、关联批次 |
| 文件生成 | 独占候选目录、版本化产物 |
| 版本激活 | 单发布者、预期旧版本比较、原子指针切换 |
| 过期执行器接管 | 旧会话、进程、迁移锁、发布记录共同核验 |

**租约失效后，旧执行器即使完成了已提交给数据库的 DDL，也不得继续激活制品或写成功状态。**

### 宿主迁移与首次安装例外

宿主空库初始化时，生命周期表和锁表尚不存在，不能先依赖它们。

首次安装使用独立安装互斥及现有 `MigrationLock`。完成宿主基础结构后，再启用完整生命周期锁体系。

---

## P0-04　生命周期状态机与恢复协议必须补齐

原稿的七种状态可以保留，但申请状态、插件状态、运行状态和迁移结果必须分开表达。

### 3.4.1 插件状态

```text
installing
disabled
enabled
upgrading
uninstalling
uninstalled
broken
```

新增派生运行状态：

```text
ready
draining
blocked
files_missing
assembly_mismatch
recovery_required
```

派生状态不能覆盖持久状态，也不能由单个 Worker 擅自改写全局账本。

### 3.4.2 插件登记表

对 `sand_system_plugin` 增量扩展：

| 字段 | 建议类型 | 含义 |
|---|---|---|
| `state` | varchar(16) | 七种生命周期状态 |
| `resume_state` | varchar(16) NULL | 升级前稳定状态 |
| `desired_state` | varchar(16) | 期望启停状态 |
| `state_version` | bigint | 状态变更版本 |
| `active_release_id` | varchar(64) NULL | 已激活制品 |
| `pending_release_id` | varchar(64) NULL | 候选制品 |
| `manifest_sha256` | char(64) | 已安装清单摘要，复用现有字段 |
| `package_sha256` | char(64) NULL | 原始签名 ZIP 摘要 |
| `publisher_key_id` | varchar(64) NULL | 发布者身份 |
| `database_requirements` | jsonb/json | 实际数据库声明快照 |
| `migration_namespace` | varchar(64) | 迁移所有权 |
| `last_request_id` | bigint NULL | 最近生命周期申请 |
| `residue` | jsonb/json NULL | 卸载保留内容摘要 |
| `last_error_code` | varchar(64) NULL | 最近失败原因 |

`databases` 不建议使用 `pgsql,mysql` 这种拼接字符串保存。优先保留已经验证的结构化声明。

`version` 字段表示实际安装版本。升级开始时不得提前覆盖旧版本号。

### 3.4.3 生命周期申请表

复用 `sand_system_lifecycle_request` 已有字段及约束，补充：

| 字段 | 建议类型 | 含义 |
|---|---|---|
| `request_hash` | char(64) | 幂等请求摘要 |
| `actor_type` | varchar(16) | `user`、`cli`、`deployment` |
| `actor_ref` | varchar(128) | 可审计操作者标识 |
| `fence_token` | bigint NULL | 当前执行权代次 |
| `attempt_no` | int | 认领次数 |
| `release_id` | varchar(64) NULL | 候选制品 |
| `previous_release_id` | varchar(64) NULL | 回滚点 |
| `migration_batch_id` | varchar(64) NULL | 迁移批次关联 |
| `recovery_ref` | varchar(255) NULL | 已核对的恢复点 |
| `approval_id` | bigint NULL | 高危授权记录 |
| `recovery_required` | boolean | 是否要求恢复处理 |

同时修订以下约束：

- `source` 增加 CLI 与部署来源。
- `kind` 增加启用、停用及独立清理动作。
- `stage_key` 扩展现有 `0003` 迁移定义的枚举。
- `requested_by` 当前强制关联宿主用户，CLI 身份必须采用真实映射或明确的非用户执行身份。
- 不得使用虚构的超管 ID 代替 CLI 操作者。

### 3.4.4 状态迁移

```mermaid
stateDiagram-v2
    [*] --> installing
    installing --> disabled: 安装与装配成功
    installing --> broken: 已产生无法确认的副作用
    installing --> [*]: 完全无副作用且恢复确认
    disabled --> enabled: 兼容及授权验证通过
    enabled --> disabled: 禁止新请求并完成排空
    enabled --> upgrading: 进入受控升级
    disabled --> upgrading
    upgrading --> enabled: 前态启用且新版本验收成功
    upgrading --> disabled: 前态停用或安全恢复旧版
    upgrading --> broken: 数据或制品不一致
    disabled --> uninstalling
    uninstalling --> uninstalled: 文件移除且数据保留
    uninstalling --> broken: 结果不明
    uninstalled --> installing: 验证所有权后重装
    broken --> disabled: 恢复成功
    broken --> uninstalled: 确认无可运行文件
```

### 开箱即用默认行为

源码态网页默认提供一个主操作：

> 安装并启用

后台实际执行两个独立步骤：

1. 安装成功，形成 `disabled`。
2. 完成契约、兼容性、前端资源和授权检查后启用。

如果第二步失败，显示：

> 插件已经安装，暂时无法启用。处理下方问题后，可以直接重试启用。

不得要求用户重复下载安装。

### 恢复命令修订

现有 `PackageExecutor::recover()` 会扫描暂存、隔离和备份目录，CLI 还为恢复操作使用内存登记表。

新恢复流程必须改为：

```text
校验构建形态及维护权限
→ 获取原申请与真实数据库账本
→ 取得执行租约
→ 证明旧执行器不再执行
→ 读取文件日志、迁移意图、发布记录
→ 检查当前结构与目标结构
→ 决定恢复、继续发布或转人工处理
→ 写审计和最终状态
```

禁止根据目录名批量清理其他尚在运行的安装任务。

---

## P0-05　Webman 多 Worker 一致性必须提升为发布协议

### 现状

`ContractBuild.php:137–172` 一次生成多份产物。

`ContractBuild.php:445–452` 直接使用 `file_put_contents()` 写入。

即使将每份文件改为单独原子 rename，仍然可能出现：

```text
Worker A 读到新版路由
Worker B 仍持有旧版权限表
Worker C 读到新版错误码
当前前端仍使用上一版 API 类型
```

这属于整组装配不一致。

### 最终方案

**不可变版本目录 + 单一激活指针 + Worker 就绪确认。**

建议结构：

```text
server/
├── config/
│   └── plugin/
│       └── sandadmin/
│           └── assembly.php
├── plugin/
│   ├── sandadmin/
│   └── <app>/
└── runtime/
    └── assembly/
        ├── releases/
        │   ├── <release-a>/
        │   └── <release-b>/
        └── current.json
```

上述 `runtime/assembly/` 只适用于具有独立可写部署卷并允许构建的环境。

生产不可变部署采用随制品发布的只读装配目录。生产运行进程不负责生成或修改它。

### 发布步骤

1. 根据宿主版本和已验证插件集合建立候选清单。
2. 在独占目录生成完整候选产物。
3. 完成契约冲突检查、文件摘要、结构验证及构建测试。
4. 将全部候选文件固定为不可变版本。
5. 核对执行租约、发布者身份及预期旧版本。
6. 同文件系统内原子切换小型激活指针。
7. 执行受控 Worker 重载或整实例滚动替换。
8. 新 Worker 上报已加载的 `release_id`、装配摘要和就绪状态。
9. 确认流量已经切换，旧请求完成排空。
10. 最终提交插件运行状态。
11. 保留上一版完整制品供回退。

跨文件系统 rename 必须拒绝，不能静默退化成公开目录中的逐文件复制。

### Webman 特殊边界

当前 `server/support/bootstrap.php` 在路由加载前已经处理插件配置、autoload、中间件和 bootstrap。

Webman 主进程还可能提前加载配置与创建自定义进程。

因此必须区分：

| 变更类型 | 是否需要 reload | 是否需要整实例替换 |
|---|---|---|
| 已发布插件启用、停用 | 原则上不需要 | 否 |
| 纯 Worker 内加载的路由与业务代码更新 | 需要，并核验代次 | 视装载位置 |
| 主进程预加载类变化 | reload 不足 | 是 |
| Composer autoload 或进程定义变化 | reload 不足 | 是 |
| 增删自定义 Worker | reload 不足 | 是 |
| 编译制品版本变化 | 按完整发布处理 | 是 |
| 长连接进程版本变化 | 需要独立排空 | 是 |

Workerman 官方说明，平滑重载对主进程启动时已载入的代码存在范围限制，长连接还需独立处理。[Workerman 平滑重启原理](https://manual.workerman.net/doc/zh-cn/faq/reload-principle.html)

### 发布失败

- 新实例未就绪，旧实例继续承接流量。
- 候选装配校验失败，禁止切换。
- 激活后部分 Worker 未更新，停止扩大流量，进入回退或隔离。
- 数据库保留兼容性扩展结构。
- 新旧版本无法兼容时禁止无停机滚动，转维护窗口。

不能通过修改 `enabled` 账本后立即返回成功来替代发布完成确认。

---

## P0-06　五秒 TTL 不能承担权限撤销

Fable 第 4.7 节提出依靠进程内缓存五秒轮询实现启停一致性，必须修改。

### 安全底线

**停用事务提交后，任何新进入的受保护插件操作均不得再获得执行许可。**

不同对象应采用不同一致性策略。

| 对象 | 允许延迟 | 实现要求 |
|---|---:|---|
| 插件 HTTP 写请求 | 0 个后续请求 | 权威运行状态判定 |
| 插件 HTTP 读请求 | 0 个后续请求 | 同一权威判定 |
| 新任务认领 | 0 个后续认领 | SQL 条件包含启用状态 |
| 新建 SSE | 0 个后续连接 | 开流前检查 |
| 已运行 SSE | 建议 ≤5 秒 | 周期授权复核、受控关闭 |
| 权限变更 | 下一次请求生效 | 授权版本校验 |
| 用户可见菜单 | ≤5 秒 | 失效广播、版本轮询兜底 |
| 前端运行清单 | ≤5 秒 | 刷新、失效通知或短轮询 |
| 插件管理页 | ≤5 秒 | 查询实时状态 |

### 具体落点

必须覆盖：

```text
S/Http/PluginHttpEntry.php
S/Http/BizKernel.php
S/Infra/Db/Connection/PluginExecutionScope.php
S/Infra/Db/Connection/PluginConnectionIdentity.php
S/Infra/Db/Connection/DeferredPluginRegistry.php
S/Infra/Plugin/ScheduleClaim.php
S/Infra/Audit/AuditModuleOptions.php
S/Module/Menu/MenuService.php
S/Module/Dict/DictService.php
S/Module/Package/DbalPluginRegistry.php
S/Application/Plugin/
```

原稿所列三个 `installed` 读取位置不足。

已查明：

- `ScheduleClaim.php:40` 仍使用 `installed`。
- `AuditModuleOptions.php:66` 仍按 `installed` 过滤。
- `PluginExecutionScope.php:215` 使用已安装状态判断执行资格。
- `PluginConnectionIdentity.php:54` 同样依赖 `installedVersion()`。
- `DictService.php:467` 读取插件登记信息时没有区分运行状态。

需要明确区分：

```text
installedVersion()    已安装版本
enabledVersion()      当前可运行版本
isExecutable()        当前执行资格
```

不得直接改变 `installedVersion()` 的全部既有语义，否则停用插件可能被误认为已卸载。

### 推荐实现

采用数据库权威状态、事务内版本递增、可靠失效事件以及 Redis 缓存配合。

安全关键判定无法确认最新状态时回查权威库。数据库不可用时拒绝执行，不能根据旧缓存继续放行。

前端 `staleTime: 30 秒` 与五秒内隐藏的目标冲突，应改成版本驱动刷新，并提供最长五秒兜底。

---

## P0-07　网页安装与 CLI 必须共用严格授权链

### 源码问题

`LifecycleController::show()` 当前执行顺序为：

```text
取得 runtime
→ 调用 PackageOps::advance()
→ 调用 LifecycleHttp::show() 判断读取资格
```

GET 查询承担了推进生命周期的写操作，并且执行位置早于申请可见性检查。

现有 `CsrfMiddleware` 将 GET、HEAD、OPTIONS 视为安全方法。

因此第一项整改必须是彻底删除 GET 查询推进状态的行为。

### 通道权限矩阵

| 操作 | 源码态网页 | 源码态 CLI | 生产编译态网页 | 生产编译态 CLI |
|---|---|---|---|---|
| 查看已安装插件 | 允许 | 允许 | 允许 | 只读诊断可允许 |
| 查看市场 | 允许 | 允许 | 只读信息按产品策略展示 | 不执行安装 |
| 安装 | 受限申请 | 允许 | 404 | 禁止 |
| 升级 | 受限申请 | 允许 | 404 | 禁止 |
| 上传代码包 | 默认关闭，严格受限 | 离线包 | 404 | 禁止 |
| 启用 | 超管＋二次验证 | 受控授权 | 超管＋二次验证 | 按运维授权策略 |
| 停用 | 超管＋二次验证 | 受控授权 | 超管＋二次验证 | 按运维授权策略 |
| 卸载 | 受限申请 | 允许 | 404 | 禁止 |
| 数据清理 | 1.0 不开放 | 独立维护能力 | 404 | 不随生产宿主提供 |
| 执行插件迁移 | 禁止 HTTP 直接执行 | 统一迁移执行器 | 禁止 | 独立部署维护过程 |
| 修改信任根 | 禁止 | 独立审计授权 | 禁止 | 按制品维护流程 |

生产部署需要新增插件时，在受控构建或部署环境生成、验证完整新制品，再执行发布。

### 网页通道五项硬条件

全部满足才允许提交：

1. 真实开发构建，`BuildKind` 明确判定为 development。
2. 显式开启网页申请通道。
3. 网络层限制在可信管理网络。
4. 平台超管身份和真实会话。
5. 已完成操作级二次验证。

提交申请时同时验证：

- 站点 Origin 或 Referer。
- 既有 CSRF 自定义请求头。
- 高危操作确认凭据。
- 请求幂等键。
- 包身份、版本及摘要。
- 签名信任来源。
- 数据库兼容性。
- 当前操作状态。

写操作缺少任一必要证据都必须拒绝。高危写操作不能被 GET 查询、轮询、机器令牌或普通登录状态替代。相关设计遵循 [OWASP CSRF 防护指引](https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html)。

### 二次验证凭据

推荐一次性高危操作凭据，绑定：

```text
user_id
session_id
authz_version
operation
plugin_code
target_version
package_sha256
request_hash
expires_at
consumed_at
```

建议有效期 5 分钟，单次消费。

执行器认领前必须复核申请人的账户状态、超管资格、撤权状态及批准记录。用户在排队期间被撤权时，申请不得继续执行。

### 真实 ZIP 上传

当前 `PackageOps::rejectUpload()` 按 JSON 解析上传内容，与真实 ZIP 流程不一致。

新实现：

- Web 进程只负责受限上传及登记。
- 上传文件进入不可执行的隔离存储。
- 限制上传体积、并发和总空间。
- 不直接读取整个安装包到 PHP 内存。
- 生命周期执行器使用独占副本验签、检查和解包。
- 验签失败或载荷不合法时，业务账本、插件目录和数据库结构不得改变。
- 上传记录和拒绝审计可保留，不能笼统承诺零落盘。

原稿的「所有拒绝结果零落库零落盘」应修订为：

> 不产生插件安装副作用，允许存在必要且受控的安全审计与隔离证据。

### 系统更新演示实现

`PackageOps::statusBody()`、`apply()` 中写死的升级版本和演示进度必须清除。

1.0 若系统在线更新尚未形成真实签名制品、升级及回退闭环：

- 移除执行入口。
- 保留真实当前版本信息。
- 提供正式发行版与部署说明入口。
- 服务端同时关闭对应演示写接口。

不得发布虚假升级成功结果。

---

## P0-08　禁止通过插件声明前缀取得删表权限

这是本轮插件安全审计的最高风险项之一。

### 原稿危险点

原稿以如下信息共同决定删表：

```text
manifest.table_prefix
residue.data_tables
现场表名匹配
```

这三项不足以证明数据所有权。

插件自报的前缀、数据库中可修改的 JSON、名称相似的表，都不能单独成为删除依据。

### 强制原则

**插件数据所有权由宿主根据已验证迁移的实际执行结果登记。清单只能提出声明。**

### 词干与前缀规则

由宿主统一计算：

```text
sand-ai         → sand_ai_
sand-workflow   → sand_workflow_
sand-spatial    → sand_spatial_
```

以下情况一律拒绝：

- 保留的宿主标识。
- `system` 及其保留命名空间。
- `host`、`sandadmin` 等内核身份。
- 与现有插件产生规范化碰撞的标识。
- 前缀相同或存在包含关系的插件。
- 清单前缀与实际计算结果不一致。
- 已卸载但数据仍保留的其他插件所占前缀。

### 新增对象所有权登记

建议新增：

```text
sand_system_plugin_object
```

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | int 自增 | 可预见对象登记 |
| `plugin_code` | varchar(64) | 插件归属 |
| `connection_name` | varchar(64) | 数据库连接 |
| `database_identity` | varchar(128) | 数据库身份 |
| `schema_name` | varchar(64) | schema |
| `object_type` | varchar(24) | 表、索引、序列等 |
| `object_name` | varchar(128) | 数据库规范化对象名 |
| `migration_namespace` | varchar(64) | 来源命名空间 |
| `migration_version` | char(4) | 来源迁移版本 |
| `definition_hash` | char(64) | 审定结构摘要 |
| `created_request_id` | bigint | 创建申请 |
| `ownership_state` | varchar(16) | active、retained、purged |
| `create_time` | 方言时间类型 | 创建时间 |
| `update_time` | 方言时间类型 | 更新时间 |

唯一约束覆盖：

```text
数据库身份 + schema + 对象类型 + 对象名称
```

对象所有权创建、转移和清除必须可追溯。

### 迁移 SQL 约束

现有 `MigrationSchema::statementKind()` 可以识别部分语句类型，但语句类型识别不代表对象授权已经完成。

插件迁移必须进一步实施：

- 限定允许的声明式操作。
- 对所有目标对象和引用对象解析并核对所有权。
- 禁止修改宿主表及其他插件对象。
- 禁止通过插件迁移修改账户、角色、授权或数据库服务配置。
- 禁止脚本自行切换数据库和 schema。
- 无法可靠解释的 SQL 一律拒绝。
- PostgreSQL 使用受限 schema、角色和实际对象授权。
- MySQL 使用受限账号及明确授权。
- Web 运行账户不得拥有插件安装维护所需的广泛 DDL 权限。

插件 PHP 与宿主同进程，仍属于受信任代码。数据库权限隔离用于纵深保护，不能对外宣称已经实现恶意插件沙箱。

### purge 最终协议

原有卸载参数：

```text
purge_data=true
```

统一返回 `422`，不执行销毁。

普通卸载永远保留数据。

独立清理操作必须同时满足：

1. 插件状态为 `uninstalled`。
2. 当前所有相关执行者已经排空。
3. 不存在依赖该插件的运行实例或数据引用。
4. 所有权登记完整。
5. 最后一次签名清单和迁移终态可验证。
6. 实际数据库目标与历史目标一致。
7. 对象结构、名称和依赖通过现场复核。
8. 恢复点已经核实可用。
9. 操作者明确确认插件标识及删除范围。
10. 具备独立批准凭据和完整审计。

不允许：

- 按前缀批量推导删除目标。
- 执行插件提供的卸载 PHP。
- 自动级联删除不属于该插件的对象。
- 自动删除未知引用关系。
- 先删除所有权与迁移账本，再执行物理删除。

清理成功后保留不可变的历史审计与删除回执。可运行登记和活动迁移记录按已审定的归档协议退出，不得抹掉历史证据。

MySQL 清理中断同样进入 `broken/recovery_required`，逐对象恢复核验。

---

## P0-09　SandAI 剥离必须先解决历史兼容

### 原稿方案 A 的问题

原稿建议删除宿主 `0015`–`0040`，随后重新使用这些编号。

这会导致旧库中：

```text
host/0015
```

可能同时代表原 AI 迁移和新的宿主迁移。

即便修改历史账本命名空间，仍然存在：

- 原始文件名与摘要不一致。
- 已有意图日志找不到对应迁移文件。
- 历史 `plan_hash` 和 `manifest_hash` 失效。
- 已卸载插件无法提供原始迁移文件。
- MySQL 被错误登记成已经安装 PG 专属插件。
- 既有权限和历史数据归属不确定。

### 推荐方案 C

**冻结历史编号，建立独立历史接管包，宿主新迁移从 `0041` 开始。**

这是本审计推荐的默认方案。

#### 宿主新安装

宿主有效迁移序列：

```text
host/0001–0014
host/0041–后续
```

`0015–0040` 作为经过审定的退役编号区间。

修改 `MigrationCatalog::assertVersionRules()`：

- 默认仍要求连续。
- 只接受由宿主可信历史清单声明的退役区间。
- 普通插件不能声明退役区间绕过检查。
- 全新数据库跳过退役区间。
- 禁止在宿主核心发行包中保留原 AI 建表 SQL。
- `previousVersion()` 改为查询实际目录顺序，不能继续简单减一。

核心只需保留通用的历史编号退役机制。具体 AI 迁移证据由独立迁移接管制品保存。

#### 历史接管制品

建议独立交付：

```text
sand-ai-migration-bridge
```

它是一次性升级维护工具，不作为内置业务插件随核心运行。

包含：

- 两套原始迁移文件及已知可信摘要。
- 旧宿主与新插件版本映射。
- 旧结构和新结构清单。
- 数据核验规则。
- 权限映射。
- 恢复与回滚说明。
- 可重入的执行回执。

#### 老实例分流

| 实例状态 | 处理方案 |
|---|---|
| 空库 | 直接安装纯核心 |
| `host ≤0014` | 直接进入新宿主序列 |
| PG 已执行全部 AI 迁移 | 校验原始账本和 12 张表，再由独立插件接管 |
| PG 仅执行部分 AI 迁移 | 按实际连续前缀和结构恢复，禁止直接标记完成 |
| MySQL 已存在 AI 表 | 登记为历史保留数据，不登记为可运行插件 |
| 存在失败或开放迁移意图 | 先完成迁移恢复，再进行剥离 |
| 未知来源同名表 | 进入人工核验，不自动认领 |
| 原始校验和不一致 | 停止接管，提供差异报告 |

#### PostgreSQL 接管顺序

```text
检查旧版本及数据库身份
→ 停止 AI 新写入
→ 排空 SSE、配额租约及任务
→ 验证恢复点
→ 校验原始迁移、结构、数据及权限
→ 登记不可变历史引用
→ 完成新插件迁移所有权映射
→ 核对新插件期望结构
→ 迁移权限引用及缓存版本
→ 安装独立插件
→ 启用并验证
→ 解除旧版运行入口
```

迁移历史映射保留原始：

```text
namespace
version
filename
checksum
release_version
applied_time
actor
```

不得通过重写原始 checksum 伪造新插件迁移已经正常执行的历史。

#### MySQL 存量实例

必须向使用者明确说明：

> 当前数据库可以继续使用 SandAdmin 核心。原有 AI 数据已经保留，AI 功能需要迁移至 PostgreSQL 后才能继续使用。

提供独立的数据导出、校验和 PG 导入能力。

默认不自动删除 MySQL 原有 AI 表，不自动创建 PostgreSQL 数据库，不在 MySQL 上启用 `sand-ai`。

---

## P0-10　SandAI 数据迁移必须包含加密、授权和幂等语义

原稿重点描述了表与权限，但实际业务连续性还需要以下内容。

### 数据核验矩阵

| 数据 | 必须验证 |
|---|---|
| `sand_ai_provider` | 供应商、密文、密钥版本、可正常读取既有配置 |
| `sand_ai_conversation` | 会话归属、供应商引用、Agent 标识 |
| `sand_ai_message` | 消息顺序、引用、内容、计费字段、重试语义 |
| `sand_ai_usage` | 用量、金额、时间范围与汇总一致 |
| `sand_ai_tool_audit` | 历史审计完整且可查询 |
| `sand_ai_confirmation` | 旧高危确认凭据失效，不跨版本继续有效 |
| `sand_ai_org_config` | 组织配置与默认值保持 |
| `sand_ai_quota` | 配额及累计消费保持 |
| `sand_ai_quota_lease` | 未结算租约有明确清算结果 |
| `sand_ai_knowledge_collection` | 组织、权限范围及名称保持 |
| `sand_ai_knowledge_document` | 来源键、元数据和文档关系保持 |
| `sand_ai_knowledge_chunk` | 文档归属、文本和检索结果可核验 |

### 关键要求

- 原有雪花 ID 原样保留。
- API 输出仍为字符串。
- 现有 `sandadmin.assistant` Agent 标识必须提供兼容映射。
- 密钥不得以明文形式出现在迁移文件、日志或中间导出物中。
- 密钥读取通过既有受信任密钥提供者完成，必要时使用受控重新封装。
- 既有会话、请求幂等键和消费记录需要检查跨版本重复执行风险。
- 不得只验证行数，必须验证关键字段摘要、关系完整性和业务读取。
- 迁移后必须完成一次真实的供应商连接测试、历史对话读取、知识检索和受控计费验证。

### 权限迁移

必须完整覆盖 16 条权限码。

| 原权限域 | 新权限域 | 动作 |
|---|---|---|
| `ai:provider` | `sand_ai:provider` | index、create、update、delete、test |
| `ai:conversation` | `sand_ai:conversation` | index、create、update、delete、chat |
| `ai:knowledge` | `sand_ai:knowledge` | index、search |
| `ai:health` | `sand_ai:tool_health` | index |
| `ai:audit` | `sand_ai:tool_audit` | index |
| `ai:task` | `sand_ai:tool_task` | index |
| `ai:org` | `sand_ai:tool_org` | index |

迁移时必须：

- 保留角色与权限之间的原有对应关系。
- 检查新旧权限映射冲突。
- 避免重复插入。
- 增加授权版本。
- 失效旧权限缓存。
- 插件未启用时，不允许保留权限产生实际访问能力。
- MySQL 历史实例保留映射证据，禁止启用 PG 专属权限。

---

## P0-11　补全 SandAI 零残留清单

Fable 第 1.2 节主要目录判断正确，但尚未形成完整删除与迁移清单。

### 必须追加的落点

| 位置 | 实际发现 | 修订要求 |
|---|---|---|
| `S/Infra/Audit/AuditModuleOptions.php:46` | 硬编码 `sand_ai` 审计模块 | 改为插件贡献或运行期登记 |
| `K/config/stream.php:29–31` | `ai_stream` 专用配置 | 迁至插件，宿主保留通用流式 profile |
| `S/Application/Stream/StreamRuntime.php` | 角色说明涉及 `ai_stream` | 清除具名业务假设 |
| `S/Domain/Stream/ProcessProfileInterface.php` | AI 流式角色示例 | 统一通用示例 |
| `S/Infra/Http/CurlOutboundClient.php` | AI 客户端相关描述 | 保留通用敏感凭据出网策略 |
| `admin-web/src/pages/shell/workbench/NoticeBanner.tsx` | AI 供应商缺失跳转 | 改为声明式通知动作 |
| `OnboardingCard.tsx` | `connect_ai` 与供应商入口 | 改为插件引导贡献 |
| `SummaryCards.tsx` | AI 月使用量卡片 | 改为工作台扩展 |
| `TrendCharts.tsx` | `ai_usage` 图表 | 改为插件扩展 |
| `admin-web/src/i18n/locales/zh-CN/workbench.ts` | AI 引导、统计、图表翻译 | 随插件迁移 |
| `admin-web/src/layouts/menuTree.test.ts` | AI 菜单相关用例 | 改为通用插件夹具 |
| `tests/Integration/Infra/Migration/MigrationRunnerTest.php` | 明确断言 AI 表存在及迁移至 0040 | 改纯核心与历史接管分离测试 |
| `tests/Unit/Infra/Migration/MigrationCatalogTest.php` | `sand-ai` 与迁移边界假设 | 使用通用夹具 |
| `tests/Unit/Infra/Migration/MysqlMigrationPairingTest.php` | 固定版本集合 | 调整退役编号及双库匹配 |
| `tests/Unit/Infra/Runtime/StartupConfigValidatorTest.php` | AI 流式 profile | 换通用流式夹具 |
| `tests/Unit/Infra/Stream/StreamProfileTest.php` | `ai_stream` | 换通用 profile |
| `tests/Integration/Infra/Audit/AuditModuleOptionsTest.php` | 具名审计模块 | 改插件贡献用例 |
| `tests/Contract/Generated/ContractSurfaceTest.php` | 生成契约内容 | 自动重建 |
| `contract/api-conventions.md` | 业务接口与权限说明 | 迁移至插件契约 |
| `server/README.md` | 核心能力描述 | 修订双库与独立插件说明 |

还应检查容器、翻译、静态资源、构建缓存、契约副本、生成类型、前端路由注册入口、测试引导和发行归档。

### 零残留门禁分四层

#### 第一层：源码

核心可运行源码中禁止存在：

```text
Sandadmin\Domain\Ai
Sandadmin\Module\Ai
Sandadmin\Infra\Ai
AiAdminController
AiExtensionCatalog
/api/admin/v1/ai/
sand_ai_
ai:provider:
ai:conversation:
ai:knowledge:
ai_stream
```

允许文档、独立插件元数据、纯测试负例及经批准的历史迁移工具使用相应标识。

不得通过大范围忽略目录使运行时代码残留逃过门禁。

#### 第二层：构建产物

检查：

- Composer 自动加载映射。
- PHP 生成注册表。
- OpenAPI 副本。
- 前端 JS、CSS、路由表及分包。
- 内嵌配置和语言包。
- 生产发行归档。

纯核心制品不得携带 SandAI 可执行代码或页面。

#### 第三层：数据库

空库安装：

| 数据库 | 新建 AI 表数量 |
|---|---:|
| PostgreSQL 15 | 0 |
| PostgreSQL 17 | 0 |
| MySQL 8.4 | 0 |

同时验证 AI 权限、菜单、任务、默认配置、插件登记数量均为零。

旧实例的明确历史保留数据单列检查。

#### 第四层：真实运行

纯核心必须满足：

- 正常安装。
- 正常登录。
- 宿主业务完整可用。
- 菜单无 AI。
- 权限树无 AI。
- 原 AI 地址不可访问。
- 工作台无 AI 配置提醒。
- 不出现模型供应商或知识库相关环境要求。
- 不依赖 PostgreSQL 专属扩展。

---

## P0-12　SandAI 不能直接把内部类清单当成公开 SDK

Fable 第 2.6 节提出把 SandAI 所引用的内核类直接登记为公开 API，建议范围过大。

### 实际依赖

`AiModuleFactory.php` 目前通过同一个 `Connection` 装配：

- 供应商仓储。
- 对话仓储。
- 幂等存储。
- 知识库。
- 权限探测。
- 内置工具。
- 工具审计。

进一步核查发现：

| 文件 | 直接访问的宿主数据 |
|---|---|
| `Infra/Ai/DatabasePermissionProbe.php` | 用户、角色、权限关联 |
| `Module/Ai/AiStreamProbe.php` | 用户授权版本 |
| `Module/Ai/Tool/QueueStatusTool.php` | 宿主任务表 |
| `Module/Ai/Tool/OrgStatsTool.php` | 用户、角色、关联表 |
| `Module/Ai/Tool/SystemHealthTool.php` | 宿主迁移账本 |
| `Module/Ai/Tool/AuditSummaryTool.php` | 宿主审计日志 |

如果原样搬入独立插件，并给插件账号开放这些宿主表，将破坏插件访问边界。

### 公开 API 分级

| 分级 | 对象 | 处理 |
|---|---|---|
| 稳定契约 | 身份、权限、时钟、发号、流式输出、扩展点、密钥接口 | 对外公开 |
| 受控服务 | 组织统计、任务摘要、审计摘要、健康状态 | 通过最小化 SDK 查询接口提供 |
| 插件专属能力 | AI 工具、智能体、知识库、A2UI | 放在独立插件 |
| 内核内部实现 | `BizKernel`、具体 DBAL 存储、原始宿主连接、内部工厂 | 不承诺为公开插件 API |
| 基础设施实现 | 具体环境密钥读取器、内部执行身份签发器 | 由宿主注入 |

建议增加：

```text
K/contract/kernel-api-surface.json
```

记录公开类型、方法、起始 API 版本、弃用状态及兼容策略。

静态检查需覆盖：

- import 和完整限定类名。
- 继承及实现。
- 类型声明与属性。
- 实际依赖关系。
- 受限宿主数据库对象访问。

单纯扫描 `use Sandadmin\...` 无法覆盖全部依赖。

---

## P0-13　SSE 插件化必须解决执行身份生命周期

### 已查明的源码链路

```text
PluginHttpEntry
→ BizKernel::dispatchPluginHttp()
→ PluginExecutionScope::dispatchHttp()
→ PluginHttpInvoker::invoke()
→ 插件控制器
```

`PluginExecutionScope.php:69–110` 在 `finally` 中撤销插件连接身份。

`BizKernel.php:130–172` 在请求结束时回收请求作用域并核对事务状态。

现有 `AiAdminController::conversationsStream()` 会启动流式处理，随后返回 `Response`。

因此，简单更换路由后，异步处理可能已经脱离原请求授权和连接作用域。

另外，`PhpEmit::emitPluginHttpInvoker()` 生成的控制器参数顺序包含：

```text
$request
$identity
$registry
...$routeParams
```

现有 AI 控制器中的路径参数签名不能直接原样搬迁。

### 正式修订

宿主提供受控的流式执行会话。

```text
StreamSession
├── plugin_code
├── actor_id
├── authz_version
├── plugin_state_version
├── release_id
├── request_id
├── deadline
└── cancellation_state
```

要求：

- HTTP 请求结束后原 RequestScope 正常释放。
- 不允许把已撤销的原始连接身份永久保存到闭包中。
- 流式事件需要数据库操作时，由受信任执行域重新核验并取得短期访问资格。
- 每次操作结束及时释放连接。
- 长连接不持有长事务。
- 授权变化、插件停用、客户端断线、上游异常和超时均能终止任务。
- 维持背压、限额、计费结算及幂等。

这一项由 Neon 负责宿主执行协议，独立插件由 SWE 按冻结契约适配。

未完成真实流式测试前，禁止认定 SandAI 已成功独立化。

---

## P0-14　统一插件 ZIP 布局、命名空间及清单

Fable 的示例清单和现有工具存在多处直接冲突。

| 项目 | 现状 | Fable 示例 | 修订 |
|---|---|---|---|
| ZIP 载荷 | `plugin/<app>/` 或 `server/` | 仓库根直接作为安装载荷 | 区分源码根与发行载荷 |
| 命名空间 | 检查器要求 `plugin\` 开头 | `SandAi\` | 统一模板和运行规则 |
| 无依赖 | 当前检查器要求省略 | `requires: {}` | 无依赖时省略 |
| 权限清单 | 目前检查器要求 `permissions` | 仅声明 `permissions_domain` | 补完整声明并与契约比对 |
| MySQL 版本要求 | 检查器接受字符串格式 | 新增对象结构 | 统一解析后共同验证 |
| `source_dir` | 必须为 `src` | `src` | 保留 |
| 迁移目录 | 工具要求声明，执行器拒绝 | `database/migrations` | 先落地受控执行器 |
| 前端目录 | `plugin-web/<app>` | 相同 | 保留 |
| AI 扩展 | 脚手架生成 `ai` 声明 | 独立插件 SDK | 统一可选集成机制 |

### 推荐标准发行包

```text
sand-ai-<version>.zip
├── manifest.json
├── composer.lock
├── sbom.cdx.json
├── LICENSE
└── plugin/
    └── sand-ai/
        ├── config/
        ├── contract/
        │   └── openapi.yaml
        ├── database/
        │   └── migrations/
        │       ├── schema-contract.json
        │       ├── 0001_*.sql
        │       └── 0001_*.down.sql
        ├── src/
        ├── resource/
        └── plugin-web/
            └── sand-ai/
```

发行包之外保留分离签名及可信摘要。

无第三方依赖时，也必须生成合法、可解析的依赖锁与 SBOM，禁止空文件占位。

### 推荐命名空间

1.0 沿用现有工具链：

```text
plugin\sandai\src\
```

其公开契约位于：

```text
plugin\sandai\src\Contract\
```

目录标识仍使用 `sand-ai`。

若未来决定采用 `SandAi\`，必须一次性修订脚手架、检查器、autoload、契约生成器、静态依赖规则及真实安装测试。

### 数据库清单

推荐接受以下语义：

```json
{
  "app": "sand-ai",
  "version": "1.0.0",
  "kernel_api_min": "1.0.0",
  "databases": ["pgsql"],
  "database_requirements": {
    "pgsql": {
      "min_version": "15",
      "extensions": {
        "required": [],
        "optional": []
      }
    }
  },
  "namespace": "plugin\\sandai\\src\\",
  "source_dir": "src",
  "table_prefix": "sand_ai_",
  "migrations": {
    "namespace": "sand-ai",
    "directories": {
      "pgsql": "database/migrations"
    }
  }
}
```

这是字段增量示例，实际发行清单还必须包含完整权限、菜单、许可及前端声明。

版本兼容建议延续既有跨插件约定。默认声明有依据的最低宿主 API 版本，并在同一 API 主版本内向上兼容。当前解析器强制要求 `kernel_api_max`，需要同步升级解析与检查工具。新版本提高宿主要求后，再为旧插件版本明确划定兼容上限。

不得凭空设定 `1.9.9` 为已经验证的最高兼容版本。

当前知识检索实现未形成可证明的向量检索能力，1.0 暂不开放虚假的向量检索开关。待真正接入后再声明对应可选扩展。

---

## P0-15　契约聚合必须解决完整性与自动发现边界

### 实际遗漏

`ContractBuild` 生成的内容超过原稿列出的四类运行产物。

至少包括：

```text
route.generated.php
plugin-routes.generated.json
connection-budget.generated.json
PluginHttpInvoker.php
PermissionRegistry.php
McpToolRegistry.php
ErrorCodeRegistry.php
resource/translations/zh_CN/error.php
前端 contract.generated.ts
测试契约骨架
插件 route.php / route.generated.php
```

`GeneratedIntegrity` 默认检查六份产物，未完整覆盖静态调用器、翻译及插件路由实际内容。

同时，`SourceHash` 的作用是表明输入源版本。文件正文完整性还需要单独的产物摘要。

### 最终装配清单

每一代发布至少包含：

```text
assembly-manifest.json
routes.json
plugin-routes.json
permissions.json
permission-tree.json
errors.json
mcp-tools.json
connection-budget.json
frontend-manifest.json
translations/
静态 PluginHttpInvoker 产物
```

`assembly-manifest.json` 至少记录：

```text
release_id
kernel_version
kernel_api_version
generator_version
host_contract_sha256
plugin_set_sha256
plugin_versions
plugin_manifest_sha256
artifact_paths
artifact_sha256
build_kind
```

生产装配清单必须由可信发布流程签名并验证。

### `ContractIntegrityGuard` 强制规则

- 丢失装配清单，拒绝激活候选版本。
- 成员摘要不一致，拒绝激活。
- 发现未登记路由入口，拒绝装配。
- 出现额外 PHP 执行载荷，拒绝构建。
- 插件 API 使用他人前缀，拒绝。
- 静态调用器与路由记录不一致，拒绝。
- 宿主明确声明零插件时，允许使用经过验证的纯核心装配。
- 已声明插件存在但装配缺失时，禁止静默降级成无插件模式。

### 移除自动扫描兜底

实际源码中：

- `ContractBuild::collect()` 允许无契约插件使用旧 `config/route.php`。
- `server/support/bootstrap.php:160` 在路由清单缺失时回退扫描插件目录。
- Webman 配置加载在业务路由前已经发生。

生产必须取消上述不受控扫描兜底。

尤其要解决：

> 插件即使没有注册业务路由，也可能已通过配置、autoload、bootstrap 或 process 被加载。

安装候选目录不得放进 Webman 会自动发现的运行目录。发布前必须检查插件配置入口，并限制生命周期外的自启动行为。

禁用插件的代码可以存在于受信任制品中，但不能自动执行插件任务、建立外部连接或启动未经登记的进程。

---

## P0-16　Packagist 双模与只读文件系统

### 模式边界

| 项目 | 模式 L，本地内核 | 模式 V，正式发包内核 |
|---|---|---|
| 内核源码 | `server/plugin/sandadmin/` | 正式 Composer 安装路径 |
| 是否要求 Packagist 已发布 | 否 | 是 |
| `server/composer.json` | 已有 PSR-4 本地映射 | 正式 require |
| 业务插件 | `server/plugin/<app>/` | `server/plugin/<app>/` |
| 生产运行修改源码 | 禁止 | 禁止 |
| 修改 `vendor/` | 禁止 | 禁止 |

严禁：

- 未发包内核手工复制到 `vendor/`。
- Composer path 仓软链未发包代码到 `vendor/`。
- 本地 artifact 仓安装未正式发包的内核到 `vendor/`。
- 以测试、演练或 CI 为由放宽这一规则。

### KernelPaths

建议保留 Fable 的统一路径解析器，并扩充职责边界。

```text
KernelPaths
├── hostRoot()
├── kernelRoot()
├── pluginDir()
├── kernelConfigDir()
├── hostContract()
├── kernelMigrations()
├── assemblyRoot()
├── activeAssembly()
├── runtimeRoot()
└── publicRoot()
```

必须改造的额外落点：

```text
server/support/bootstrap.php
server/config/process.php
server/config/container.php
S/Infra/BuildKind.php
S/Contract/SourceHash.php
S/Contract/GeneratedIntegrity.php
S/Bootstrap/ContractIntegrityGuard.php
S/Bootstrap/ExecutionAssemblyGuard.php
S/Module/Setup/SetupService.php
S/Infra/Migration/MigrationCommand.php
S/Module/Package/PackageOps.php
tools/package-ops
tools/contract-build
tools/build-release.sh
```

`BuildKind.php` 当前使用 `dirname(__DIR__, 4)` 推导构建清单位置，换成 Composer 包后不能假设路径层级保持不变。

### 双份内核检测

在任何内核类或业务配置发生实际装载之前，宿主入口完成预检。

发现两份内核时：

- 拒绝启动。
- 报告两个实际路径。
- 报告两个版本。
- 不自动删除。
- 不根据 Composer 加载顺序静默选择。

### 只读容器部署

生产运行目录按用途拆分：

| 目录 | 权限 |
|---|---|
| `server/vendor/` | 只读 |
| `server/plugin/` | 只读 |
| `server/config/` | 只读 |
| `server/public/` | 只读 |
| 生产装配制品 | 只读 |
| 应用运行临时目录 | 受限可写 |
| 日志 | 标准输出或独立日志卷 |
| 用户上传文件 | 独立存储 |
| 安装生成配置 | 初始化阶段独立持久化 |
| 密钥 | 受限持久存储或部署密钥挂载 |

原稿将聚合结果直接写入 `server/config/plugin/sandadmin/assembly/`，只能作为构建阶段方案。

若选择该目录，必须在发布前完成生成，生产只读加载。

建议固定配置通过 `config/plugin/sandadmin/assembly.php` 指向实际装配资源，避免把多个代次的 PHP 文件放进 Webman 可递归加载的配置树。

### 网页安装向导补充

`SetupService.php:259` 已明确 `.env` 原子替换需要目录写权限，`runRuntimeMigration()` 还直接执行宿主初始化迁移。

只读容器必须提供：

- 初始化阶段，完成环境配置、密钥生成及宿主初始化。
- 正常运行阶段，宿主目录只读。
- 多实例启动时只有一个初始化执行者。
- 不存在授权数据库时给出连接提示，禁止隐式创建数据库。

---

## P0-17　开发期 CRUD MCP 必须完整保留并自动剔除

老板已明确开发期 CRUD MCP 属于 1.x 核心。

当前已有：

```text
S/Http/McpController.php
S/Infra/Mcp/Dev/
S/Infra/Mcp/Biz/
S/Application/Mcp/
S/Domain/Mcp/
K/config/mcp.php
```

`DevCatalog` 目前承担路由检查、错误读取、测试和门禁工具。

`BusinessCatalog` 已映射部分菜单、部门、岗位、角色、用户和字典操作，但仍存在手工维护的业务工具登记。

因此 1.0 需要单独建立 CRUD MCP 完整性验收，不能仅凭开发控制器存在判定完成。

### 开发期验收

必须验证：

- 可发现宿主允许公开的表结构、接口、菜单和权限。
- CRUD 操作与现有 v1 权限及业务规则一致。
- 普通写操作支持幂等与 `dry_run`。
- 高危操作只生成待确认申请。
- 机器身份无法批准自己的高危请求。
- 开发令牌、回环、来源、限流和审计实际生效。
- 不安装 SandAI 仍可使用。

### 生产剔除

现有 `tools/dev-only-paths.txt` 已覆盖部分开发控制器、配置和工具目录，需要进一步核查：

- `McpToolRegistry.php` 中的 `dev_only` 记录。
- OpenAPI 内嵌开发工具声明。
- 业务 CRUD 工具映射与 runner。
- Composer classmap。
- 前端生成类型及 JS。
- 信任根测试配置。
- 开发脚手架执行入口。
- 测试工具、子进程调用能力。

生产制品验收标准：

```text
开发 MCP 路由数量 = 0
开发 MCP 可调用工具数量 = 0
开发 CRUD 执行入口数量 = 0
开发专用配置残留 = 0
开发令牌开启生产能力 = 不可能
```

通用 MCP 协议和未来外部 MCP 客户端能力按宿主契约保留，不能将通用基础设施与开发期执行入口混为一体。

---

# 4. P1 强烈建议

| 编号 | 修改项 | 具体施工要求 |
|---|---|---|
| P1-01 | 依赖图 | 启用、停用、升级、卸载均检查强依赖、反向依赖和循环依赖 |
| P1-02 | 降级保护 | `PackageExecutor::gateProblems()` 当前主要拦同版本，必须禁止普通升级提交更低版本 |
| P1-03 | 版本兼容 | 核心 API、插件自身版本、依赖版本、数据库版本分别判断 |
| P1-04 | 数据库事实 | 执行前重新探测真实连接、版本、扩展和角色，避免仅依靠进程启动缓存 |
| P1-05 | 包身份 | 验签后核对清单 app、版本、ZIP digest、发布者和 catalog 条目 |
| P1-06 | 依赖供应链 | lockfile、SBOM、依赖安全审计及签名吊销状态进入安装闸 |
| P1-07 | 扩展声明 | `optional_requires` 不得在依赖缺失时实例化对应实现类 |
| P1-08 | 前端版本 | 不兼容版本直接阻止加载，兼容小版本差异才允许提示后继续 |
| P1-09 | 页面收集 | 新建独占候选目录并整体替换，禁止对整个 `src/plugins` 直接清空 |
| P1-10 | 入口加载 | 由生成清单提供惰性入口，避免 eager import 导致停用插件执行顶层逻辑 |
| P1-11 | 插件异常 | 页面 ErrorBoundary、加载失败重试、版本不一致提示、宿主独立可用 |
| P1-12 | 权限树 | 角色保存权限时保护未展示的停用插件授权，避免编辑一次角色就误删历史权限 |
| P1-13 | 菜单 | 验证菜单路径、角色授权、父子关系、外链约束及插件域归属 |
| P1-14 | 运行状态接口 | `/plugins/runtime` 在动态 `{plugin_code}` 路由之前登记，避免静态路径冲突 |
| P1-15 | 进度 | 由真实阶段和实际执行数量生成，不使用模拟百分比 |
| P1-16 | 日志 | 生命周期申请、迁移批次、发布代次及操作审计全程关联 |
| P1-17 | 编号 | 对生命周期、迁移、插件登记、历史保留数据执行编号分类复核 |
| P1-18 | 生产资源 | 验证日志卷、临时卷、上传存储和只读目录的真实运行情况 |
| P1-19 | 多插件构建 | 未登记插件、无清单目录、旧路由及前端孤儿必须进入检查报告 |
| P1-20 | 历史维护 | 发布前实际验证上一版签名制品能够重新部署 |

### 关于前端收集失败的处理

Fable 建议不合格插件跳过并继续构建。

修订为：

- 开发态可跳过尚未登记的实验插件，同时明确展示原因。
- 正式构建清单中已经声明的插件缺失或不合格，构建必须失败。
- 禁止后端已声明启用、正式前端包静默缺失插件页面。

---

# 5. P2 可选优化

| 编号 | 优化项 | 推荐时机 |
|---|---|---|
| P2-01 | 多语言市场与插件帮助中心 | 1.1 |
| P2-02 | 插件安装耗时预测 | 有足够真实运行样本后 |
| P2-03 | 插件依赖关系可视化 | 1.1 |
| P2-04 | 统一插件运行健康评分 | 完成基础指标后 |
| P2-05 | 用户级灰度启用插件 | 需要多批次发布时 |
| P2-06 | 独立插件资源配额 | 引入进程隔离后 |
| P2-07 | 前端远程模块加载 | 完成独立供应链及运行隔离设计后 |
| P2-08 | 插件签名与 SBOM 可视化 | 供应链基础稳定后 |
| P2-09 | 自动生成插件兼容性报告站点 | 独立插件数量增长后 |

---

# 第三部分　模块二：1.0 四道关高标准验收契约

# 6. 统一测试与数字口径

## 6.1 基准来源

仓内已有明确的性能与容量要求，位于：

```text
.agents/skills/sandadmin1x-design-standard/SKILL.md
```

重点包括：

- `A6` 首期 2,000 高峰在线。
- `Q1` 750 请求/秒、900 峰值、24 小时浸泡。
- `P1` 80,000 QPS 裸吞吐、5,000 QPS 鉴权单查。
- `P2` 分端点 P95/P99。
- `P3` 300 路流式并发。
- `P4` 平滑重载零失败。
- `P5` 单 Worker 五秒恢复。
- `P6` 24 小时 RSS 增长不超过 10%。
- `M1` RPO 五分钟、RTO 一小时。

这些目标继续作为正式基线。

新增开发机数字、P50、测试时长、故障恢复细分及开箱即用指标属于本文建议值，须在第一次可重复压测后复核。

## 6.2 测试环境分级

| 项目 | D 档：普通开发机 | R 档：正式发布基准 |
|---|---|---|
| 应用 CPU | 2 核有效配额 | 4 核固定配额 |
| 应用内存 | 4 GB | 8 GB |
| PHP | 8.4 系列，记录具体版本 | 同发布候选版本 |
| Webman/Workerman | 由 lockfile 锁定 | 与实际生产候选一致 |
| Web Worker | 初始 4 个 | 初始 16 个，按实测冻结 |
| 数据库 | 可用独立测试库 | 独立固定资源数据库 |
| Redis | 测试实例 | 会话与缓存按正式策略隔离 |
| 压测端 | 可同机，注明干扰 | 独立客户端 |
| 数据规模 | ≥1,500 用户、≥10 GB | ≥15,000 用户、约 100 GB |
| 并发在线 | 500 | 2,000 |
| 目的 | 开发回归、快速发现退化 | 发布验收 |

正式 R 档补充参考配置：

- 数据库建议独立 4C8G，SSD/NVMe。
- 主从切换演练额外包含同规格备库。
- 压测客户端与应用位于同一低延迟网络。
- 容器 CPU、内存、文件描述符、磁盘和连接上限全部记录。
- 不允许将应用、压测器、数据库全部挤进同一台 4C8G 后与独立服务基准混用。

D 档通过不能替代 R 档发布验收。

## 6.3 三数据库矩阵

| 场景 | PG15 | PG17 | MySQL8.4 |
|---|---|---|---|
| 纯核心 | 必测 | 必测 | 必测 |
| 通用双库测试插件 | 必测 | 必测 | 必测 |
| 多插件装配 | 必测 | 必测 | 使用双库插件组合 |
| `sand-ai` 正常安装 | 必测 | 必测 | 禁止安装 |
| `sand-ai` 不兼容拒绝 | 不适用 | 不适用 | 必测 |
| 老实例接管 | 必测 | 必测 | 历史保留与导出必测 |
| 宿主升级与恢复 | 必测 | 必测 | 必测 |

---

# 7. 第一关：安全关

## 7.1 核心数字门槛

| 指标 | 发布要求 |
|---|---:|
| 未关闭 P0 | 0 |
| 未解决可利用的严重、高危问题 | 0 |
| 未授权敏感读取 | 0 |
| 未授权写入 | 0 |
| 跨用户、跨组织数据泄漏 | 0 |
| 生产开发登录入口 | 0 |
| 生产开发 CRUD MCP 入口 | 0 |
| 生产插件安装、升级、上传、卸载执行入口 | 0 |
| 插件直接写宿主表 | 0 |
| 不可信插件获得执行机会 | 0 |
| 非所属对象被清理 | 0 |
| 明文密钥、令牌进入日志或归档 | 0 |
| 高危操作缺审计 | 0 |
| 高危操作缺二次验证 | 0 |
| 预期拒绝用例通过率 | 100% |

## 7.2 强制安全测试矩阵

| 编号 | 测试范围 | 通过标准 |
|---|---|---|
| SEC-01 | 无登录、普通用户、普通管理员、超管、机器身份 | 逐能力判断一致 |
| SEC-02 | CSRF 来源、请求头、跨站请求 | 未通过验证无业务副作用 |
| SEC-03 | 二次验证过期、重复消费、对象变化 | 全部拒绝 |
| SEC-04 | 伪造或不匹配安装包、签名、摘要 | 全部拒绝 |
| SEC-05 | 非法载荷、越界路径、链接、超量解包 | 不产生受保护目录外写入 |
| SEC-06 | 宿主保留词、冲突前缀、非法迁移对象 | 全部拒绝 |
| SEC-07 | 非所属对象数据清理 | 实际受影响对象为零 |
| SEC-08 | 编译态修改环境变量尝试开启开发入口 | 不可开启 |
| SEC-09 | 插件停用后的请求、任务、扩展调用 | 新执行许可为零 |
| SEC-10 | 插件卸载与重装历史权限 | 仅原授权范围恢复 |
| SEC-11 | 环境配置、密钥轮换和出网限制 | 敏感数据不泄漏 |
| SEC-12 | 开发 CRUD MCP 人机权限 | 机器不能直执高危或自行批准 |
| SEC-13 | 角色撤权、会话失效、并发更新 | 下一次受保护请求生效 |
| SEC-14 | 真实发行包剥离 | 扫描及启动验证同时通过 |

每个涉及数据库的测试在三个数据库环境独立执行。

### 安全审计要求

安全类审计至少保存：

```text
操作者身份
授权身份
来源
操作对象
插件版本
安装包摘要
请求标识
迁移批次
发布代次
开始时间
结束时间
结果
拒绝原因
恢复点引用
```

同库安全写入与业务修改采用一致事务边界。跨连接操作通过持久 outbox 关联，具备幂等投递和异常补偿。

安全类日志留存沿用仓内至少六个自然月的产品标准，其他适用合规要求由具体部署方复核。

---

# 8. 第二关：稳定关

## 8.1 核心稳定性门槛

| 指标 | D 档 | R 档 |
|---|---:|---:|
| 连续浸泡 | 2 小时 | 24 小时 |
| 浸泡业务负载 | 100 RPS | 300 RPS |
| 通用 SSE 并发 | 50 路 | 150 路 |
| 正常业务 5xx | <0.1% | <0.1% |
| Worker RSS 增长 | ≤10% | ≤10% |
| Worker 崩溃恢复 | ≤5 秒 | ≤5 秒 |
| 重载期间新增 5xx | 0 | 0 |
| 重载期间连接错误 | 0 | 0 |
| 事务泄漏 | 0 | 0 |
| 请求身份泄漏 | 0 | 0 |
| 重复任务业务效果 | 0 | 0 |
| 未关闭迁移意图误放行 | 0 | 0 |

纯核心使用通用 SSE 测试夹具。

`sand-ai` 独立插件额外使用真实对话协议和受控上游进行验证，核心无需内置任何 AI 运行代码。

## 8.2 RSS 内存红线

### 测量方法

- 预热 15 分钟。
- 每 10 秒采集一次每个 Worker 的 RSS。
- 以稳定预热后的连续五分钟中位值作为基准。
- 以结束前连续五分钟中位值作为终值。
- 同时记录进程角色、PID、启动时间、请求处理数量、重启次数。
- 在同一 Worker 生命周期内比较，不允许换进程掩盖增长。

```text
RSS 增长率 = (终值 - 基准值) ÷ 基准值 × 100%
```

### 建议补充绝对红线

| Worker 类型 | 稳态 RSS 建议上限 | 单进程增长上限 |
|---|---:|---:|
| 普通 HTTP | 256 MiB | 10% 且 ≤32 MiB |
| 流式 Worker | 512 MiB | 10% 且 ≤64 MiB |
| 常规任务 Worker | 512 MiB | 10% 且 ≤64 MiB |
| 生命周期执行器 | 512 MiB | 每次结束后回到稳定基线 |

额外要求：

- 应用容器峰值工作内存 ≤70%。
- OOM 次数为零。
- 请求上下文断言失败为零。
- 无持续单调增长的连接数、定时器数量和文件描述符数量。
- 正常浸泡不得依靠无限频繁的自动重启通过。

上述绝对 RSS 数字为建议上限，首次真实压测后按进程职责校正。

## 8.3 平滑重载

### R 档测试

- 两个应用实例。
- 300 RPS 持续负载。
- 150 路受控长连接。
- 连续完成至少 10 次平滑重载。
- 另执行一次真实新旧版本滚动替换。

验收：

| 指标 | 要求 |
|---|---:|
| 重载导致的 5xx | 0 |
| 重载导致的请求超时 | 0 |
| 不可恢复连接中断 | 0 |
| 重复写入 | 0 |
| 已完成请求结果丢失 | 0 |
| 旧 Worker 超时未退出 | 0 |
| 新 Worker 装配版本不一致 | 0 |
| 已登录会话丢失 | 0 |

长连接必须区分持续保持与明确的排空重连。涉及整实例替换时，通过游标补发、幂等及完整性验证保证业务连续。

## 8.4 并发安装与锁竞争

建议每种数据库执行以下矩阵：

| 场景 | 并发数 | 重复轮次 | 要求 |
|---|---:|---:|---|
| 同一个插件，同一版本 | 32 | 100 | 每轮唯一成功 |
| 不同插件同时安装 | 32 | 100 | 每轮最多一个执行者 |
| CLI 与网页同时申请 | 16+16 | 100 | 同一账本、唯一成功 |
| 安装与宿主迁移竞争 | 2 | 50 | 无死锁、无交叉变更 |
| 升级与停用同时申请 | 16 | 50 | 唯一合法终态 |
| 相同幂等键重试 | 32 | 100 | 同一申请结果 |
| 执行器崩溃后的恢复竞争 | 8 | 50 | 唯一恢复执行者 |

数字要求：

- 每个竞争窗口最多一个实际执行者。
- 不同请求竞争失败返回 `409 PLUGIN_BUSY` 或明确的目标状态冲突。
- 重复幂等请求返回原申请。
- 同一数据库结构变更成功次数严格为一次。
- 抢锁失败 P95 ≤500 ms，P99 ≤1 秒。
- 无永久遗留的活动申请。
- 不出现后来的执行器覆盖已经完成的较新结果。

## 8.5 数据库断连自动恢复

分普通业务和迁移流程分别处理。

### 普通业务请求

| 故障 | 建议恢复目标 |
|---|---:|
| 单条失效连接 | 下一次安全请求 ≤3 秒 |
| 数据库短暂断连后恢复 | 数据库重新可用后 ≤5 秒 |
| 数据库主备切换 | ≤60 秒 |
| Redis 主备切换 | ≤60 秒 |
| 单从库故障 | ≤5 秒内回主 |
| 连接池或连接预算耗尽 | ≤2 秒明确拒绝或降级 |

验收要求：

- 依赖不可用时返回明确的 503。
- 不能将依赖失败误报成登录失效 401。
- 已登录用户恢复后不被无故注销。
- 写请求结果未知时通过幂等记录核实。
- 禁止无条件重试非幂等写操作。
- 不通过无限等待维持表面上的低错误率。

### 迁移及生命周期请求

迁移执行器断连后不得自动重连并从下一条 SQL 继续。

```text
检测物理会话丢失
→ 停止当前执行
→ 保留开放意图
→ 核验实际数据库结构
→ 经恢复协议重新取得执行权
```

数据库恢复时间与迁移恢复时间分别统计。

## 8.6 必做故障注入

| 故障点 | 预期 |
|---|---|
| 验签后中断 | 无运行代码落位 |
| 解包后中断 | 候选目录可识别 |
| 第 N 条迁移失败 | 实际结构、步骤回执和状态一致 |
| DDL 成功后回执前中断 | 禁止盲目重复执行 |
| 数据库提交响应丢失 | 重新核对提交结果 |
| 文件切换前中断 | 原版本仍可用 |
| 文件切换后账本确认前中断 | 根据发布记录恢复 |
| 权限表生成后中断 | 整代装配不被部分激活 |
| 租约过期 | 旧执行器不得写成功状态 |
| 单 Worker 异常退出 | 五秒内恢复 |
| Redis 不可用 | 安全路径拒绝，业务按明确策略降级 |
| 磁盘空间不足 | 原版本不损坏，操作失败有恢复入口 |
| 插件目录缺失 | 识别异常，禁止未经验证的代码加载 |

---

# 9. 第三关：高效关

## 9.1 吞吐目标

| 场景 | D 档开发底线 | R 档正式门槛 | 持续时间 |
|---|---:|---:|---:|
| Hello World | ≥25,000 QPS | ≥80,000 QPS | 每轮 ≥60 秒 |
| 真实鉴权＋一次数据库查询 | ≥1,500 QPS | ≥5,000 QPS | 每轮 ≥60 秒 |
| 混合业务设计负载 | 100 RPS | 300 RPS | 持续运行 |
| 混合业务达标负载 | 250 RPS | 750 RPS | 30 分钟 |
| 混合业务峰值 | 300 RPS | 900 RPS | 5 分钟 |
| 长时间浸泡 | 100 RPS | 300 RPS | 2/24 小时 |
| 流式达标并发 | 100 路 | 300 路 | 30 分钟 |
| 流式浸泡并发 | 50 路 | 150 路 | 2/24 小时 |

R 档吞吐沿用仓内已有目标。D 档采用本文建议的开发回归目标。

正式基准必须分别报告 PG15、PG17、MySQL8.4，不允许三者平均后判定通过。

## 9.2 延迟目标

单位为毫秒。

| 请求类型 | P50 | P95 | P99 |
|---|---:|---:|---:|
| 健康检查 | 2 | 10 | 30 |
| 真实鉴权＋单查 | 10 | 50 | 100 |
| 密码登录 | 150 | 500 | 1,000 |
| 当前用户与菜单 | 50 | 150 | 400 |
| 常规分页列表 | 100 | 300 | 800 |
| 权限树、组织树 | 100 | 300 | 800 |
| 常规业务写入 | 150 | 500 | 1,000 |
| 插件运行清单 | 30 | 100 | 250 |
| 插件管理列表 | 100 | 300 | 800 |
| 生命周期申请登记 | 150 | 500 | 1,000 |
| 生命周期状态查询 | 30 | 100 | 250 |
| 增量同步，每批 ≤1 MB | 300 | 1,000 | 3,000 |
| 独立 AI 插件首字，扣除上游等待 | 800 | 2,000 | 5,000 |

说明：

- 登录、列表、写入、同步及 AI 首字的 P95/P99 沿用已有设计标准。
- P50 与新增端点指标为本文建议值。
- D 档允许普通业务延迟上限为 R 档的 1.5 倍。
- 安全拒绝、数据库故障和恢复操作独立统计。
- 文件上传、下载、批量导出按文件规模另设吞吐口径。

## 9.3 混合业务模型

R 档建议流量构成：

| 请求类型 | 比例 |
|---|---:|
| 用户信息、权限、菜单 | 20% |
| 用户、组织、角色列表 | 20% |
| 字典、公告、工作台 | 15% |
| 文件元数据及业务详情 | 10% |
| 审计、任务状态 | 10% |
| 普通业务写入 | 10% |
| 插件 API 与运行清单 | 10% |
| 登录、会话及安全操作 | 5% |
| **合计** | **100%** |

登录类流量中必须进一步控制昂贵密码校验请求的占比，分别报告 Argon2id 核时开销、登录限流和正常会话刷新。

不能通过关闭密码验证、停用权限检查或跳过审计获取高吞吐成绩。

## 9.4 数据造量

| 数据对象 | D 档 | R 档 |
|---|---:|---:|
| 用户 | 1,500 | 15,000 |
| 角色 | 50 | 300 |
| 部门 | 100 | 1,000 |
| 审计日志 | 10 万 | 1,000 万以上 |
| 任务记录 | 5 万 | 100 万 |
| 文件元数据 | 1 万 | 100 万 |
| 活跃会话 | 500 | 2,000 |
| 数据库规模 | ≥10 GB | 约 100 GB |

数据库规模必须记录实际表数据与索引大小，不得通过无业务意义的填充字段凑容量。

## 9.5 资源预算

| 指标 | 正式门槛 |
|---|---:|
| 主库 CPU | 达标段 ≤70% |
| 主库 CPU 升档预警 | 持续 >60% |
| 数据库连接占用 | ≤70% |
| 应用容器内存 | ≤70% |
| Redis 缓存、会话容量 | 各自 ≤70% |
| 慢查询持续超时 | 0 |
| 数据库事务泄漏 | 0 |
| 无解释的连接增长 | 0 |
| 事件循环延迟 P99 | 建议 ≤100 ms |
| 受控长连接丢失 | 0 |
| 资源超限后无界排队 | 0 |

连接预算按实际部署计算：

```text
连接预算 =
Σ（实例数 × 各进程数量 × 每进程持有连接上限）
+ 独立任务连接
+ 生命周期及迁移连接
+ 运维保留连接
```

遵循仓内标准：

```text
max_connections ≥ max(200, 向上取整(连接预算 × 1.5))
```

安装新插件前重新计算连接预算。超过安全水位必须拒绝激活并给出明确原因。

## 9.6 流式隔离验收

在正式 300 路流式并发下，同时运行 750 RPS 业务流量。

分别模拟：

- 正常上游。
- 慢上游。
- 读取缓慢客户端。
- 上游超时。
- 客户端主动断线。
- 高并发取消。
- 插件停用。
- 流式 Worker 排空。

通过标准：

- 普通业务满足既定 P95/P99。
- 普通业务 P95 相对无流式基线劣化 ≤10%，作为测量误差与容量复核界限。
- SSE 心跳间隔 ≤15 秒。
- 受控上游首个有效响应超时建议 30 秒。
- 超出并发限制返回 429 和明确重试提示。
- 未释放会话、连接、配额租约为零。

### 9.7 前端性能

| 指标 | 建议门槛 |
|---|---:|
| 新增插件首屏入口增量 | 每插件 ≤5 KiB gzip |
| 停用插件页面代码执行 | 0 |
| 初次登录后首屏可操作 | P95 ≤2.5 秒 |
| 已缓存后台页面切换 | P95 ≤500 ms |
| 插件菜单变化可见 | ≤5 秒 |
| 插件加载异常导致整站白屏 | 0 |
| 卸载后正式新制品的孤儿插件页面 | 0 |

环境基准固定浏览器版本、网络条件和客户端规格。

---

# 10. 第四关：开箱即用关

## 10.1 最终用户目标

普通使用者完成安装时只需要知道：

1. 自己准备使用的数据库。
2. 数据库连接信息。
3. 初始管理员信息。
4. 实际访问地址，能够可靠推导时自动填写。

系统自行完成：

- 环境检查。
- 数据库兼容性检查。
- 空库和既有安装状态判断。
- 密钥生成。
- 宿主建表。
- 初始数据生成。
- 权限及菜单挂载。
- 缓存初始化。
- 安装锁登记。
- 登录引导。

数据库必须已经由用户或部署方准备好，安装器不得擅自建库。

## 10.2 数字门槛

以下为本文建议的 1.0 使用体验目标。

| 指标 | 目标 |
|---|---:|
| 官方生产包安装推荐路径 | 1 条 |
| 手工修改源码 | 0 次 |
| 手工编写 SQL | 0 次 |
| 手工创建业务表 | 0 次 |
| 手工登记菜单 | 0 次 |
| 手工分配基础默认配置 | 0 次 |
| 手工制作密钥 | 0 次 |
| 安装前要求安装 SandAI | 0 |
| 安装前要求安装其他业务插件 | 0 |
| 发布包要求本机安装前端编译工具 | 0 |
| 核心安装向导 | ≤4 个主要步骤 |
| 数据库连接检查 | P95 ≤3 秒 |
| 空库自动初始化 | P95 ≤60 秒 |
| 完整安装至首次登录 | ≤5 分钟 |
| 源码态插件安装主操作 | 1 个 |
| 安装插件后手改宿主文件 | 0 |
| 启用插件后手工挂菜单 | 0 |
| 停用后重编前端 | 0 |
| 普通用户可理解的故障提示 | 100% 覆盖已知失败分类 |

上述时间从已准备好运行依赖、数据库和安装包开始计量，不包含下载安装包、数据库采购或外部网络等待。

## 10.3 新用户盲测

建议至少邀请五名未参与该功能开发的使用者。

| 用例 | 成功条件 |
|---|---|
| 首次安装 PG | 独立完成并登录 |
| 首次安装 MySQL | 独立完成并登录 |
| 数据库连接信息错误 | 看懂错误并自行修正 |
| 重复访问安装页面 | 系统明确阻止重复初始化 |
| 安装通用插件 | 自动建表、挂菜单、完成启用 |
| MySQL 查看 SandAI | 明白不兼容原因和处理方法 |
| 停用插件 | 菜单隐藏、功能不可访问 |
| 卸载后重装 | 确认数据仍然存在 |
| 缺少插件文件 | 看懂异常及恢复方式 |
| 查看升级结果 | 能确认当前版本与实际执行结果 |

目标：

- 核心安装任务五人全部完成。
- 全部任务首轮独立完成率 ≥90%。
- 经产品修复复测后关键任务完成率达到 100%。
- 不得依赖开发人员现场给出隐藏命令或数据库修复步骤。

## 10.4 四个插件联装验收

测试组合：

```text
sand-ai
sand-workflow
sand-spatial
sand-oa
```

前三个外围业务插件尚无对应真实发行版时，可以先使用同结构探针验证框架能力。

验收报告必须区分：

- 真实业务插件。
- 通用测试插件。
- 仅验证扩展点的占位件。

不得将占位插件测试写成四个业务产品均已交付。

---

# 11. 测试执行及判定规范

## 11.1 执行轮次

每项正式吞吐测试：

1. 环境自检。
2. 数据规模复核。
3. 预热。
4. 固定并发测试。
5. 固定到达率测试。
6. 峰值测试。
7. 故障演练。
8. 浸泡测试。
9. 结果复核。
10. 数据与临时资源清理。

普通短基准至少独立执行三轮，报告中位数及最差轮次。

发布门槛要求三轮全部满足关键红线。不得通过平均值掩盖单轮严重失败。

## 11.2 负载生成要求

- 固定到达率与固定并发分开。
- 记录客户端实际发出请求数。
- 记录计划负载与完成负载差异。
- 记录超时、网络异常、错误业务响应和非预期状态码。
- 不允许将失败请求从分位数和错误报告中静默删除。
- 正常业务负载与故障注入窗口分开统计。
- 不允许负载客户端自身成为未说明的瓶颈。

## 11.3 正式验收凭据

每次报告必须包含：

```text
宿主仓库及 commit
插件仓库及 commit
发行版本及签名摘要
安装包 SHA-256
数据库版本及拓扑
PHP / Webman / Workerman 版本
应用实例与 Worker 数量
CPU / 内存 / 磁盘 / 网络条件
数据规模
实际压测脚本及参数
原始请求统计
P50 / P95 / P99
RSS 曲线
数据库 CPU 与连接曲线
故障注入时间线
恢复时间
失败案例及复测结果
临时资源清理结果
```

仓内 `tools/bench/report.php` 目前已有 QPS、P50 和 P99 报告基础，须补 P95、按端点分类、实际吞吐、故障窗口及资源曲线。

---

# 第四部分　高标准设计覆盖与 1.0 减法

# 12. 仓内 54 项高标准覆盖表

以下逐项登记设计落点。这里的“纳入”表示列入施工和验证范围，不表示现有实现已经通过。

| 编号 | 1.0 落地要求 | 后续扩展方向 |
|---|---|---|
| D1 | 主从路由、强一致读走主、从库故障回主 | 多从库策略 |
| D2 | 连接预算、装配前复算、峰值 ≤70% | 异步连接池 |
| D3 | 保留分区及数据路由边界 | 分片和跨库迁移 |
| D4 | 可预见表 int 自增，持续增长表雪花 bigint，API 字符串 | 节点规模扩展 |
| D5 | 同库事务、跨库 outbox、幂等回执 | 多服务补偿 |
| D6 | 慢查询阈值及大表受控变更 | 自动分析 |
| H1 | 两实例无状态及会话、任务、发布一致性 | 自动扩容 |
| H2 | 会话共享、Redis 故障明确返回 503 | 多区域会话能力 |
| H3 | 主备切换及 60 秒恢复目标 | 跨地域容灾 |
| H4 | live、ready 独立，装配错误不可就绪 | 组件级探针 |
| H5 | 连接排空及零失败滚动发布 | 自动部署编排 |
| A1 | 可靠任务认领、执行回执 | 独立 MQ |
| A2 | 有上限重试及退避 | 分类重试策略 |
| A3 | 失败任务可查询、可处置 | 完整死信管理 |
| A4 | 生命周期及 MCP 写入幂等 | 全接口通用幂等 |
| A5 | 数据库租约、迁移锁及明确加锁顺序 | 分资源并发调度 |
| A6 | 300/750/900 RPS，2,000 在线 | 更高容量分档 |
| A7 | 多进程角色隔离、连接与内存预算 | 新运行模型另行验证 |
| A8 | 背压、429、慢消费者隔离 | 自适应卸载 |
| C1 | 进程内不可变资源、共享缓存分层 | 更细粒度本地缓存 |
| C2 | 授权版本、失效事件及 TTL 兜底 | 专用事件总线 |
| C3 | 热点互斥重建、空值短缓存、过期抖动 | 更大规模穿透防护 |
| T1 | 共享限流、用户与端点维度 | 自适应限流 |
| T2 | 外部依赖超时及受控降级 | 通用熔断组件 |
| T3 | DB、HTTP、文件与任务明确超时 | 动态预算 |
| S1 | 本机及对象存储接口，插件文件独立归属 | 多供应商容灾 |
| S2 | 静态资源版本化、私有文件受控访问 | CDN 精细化 |
| X1 | 统一身份、RBAC、sudo、人机分离 | 细粒度策略 |
| X2 | 不可随意修改的追加审计、跨库回执 | 外部防篡改存储 |
| X3 | 自动生成密钥、密钥提供者、轮换 | KMS/Vault |
| X4 | TLS、密码安全哈希、敏感凭据保护 | 更多字段加密 |
| X5 | 安全日志留存、管理员双因素 | 自动合规报告 |
| O1 | 结构化日志及全过程请求标识 | 集中采集 |
| O2 | QPS、延迟、错误率、连接、RSS | 完整监控面板 |
| O3 | 请求及 DBAL 追踪接口预留 | OpenTelemetry |
| O4 | 阈值告警与发布冻结规则 | 外部告警通道 |
| M1 | 真实恢复点，RPO 5 分钟、RTO 1 小时演练 | 自动恢复 |
| M2 | 双可用区部署及故障方案 | 跨地域多活 |
| M3 | 兼容性升级及上一版制品回退 | 自动化发布控制 |
| M4 | 实例级滚动、明确版本确认 | 用户级灰度 |
| M5 | 大表在线变更、限速、暂停、恢复 | 自动影响分析 |
| E1 | 核心单租户，保留上下文隔离契约 | 独立多租户产品 |
| E2 | 插件命名空间、连接、契约、所有权隔离 | 进程级隔离 |
| E3 | 中文语言包及插件国际化 | 新语言包 |
| Q1 | 三数据库固定负载及原始证据 | 持续性能回归 |
| Q2 | 断库、断 Redis、杀进程、发布失败演练 | 自动故障注入平台 |
| Q3 | OpenAPI 唯一权威及生成物一致性 | 契约差异报告 |
| P1 | 裸吞吐与真实业务吞吐分开验证 | 更高负载档位 |
| P2 | 分端点 P50/P95/P99 | P99.9 |
| P3 | 核心通用流式能力，独立 AI 插件 300 路 | 双向实时通道 |
| P4 | 平滑重载、整实例滚动零失败 | 蓝绿发布 |
| P5 | Worker 五秒恢复与连续异常告警 | 健康度联动 |
| P6 | 24 小时 RSS、请求隔离及资源释放 | 自动泄漏定位 |
| G1 | 环境差异进 `.env`，固定默认进配置，运行开关有权威来源 | 配置中心 |

**设计覆盖为 54/54。实际能力通过数量须由后续逐项验收确定。**

---

# 13. 1.0 明确减法清单

高标准能力先完整登记，再按 1.0 的使用价值、工程风险和依赖条件做以下减法。

| 编号 | 高标准完整能力 | 1.0 保留 | 延后内容 | 理由 | 以后补的代价 |
|---|---|---|---|---|---|
| R01 | 任意插件动态前端加载 | 构建期集成与运行期开关 | 远程模块热加载 | 供应链及运行隔离成本高 | 中高，需要新加载协议 |
| R02 | 多插件并行安装 | 全局单飞 | 按插件并行 | 装配产物全局共享 | 中，需要独立计划合并 |
| R03 | 全自动 MySQL DDL 回滚 | 开放意图、结构核验、人工恢复 | 自动补偿编排 | 无法保证通用逆操作安全 | 高，需受限声明式变更模型 |
| R04 | 网页一键清理业务数据 | 独立维护清理 | 网页清理 | 误删风险高 | 中，需完整批准与恢复体系 |
| R05 | 插件导出后自动删除 | 保留数据及独立清理 | 插件通用导出编排 | 数据语义由插件决定 | 中，增加导出契约 |
| R06 | 运行实例在线安装业务代码 | 构建环境操作及生产整包发布 | 生产在线安装 | 与生产边界冲突 | 不建议补回 |
| R07 | 插件进程级强隔离 | 签名、来源、代码审查、最小数据库权限 | 强沙箱 | Webman 同进程模型限制 | 高，需独立执行宿主 |
| R08 | 正式 Packagist 多模式全面覆盖 | 统一路径及本地模式 | 未正式发包时的 V 模式真实安装 | 受目录铁律约束 | 正式发包后增加完整验收 |
| R09 | AI 向量知识库 | 现有文本检索 | 向量检索与高级索引 | 当前缺完整实现 | 中，需迁移、索引与召回验证 |
| R10 | 独立自定义 AI 进程编排 | 通用流式运行契约及按实测配置的流式进程 | 任意插件进程扩展 | 首版必须控制进程数量 | 中，需扩展装配器 |
| R11 | 通用分布式事务 | 同库事务及跨库 outbox | XA、通用 Saga | 首版没有强需求 | 高 |
| R12 | 自动分库分表 | 数据路由及分区接口 | 真实大规模分片 | 当前首期容量无此必要 | 高，主要是数据迁移 |
| R13 | 完整配置中心 | 配置分层与运行期开关 | Nacos、Apollo 等 | 单体部署足够 | 中 |
| R14 | 全链路 APM | 请求标识、关键指标、追踪入口 | 完整 OTel 平台 | 首期先保证可定位 | 中 |
| R15 | 全自动灰度和跨地域多活 | 双实例滚动与恢复演练 | 用户灰度、跨地域自动切换 | 运维复杂度高 | 高 |
| R16 | 全量多语言 | 中文及语言包机制 | 更多语言内容 | 不影响核心可用性 | 低 |
| R17 | P99.9 及持续性能云平台 | P50/P95/P99、正式长稳 | 更高分位及持续平台 | 首期样本及维护成本 | 低至中 |
| R18 | 一站式在线系统升级 | 真实版本与离线发布流程 | 未完成的在线更新能力 | 防止假进度和错误成功 | 中高 |

### 绝不允许削减

- PostgreSQL 15、17 和 MySQL 8.4 核心支持。
- SandAI 完整剥离。
- 数据库不兼容拦截。
- 已运行老实例的数据保护。
- 插件签名与执行权限。
- 开发期 CRUD MCP 及生产剔除。
- 生命周期状态机与迁移恢复。
- 高危操作二次验证。
- 开箱即用。
- 正式发布包验证。
- 真实生产部署与全站人工验收。

---

# 第五部分　最终施工拆包与排兵

# 14. 拆包原则

## 14.1 人员配置

### Neon 核心开发

承担会影响以下内容的关键代码：

- 数据库一致性。
- 迁移恢复及历史兼容。
- 生命周期状态机。
- 数据库锁与租约。
- 插件执行身份。
- 核心装配及配置路径。
- 生产高危授权。
- 核心发布与生成链。
- 生产资源治理。

### 云端免费 SWE

承担可以通过冻结契约独立验收的内容：

- 独立插件仓开发。
- 前端页面与组件。
- 插件脚手架。
- 自动化回归测试。
- 压测工程及报告。
- 文档。
- 宿主业务代码迁出。
- 历史数据核验工具的非破坏性部分。

高危代码由 Neon 定义并审查最终操作边界。SWE 可以编写外围测试和适配，不负责独立放宽核心安全策略。

---

## 14.2 零文件冲突规则

零冲突通过明确文件所有权与施工顺序实现。

1. 每个文件同一施工阶段只允许一个写入者。
2. 顶层 OpenAPI、生成器、双库迁移编号、发布脚本和 CI 文件实行唯一负责人制度。
3. 各包交付接口需求和测试，不自行修改其他包拥有的共享文件。
4. 新增测试目录按包号和实际模块归属明确分配。
5. 自动生成文件只能由指定的集成包统一生成。
6. 同一文件必须被多个阶段修改时，前包先完成合并并释放所有权，后包更新基线再接管。
7. 禁止各包自行修改依赖锁、全局豁免及门禁脚本来绕过集成问题。
8. 发布包验证、验收记录与源码修改分开登记。

以下以施工包编号作为依赖与验收依据。

---

# 15. 核心硬代码包

## N00　契约冻结与共享文件控制

**负责人：Neon**

**优先级：P0**

**前置：无**

独占范围：

```text
contract/openapi.yaml
contract/api-conventions.md
K/contract/kernel-api-surface.json
```

交付：

- 生命周期动作、状态及错误码。
- 插件运行清单。
- 二次验证契约。
- 插件清单结构。
- 路由、权限、错误码及扩展点命名。
- 运行时版本及装配代次协议。
- 历史迁移接管契约。
- API 兼容策略。

验收：

- 全部其他包可依据冻结 DTO、字段和接口开工。
- 现有能力与目标能力明确区分。
- 不提前删除现有 AI 运行契约，最终删除由集成阶段接管。

---

## N01　插件生命周期及对象所有权数据库结构

**负责人：Neon**

**优先级：P0**

**前置：N00**

独占范围：

```text
K/database/migrations/
K/database/migrations/mysql/
两套 schema-contract.json
数据库结构生成与校验相关修改
```

交付：

- 历史编号冻结。
- 插件状态迁移。
- 生命周期申请扩展。
- 对象所有权登记。
- 发布记录与恢复关联。
- 双库结构清单。
- 旧 `installed` 数据安全迁移。

验收：

- 三种数据库全新安装成功。
- 真实旧库升级成功。
- 结构清单完全匹配。
- 历史编号无复用。
- 测试环境升级、回退、再升级通过。

---

## N02　多命名空间迁移执行器

**负责人：Neon**

**优先级：P0**

**前置：N00，最终集成依赖 N01**

独占范围：

```text
S/Infra/Migration/
S/Infra/Db/Connection/NamedMigrationConnectionProvider.php
K/bin/migrate.php
```

交付：

- `MigrationTarget`。
- 命名空间级执行计划。
- 方言结构清单加载。
- 宿主与插件边界隔离。
- 数据库角色和身份核验。
- 退役编号支持。
- 插件 SQL 许可范围。
- MySQL 中断恢复。
- 升级、状态、诊断与结案统一。

验收：

- 三数据库同宿主多插件迁移测试。
- 独立命名连接验证。
- 第 N 条失败矩阵。
- 不允许跨命名空间操作。
- 不允许遗漏结构清单。

---

## N03　生命周期锁、租约与并发协议

**负责人：Neon**

**优先级：P0**

**前置：N00**

独占范围：

```text
S/Infra/Lock/
K/config/locks.php
新增生命周期执行权协调类
```

不修改 N02 拥有的 `MigrationLock.php`，通过冻结接口协作。

交付：

- 全局执行租约。
- 可靠续租。
- fencing 校验。
- 执行者接管。
- 执行器失联判断。
- 发布锁及锁顺序检查。

验收：

- 32 并发单飞。
- CLI 与网页竞争。
- 租约失效。
- 旧执行器恢复运行。
- 长 DDL 与租约同时发生。
- 无死锁、无重复生效。

---

## N04　KernelPaths 与 Webman 双模装配入口

**负责人：Neon**

**优先级：P0**

**前置：N00**

独占范围：

```text
S/Infra/KernelPaths.php
S/Infra/BuildKind.php
新增 KernelLocationGuard
server/support/bootstrap.php
server/config/process.php
server/composer.json
server/composer.lock
```

交付：

- 单一内核路径解析。
- 主进程提前检测。
- 禁止双份内核。
- Webman 插件发现控制。
- 只读部署路径。
- 配置与运行资源边界。
- 正式发包模式适配接口。

验收：

- 本地模式完整启动。
- 缺失或重复内核正确报错。
- 不写 `vendor/`。
- 不写只读配置。
- 未发布代码不进入 Composer 安装路径。

---

## N05　契约生成与不可变 assembly

**负责人：Neon**

**优先级：P0**

**前置：N00、N04**

独占范围：

```text
S/Contract/Build/
S/Contract/GeneratedIntegrity.php
S/Contract/SourceHash.php
S/Bootstrap/ContractIntegrityGuard.php
tools/contract-build
新增 assembly 构建与发布类
```

交付：

- 严格插件集合收集。
- 路由、权限、错误码、MCP 及连接预算完整聚合。
- 静态插件调用器。
- 候选目录生成。
- 全量产物摘要。
- 版本切换与失败恢复。
- 旧机制扫描兜底移除。

验收：

- 生成中断不污染现役版本。
- 任意成员缺失或摘要异常不得激活。
- 插件声明冲突在发布前被阻止。
- 不修改第三方包源码。

---

## N06　签名包、兼容判定与供应链

**负责人：Neon**

**优先级：P0**

**前置：N00**

独占范围：

```text
S/Module/Package/PackageArchive.php
S/Module/Package/PluginPackageManifest.php
S/Module/Package/PackageSignature.php
S/Module/Package/PackageTrustStore.php
新增 PluginCompatibility 等校验类
```

交付：

- ZIP 标准载荷。
- 真实迁移声明。
- 数据库驱动及版本 requirements。
- 必选与可选扩展。
- 依赖版本与反向依赖。
- 保留命名空间及对象前缀检查。
- 包摘要、签名、SBOM、lockfile。
- 禁止未登记载荷。

验收：

- 不受支持数据库不得安装。
- 所有拒绝路径无插件运行副作用。
- 合规双库探针可通过。
- 合规 PG 专属插件可通过 PG 检查。

---

## N07　生命周期执行器与恢复系统

**负责人：Neon**

**优先级：P0**

**前置：N01、N02、N03、N05、N06**

独占范围：

```text
S/Module/Package/PackageExecutor.php
S/Module/Package/PackageJournal.php
S/Module/Package/PluginRegistry.php
S/Module/Package/DbalPluginRegistry.php
S/Module/Package/MemoryPluginRegistry.php
tools/package-ops
新增生命周期执行及恢复类
```

交付：

- 唯一执行器。
- 安装、升级、卸载。
- 启用、停用。
- 真实申请认领。
- 迁移与文件回执。
- 实际恢复。
- 保留数据重装。
- 受控独立清理编排。

验收：

- 全生命周期双库运行。
- 故障注入完整通过。
- CLI 与网页状态一致。
- 未确认的残留不得被报告为成功。

**这是整个冲刺的主要关键路径。**

---

## N08　插件执行权限、运行状态及流式身份

**负责人：Neon**

**优先级：P0**

**前置：N00、N04，最终接入 N05、N07**

独占范围：

```text
S/Application/Plugin/
S/Domain/Plugin/
S/Http/PluginHttpEntry.php
S/Http/BizKernel.php
S/Infra/Db/Connection/PluginExecutionScope.php
S/Infra/Db/Connection/PluginConnectionIdentity.php
S/Infra/Db/Connection/DeferredPluginRegistry.php
S/Bootstrap/ExecutionAssemblyGuard.php
S/Application/Stream/
S/Domain/Stream/
S/Infra/Stream/
K/config/stream.php
server/config/container.php
```

交付：

- 插件执行资格统一判定。
- 状态版本与缓存失效。
- 插件执行身份。
- 安全流式会话。
- 最小化插件 SDK。
- 宿主数据受控查询服务。
- 受控扩展点。

验收：

- 停用后新请求零放行。
- SSE 断线与授权变化正常处理。
- 不允许插件直接使用原始宿主数据库权限。
- 多 Worker 身份与状态不泄漏。

---

## N09　网页通道、sudo 及真实申请服务

**负责人：Neon**

**优先级：P0**

**前置：N00、N01，最终接入 N06、N07、N08**

独占范围：

```text
S/Module/Package/PackageOps.php
S/Module/Package/PackageGate.php
S/Http/PackageController.php
S/Http/LifecycleController.php
S/Module/Lifecycle/
S/Http/HostReadController.php
S/Http/Middleware/CsrfMiddleware.php
K/config/process.php
新增高危批准及生命周期 Worker
```

交付：

- 删除模拟市场与模拟进度。
- GET 查询纯读取。
- 操作级二次验证。
- 内网及构建形态限制。
- 真实上传隔离与申请。
- 生命周期 Worker。
- 运行清单。
- 系统更新演示能力退役。

验收：

- 未授权、撤权、过期、重复提交均有确定结果。
- 生产受限路由不可用。
- 网页只登记，由独立执行器完成业务操作。

---

## N10　宿主插件消费面与 SandAI 核心剥离

**负责人：Neon**

**优先级：P0**

**前置：N07、N08、S01、S02、S03、S04**

独占范围：

```text
S/Module/Menu/MenuService.php
S/Module/Dict/DictService.php
S/Infra/Audit/AuditModuleOptions.php
S/Infra/Plugin/ScheduleClaim.php
S/Domain/Ai/
S/Module/Ai/
S/Infra/Ai/
K/config/ai.php
K/resource/translations/zh_CN/error_detail.php
宿主 AI 专属测试与交叉测试
```

交付：

- 删除核心 AI 实现。
- 保留通用能力。
- 消除具名业务假设。
- 菜单、审计、字典、任务按运行状态过滤。
- 通用插件夹具替换。
- 开放稳定的插件使用路径。

验收：

- 核心 AI 源码残留为零。
- 纯核心所有基础业务正常。
- 独立插件仍能完整安装和运行。

本包不得单独提前合入 `main`，需与最终切换集成包配套。

---

## N11　发行、安全剔除与集成总包

**负责人：Neon**

**优先级：P0**

**前置：全部核心功能包及独立插件候选完成**

独占范围：

```text
tools/build-release.sh
tools/dev-only-paths.txt
tools/strip-dev.php
tools/check-dev-refs.php
tools/pre-merge.sh
.github/workflows/
最终契约源修改及全部生成产物
```

N00 和 N05 完成后移交共享生成文件所有权。

交付：

- 最终删除宿主 AI 契约。
- 统一重建生成物。
- 开发 CRUD MCP 生产剔除。
- 生产安装及演示执行入口剔除。
- 纯核心制品与组合制品。
- 三数据库 CI。
- 发行制品完整性检查。
- 版本及回滚验证。

验收：

- 静态、编译构建、自动化测试三关全部通过。
- 实际下载或取用的发布候选通过零残留检查。
- 真实安装路径通过。
- 不存在允许带病发布的临时豁免。

---

## N12　生产稳定性与剩余基础能力收口

**负责人：Neon**

**优先级：P0/P1**

**前置：N00，可与前期工作并行**

独占范围：

```text
未由 N02/N03/N08 占用的数据库连接治理代码
S/Infra/Runtime/
S/Infra/Observability/
既有健康检查与运行预算模块
S/Module/Setup/
宿主初始化及只读环境适配
```

交付：

- 真实连接断开恢复。
- 主从切换、连接预算、超时及事务断言。
- Worker 资源和运行状态指标。
- 只读部署初始化。
- 安装向导补缺。
- 54 项基线中经实测确认的宿主基础能力缺口。

涉及已被其他包占有的文件，必须由原文件负责人接收修复项，禁止交叉直接修改。

---

# 16. 云端免费 SWE 并行施工包

## S01　SandAI 独立仓后端

**负责人：云端 SWE**

**前置：N00**

独占范围：

```text
独立 sand-ai 仓：
src/Domain/
src/Module/
src/Infra/
src/Contract/
config/
contract/
resource/
```

交付：

- 原 101 个 PHP 文件对应的独立实现。
- 四类业务插件接入契约。
- 新路由域和 16 条权限映射。
- AI 工具与宿主 SDK 适配。
- 不再直接访问宿主原始数据表。
- PG 专属能力。

条件：

- 迁移及运行身份设计由 Neon 审定。
- 不修改宿主核心源码。

---

## S02　SandAI 独立仓前端

**负责人：云端 SWE**

**前置：N00**

独占范围：

```text
独立 sand-ai 仓：
plugin-web/sand-ai/
```

交付：

- 对话工作台。
- 知识库。
- 模型供应商。
- A2UI。
- API 客户端。
- 国际化。
- 工作台贡献及卡片扩展。

验收：

- 所有路由固定在 `/plugin/sand-ai/`。
- 无宿主 AI 页面依赖。
- 授权不足、停用、SSE 异常均能正常处理。

---

## S03　SandAI 独立迁移与历史数据核验

**负责人：云端 SWE 编写，Neon 审定**

**前置：N00、N02 的迁移契约**

独占范围：

```text
独立 sand-ai 仓：
database/migrations/
tests/Migration/

独立历史接管工具的只读核验部分
```

交付：

- PostgreSQL 插件迁移序列。
- 插件结构清单。
- 原 26 份迁移映射。
- 12 张表核验。
- 行数、摘要、引用及权限检查。
- PG15、PG17 测试。

破坏性接管、所有权转移和账本写入由 Neon 核心维护流程负责。

---

## S04　SandAI 独立仓测试及发行工程

**负责人：云端 SWE**

**前置：N00，可先搭测试体系**

独占范围：

```text
独立 sand-ai 仓：
tests/（不含 S03 目录）
e2e/
.github/
发行工具
manifest.json
README.md
LICENSE
依赖锁与 SBOM
```

交付：

- 现有 AI 单元、集成、契约及端到端测试迁移。
- 独立插件 ZIP 打包。
- 签名接口接入。
- 兼容矩阵。
- 干净宿主安装。
- 真实旧版升级。
- 插件卸载及重装。

正式签名和公开发布仍需相应授权。

---

## S05　宿主前端插件管理页面

**负责人：云端 SWE**

**前置：N00**

独占范围：

```text
admin-web/src/pages/system/plugins/
admin-web/src/api/v1/plugins.ts
插件管理专属语言包
插件管理专属组件与测试
```

交付：

- 真实市场。
- 数据库支持标签。
- 不兼容原因。
- 安装并启用。
- 进度和失败恢复。
- 启停及卸载。
- 文件缺失和装配异常。
- 历史数据保留提示。
- 编译态入口限制。

页面禁止实现本地模拟成功逻辑。

---

## S06　宿主前端插件收集及运行注册

**负责人：云端 SWE**

**前置：N00**

独占范围：

```text
admin-web/scripts/collect-plugin-pages.mjs
admin-web/src/plugins/
admin-web/src/pages/plugin/
新增插件运行清单 Hook
新增通用 PluginSlot 组件
```

交付：

- 候选目录构建。
- 受管清单。
- 孤儿页面处理。
- 模块懒加载。
- 版本匹配。
- 失效刷新。
- 插件模块错误边界。
- 通用工作台、设置、个人中心扩展组件。

不得擅自清除未受管开发目录。

---

## S07　宿主前端 AI 清退与工作台通用化

**负责人：云端 SWE**

**前置：S02 具备完整迁移候选，N00 已冻结**

独占范围：

```text
admin-web/src/pages/ai/
admin-web/src/pages/system/ai-providers/
admin-web/src/components/a2ui/
admin-web/src/pages/shell/workbench/
admin-web/src/api/v1/{ai,aiProviders,knowledge}.ts
admin-web/src/routes/
admin-web/src/layouts/menuTree*
admin-web/src/mocks/
宿主 AI 相关语言包和测试
```

交付：

- 删除具名 AI 页面、路由、菜单和接口。
- 清除工作台 AI 硬编码。
- 用通用扩展组件接收贡献。
- 清除 AI mock 与独立测试入口。
- 保证零插件工作台完整可用。

与 N10、N11 同步切换。

---

## S08　通用插件脚手架及探针插件

**负责人：云端 SWE**

**前置：N00、N06 清单格式冻结**

独占范围：

```text
tools/plugin-templates/
tools/sand-plugin-init.php
tools/sand-plugin-check.php
tools/sand-plugin-scaffold-test.php
独立测试夹具目录
```

交付：

```text
sand-probe
sand-probe-pg
sand-probe-dependent
sand-probe-conflict
```

覆盖：

- 双库申明。
- 数据库不兼容。
- 依赖与反向依赖。
- 权限和路由冲突。
- 前端页面。
- 生命周期测试。
- 合法 ZIP 发行结构。
- `--with-ai` 可选契约。

不得让可选 AI 模板在未安装 `sand-ai` 时产生运行依赖。

---

## S09　生命周期黑盒集成测试

**负责人：云端 SWE**

**前置：N00**

独占范围：

```text
新增测试目录：
tests/acceptance/plugin-lifecycle/
```

交付：

- 三数据库生命周期矩阵。
- 并发抢锁。
- 幂等。
- CLI/网页一致性。
- 升级与恢复。
- 依赖阻断。
- 文件缺失。
- 保留数据重装。
- 清理误操作防护。

仅编写测试和验证支持，不直接修改核心执行器。

---

## S10　性能、长稳及故障演练工具

**负责人：云端 SWE**

**前置：无，可立即开工**

独占范围：

```text
tools/bench/
tools/accept-graceful-drain.php
tools/accept-kill9-selfheal.php
新增性能测试场景目录
```

交付：

- D/R 两档测试。
- 三种数据库报告。
- P50/P95/P99。
- 固定到达率与固定并发。
- RSS 与连接采集。
- 24 小时浸泡。
- reload 与实例滚动。
- 数据库、Redis 断连及恢复。
- 通用 SSE 与独立 AI 流式场景。
- 机器可判定的门槛报告。

测试脚本须实时展示阶段与实际进度，并保留原始失败状态。

---

## S11　核心纯净度与发行制品检查

**负责人：云端 SWE**

**前置：N00**

独占范围：

```text
tools/check-core-purity.php
新增发行制品检查脚本
新增独立纯净度测试目录
```

交付：

- 核心 SandAI 零残留扫描。
- 生成物检查。
- 生产开发 CRUD MCP 残留检查。
- 核心数据库对象清单检查。
- 前端资源与菜单检查。
- 双库空安装结果核对。

脚本完成后交 N11 接入统一门禁，不直接争抢 CI 文件。

---

## S12　开箱即用文档与安装验收

**负责人：云端 SWE**

**前置：N00**

独占范围：

```text
README.md
server/README.md
RELEASE-CHECKLIST.md
DEPLOYMENT.md
docs/ 下相关公开文档
独立新用户验收用例
```

交付：

- 纯核心最小安装路径。
- 已准备数据库要求。
- 默认端口 8791。
- 安装后行为。
- `.env` 与固定配置边界。
- 插件安装及启停。
- PG 专属插件提示。
- 历史实例接管说明。
- 生产只读部署及恢复。
- 旧 0.x 无效指引清退。

文档示例必须与最终实物一致，模拟操作明确标注。

---

## S13　开发 CRUD MCP 契约与生产剥离验证

**负责人：云端 SWE，Neon 安全复核**

**前置：N00**

独占范围：

```text
S/Infra/Mcp/Dev/
S/Infra/Mcp/Biz/
S/Application/Mcp/
S/Domain/Mcp/
S/Http/McpController.php
K/config/mcp.php
对应 MCP 测试目录
```

交付：

- 已有工具覆盖盘点。
- CRUD 业务能力缺口补齐。
- `BusinessCatalog` 与 OpenAPI 契约一致性。
- 三档操作权限。
- 真实开发态运行。
- 不安装 SandAI 正常工作。
- 生产剔除清单要求交 N11。

不自行修改全局 OpenAPI 或生产发布脚本。

---

## S14　使用者全路径与前端验收套件

**负责人：云端 SWE**

**前置：N00，最终执行依赖集成制品**

独占范围：

```text
admin-web/e2e/ 下新增通用验收用例
独立浏览器验收夹具
```

交付：

- 首次安装至登录。
- 登录、退出及会话失效。
- 普通用户权限。
- 管理员角色与数据范围。
- 插件市场、安装、启停、重装。
- 系统设置。
- 文件上传与下载。
- 任务进度。
- 零插件工作台。
- 多插件菜单。
- AI 独立插件流式交互。
- 已知错误的用户自恢复路径。

自动化覆盖完成后仍须进行真实生产全站人工验收。

---

## S15　市场目录及独立发行元数据

**负责人：云端 SWE**

**前置：N00、N06**

独占范围：

```text
catalog.json
新增 catalog 校验及兼容性测试
```

交付：

- 1.x 市场条目格式。
- 插件版本、数据库兼容及内核 API 范围。
- 可信来源及签名元数据。
- 历史目录条目兼容或退役方案。
- 不支持数据库时的可见且可理解提示。

正式条目只登记已真实发布、可下载、可核验的资产。不得填入虚构版本或占位摘要。

---

# 17. 全部施工包汇总

| 包号 | 内容 | 建议负责人 | 前置依赖 | 优先级 |
|---|---|---|---|---|
| N00 | 全局契约冻结 | Neon | 无 | P0 |
| N01 | 双库生命周期结构 | Neon | N00 | P0 |
| N02 | 多命名空间迁移 | Neon | N00，集成 N01 | P0 |
| N03 | 锁与租约 | Neon | N00 | P0 |
| N04 | KernelPaths 与宿主入口 | Neon | N00 | P0 |
| N05 | 契约及 assembly | Neon | N00、N04 | P0 |
| N06 | 包检查与兼容性 | Neon | N00 | P0 |
| N07 | 生命周期执行器 | Neon | N01、02、03、05、06 | P0 |
| N08 | 执行身份与运行时 | Neon | N00、04，集成 05、07 | P0 |
| N09 | 网页申请与 sudo | Neon | N00、01，集成 06、07、08 | P0 |
| N10 | 核心 AI 清退 | Neon | N07、08、S01–04 | P0 |
| N11 | 发行与集成总包 | Neon | 全部必要功能候选 | P0 |
| N12 | 生产基础能力收口 | Neon | N00 | P0/P1 |
| S01 | 独立 AI 后端 | SWE | N00 | P0 |
| S02 | 独立 AI 前端 | SWE | N00 | P0 |
| S03 | AI 迁移及数据核验 | SWE | N00、N02 契约 | P0 |
| S04 | AI 测试与发行工程 | SWE | N00，集成 S01–03 | P0 |
| S05 | 插件管理页面 | SWE | N00 | P0 |
| S06 | 前端注册与收集 | SWE | N00 | P0 |
| S07 | 前端 AI 清退 | SWE | S02 候选 | P0 |
| S08 | 脚手架与探针 | SWE | N00、N06 契约 | P0 |
| S09 | 生命周期黑盒测试 | SWE | N00 | P0 |
| S10 | 压测及故障工具 | SWE | 无 | P0 |
| S11 | 核心纯净度门禁 | SWE | N00 | P0 |
| S12 | 文档与安装验收 | SWE | N00 | P1 |
| S13 | CRUD MCP | SWE＋Neon 复核 | N00 | P0 |
| S14 | 全路径使用验收 | SWE | N00 | P0 |
| S15 | 市场目录 | SWE | N00、N06 | P1 |

合计：

| 分类 | 数量 |
|---|---:|
| Neon 核心施工包 | 13 |
| 云端免费 SWE 包 | 15 |
| **施工包总数** | **28** |

28 个包是任务和所有权划分，不代表必须同时申请 28 个执行实例。

---

# 18. 并行施工顺序

## 第一波：立即启动

```text
Neon
└── N00 全局契约冻结

云端 SWE
├── S10 压测及故障工具
├── S01 独立 AI 原始资产盘点
├── S02 独立 AI 前端资产盘点
└── S11 纯净度扫描器初版
```

此阶段可以按当前源码制作只读清单、测试计划和适配边界。未冻结接口的代码不得自行猜测最终契约。

## 第二波：核心地基与外围并行

```text
Neon
├── N01 数据库结构
├── N02 迁移执行器
├── N03 并发锁
├── N04 路径与宿主入口
├── N06 包与兼容性
└── N12 生产基础治理

云端 SWE
├── S01 独立 AI 后端
├── S02 独立 AI 前端
├── S03 AI 数据核验
├── S04 独立仓测试
├── S05 插件管理页
├── S06 前端收集与注册
├── S08 探针及脚手架
├── S09 生命周期黑盒
├── S12 文档
├── S13 CRUD MCP
├── S14 用户路径验收
└── S15 市场目录
```

## 第三波：关键链路合龙

```text
N04 → N05
N01 + N02 + N03 + N05 + N06 → N07
N05 + N07 → N08 最终接线
N06 + N07 + N08 → N09 最终接线
S01 + S02 + S03 → S04 独立发行候选
```

必须优先用通用双库探针验证，避免把 SandAI 自身业务问题与宿主框架问题混在一起。

## 第四波：SandAI 正式剥离

前置条件：

- 真实插件安装通过。
- 旧库接管通过。
- PG15、PG17 插件可运行。
- MySQL 能正确拒绝。
- SSE 已通过真实运行验证。
- 纯核心无插件能够正常启动。

随后：

```text
N10 核心后端 AI 清退
S07 核心前端 AI 清退
N01 最终历史迁移切换
N11 契约及发行物统一重建
```

上述包以同一集成候选完成切换。

禁止出现以下中间主干状态：

```text
核心已删除 AI
+
独立 AI 仍无法安装
```

## 第五波：四道关与真实发行

```text
S09 生命周期验收
S10 性能与长稳
S11 制品纯净度
S12 安装及文档
S14 全路径用户验收
S15 实际发行目录核对
N11 最终发布门禁
N12 性能及稳定问题修复
```

发现问题后直接回派原责任包，修复后重新执行受影响矩阵。

---

## 18.1 关键路径图

```mermaid
flowchart TD
    A[N00 契约冻结]
    A --> B[N01 双库结构]
    A --> C[N02 迁移器]
    A --> D[N03 生命周期锁]
    A --> E[N04 KernelPaths]
    A --> F[N06 签名与兼容]
    E --> G[N05 不可变装配]
    B --> H[N07 生命周期执行器]
    C --> H
    D --> H
    F --> H
    G --> H
    H --> I[N08 运行权限与 SSE]
    I --> J[N09 网页申请与 sudo]
    A --> K[S01-S04 独立 SandAI]
    A --> L[S05-S08 前端与探针]
    H --> M[真实探针安装验收]
    J --> M
    L --> M
    M --> N[N10 核心后端清退]
    K --> N
    K --> O[S07 前端清退]
    N --> P[N11 最终制品]
    O --> P
    A --> Q[N12 运行治理]
    Q --> P
    P --> R[四道关验收]
    R --> T[真实生产部署]
    T --> U[全站人工验收]
    U --> V[1.x 100% 收口]
```

---

# 19. 共享文件所有权总表

这是并行施工的强制约束。

| 共享资源 | 唯一写入包 |
|---|---|
| 根 OpenAPI 与 API 规范 | N00，冻结后移交 N11 |
| 宿主双库迁移及编号 | N01 |
| 两套宿主结构清单 | N01 |
| 迁移执行器及迁移锁 | N02 |
| 通用租约及资源登记 | N03 |
| 宿主 Composer 定义 | N04 |
| 宿主启动及 Webman 发现入口 | N04 |
| 契约生成器 | N05 |
| 安装包解析与验证 | N06 |
| 插件登记与生命周期执行器 | N07 |
| 插件执行身份及宿主容器 | N08 |
| 网页生命周期入口 | N09 |
| 后端核心 AI 清退 | N10 |
| 所有生成文件最终提交 | N11 |
| 发布与 CI 总门禁 | N11 |
| 宿主安装向导及运行治理 | N12 |
| 前端插件管理 | S05 |
| 前端插件注册机制 | S06 |
| 前端公共路由及工作台清退 | S07 |
| 插件脚手架 | S08 |
| 压测工具 | S10 |
| 纯净度独立脚本 | S11 |
| README、部署及新用户验收文档 | S12 |
| CRUD MCP 专属实现 | S13 |
| `catalog.json` | S15 |

其他包需要改动共享资源时，提交明确的契约增量需求，由拥有者完成。

---

# 20. 接近 100% 的最终合并与发布门禁

## 20.1 候选集成前

- [ ] 基线 commit 明确。
- [ ] 28 个施工包的文件所有权已确认。
- [ ] 公开接口已冻结。
- [ ] 数据库历史版本策略已批准。
- [ ] 未引入主仓业务插件源码。
- [ ] 旧实例迁移方案具备恢复路径。

## 20.2 合并前

- [ ] PHPStan 及仓内自定义检查通过。
- [ ] deptrac 通过。
- [ ] TypeScript 类型检查通过。
- [ ] ESLint 通过。
- [ ] 命名检查通过。
- [ ] OpenAPI 与生成物一致。
- [ ] 双库结构检查通过。
- [ ] 开发专用代码剥离检查通过。
- [ ] 生产包构建检查通过。
- [ ] 单元、契约、集成和生命周期测试通过。
- [ ] PostgreSQL 15、17、MySQL 8.4 全部通过。
- [ ] 新增及修改模块测试完整。
- [ ] 安全敏感路径获得独立审查。
- [ ] 无未解释基线增加或临时绕过。

## 20.3 发行前

- [ ] 第一关安全通过。
- [ ] 第二关稳定通过。
- [ ] 第三关高效通过。
- [ ] 第四关开箱即用通过。
- [ ] 历史实例接管演练通过。
- [ ] 核心纯净归档核对通过。
- [ ] 独立插件真实签名发行候选核对通过。
- [ ] 上一版签名制品及恢复点可用。
- [ ] 回退演练通过。
- [ ] 生产部署包不要求现场安装开发依赖。
- [ ] 正式发包功能仅在真实 Packagist 发行后标记已验证。

## 20.4 业务闭环

必须走通以下真实使用流程：

```text
取得生产制品
→ 使用既有数据库完成安装
→ 自动初始化
→ 首次登录
→ 使用全部核心管理能力
→ 查看插件
→ 在受控构建流程加入真实插件
→ 发布组合制品
→ 启用插件
→ 使用真实业务
→ 停用插件
→ 验证访问已撤销
→ 受控卸载并保留数据
→ 重装恢复数据
→ 实际升级旧版本
→ 故障恢复与回退
```

必须覆盖实际数据库结果、应用行为、用户可见结果以及制品版本。

---

# 21. 100% 收口判定与证据口径

本轮不能仅凭 28 个施工包开发完成宣告 100%。

正式判定采用以下五层证据。

| 层级 | 分子 | 分母 | 完成标准 |
|---|---|---|---|
| 实现 | 已完成且经审查的施工包 | 28 | 28/28 |
| 设计基线 | 已验证的设计标准条目 | 54 | 54/54 |
| 四道关 | 已通过正式门槛 | 4 | 4/4 |
| 数据库 | 独立通过的核心数据库环境 | 3 | 3/3 |
| 最终交付 | 实际部署、人工验收、回退验证等必要证据 | 冻结后的验收项总数 | 全部通过 |

额外约束：

- P0 未完成数量必须为零。
- 不得以平均百分比掩盖单项安全失败。
- 未验证项目不得计入已通过。
- 暂缓项目必须明确属于已批准减法清单。
- 脚手架成功不代表真实插件安装成功。
- 构建通过不代表生产部署成功。
- 部署成功不代表普通使用者验收通过。

本轮已完成的是设计审计及施工拆包，未产生可用于计算上述实际开发或交付进度的新测试证据。

---

# 第六部分　老板最终拍板事项

# 22. 只保留五项决策

| 编号 | 决策 | 推荐默认值 | 理由 |
|---|---|---|---|
| D01 | 如何处理已执行的宿主 AI 迁移历史 | **采用方案 C，冻结 0015–0040，宿主从 0041 继续，独立接管工具处理老实例** | 防止历史编号复用、账本失真和旧数据损失 |
| D02 | 插件标准发行目录与命名空间 | **源码沿用现有 `src/`、`plugin-web/<app>/`，ZIP 使用 `plugin/<app>/` 载荷，命名空间沿用 `plugin\...`** | 改动最少，与现有检查工具结合最直接 |
| D03 | 卸载及销毁边界 | **卸载永远保留数据，1.0 不开放网页清理，仅保留独立离线维护流程** | 最大限度消除误删和越权 |
| D04 | 正式 Packagist 模式进入 1.0 的程度 | **1.0 完成统一路径和本地正式交付，只有取得真实 Packagist 发布授权并发布后才执行 V 模式安装验收** | 严格遵循目录铁律 |
| D05 | 施工资源与发布门槛 | **批准 13 个 Neon 核心包、15 个 SWE 外围包，沿用正式 750 RPS、900 峰值、24 小时浸泡及四道关** | 将核心资源集中在迁移、安全和常驻进程一致性 |

其他问题均可按本文默认设计直接形成施工契约，无需继续拆成零散的老板决策。

---

# 23. 首席架构与安全审计最终意见

**最终审核结论：有条件通过。**

Fable 主设计稿可以作为模块一基础设计保留。本文补齐的 17 项 P0、20 项 P1、9 项 P2、54 项设计基线、四道关及 28 个施工包共同构成后续施工依据。

建议首先申请 Neon 投入以下六个核心方向：

1. **N00**　冻结公开契约。
2. **N01**　生命周期与数据所有权结构。
3. **N02**　插件迁移及历史兼容。
4. **N03**　生命周期锁与恢复权。
5. **N04**　KernelPaths 与 Webman 装配。
6. **N06**　安装包、签名与兼容性。

与此同时，云端 SWE 可以开展独立 SandAI 迁出、前端管理、通用探针、测试、压测和文档工程。

**首个真正的技术里程碑应当是一个具备真实迁移和前端页面的双库通用插件，在三个数据库环境走完整生命周期，并通过中断恢复。**

该里程碑通过后，再完成真实 `sand-ai` 接管及核心清退，可以显著减少框架和业务插件相互干扰造成的返工。

---

## 本轮审计执行记录

| 项目 | 实际结果 |
|---|---|
| Fable 全文审阅 | 已完成，使用本次消息附带全文 |
| 当前源码交叉核验 | 已完成 |
| 数据库及常驻进程机制核验 | 已完成静态核验，并参考官方技术文档 |
| 性能成绩 | 未实测，本文数字为验收目标 |
| 仓库文件修改 | 无 |
| 安装、数据库迁移 | 未执行 |
| 构建及自动化测试 | 未执行 |
| 提交、推送、部署 | 未执行 |
| 生产及全站人工验收 | 未执行 |
| 主 Agent | `gpt-6.3-astra` |
| 推理档位 | `high` |
| Provider | `openai` |
| 模型证据 | 当前线程 `thread_settings_applied` |
| 子 Agent | 未使用 |


=== RUN COMPLETE ===
