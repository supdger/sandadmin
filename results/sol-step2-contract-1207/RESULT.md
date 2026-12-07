# RESULT — SandAdmin 1.x 第二步核心施工契约（2026-12-07）

迁移器契约的核心是：先落一条独立提交的执行意图，再在同一物理会话执行迁移，用结构清单核验真实结果，最后把主账本更新和意图结案放进同一事务；MySQL 中断后禁止靠同名对象或 `IF EXISTS` 猜状态，也禁止自动重放，只能诊断、恢复到可信边界或凭证据人工结案。雪花契约的核心是：节点号永久登记、固定配置和动态租用互斥、随机令牌加租约再加持久时间窗口上界共同防重；单靠业务库无法识别“数据库被恢复到旧备份”，所以契约定稿硬性引入独立于业务库回档边界的 witness 水位服务，没建好前生产固定/动态发号都不能启用。down 门禁比“只禁生产”更严：只有环境为 `test` 且目标命中 root 所有的隔离测试白名单时才允许 down，否则退出码 `6`。接下来可免费派 SWE-2.1 直接做 `0008` 机械 SQL、配置/DTO、纯算法、CLI 参数解析、测试夹具和文档；迁移状态机、租约并发、故障恢复、witness 协议和双库故障证据只允许按契约起草，必须独立复核后才能放行。

## 1. 交付物与完整性

| 文件 | 大小/行数 | SHA-256 | 说明 |
| --- | ---: | --- | --- |
| `/Users/supdger/agent-work/assistant/sol-step2-contract-1207/sol-contract-input.md` | 17,510 bytes / 175 行 | `d2078dbc87b833d98120b26edbee81473689c50bd17c1f519c36caf0e4898ddf` | 喂给 Sol 的唯一输入 |
| `/Users/supdger/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md` | 78,831 bytes / 632 个换行计行（末行无换行） | `c57843f134ebb613ce9e57b73a80dd5032de7eddcee1ca15d25463efb5f95e18` | 已定稿施工契约正文 |
| `/Users/supdger/agent-work/assistant/sol-step2-contract-1207/sol-contract-run.log` | 655,275 bytes / 8,741 行 | `adc9782c414813043ac2fd164625610ccdcbbe041ff6a9fdca2dab1161a553fd` | 完整运行日志，含一次模型启动前失败痕迹 |
| `/Users/supdger/agent-work/assistant/sol-step2-contract-1207/RESULT.md` | 本文件 | — | 汇总与后续施工边界 |

核对结果：

- 契约包含迁移器的账本/意图/自举、状态机、up/down 流程、CLI/status/diagnose、结构核验、幂等重入恢复矩阵、恢复点、生产 down 门禁、文件修改清单和必测回归用例。
- 契约包含 `0008_create_id_node` 双库 DDL、配置、固定/动态互斥、租约与独立水位状态机、时间窗口算法、停发/切主/回档恢复、类接口、文件修改清单和必测回归用例。
- 设计高标准清单 54 项（D/H/A/C/T/S/X/O/M/E/Q/P/G）全部有对应落点，无缺项。
- 未发现“尽量、适当、视情况、应该可以、后续再讨论”这类把关键取舍推回执行层的措辞。
- 契约明确这是施工契约，不是实现完成、不是已验证、不是上线授权。

## 2. Sol 调用与边界证据

- 基线：`supdger/sandadmin` `origin/main` = `bdbc790f1a97d5f80b944793f8e5d73a9e938595`。工作区使用 `git archive origin/main` 生成的 `sandadmin-origin-main/` 快照；`.agents` 是任务材料副本，不是业务仓库改动。
- 第一次 CLI 前置尝试在模型启动前被本机 trust 检查拒绝：`Not inside a trusted directory and --skip-git-repo-check was not specified`，`rc=1`，没有 session id、没有模型输出；这次不是有效模型调用，日志保留未隐瞒。
- 随后按 `codex exec --help` 增加 `--skip-git-repo-check` 后，只发生 1 次有效 Sol 调用：`model=gpt-6.2-sol`、`provider=openai`、`sandbox=read-only`、`reasoning effort=high`、session id `01a24ff7-c538-7132-8cb4-ca2732307eef`，最终 `SOL_RUN_EXIT rc=0`。
- 运行日志中 Sol 共执行 18 条本机命令，均为 `cat`、`wc`、`rg` 等只读读取/检索；没有执行写文件命令，没有 `psql`/`mysql` 连接命令，没有建库、迁移、联网或提交命令。
- 本任务没有修改真实仓库业务代码、没有建真实数据库、没有执行真实迁移、没有触碰 pet_retail/进销存或 #95/#121/#147/#148/#149。

