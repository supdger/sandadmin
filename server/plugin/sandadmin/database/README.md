# 数据库迁移与在线变更门禁

本目录只保存结构迁移。迁移执行器、账本、恢复点和命名连接的实现归 `server/plugin/sandadmin/src/Infra/Migration/`；本文件规定线路 5 的静态门禁与在线预检输入。生产库创建、生产迁移执行和外部在线 DDL 不在本阶段授权范围内。

## 1. 迁移文件门禁

本地与 CI 统一执行：

```sh
php tools/check-db-schema.php
```

规则：

1. PostgreSQL 文件在 `migrations/`，MySQL 8.4+ 对等文件在 `migrations/mysql/`；两侧文件名（含 `.down.sql`）必须完全一致。
2. up 文件序号从 `0001` 连续，不重复、不跳号；`0004` 起必须有同名 down。`0001–0007` 是冻结历史材料，按 SHA-256 逐字节验收。
3. 新增 up/down 文件头必须声明 `迁移版本（release_version）：x.y.z` 和 `兼容标记：compatible|breaking`。
4. 每份文件、每个方向只做一个结构单元。`CREATE TABLE` 可包含该表列约束与注释；另外创建索引必须单独一份迁移。禁止多表 DDL、直接 rename、同文件回填 DML、事务/会话控制、`IF NOT EXISTS` 和 `CREATE INDEX CONCURRENTLY`。
5. 外键两端逐列同型：整数宽度、符号、字符串长度、精度/标度一致；`SET NULL` 子列必须可空；目标列必须由主键或普通唯一列覆盖。双库外键名称、列序、目标和动作必须一致。跨库类型等价只承认已列明枚举，不允许新增隐式豁免。
6. 分区表不建数据库级外键；引用完整性由应用校验与对账任务负责。

## 2. Expand–Contract

顺序固定为：

```text
expand → 可恢复回填 → 应用切读写 → contract
```

- `expand` 只加兼容结构。
- 回填是独立、可恢复的数据工作，不塞进普通迁移 SQL。
- 应用切读写是发布动作，不伪装成 DDL。
- 删列、删表和收窄类型最早在切换后的下一独立发布版本执行。

contract 迁移必须带完整证据头：

```sql
-- 迁移阶段（migration_phase）：contract
-- 前置发布版本（prior_release）：x.y.z
-- 旧写方排干证据（drain_evidence）：<发布/排干记录>
-- 回填验证证据（backfill_validation）：<验证记录>
-- 恢复凭据（recovery_evidence）：<快照或 PITR 凭据>
```

缺任一字段即拒绝。down 是 up 的逆向验证文件：expand 建表对应的 down 删除该新表不视为独立 contract；生产在线回滚仍保留 expand 结构。

## 3. 大表在线变更预检

命令形态：

```sh
APP_ENV=test php tools/check-db-change.php --plan=<file>
```

当前阶段只交付前置机检、离线计划和夹具；工具不执行 DDL、不写账本、不承接生产在线执行。计划 JSON 字段：

| 字段 | 含义 |
| --- | --- |
| `plan_version` | 固定 `1` |
| `environment` | 固定 `test` |
| `database.dialect` | `pgsql` 或 `mysql` |
| `database.identity` | 目标库身份（host:port/dbname 口径） |
| `database.structure_sha256` | 当前结构摘要 |
| `database.baseline_structure_sha256` | 发布基线结构摘要 |
| `target.identity` | 实查目标身份；必须与 `database.identity` 相同 |
| `recovery_point.id/captured_at` | 恢复点引用和捕获时间 |
| `candidate.path/sha256` | 候选 SQL 文件与内容摘要 |
| `changes[]` | 每个受影响对象的表、操作、规模、权限、目标与基线验证结果 |

普通发布路径阈值：行数 `> 1000000`、整表加索引字节 `> 10000000000`、分区汇总超过同一字节阈值、大小无法确定、权限不足、目标未验证或对象偏离基线，均拒绝。等于阈值仍可按普通路径预审。目录统计不足时，只允许在硬超时内有界复核，最多探测 `1000001` 行。

新建空表的 `operation` 是 `create_table`，必须提供 `prestate_confirmed=true`、零行和零字节证据。夹具位于 `server/plugin/sandadmin/tests/Unit/Infra/Migration/fixtures/online-change/`，覆盖小表通过、两条阈值、未知大小、冻结 `0007` 重放和裸并发索引。

## 4. 本期硬阻断

生产在线执行及记账接续仍然阻断。禁止：

- 外部 DDL 后手填 `applied`；
- 把 `IF NOT EXISTS` 当账本桥；
- 伪造 `reconcile` 前态；
- 在未另立在线执行与记账契约前运行 gh-ost/pt-osc/`CREATE INDEX CONCURRENTLY` 的生产切换。

专用在线通道的最小交接清单：物理目标、变更摘要、实际大小、工具及版本、锁预算、复制延迟暂停阈值、批进度、停止及恢复凭据、验证和切换人。两库状态机统一为 `planned/running/paused/verified/cutover/failed`。
