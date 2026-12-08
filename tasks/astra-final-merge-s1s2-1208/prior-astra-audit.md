# 第二步 8 张大块改动单 Astra 6.2 集中复审与审放结果

- 已通过 Astra 6.2 复审并实际合入主干：无
- 通过但暂未合入（待 rebase 或 CI 补绿）：无
- Astra 6.2 原始推荐合并顺序：NONE
- 本次仅调用 1 次 ChatGPT CLI Astra 6.2（gpt-6.2-astra，read-only），未动 Opus/Fable，未占 Devin Local 额度。

---

MERGE_ORDER: NONE

## 整体复审结论

**通过 0 张，打回 8 张。** #172 的 PG15、PG17、MySQL 8.4 检查均已转绿。当前唯一有红灯的是 #171，`pre-merge --fast` 有一次失败。其余七张各自全绿，仍有可定位的合入阻断。[#171 检查记录](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-171.meta.txt:4) · [#172 检查记录](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-172.meta.txt:4)  
三个直接影响合入结果的冲突是：同名 MySQL `0008` 有两种列宽，三份迁移器携带不同版本的结构清单，#171 的 CLI 发号调用与 #170 的参数类型不兼容。  
8 张完整候选均未改动 `pet_retail`、进销存、已下线旧 `sand-package` 或封存的 `0001–0007` SQL。数据库基线按 MySQL 8.4 LTS+、PostgreSQL 15+ 核对。首轮点名的 #95、#121 冻结文件仍有六张 PR 命中，与 #147–#149 的冻结清单无交集。  
#168、#169、#173 的采集脚本只保留前 350,000 字节。本轮用本地 Git 对象补齐，核对了补丁前缀、文件数、增删行数和共同基线 `bdbc790f`。以下裁决绑定逐单列出的提交；CI 引用所给快照，本轮未重跑数据库。[采集脚本](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/run.sh:17) · [首轮清单](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prior-sol-audit.md)

## 逐单裁决

### #167 · `0008` 节点表与 B2 草案 · 结论（REJECT）· `a9471bdd`

- **首轮核销。** 双库已移除 `CREATE TABLE IF NOT EXISTS`，占用时要求 `owner_id` 恰好 32 字符，所有行强制 `delete_time IS NULL`。时间默认值、MySQL unsigned、PG `"C"` 排序规则均已整改。永久行即使释放也会阻止 down，已有对应测试。[双库 DDL](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-167.diff:24) · [释放后回退测试](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-167.diff:841)
- **必须修复。** 定稿和 #172 要求 MySQL `id INT`、`node_id SMALLINT`，本单写成 `BIGINT/INT`，单测还明确要求 `BIGINT`。这也与 #171 编号表的 `signed_int_auto_increment` 不一致。须统一 SQL、编号表和断言。当前 Runner 的新增门禁只数行，须接入同时验证隔离测试库、消费者停机、永久行数为零的统一 down 路径。B2 草案的 `forPlugin(string)` 也须与 #169 的身份参数收口。[定稿 §3.2](/Users/supdger/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md:281) · [错误列宽](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-167.diff:89) · [错误断言](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-167.diff:1165) · [down 预检](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-167.diff:664)

### #168 · 迁移器与回退门禁 · 结论（REJECT）· `2a530113`