## 3. 切片 1 关键施工规范摘录

权威全文见 `step2-core-contract.md` §2；以下是为后续免费施工准备的压缩版，不替代全文。

### 3.1 不变量

1. 业务迁移 SQL 或账本形状变更前，必须先有独立提交的执行意图；意图写入或提交结果不明时，本连接不得执行任何迁移 SQL。
2. 一个物理库同一时间只允许一条未结案意图；锁、SQL、目录探测和记账必须走同一非持久、禁自动重连的物理会话。
3. 主账本只有实际结构核验通过后才能记 `applied`/`rolled_back`；账本更新和意图结案必须同事务。
4. 半成品结构、未结案意图、目录/摘要失配、未知账本形状、目录元数据不可读时整批停止。
5. 不能用同名对象、`IF EXISTS`/`IF NOT EXISTS`、影响行数或日志证明迁移完成。
6. 生产和无法证实为隔离测试目标的环境硬禁 down，包括 down 意图结案。
7. 禁止旁路 DDL；MySQL `0007` 这种含数据换算的迁移必须额外绑定业务写入暂停和完成证据。

### 3.2 控制面与状态机

- 新增执行器基础设施表 `sand_system_migration_attempt`；它不是业务迁移版本，由迁移执行器在受控条件下自举/校验，避免把控制面本身塞进历史 `0001`。
- 尝试状态：`prepared → executing → sql_done → succeeded`，人工取消为 `aborted`；失败现场用开放尝试加错误码保存，不自动重放。
- PG 每个文件可在事务内执行并同事务记终态；MySQL 每步 DDL 隐式提交，必须持久化步进和结构证据，`0007` 的 DML 与计数回执要原子提交。
- 普通 `up/down` 遇开放尝试返回 `4`；只允许 `reconcile` 在复核目标、边界、摘要和证据后执行 `abort` 或 `finalize`，结案动作本身不执行业务迁移 SQL。

### 3.3 结构核验与恢复

- 每个迁移目录新增 `schema-contract.json`，记录受管对象、`0000..NNNN` 规范化结构、up/down 文件 SHA-256、步骤清单和期望 down 终态。
- 清单必须由获授权的干净 PG/MySQL 参考环境采集，运行时只读，不得从目标库“学习”期望值；缺条目、摘要不符或不认识语句类型都返回 `4`。
- MySQL 中间 DDL 后崩溃：禁止自动重放；只能恢复到原边界并提供独立证据，或从原恢复点恢复。
- MySQL 最后一步已提交但未记账：`0001–0006`、`0008` 可在完整后态和前置步骤证据齐全时显式 `finalize`；`0007` 还必须有四条 DML 的持久提交证据，完整结构不能代替缺失 DML 回执。
- 恢复点引用只是审计凭据，迁移器不执行备份/还原/PITR，也不能把格式校验当作可恢复证明。

### 3.4 CLI 与 down 门禁

- CLI 仍是 `php server/bin/migrate.php`：`up` 必填 `--recovery-point`；`down` 必填 `--recovery-point --to=NNNN`；`status` 只读；`diagnose` 可指定 attempt；`reconcile` 只处理人工结案或 legacy baseline 接管。
- 退出码：`0` 成功/一致，`1` 环境或基础设施错误，`2` 参数非法，`3` 锁明确被占用，`4` 不一致/开放尝试/结果未知，`5` 已知失败可确认保留，`6` down 门禁拒绝。
- down 建连前只接受规范化后唯一值 `test`；`prod`、`production`、空值、未知、`dev/local/staging` 全部拒绝。建连后还必须命中 `/etc/sandadmin/migration-test-targets.json` 的隔离测试白名单；该文件必须 root 所有、非软链、父目录不可被组/其他人写。

