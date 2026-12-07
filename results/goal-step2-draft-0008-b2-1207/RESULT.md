# 第二步 0008 节点表与 B2 连接注册表草案交付结果

大白话结论：ready PR 已开好且未合并：<https://github.com/supdger/sandadmin/pull/167>。交付的是 `0008_create_id_node` PostgreSQL/MySQL 成对迁移候选、B2 命名连接注册表接口草案、旧连接类退役清单和配套测试。作者没有手工建库、连库或执行真实迁移；仓库既有 CI 在一次性临时库跑过集成验证。当前 HEAD `17e7b62c06745e66c1434bc663476d76ec0585c8` 本地 fast 全绿、GitHub 三库集成全绿，独立 reviewer 最终 PASS。

## PR 与分支

- PR：<https://github.com/supdger/sandadmin/pull/167>
- 分支：`feat/step2-idnode-b2-draft-1207`
- HEAD：`17e7b62c06745e66c1434bc663476d76ec0585c8`
- 状态：OPEN、ready（非 draft）、未合并、MERGEABLE。
- 提交：`1c72e7c` 起草迁移与契约，`17e7b62` 对齐 0008 真库集成测试期望；第二次推送是普通 fast-forward，没有 force push。

## 交付内容

1. `0008_create_id_node` 双库候选：
   - `server/database/migrations/0008_create_id_node.sql/.down.sql`
   - `server/database/migrations/mysql/0008_create_id_node.sql/.down.sql`
   - 覆盖 Sol 审计条件：int 自增 `id`、`node_id` 唯一且 0-8191、`fixed`/`lease` 互斥、占用四元组整体存在或为空、32 字节 `lease_token`、`heartbeat_time < lease_expire_time`、占用时 `reserved_until_time` 非空且 `delete_time` 为空。
   - 注释明确节点行永久保留、禁止物理删除后重用节点号；down 只限未发号测试库或人工确认应急回退，生产不执行。

2. B2 命名连接注册表草案：
   - 新增 `server/src/Infra/Db/Connection/` 下接口、枚举和 readonly `ConnectionDefinition`。
   - 运行期连接与 CLI 迁移连接分离；迁移目标必须显式声明，未知/重复/跨归属访问不得静默回落。
   - 设计说明在 `server/docs/named-connection-registry-draft.md`，含配置映射、CLI 边界、账本/迁移锁归属、#139 保留条款、54 条设计标准逐项回答、旧 `FileConnection`/`TaskConnection`/`DbalConnection` 精确引用盘点和 0-7 步退役清单。本 PR 未删除仍在使用的旧类。

3. 测试更新：
   - 新增 `IdNodeMigrationTest`、`ConnectionRegistryDraftTest`。
   - 更新 `MysqlMigrationPairingTest` 到 8 组成对迁移，`BaselineHashTest` 覆盖 0008 down。
   - 更新 PG/MySQL readiness 与 MigrationRunner 集成期望：最新账本 `0008`，升级/回退/再升级覆盖 `sand_system_id_node` 建表、删表、重建。

## 验证结果

本地最终快档（提交完成后重跑，非跨提交混合日志）：

```bash
PHP_INI_SCAN_DIR=/Users/supdger/agent-work/assistant/goal-step2-draft-0008-b2-1207/php-ini tools/pre-merge.sh --fast
```

- 退出码：0，末段为“全部门禁通过”。
- PHPUnit unit：`OK (1340 tests, 9580 assertions)`。
- 前端 vitest：125 个文件通过，536 通过、2 跳过。
- PHPStan：无错误；命名自查 FAIL=0/WARN=0；TypePHP diff FAIL=0/WARN=0。

GitHub PR 当前 HEAD 上两套重复 CI run 均通过：phpunit、phpstan、security-regression、dependency-audit、快档，以及 PG15/PG17/MySQL 8.4 integration。reviewer 抽查原始日志确认 PG15 与 MySQL 都实际执行了 `升级 host/0008`，integration 不是空跑：PG15 `Tests: 246, Assertions: 1387, Skipped: 8`，MySQL `Tests: 246, Assertions: 1341, Skipped: 11`。

过程事实没有隐藏：第一次本地 fast 因 SQL 注释缺少测试要求的精确句子和一处注释废话开头失败，已在未推送前 amend；第一次 PR CI 因既有集成断言仍停在 `0007` 失败，随后补了 `17e7b62` 并对齐到 `0008`。这些返工都已完成，最终证据以上述当前 HEAD 为准。

## 独立 reviewer 结论

最终结论：**PASS**。

reviewer 复核了当前 HEAD、fast-forward 形状、提交完成后的 fast 日志、PR 状态和三库 integration 原始结果。上一轮它曾 REJECT，原因不是代码逻辑，而是 fast 日志跨越提交时刻、远端未更新、RESULT 未同步；三项程序性缺口现已全部闭合。

非阻塞登记：`migrationTargetKey` 示例形状在 PHP 测试与设计文档里仍不完全一致；当前没有实现消费该字段，后续实现注册表时应统一成唯一规范。

## 明确未做/不能声称完成

- 作者未手工创建/连接任何非临时数据库，也未手工执行 migration up/down；CI 一次性临时库集成不等同于生产库放行。
- 未修复 MySQL 迁移器 DDL 与记账之间的中断窗口；0008 仍只是候选，不能视为生产可执行放行。
- 未实现节点租约发号、fixed/lease 启停恢复、B10 缓存/锁表、连接注册表运行时实现或旧连接类删除。
- 未触碰 `pet_retail`、进销存、`#95/#121/#147/#148/#149` 路径；未发现新增密钥/token。
- 未 force push、未 `--admin`、未合并 PR。

## 待申请收费模型

1. **节点重租防重叠**：每次重租必须使用与前任不重叠的 `[起点, reserved_until_time)` 编码窗口；扩窗先提交新上界再使用，丢上界时冻结号段。
2. **fixed/lease 停发与恢复语义**：互斥号段、旧进程隔离、租约失败禁止回退固定模式、时钟异常/续租不明/号段耗尽时的停发和 ready 行为。
3. **迁移账本原子性与意图日志**：先记录执行意图，再 DDL，再结构核验和终态；未完成意图重启必须阻断并走受控恢复，重点覆盖 MySQL DDL 隐式提交。
4. **注册表/账本/迁移锁目标绑定**：逻辑别名、`migrationTargetKey`、命名空间、账本与物理锁必须一致；同目标别名共享账本/锁或拒绝登记。
5. **恢复点有效性**：恢复点不能只校验非空，必须验证备份位点、目标一致性、旧写主隔离和号段冻结/解冻条件。
6. **连接注册表实现验收**：一万次请求、双连接交替、预编译 SQL、断线重连、事务/锁零残留、请求号零串号、连接数与文件描述符无持续增长。
7. **B10 前置依赖**：缓存表/锁表必须等安全发号入口和迁移记账一致性落地后再施工；Redis 故障不得自动把全部缓存或同一把锁切到数据库。

=== RUN COMPLETE ===
