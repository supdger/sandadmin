# 第二步 8 张大块改动单 Sol 集中审放结果

- 已通过 Sol 审计并实际合入主干：无
- 通过但暂未合入（待 rebase 或 CI 补绿）：无
- Sol 原始推荐合并顺序：NONE
- 本次仅调用 1 次 ChatGPT CLI Sol（gpt-6.2-sol，read-only），未动 Opus/Fable，未占 Devin Local 额度。

---

## 总结（大白话，3-5句）

8 张改动单，0 张通过，8 张打回。#172 的三套数据库集成都失败了，其余 7 张虽然 CI 全绿，仍有明确的契约缺口或触碰了冻结文件。最严重的风险是迁移做了一半却无法可靠恢复、发号在缺少可信见证时仍可启用，以及大表变更依据未经实库核验的数据获得通过。后续先处理冻结文件冲突，再由免费 SWE 修好迁移和安全连接底座，随后用同一组候选版本复跑双库和故障用例。

## 逐张结论

- PR #167: REJECT | `0008` 的双库表结构偏离定稿，空闲节点可以带删除标记，回退也缺少永久行保护。
- PR #168: REJECT | 迁移意图和终态记账已接入，但执行期间缺少写主与持锁会话复核，并触碰 #95、#121 冻结文件。
- PR #169: REJECT | 连接缓存按归属分键，但插件调用者身份未经绑定，迁移 CLI 也偏离核心门禁并触碰冻结文件。
- PR #170: REJECT | 配好见证地址即可进入生产领取流程，缺少可信见证的启用门禁，并触碰 #121 冻结文件。
- PR #171: REJECT | 存量切换只校验证据字符串格式，默认兼容模式改变已有 MySQL 发号行为，并触碰 #121 冻结文件。
- PR #172: REJECT | PG15、PG17、MySQL 8.4 均有实质性失败，预热激活和事务内 fencing 也有缺口。
- PR #173: REJECT | CI 未验证真实 TLS 拒绝路径，迁移入口仍缺隔离测试 down 门禁，并触碰 #95、#121 冻结文件。
- PR #174: REJECT | 在线预检仍可在物理目标和容量未经核验时通过，外键折叠遗漏关键变更，并触碰 #95 冻结文件。

MERGE_ORDER: NONE

## 审查证据与红线

- 按两份定稿契约、8 份 PR 元数据和候选差异作裁决。#168 的采集文件被截断，我用本地同分支提交 `8694a32d803d` 补齐。前 350,000 字节的 SHA-256、可见 Git 对象指纹、30 个变更文件及 `+104607/-439` 均吻合。CI 结论来自任务快照，本轮未重跑。 [核心契约](/Users/supdger/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md) · [剩余契约](/Users/supdger/agent-work/assistant/sol-step2-remaining-contract-1207/step2-remaining-contract.md) · [#168 快照](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-168.meta.txt)
- 用冻结 PR 的留存文件清单逐一比对。#168、#169、#170、#171、#173、#174 与 #95 或 #121 有实际文件交集。与 #147、#148、#149 的留存清单无交集，候选差异中也未见 `pet_retail`、进销存、旧 `sand-package` 源码或封存的 `0001–0007` SQL 被修改。#171 的 `PackageOps.php` 是宿主实现，其红线来自 #121 的文件交集。 [#95 冻结差异](/Users/supdger/agent-work/assistant/goal-stale-prs-1202/evidence/pr95.diff) · [#121 冻结差异](/Users/supdger/agent-work/assistant/goal-stale-prs-1202/evidence/pr121.diff) · [#147](/Users/supdger/agent-work/assistant/verify-148-1202/pr147.json) · [#148](/Users/supdger/agent-work/assistant/verify-148-1202/pr148.json) · [#149](/Users/supdger/agent-work/assistant/verify-148-1202/pr149.json)
- 七张 PR 各有 16 项检查通过。#172 为 10 项通过、6 项失败，三种数据库各失败两次。快照提供检查结论，缺少失败任务的完整日志，因此无法确认这 6 项失败的根因。 [#172 CI 快照](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-172.meta.txt)