### 3.5 文件和测试落点

- 核心修改：`MigrationCommand.php`、`MigrationRunner.php`、`MigrationDialect.php`、`MigrationLedger.php`、`MigrationLock.php`、`MigrationCatalog.php`、`MigrationFile.php`、`LedgerConsistency.php`。
- 新增：`MigrationAttempt.php`、`MigrationJournal.php`、`MigrationSchema.php`、`MigrationDownPolicy.php`、`MigrationDownDeniedException.php`、双库 `schema-contract.json`、结构清单导出脚本和恢复/结构测试。
- 必测覆盖：连续版本与历史 down 例外、已发布 SQL 字节锁定、down 门禁先于连接、结构漂移按对象/属性报告、无意图零 DDL、恢复矩阵逐格、中断不重放、`0007` DML 回执原子性、只读 status、跨 `0002/0003` 无 down 的整批拒绝、双库 `0000→0008→0007→0003→0008` 循环。

## 4. 切片 4 关键施工规范摘录

权威全文见 `step2-core-contract.md` §3；以下同样只是施工导航。

### 4.1 不变量

1. ID 布局仍是 `41 ms + 13 node + 9 sequence`，纪元 `2026-01-01T00:00:00Z`，输出正的 signed 64 位整数字符串。
2. 同一发号域内一个 `node_id` 永久一行；两个占用可使用的编码毫秒区间绝不相交。
3. 窗口上界必须先由独立 witness 登记，再由主库提交，最后才交给发号器；释放和崩溃都不得降低上界。
4. 固定配置与动态租用互斥，禁止配置回退、切从库、本地补号、跨进程复制许可或旧 token 复活。
5. 永久行不能软删、不能清零水位、不能复用已封存节点；只有隔离测试的空表 down 可删除整表。

### 4.2 表结构和配置

- `sand_system_id_node` 字段：`id`、`node_id`、`deployment_key`、`allocation_mode`、`owner_id`、`lease_token`、`lease_expire_time`、`heartbeat_time`、`reserved_until_time`、审计三件套。
- `node_id` 唯一且 `0..8191`；`allocation_mode` 只允许 `fixed`/`lease`；`delete_time` 数据库强制为 `NULL`；活跃租约要求 owner、token、到期、心跳、非空上界同时存在。
- 两库 `id` 都是 signed `int` 自增，`node_id` 都是 signed `smallint`；这是契约明确拍板的局部决策，测试要锁住。
- 配置必填：`allocation_mode`、`domain_key`、`deployment_key`、`node_range`、`max_clock_backwards_ms`、`registry_url`、`witness_url`、witness mTLS 三文件；`fixed` 另必填 `node_id`，`lease` 下 `node_id` 必须为空。

### 4.3 witness 是硬依赖，不是可选项

契约明确说明：数据库可能连同租约表和上界一起被恢复到旧备份，单靠主库自身无法证明“当前水位是真的最新”。因此必须有一个独立 witness 端维护线性一致的域代次、目标身份、冻结状态和每节点 `confirmed/reserved` 水位，并且它的持久记录不得随业务数据库备份一起回档。

没有 witness 时，fake、适配器、状态机代码和测试仍然可以施工，但生产启用固定或动态发号都被阻断。witness 自己双主、重放旧副本或回档且不能证明完整水位时，也必须冻结整个发号域。

### 4.4 领取、续期、释放与恢复

- `acquire`：先读主库行和 witness 线性快照，确认身份、范围、归属、模式一致；事务外 `reserve` 新上界，事务内锁行并按旧 token/旧上界/到期状态条件写，主库提交和 witness `seal` 都确认成功后才创建本地许可。
- `renew/extend`：只允许本进程原 token 和原窗口；先预留更高上界，再按 owner/token/旧上界条件续租。确认前继续使用旧本地上界；提交或 seal 结果不明即熔断 token。
- `release`：先本地停发、取消续租，再按完整身份条件清空占用字段；结果未知也保持停发，交给到期回收。
- `expire/crash`：不删永久行，不清水位；后继节点从保存的排他上界开始，旧 worker 暂停后恢复也不能越过自己的上界。
- `recover`：先冻结并隔离旧主/旧 worker，再以 witness 的 `max(confirmed,reserved)` 恢复新主，只增不减；pending 也算已消耗上界。见证记录损毁且无法证明旧上界时，原号段永久封存。