- **首轮核销。** Runner 已在执行 SQL 和终态提交前复核原会话、持锁关系与写主身份，拒绝已有外层事务，并在发送 SQL 前复读意图状态。MySQL 已查严格模式、自动提交、外键和唯一性开关。双库清单已到 `0008`，工作流也移除了原先直接建删参考库的命令。新增用例覆盖非空永久行、已连接的空闲消费者、会话或写主丢失及提交未知；其中故障注入用例与真实双库断线演练应分别记账。[会话保护]‌(https://github.com/supdger/sandadmin/blob/2a53011392183871f5b3ca64ea65d6a64a7136ba/server/src/Infra/Migration/MigrationRunner.php#L1388) · [故障注入测试](https://github.com/supdger/sandadmin/blob/2a53011392183871f5b3ca64ea65d6a64a7136ba/server/tests/Unit/Infra/Migration/MigrationRecoveryTest.php#L127)
- **必须修复。** `0008` 清单固化了 #167 的错误 MySQL 列宽。down 用一次连接数查询判断消费者已停；MySQL 低权限账号可能看不见其他账号的连接，查询结束后也仍可接入新消费者。须让停机隔离持续到回退结束，权限或隔离状态不可确认时拒绝，再验证其他账号及迟到连接。统一 SQL 后重采清单，并解决 #95 的 `merge-gates.yml`、#121 的 `MigrationCommand.php` 冻结交集。[消费者判断](https://github.com/supdger/sandadmin/blob/2a53011392183871f5b3ca64ea65d6a64a7136ba/server/src/Infra/Migration/MigrationRunner.php#L852) · [MySQL 候选](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-168.diff:233)

### #169 · B2 统一连接入口 · 结论（REJECT）· `cf139e5f`

- **首轮核销。** 命名迁移连接已有限额和关闭路径。CLI 已恢复常规连接参数、隔离测试 down 白名单、`diagnose/reconcile`，已移除首轮指出的 `.env` 加载问题。测试已覆盖连接槽、事务残留和重连，但读写槽使用同一数据库，不能据此核销真实角色隔离及 HTTP、任务、文件各入口的完整验收。[连接预算](https://github.com/supdger/sandadmin/blob/cf139e5fe490c8a1dbbb477fb2422f1549fc2247/server/src/Infra/Db/Connection/NamedMigrationConnectionProvider.php#L75) · [迁移 CLI](https://github.com/supdger/sandadmin/blob/cf139e5fe490c8a1dbbb477fb2422f1549fc2247/server/src/Infra/Migration/MigrationCommand.php#L53)
- **必须修复。** 身份签发 `begin()` 仍公开接受调用方传入的插件名和注册表，生产源码没有内核执行入口调用 `begin/leave`。克隆后的吊销已修，调用者身份仍未经内核证明。命名迁移虽查写主、库名和 schema，却未将实测服务器身份与登记值比对，同名库可落在另一台写主。须由内核入口签发和吊销身份，绑定真实目标及预期角色，再验各入口、观测只计一次和日志脱敏。本单还携带止于 `0007` 的清单和旧 Runner，须与 #168、#173 统一，并处理 #95 工作流及 #121 的迁移、文件、业务内核和任务等十处冻结入口。[身份签发](https://github.com/supdger/sandadmin/blob/cf139e5fe490c8a1dbbb477fb2422f1549fc2247/server/src/Infra/Db/Connection/PluginConnectionIdentity.php#L28) · [目标比对](https://github.com/supdger/sandadmin/blob/cf139e5fe490c8a1dbbb477fb2422f1549fc2247/server/src/Infra/Migration/MigrationCommand.php#L372)

### #170 · 雪花节点租约与见证 · 结论（REJECT）· `43543ff0`

- **首轮核销。** 生产 fixed/lease 均已增加见证准入，永久行登记改成见证先授权、本库再写。恢复先核隔离证据，复读全域归属、水位和空闲状态后才推进代次。登记连接也增加了 TLS、写主和超时检查。独立见证能否在业务库回档后保有可信水位，现有替身证据仍不足以核销。[生产准入](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-170.diff:197) · [登记与恢复](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-170.diff:1632)
- **必须修复。** 集成测试手建弱约束节点表，并直接插入校验和全零的 `0008/applied` 账本；“竞争 worker”用例顺序调用两次领取。须用正式迁移建立两库，在独立会话并发领取，验证回档、旧 worker 晚到、真实见证拒绝和登记连接 TLS 拒绝。#121 的 `IdGeneratorGuard.php` 仍被修改，新增 `ResidentStateRule` 豁免也须撤出或独立审定。[竞争用例](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-170.diff:4604) · [手造表与账本](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-170.diff:4749) · [规则豁免](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-170.diff:572)

### #171 · 宿主发号与存量兼容 · 结论（REJECT）· `b22ce3c0`

- **首轮核销。** `compat` 已恢复已有 MySQL writer 的显式雪花行为，`task_run` 继续禁止统一切换。启动策略已绑定物理目标、发行版、编号下界、writer 清单、排干文件摘要及实测水位。旧行、外键、幂等、主键冲突和切回默认取号已有回归用例。审批与停机引用的可信来源仍未在候选中得到验证。[策略绑定](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-171.diff:1042) · [排干证明](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-171.diff:1356)
- **必须修复。** CLI 取得数据库会话锁后直接挂载 `SnowflakeGenerator`，缺少 #170 的见证和持久窗口。#170 的 `mount()` 只接受 `LeasedSnowflake`，两份代码组合后该调用会触发 `TypeError`。须移除独立发号路径，让纯运维命令不占节点，仅在有许可交接的 writer 上启用发号。还须核验签核来源、处理 #121 的 `PackageOps.php` 和静态规则豁免，并在最终提交上查明快档失败原因、复跑至全绿。[CLI 调用](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-171.diff:795) · [#170 参数类型](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-170.diff:3928) · [失败检查](https://github.com/supdger/sandadmin/actions/runs/48057054536/job/147445169858)

### #172 · 缓存、固定后端锁与预热 · 结论（REJECT）· `0c95a637`

- **首轮核销。** 16 项检查全绿。已补双库 `0008`，回退测试已改为 `0008→0011→0008→0011` 并检查节点表保留。锁保护已验证活跃事务、物理会话代次和写主。预热入口已有 Redis 健康探测，重跑先撤激活，激活前复读本批载荷和有效期。本单 MySQL `0008` 的 `INT/SMALLINT` 符合定稿，与 #167、#168 同路径内容冲突。[正式列宽](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-172.diff:529) · [事务与会话](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-172.diff:2977) · [回退边界](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-172.diff:5081)
- **必须修复。** 白名单和候选均由调用方提供，实际载荷摘要未与签核摘要比较。同一版本先预热 A、B，再只预热 A，旧 B 仍可随新激活标记被读出。须从可信全量清单核对键、载荷、数量和字节，并让读取绑定已验批次。长批续租还须改为到期前执行。`0009` down 的空表检查已实现，消费者停机仍只有注释；测试夹具还会自行建删库。须改用预分配目标，在统一清单和执行器上补验活跃消费者、批次中断、同版本缩集、提交回包丢失及真实 Redis 停机时零回源、零换锁后端。[签核入口](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-172.diff:1785) · [激活读路径](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-172.diff:2241) · [down 门禁](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-172.diff:562) · [测试库处理](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-172.diff:5030)

### #173 · 安全连接与会话生命周期 · 结论（REJECT）· `c0600433`

- **首轮核销。** 已有真实 PDO 握手成功查询，以及错主机、错 CA、过期证书、无 TLS 四类拒绝用例。直接 PDO 的旧语句已补代次检查，也增加了重连后会话参数重设、PDO/DBAL 慢查询各计一次的测试。迁移 CLI 已接入 down 白名单和诊断结案。[TLS 用例](https://github.com/supdger/sandadmin/blob/c0600433652909f256283dc5d5dac6387a3a355d/server/tests/Integration/Infra/Db/DatabaseTlsTransportTest.php#L34) · [PDO 代次检查](https://github.com/supdger/sandadmin/blob/c0600433652909f256283dc5d5dac6387a3a355d/server/src/Infra/Db/SlowPdoStatement.php#L33)
- **必须修复。** TLS 夹具硬编码 `postgres:15`，PG17 作业里的 TLS 用例实际仍连 PG15。负例接受任意非空驱动或运行时异常，同一代理缺少正确证书成功对照，无法排除代理故障导致的假通过。须随矩阵选择实库版本，并断言拒绝发生在预期握手阶段。迁移器仍缺 #168 的执行期持锁复核，清单止于 `0007`；须统一 Runner、CLI 和清单，并处理 #95 工作流及 #121 `MigrationCommand.php` 冻结交集。[镜像选择](https://github.com/supdger/sandadmin/blob/c0600433652909f256283dc5d5dac6387a3a355d/server/tests/Support/TlsProxyHarness.php#L175) · [负例断言](https://github.com/supdger/sandadmin/blob/c0600433652909f256283dc5d5dac6387a3a355d/server/tests/Integration/Infra/Db/DatabaseTlsTransportTest.php#L70)

### #174 · 双库结构、外键和在线预检 · 结论（REJECT）· `b6bb9803`

- **首轮核销。** 探针已读取服务端物理身份及两库分区容量，容量未知会拒绝。静态门禁已处理删除主键、索引和可空性变化；`mysql80` 与直接执行目录 SQL 的旧入口已移除。外部在线 DDL 执行及记账仍保持阻断。[物理身份与容量](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-174.diff:2041) · [ALTER 折叠](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-174.diff:2970) · [旧入口移除](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-174.diff:3507)
- **必须修复。** 按文档只配置 `PRE_MERGE_DB` 运行 `--full` 时，脚本先决定是否加 `--probe`，随后才导出数据库 URL，导致正常入口只跑离线检查。内存复核还确认两项误判：坏计划提前退出时整体为失败，却输出 `target_verified=true`；MySQL 父子列同为 `varchar(20)`、字符集不同且未显式指定排序规则时，外键检查未报错。结构摘要还遗漏 FK 引用目标、动作和 CHECK 内容，PG 普通表容量未计全 TOAST。须先解析唯一目标，再强制完成实库探针；按实际执行结果出具核验状态，补齐结构、有效字符集及总容量比较，用真实分区和 TOAST 表验证阈值，并解决 #95 的 `tools/pre-merge.sh` 冻结交集。[入口顺序](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-174.diff:3442) · [核验状态](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-174.diff:2351) · [外键比较](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-174.diff:3139) · [结构摘要](/Users/supdger/agent-work/assistant/astra-reaudit-step2-1208/prs/pr-174.diff:2152)

本轮仅作只读审计，无文件修改、提交、合并、部署、数据库迁移或线上验证。主 Agent 实际记录为 `gpt-6.2-astra / high / openai`。子任务 `astra_medium__migrations`、`astra_medium__connections`、`astra_medium__ids`、`astra_medium__cache`、`astra_medium__gates` 各自请求与实际记录均为 `gpt-6-astra / medium`，`sol_high__candidate_scope` 请求与实际记录均为 `gpt-6.1-sol / high`，六项实际 provider 均为 `openai`。

=== AUDIT REPORT END ===
=== RUN COMPLETE ===