## 详细发现与免费 SWE 整改

### PR #167 · `0008` 节点表与 B2 草案

- **阻断｜核心契约 §3.2。** 两库 up 都用 `CREATE TABLE IF NOT EXISTS`，同名异构表可能被保留。两库 `owner_id` 都是 `varchar(64)`，未要求占用者恰好 32 字符。`delete_time IS NULL` 只在占用分支生效，空闲永久行可带删除标记。MySQL 的 `id/node_id` 还是 unsigned，两库 `create_time` 仍有默认值，PG 字符键缺少指定排序规则。`IdNodeMigrationTest` 还把 `IF NOT EXISTS` 固定成成功断言。 [双库 up/down 差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-167.diff:1) · [测试差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-167.diff:1034)
- **整改。** 按定稿重写两库 `0008` 和测试。保留契约指定的 down SQL 形状，由统一执行器硬验证目标是隔离测试库、消费者已停、表内零行。登记过的节点即使已释放也必须挡住 down。B2 接口草案可拆开，与 #169 统一接口后独立复核。 [接口草案差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-167.diff:126)

### PR #168 · 迁移器一致性与 down 门禁

- **已核实。** 正常 CLI 路径先写 `prepared` 和 `executing`，再执行迁移。终态结构核验后，主账本和意图在同一事务结案。MySQL `0007` 的换算和步骤回执同事务提交。普通 down 也有环境和实际目标双层检查。 [执行与结案实现](/Users/supdger/agent-work/assistant/goal-fix-pr168-migrator-1207b/sandadmin/server/src/Infra/Migration/MigrationRunner.php:477) · [down 白名单](/Users/supdger/agent-work/assistant/goal-fix-pr168-migrator-1207b/sandadmin/server/src/Infra/Migration/MigrationDownPolicy.php:75)
- **阻断｜核心契约 §§2.1、2.4、3.2。** `MigrationLock::assertOwnership()` 只在取锁流程里调用。Runner 在发送迁移 SQL 和结案前未复核原物理会话及锁，目标探测也未确认写主角色。MySQL 仅查到 `STRICT_TRANS_TABLES`，缺少对约束开关的确认。`0008` down 预检只查行数，没有验证发号消费者已停止。两份结构清单均止于 `0007`，叠加 #167 后，新执行器会因缺少 `0008` 清单拒绝升级。 [迁移锁](/Users/supdger/agent-work/assistant/goal-fix-pr168-migrator-1207b/sandadmin/server/src/Infra/Migration/MigrationLock.php:56) · [down 预检](/Users/supdger/agent-work/assistant/goal-fix-pr168-migrator-1207b/sandadmin/server/src/Infra/Migration/MigrationRunner.php:679) · [会话检查](/Users/supdger/agent-work/assistant/goal-fix-pr168-migrator-1207b/sandadmin/server/src/Infra/Migration/MigrationRunner.php:1174)
- **整改。** 在 `MigrationRunner`、`MigrationLock` 和连接提供者中绑定原始物理会话、写主及锁。先拒绝已有外层事务，再确认意图独立提交。补齐会话换代、锁丢失、提交结果未知和非空节点表拒绝用例。基于定稿 `0008` 补齐双库清单。`.github/workflows/merge-gates.yml` 命中 #95，`MigrationCommand.php` 命中 #121。工作流新增的参考库建删也应改为使用预先分配的隔离空库。 [工作流差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-168.diff:1)

### PR #169 · B2 统一连接入口