### 4.5 时间窗口与停发

核心公式：

```text
B = 1_767_225_600_000
L = B + 2^41
首次占用：S = max(B, D, H 或 B)
         U = min(L, S + 10_000)
         E = D + 15_000
检查发号：只有 S <= a < U、B <= a < L 且许可仍有效才编码
```

每次发号都要检查许可；单次 `next()` 不偷偷做网络调用。小回拨可在阈值和 100ms 单次等待预算内等待，大回拨、时钟样本不合格、主库换代、会话变化、水位不一致、witness 冻结或恢复未知都必须停发。旧 token 不复活，恢复后必须新进程、新会话、新 token 重新领取。

### 4.6 文件和测试落点

- 新增双库 `0008_create_id_node.sql` 和 `.down.sql`。
- 修改：`SnowflakeConfig.php`、`SnowflakeGenerator.php`、`SnowflakeRuntime.php`、`IdGeneratorGuard.php`、`ReadinessChecker.php`、配置模板、文档和健康检查契约。
- 新增：`LeaseWindow.php`、`LeasedSnowflake.php`、`IdNodeRepository.php`、`IdNodeDialect.php`、`IdWindowWitness.php`、`HttpIdWindowWitness.php`、`IdNodeCommand.php`、`SnowflakeUnavailableException.php`、`server/bin/id-node.php`、fake witness 和双库租约集成测试。
- 必测覆盖：固定/动态互斥、节点布局与序列耗尽、等待后重新检查窗口、commit/seal 丢回复熔断 token、witness 认证和重放防护、跨进程同毫秒无重复、并发抢占与旧 token 零行、释放/崩溃后上界不降、同身份数据库回档冻结、切主后旧 worker 零发号、健康检查不因故障泄露恢复点或凭据。

## 5. 可直接排免费 SWE-2.1 的施工包

以下可以直接按契约施工，但仍需正常代码审查和测试，不等于绕过复核：

1. 已发布迁移字节锁定测试、`0008` 双库机械 SQL 和 down 文件草稿。
2. 配置解析、DTO、枚举/异常、纯雪花编码器、时间窗口算术、CLI 参数解析和输出格式。
3. 结构清单导出脚本壳、元数据查询/规范化器的可测试部件、单元测试 fake、双库集成夹具骨架。
4. 文档、`.env.example`、健康检查字段和静态契约更新。
5. 核心并发/恢复代码可以按契约起草，但迁移状态机、会话锁、结构核验、人工结案、租约条件写、witness 协议、时钟边界、恢复权限和故障证据都属于“施工后必须独立复核”。

## 6. 当前仍阻断真实运行的前置条件

1. 双库 `schema-contract.json` 必须由获授权的干净 PG 15+ / MySQL 8.4 LTS+ 参考库采集并逐项审定；本次只做契约，没有生成真实清单。
2. 隔离测试 down 白名单、专用角色、满足 TLS 和时间预算的测试目标还没有由部署侧配置；缺任一项只能跑无库验收。
3. witness 生产服务、mTLS 身份、线性持久、独立回档边界、切主隔离证明和恢复演练都不存在；因此生产固定/动态发号启用仍被阻断。
4. 迁移器修复和双库故障证据未通过前，不得把 `0008` 应用到真实目标，更不能把半成品节点表当作发号权威。

## 7. 最终判定

本次任务的目标已经达成：只发生 1 次有效 `gpt-6.2-sol` 只读调用，契约文件、输入和日志均已落盘，契约覆盖了老板要求的两项核心不变量及免费 SWE-2.1 施工边界。它是可施工设计基线，不是代码实现完成、不是测试通过、不是生产启用批准。后续应以 `/Users/supdger/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md` 为唯一契约来源拆分免费施工任务，并把 §4 的阻断项作为上线硬门槛。

=== RUN COMPLETE ===