- **阻断｜归属与用途隔离。** `ConnectionRegistry::forPlugin()` 接受调用方传入的插件名，再按该名称取连接。它没有绑定由内核验证的调用者身份。登记按 `owner:name:usage` 分键，能隔离缓存槽，却无法证明调用方有权使用对应槽。配置解析只复核驱动，迁移提供者也没有核对登记摘要与建连后探测的物理目标。 [注册表差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-169.diff:869) · [迁移连接提供者](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-169.diff:1142)
- **阻断｜CLI 和冻结文件。** `MigrationCommand` 新读 `.env`、强制 `--connection` 或 `--dsn`，down 仅按 `prod/production` 拒绝。它缺少核心契约要求的隔离测试白名单和统一诊断、结案路径。#95 交集是 `merge-gates.yml`。#121 交集包括 `MigrationCommand`、`FileRuntime`、`BizKernel`、`TaskController`、公告／生命周期／通知三个 Runtime，以及 `TaskExecutor`、`TaskRuntime`、`TaskWorker`。 [CI 差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-169.diff:16) · [CLI 差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-169.diff:2203)
- **整改。** 用内核注入的身份限定插件连接，验证实际角色、物理目标和连接预算。在同一迁移 CLI 中接合命名解析、安全工厂和 #168 的门禁。旧连接类退役前，分别验收 HTTP、任务、文件、迁移和事务清理路径，并验证新增观测只计一次、日志不带 SQL 原文和参数。 [连接观测差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-169.diff:1279)

### PR #170 · 雪花节点租约与见证

- **阻断｜核心契约 §§3.4–3.8。** 领取路径已有 `reserve → 主库提交 → seal`，fixed/lease 也有独立校验。但 `IdGeneratorGuard` 选择模式后可直接装配 HTTPS 客户端并领取。候选缺少硬门禁来确认见证独立于业务库回档、旧主已隔离、号段可证实未使用。登记还先写主库永久行，再把证据送给见证端。见证拒绝时，本地永久行已经写入。 [启动与连接装配](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-170.diff:110) · [登记与恢复](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-170.diff:1369)
- **整改。** 保留测试替身，在 `IdGeneratorGuard` 对 fixed/lease 都实行生产默认停发。由见证先验证登记授权，再写主库永久行。恢复前验证隔离证据，修复后复读全部水位和归属，再开放新代次。登记库通过安全工厂验证真实 TLS、写主和超时。补上双库并发抢占、回档和旧 worker 晚到用例。`IdGeneratorGuard.php` 命中 #121，新增 TypePHP 豁免也需从当前差异撤出或走独立审定。 [TypePHP 豁免差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-170.diff:6090)

### PR #171 · 宿主发号与存量兼容

- **阻断｜剩余契约 §§4.3–4.4。** `LegacyIdPolicy` 接受格式正确的 `target/recovery/approval` 字符串，未验证它们是否绑定当前数据库、发行版、存量上界和旧 writer 排干记录。`compat` 默认分支还让已有 MySQL `UserExportFile::write()` 和 `UserService::issueSession()` 从显式雪花改用数据库默认取号。该变化会随默认配置生效。 [切换策略差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-171.diff:587) · [原有 writer 变更](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-171.diff:1112)
- **整改。** 在进程启动时装配同一不可变策略，验证与物理目标、发布版本和编号下界绑定的签核证据。`compat` 按 writer 保留既有方言行为，`task_run` 继续禁止统一切换。补验旧行、外键、幂等、主键冲突及切回默认取号时的序列安全。`PackageOps.php` 命中 #121，相关 writer 接线须按冻结边界处理。 [宿主安装写点差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-171.diff:1193)

### PR #172 · 缓存、固定后端锁与预热

- **CI 硬阻断。** PG15、PG17、MySQL 8.4 在快照中各失败两次。另有可直接确认的合并问题。该分支从 `0007` 跳到 `0009–0011`，而 `RemainingMigrationTest` 把回退边界写成 `0007`。最终与 `0008` 集成后须保留节点表，并按定稿边界复验。 [PG15 失败](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-172.meta.txt:7) · [回退测试差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-172.diff:4170)
- **阻断｜剩余契约 §§3.3–3.6。** 缓存与锁表已分离，Redis 重建锁未见自动转 DB。实际缺口在 DB 路径。`DatabaseLeaseLock::guard()` 仅比较 DBAL 对象，未确认事务正在进行，也未绑定物理会话代次。`prewarm()` 收受调用方传入的白名单条目，写激活行前未复读并验证全量键、摘要和有效期，也未在入口确认 Redis 健康。失败重跑同版本时，旧激活记录可以继续存在。 [锁核验差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-172.diff:2493) · [预热差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-172.diff:1329)
- **整改。** 先从 CI 日志定位三个库的实际失败，再在完整候选上验证 `0008→0011→0008→0011`。给 `0009` down 加空锁表和消费者停机门禁。将 fencing 绑定到同一物理主库及活跃事务，让预热仅消费签核的数据集，经全量验证后切换激活版本。补测 Redis 中断时零回源、零换锁后端，以及半批预热不可读。 [固定后端与清理差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-172.diff:1199)

### PR #173 · 安全连接与会话生命周期

- **阻断｜剩余契约 §§5.2–5.3。** `DatabaseTransport` 已加入 `verify-full` 默认、CA 校验和握手后的 TLS 状态查询。CI 改动只将数据库集成设为 `APP_ENV=test`，连接仍指向字面回环地址。新增测试覆盖配置、驱动选项和会话参数，未覆盖实际候选驱动连接错主机证书、错误 CA、过期证书及无 TLS 时拒绝的矩阵。`ProcessPdoStatement` 的代次检查也只覆盖 DBAL 包装层，直接 PDO 路径的 `SlowPdoStatement` 缺少同等作废检查。 [CI 差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-173.diff:1) · [声明与会话校验](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-173.diff:771) · [语句包装](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-173.diff:1471)
- **整改。** 用同一 PDO 构建补齐双库真实握手正负例，并验证重连后会话参数重设、旧语句作废、慢查询只记一次。迁移连接接入 #168 同一执行器和 down 白名单。`merge-gates.yml` 命中 #95，`MigrationCommand.php` 命中 #121，须先处理冻结冲突。 [迁移入口差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-173.diff:1822)

### PR #174 · 双库内容、外键和在线预检

- **阻断｜在线门禁。** 离线计划可依据计划自身填写的身份、结构摘要和验证标志返回 `PASS`。`--probe` 只比对 URL 拼出的身份，未验证服务端物理身份和实际结构摘要。探针在字节大小未知时，如果行数低于阈值，可以不报错继续。PG 已查询的分区汇总未用于在线阈值判定，MySQL 路径直接将分区汇总设为零。 [在线预检差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-174.diff:1669)
- **阻断｜外键与执行边界。** `dbgateApplyAlter()` 忽略删除主键、索引及改变可空性的部分动作，可能继续拿已删除的唯一键当外键目标。`pre-merge.sh` 仍保留 `mysql80` 和 `PRE_MERGE_SCHEMA_DIR` 直接执行目录 SQL 的路径，与剩余契约 §4.7 相冲突。该文件也命中 #95。 [外键解析差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-174.diff:2289) · [完整门禁入口](/Users/supdger/agent-work/assistant/goal-step2-line5-dualdb-gates-1207/repo/tools/pre-merge.sh:203)
- **整改。** `check-db-schema.php` 按版本正确折叠唯一键、可空性、字符集与排序规则，无法解析即失败。`check-db-change.php` 将离线格式校验与真实目标通过状态分开，身份、结构、总字节或分区容量无法证明即拒绝。先拆出可独立验收的静态门禁，保留外部在线 DDL 执行和记账阻断。 [门禁差异](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/prs/pr-174.diff:2712)

## 合并安全性与本轮状态

整改后的依赖顺序是先收口 **#168 的迁移协议与 #173 的安全工厂**，再用定稿 **#167 的 `0008`** 验双库清单和回退边界。**#169** 要在同一个 CLI 和连接工厂上接续，**#170** 依赖可信见证及 `0008`，**#171** 依赖 #170 的安全发号，**#172** 依赖 `0008` 和 `0009–0011` 的连续迁移。**#174** 可先拆出静态部分复验。改动单单独对旧 `main` 的绿灯不能覆盖这些组合。现有批处理脚本在合并前只复查单 PR 检查状态，未绑定审定 SHA 或组合候选。 [批处理脚本](/Users/supdger/agent-work/assistant/sol-audit-step2-batch-1207/run.sh)

本轮完成只读审查和裁决。源码修改、提交、合并、部署、数据库迁移和线上验证均为零。主 Agent 由当前线程记录证实为 `gpt-6.2-sol`，`high`，provider `openai`。子 Agent：未使用。


=== RUN COMPLETE ===
