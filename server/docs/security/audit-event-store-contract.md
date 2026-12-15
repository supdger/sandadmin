# 防篡改审计事件存储契约

状态：存储契约。本文登记 `Sandadmin\Domain\Audit` / `Sandadmin\Infra\Audit`
已实现代码对应的存储形状；正式可执行迁移为 0023-0027（含审计持久出箱与容量互斥），本节 SQL 是设计原稿，执行口径以 `server/database/migrations/` 文件为准。
正式采纳时必须按当时 `server/database/migrations/` 最大序号重新编号，并补齐同序号
`.down.sql` 后先在测试库执行「升级 → 回退 → 再升级」。本文示例一律使用 `<下一序号>`
占位，不抢占 0008-0011 或其他已规划迁移号。严禁用本文直接对生产建库。

## 1. 范围与边界

本契约服务 1.x 第三步安全审计与可观测留痕，覆盖六类事件。本阶段交付的是统一事件模型、
记录器、强脱敏、防篡改链、持久出箱与专用 relay 进程；登录、多组织、MFA/sudo、找回密码和
数据权限等既有模块的逐点接入受第三步红线约束，必须由各自模块负责人在后续获准改动窗口
按本契约注入 `AuditRecorder`，本契约不回改这些模块文件。

| event_kind | 含义 | 额外硬要求 |
|---|---|---|
| `authentication` | 登录、登出、认证失败、MFA/sudo 校验结果 | 操作人可匿名；请求来源事件必须带 IP |
| `permission_change` | 角色、权限、授权关系变更 | `changes` 必须非空，逐字段含 `before` 或 `after` |
| `organization_switch` | 当前组织切换 | `metadata.from_org_id`/`to_org_id` 必须为不同正整数 |
| `high_risk_operation` | 删除、停用、信任变更、敏感批处理等高危动作 | 资源三元组必填 |
| `configuration_change` | 安全、登录、审计、系统配置修改 | `changes` 必须非空，逐字段含 `before` 或 `after` |
| `sensitive_export` | 用户、凭据引用、审计或业务敏感数据导出 | 资源三元组必填，导出内容本体不得入审计 |

事件证据字段固定为：操作人类型/编号/名称、组织 ID、Trace ID、来源 IP、
资源类型/标识/名称、动作、摘要、结果、错误码、差异快照、排障 metadata、事件时间。
`org_id` 是审计证据链隔离字段，不表示 1.x 开放多租户业务写模型；它满足
组织切换审计与未来多租户证据链拆分需要，链键固定为 `org:<org_id>`。

字段准入是封闭清单：`changes` 只允许 `permission_change`、`configuration_change`、
`high_risk_operation` 携带；每个字段只允许 `before`/`after` 两个键，不得附带第三键。
`metadata` 按事件类型逐项登记，未登记字段拒绝记录，值只允许标量或 null；新增排障字段
必须先说明审计语义并扩充策略与测试，不能借任意嵌套结构绕过审查。

## 2. 不可破坏的安全不变量

1. **先脱敏，后落库/入队**：调用方只能把 `AuditEventDraft` 交给 `AuditRecorder`；
   `AuditEventFactory` 在对象进入数据库或持久出箱前执行强脱敏管道。原始 draft
   只许活在当前调用栈，不许静态保存、跨请求保存或写入日志。`record()` 是安全类业务写
   默认入口：经审计专用独立连接同步持久提交；返回时审计已经落盘确认，业务随后
   提交或回滚都不会撤掉审计证据。`recordAsync()` 是显式异步入口，只允许不绑定业务写
   原子性、或上游已经持久化的审计流量使用，禁止用它替代安全类业务写的 `record()`。
2. **事件对象二次防绕**：`AuditEvent` 构造时再次跑严格脱敏管道做幂等校验；
   即使绕过 factory 直接构造，含疑似明文密码、令牌、TOTP 密钥、私钥、Cookie、
   Authorization、Session 等内容的 `summary`、操作人名称、资源名称、`changes`/`metadata` 也会被拒绝。
3. **占位不可逆**：敏感值统一替换为 `[已脱敏]`，不是加密、不是哈希、不可还原。
   私钥 PEM 块、JWT 形态令牌、Bearer 令牌和 `password/token/secret/cookie/...=value`
   形态按值内容再过滤；CR/LF 转可见转义，防日志注入。
4. **快照有界**：canonical payload 最大 128 KiB。超出即拒绝记录，不允许把无界导出
   内容或大文本塞进审计表拖垮写入链。
5. **批次原子与持久确认**：一个 sink 批次在审计专用独立连接的事务内追加；任一条失败，
   整批回滚。`appendBatch()` 返回前必须完成持久提交，严禁把外层业务事务或未提交
   SAVEPOINT 当作确认；外层事务内的连接直接拒绝写入。异步批失败时事件保留在持久出箱
   待重试，只有持久确认返回后才许从内存移除。禁止部分成功后吞错。
6. **链状态不落进程内存**：链头只在数据库行内推进，worker 内不缓存序号或哈希；
   多进程并发靠 `sand_system_audit_chain_head` 行锁串行化。进程重启不影响链正确性。
7. **拒绝静默丢审计**：出箱满、落库失败、上下文非法都 fail-closed 抛错；
   周期 flush 失败保留事件并继续扫。`SAND_AUDIT_ENABLED=false` 只关闭 worker 自动装配，
   生产环境禁止关闭；任何取值都不提供「事件写入失败仍继续」的降级语义。
8. **事件只增不改**：运行账号对事件表只需要 `INSERT`/`SELECT`，没有 UPDATE/DELETE API；
   `sand_system_audit_chain_head` 是链状态行不是审计事实本体，仅允许存储实现在审计专用
   短事务内推进 `head_seq/head_hash/update_time`，数据库授权应把 UPDATE 限定在链头表、禁止改事件表。
   过期清理如需删除，必须另设独立清理账号与留存期任务，不能走 web 运行账号。
9. **payload 原文保真**：`payload` 列必须按 canonical JSON 文本原样保存，不能用
   PG `jsonb` 或 MySQL `json`，避免数据库重排对象键或规范化空白后破坏哈希验证据。
   `changes`/`metadata` 只是查询副本，可用 JSON 类型。

## 3. canonical payload 与链式哈希

canonical JSON v1 规则：只含 null、布尔、字符串、有限数值和数组；对象键按字符串升序；
UTF-8 不转义、斜杠不转义；浮点零小数位保留。顶层字段为：

```text
schema, id, kind, action, summary, actor{type,id,name}, org_id, trace_id, ip,
resource{type,id,label}, event_time, succeeded, error_code, changes, metadata
```

`event_time` 用 UTC RFC3339 微秒文本（例：`2026-12-07T12:00:00.000000Z`）。
写 PostgreSQL `timestamptz` 时必须带 UTC 偏移，不依赖数据库会话 `TimeZone`；MySQL `datetime(6)`
按 UTC 朴素时间写入并由读取端固定按 UTC 还原。
第 `n` 条链记录哈希为：

```text
entry_hash = SHA256(canonical_json({
  "schema": 1,
  "chain_seq": n,
  "previous_hash": 上一条 entry_hash（首条为 64 个 ASCII 0）,
  "payload": canonical_payload_json_decoded_object
}))
```

`AuditChainVerifier` 先读取链头作为固定高水位，再按游标从 genesis 重放到该水位，
避免校验期间新提交导致“链头比记录多”的并发误报。校验检查：序号从 1 连续、
`previous_hash` 环环相扣、payload 可 canonical 解码、重算哈希相等、链头序号等于
末条序号、链头哈希等于末条哈希，并逐字段比对查询/展示副本列（kind/action/summary/
actor/org/trace/ip/resource/succeeded/error_code/changes/metadata/event_time）与 payload
一致。同一一致快照里不得存在高于当前链头序号的事件；链头异常回退而更高序号事件
仍保留时必须判违规。校验成功后把 `(chain_key, chain_seq, chain_hash)` 写入独立的可信检查点存储；
之后发现链头低于检查点、检查点位置哈希不一致或整链被替换，都必须判违规。中间改一行、
删一行、尾部截断、换掉链头、只改展示副本都会被检出。
该机制检测“入库后篡改”，不替代数据库账号最小权限、备份和 WORM/外部归档；高风险部署
可把已验证分段导出到对象存储 WORM，属于后续增强，不在本批迁移内。

## 4. Workerman/webman 持久出箱 relay 契约

- 每个进程有独立 `AuditRuntime`：factory → recorder → durable sink / persistent outbox → flush worker。
  `record()` 经 durable sink 用审计专用独立连接同步写库；显式 `recordAsync()` 先把已脱敏 canonical payload
  同步写入 `sand_system_audit_outbox`，返回即代表崩溃可恢复。HTTP worker 只同步写出箱、不轮询共享队列；
  全宿主固定一个 `audit_relay` 进程负责周期投递，空闲数据库连接预算明确为 1 条，避免连接数随 web worker 数放大。
  容器懒装配；未安装/未配置宿主下 relay 明确空转退出，不会因空审计队列拒启或阻塞 HTTP 停机。
  首次引入 `audit_relay` 属于进程拓扑变化：Workerman graceful reload 不会给运行中的 master 增补新进程，
  该次发布必须先完整重启 master。`tools/release-sequence.php` 经 `server/bin/process-manifest.php` 按 webman 同一份
  配置装载结果识别启用进程，再对照 master 子进程标题；缺少任一启用进程时拒绝 graceful release，
  reload 后也等全部启用进程出现才恢复 readiness。`enable=false` 的合法禁用进程不参与校验。
  每个真实批次边界先让审计独立连接完成本轮探活/重建准备；连接绝不随业务请求守卫复位，
  也绝不在审计事务中途替换物理连接。若断线发生在批中，当前批仍失败并保留，后续批次按同一边界恢复。
- 出箱只保存不可变、已脱敏 `AuditEvent` 的 canonical payload；默认 `batch_size=100`、`max_buffered=1000`、
  `max_buffered_bytes=4194304`、`flush_seconds=1.0`。relay 达到 batch size 同步投递。
  准入检查把本次 payload 字节计入剩余额度，并在 `sand_system_audit_outbox_mutex` 全局行锁保护的同一个
  数据库事务内完成计数、字节汇总与插入；未投递条数达到上限，或写入后总字节会超过上限，都拒绝继续接收，
  防止故障期间队列无限增长，也防并发 producer 共用同一剩余额度。
- `audit_relay` 的 `onWorkerStop`/`onWorkerReload` 在 `beginShutdown()` 调用栈内同步排空：失败按
  `shutdown_sweep_seconds`（默认 0.1 秒）重试，直到出箱无未投递行才许返回。排空是 relay 退出条件，
  不能靠普通 timer 碰运气；持续失败时每 `shutdown_report_seconds`（默认 8 秒）记一次明确
  故障日志并继续等，事件留在数据库出箱、不假装已投递。计数查询本身失败按未知存量保守等待，
  不许让错误日志二次抛错。即使 relay 被外部强杀，未投递行仍由下一进程重放。
- 事件对象不携带 Request、Response、Session、连接、闭包或原始输入对象；
  metadata 只允许该事件类型已登记的小写蛇形键，且值只允许 canonical JSON 可表达的标量/null，
  避免跨请求状态泄漏与无界嵌套旁路。

## 5. 迁移设计原稿：PostgreSQL 15+

正式文件已按 0023-0027 采纳；以下 SQL 保留作字段与约束说明，执行以迁移目录为准。

### <下一序号>_create_audit_event.sql（PG 候选）

```sql
-- 候选草案，未经迁移评审不得执行。
CREATE TABLE IF NOT EXISTS sand_system_audit_event (
    id            bigint        NOT NULL,
    chain_key     varchar(64)   NOT NULL,
    chain_seq     bigint        NOT NULL,
    event_kind    varchar(32)   NOT NULL,
    action        varchar(96)   NOT NULL,
    summary       varchar(255)  NOT NULL,
    actor_type    varchar(16)   NOT NULL,
    actor_id      varchar(64)   NULL,
    actor_name    varchar(64)   NOT NULL,
    org_id        bigint        NOT NULL,
    trace_id      varchar(128)  NOT NULL,
    ip            inet          NULL,
    resource_type varchar(64)   NOT NULL,
    resource_id   varchar(128)  NOT NULL,
    resource_label varchar(128) NOT NULL,
    succeeded     boolean       NOT NULL,
    error_code    varchar(64)   NULL,
    changes       jsonb         NOT NULL,
    metadata      jsonb         NOT NULL,
    payload       text          NOT NULL,
    event_time    timestamptz(6) NOT NULL,
    previous_hash char(64)      NOT NULL,
    entry_hash    char(64)      NOT NULL,
    create_time   timestamptz(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_audit_event PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_audit_event_chain_seq UNIQUE (chain_key, chain_seq),
    CONSTRAINT ck_sand_system_audit_event_kind
        CHECK (event_kind IN ('authentication', 'permission_change', 'organization_switch', 'high_risk_operation', 'configuration_change', 'sensitive_export')),
    CONSTRAINT ck_sand_system_audit_event_actor_type
        CHECK (actor_type IN ('user', 'machine', 'system', 'anonymous')),
    CONSTRAINT ck_sand_system_audit_event_actor
        CHECK ((actor_type IN ('user', 'machine') AND actor_id IS NOT NULL)
            OR (actor_type IN ('system', 'anonymous') AND actor_id IS NULL)),
    CONSTRAINT ck_sand_system_audit_event_chain_key CHECK (chain_key ~ '^org:[1-9][0-9]*$'),
    CONSTRAINT ck_sand_system_audit_event_chain_seq CHECK (chain_seq > 0),
    CONSTRAINT ck_sand_system_audit_event_org_id CHECK (org_id > 0),
    CONSTRAINT ck_sand_system_audit_event_action CHECK (action ~ '^[a-z][a-z0-9_]{0,95}$'),
    CONSTRAINT ck_sand_system_audit_event_error_code
        CHECK (error_code IS NULL OR error_code ~ '^[A-Z][A-Z0-9_]{0,63}$'),
    CONSTRAINT ck_sand_system_audit_event_previous_hash CHECK (previous_hash ~ '^[0-9a-f]{64}$'),
    CONSTRAINT ck_sand_system_audit_event_entry_hash CHECK (entry_hash ~ '^[0-9a-f]{64}$'),
    CONSTRAINT ck_sand_system_audit_event_payload_size CHECK (octet_length(payload) <= 131072)
);
COMMENT ON TABLE sand_system_audit_event IS '防篡改安全审计事件；只增不改；payload 为 canonical JSON 原文';
CREATE INDEX IF NOT EXISTS ix_sand_system_audit_event_org_time
    ON sand_system_audit_event (org_id, event_time DESC, id DESC);
CREATE INDEX IF NOT EXISTS ix_sand_system_audit_event_kind_time
    ON sand_system_audit_event (event_kind, event_time DESC);
CREATE INDEX IF NOT EXISTS ix_sand_system_audit_event_actor_time
    ON sand_system_audit_event (actor_type, actor_id, event_time DESC);
CREATE INDEX IF NOT EXISTS ix_sand_system_audit_event_trace
    ON sand_system_audit_event (trace_id);
CREATE INDEX IF NOT EXISTS ix_sand_system_audit_event_resource
    ON sand_system_audit_event (resource_type, resource_id, event_time DESC);
CREATE INDEX IF NOT EXISTS ix_sand_system_audit_event_failed_time
    ON sand_system_audit_event (event_time DESC) WHERE NOT succeeded;
```

### <下一序号>_create_audit_event.down.sql（PG 候选）

```sql
DROP TABLE IF EXISTS sand_system_audit_event;
```

### <下一序号+1>_create_audit_chain_head.sql（PG 候选）

```sql
-- 候选草案，未经迁移评审不得执行。
CREATE TABLE IF NOT EXISTS sand_system_audit_chain_head (
    chain_key   varchar(64)    NOT NULL,
    head_seq    bigint         NOT NULL,
    head_hash   char(64)       NOT NULL,
    create_time timestamptz(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time timestamptz(6) NULL,
    CONSTRAINT pk_sand_system_audit_chain_head PRIMARY KEY (chain_key),
    CONSTRAINT ck_sand_system_audit_chain_head_key CHECK (chain_key ~ '^org:[1-9][0-9]*$'),
    CONSTRAINT ck_sand_system_audit_chain_head_seq CHECK (head_seq >= 0),
    CONSTRAINT ck_sand_system_audit_chain_head_hash CHECK (head_hash ~ '^[0-9a-f]{64}$')
);
COMMENT ON TABLE sand_system_audit_chain_head IS '审计哈希链头；仅审计存储的审计专用事务推进';
```

### <下一序号+2>_create_audit_checkpoint.sql（PG 候选）

```sql
-- 候选草案，未经迁移评审不得执行。
CREATE TABLE IF NOT EXISTS sand_system_audit_checkpoint (
    chain_key   varchar(64)    NOT NULL,
    chain_seq   bigint         NOT NULL,
    chain_hash  char(64)       NOT NULL,
    verify_time timestamptz(6) NOT NULL,
    CONSTRAINT pk_sand_system_audit_checkpoint PRIMARY KEY (chain_key),
    CONSTRAINT ck_sand_system_audit_checkpoint_key CHECK (chain_key ~ '^org:[1-9][0-9]*$'),
    CONSTRAINT ck_sand_system_audit_checkpoint_seq CHECK (chain_seq > 0),
    CONSTRAINT ck_sand_system_audit_checkpoint_hash CHECK (chain_hash ~ '^[0-9a-f]{64}$')
);
COMMENT ON TABLE sand_system_audit_checkpoint IS '审计链可信检查点；只允许校验器单调前进';
```

### <下一序号+2>_create_audit_checkpoint.down.sql（PG 候选）

```sql
DROP TABLE IF EXISTS sand_system_audit_checkpoint;
```

### <下一序号+1>_create_audit_chain_head.down.sql（PG 候选）

```sql
DROP TABLE IF EXISTS sand_system_audit_chain_head;
```

## 6. 迁移设计原稿：MySQL 8.4 LTS+

### <下一序号>_create_audit_event.sql（MySQL 候选）

```sql
-- 候选草案，未经迁移评审不得执行。
CREATE TABLE IF NOT EXISTS sand_system_audit_event (
    id            bigint       NOT NULL,
    chain_key     varchar(64)  NOT NULL,
    chain_seq     bigint       NOT NULL,
    event_kind    varchar(32)  NOT NULL,
    action        varchar(96)  NOT NULL,
    summary       varchar(255) NOT NULL,
    actor_type    varchar(16)  NOT NULL,
    actor_id      varchar(64)  NULL,
    actor_name    varchar(64)  NOT NULL,
    org_id        bigint       NOT NULL,
    trace_id      varchar(128) NOT NULL,
    ip            varchar(45)  NULL,
    resource_type varchar(64)  NOT NULL,
    resource_id   varchar(128) NOT NULL,
    resource_label varchar(128) NOT NULL,
    succeeded     boolean      NOT NULL,
    error_code    varchar(64)  NULL,
    changes       json         NOT NULL,
    metadata      json         NOT NULL,
    payload       mediumtext   NOT NULL,
    event_time    datetime(6)  NOT NULL,
    previous_hash char(64)     NOT NULL,
    entry_hash    char(64)     NOT NULL,
    create_time   datetime(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT pk_sand_system_audit_event PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_audit_event_chain_seq UNIQUE (chain_key, chain_seq),
    CONSTRAINT ck_sand_system_audit_event_kind
        CHECK (event_kind IN ('authentication', 'permission_change', 'organization_switch', 'high_risk_operation', 'configuration_change', 'sensitive_export')),
    CONSTRAINT ck_sand_system_audit_event_actor_type
        CHECK (actor_type IN ('user', 'machine', 'system', 'anonymous')),
    CONSTRAINT ck_sand_system_audit_event_actor
        CHECK ((actor_type IN ('user', 'machine') AND actor_id IS NOT NULL)
            OR (actor_type IN ('system', 'anonymous') AND actor_id IS NULL)),
    CONSTRAINT ck_sand_system_audit_event_chain_key CHECK (chain_key REGEXP '^org:[1-9][0-9]*$'),
    CONSTRAINT ck_sand_system_audit_event_chain_seq CHECK (chain_seq > 0),
    CONSTRAINT ck_sand_system_audit_event_org_id CHECK (org_id > 0),
    CONSTRAINT ck_sand_system_audit_event_action CHECK (action REGEXP '^[a-z][a-z0-9_]{0,95}$'),
    CONSTRAINT ck_sand_system_audit_event_error_code
        CHECK (error_code IS NULL OR error_code REGEXP '^[A-Z][A-Z0-9_]{0,63}$'),
    CONSTRAINT ck_sand_system_audit_event_previous_hash CHECK (previous_hash REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT ck_sand_system_audit_event_entry_hash CHECK (entry_hash REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT ck_sand_system_audit_event_payload_size CHECK (octet_length(payload) <= 131072),
    CONSTRAINT ck_sand_system_audit_event_ip CHECK (ip IS NULL OR INET6_ATON(ip) IS NOT NULL),
    CONSTRAINT ck_sand_system_audit_event_succeeded CHECK (succeeded IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='防篡改安全审计事件；只增不改；payload 为 canonical JSON 原文';
CREATE INDEX ix_sand_system_audit_event_org_time
    ON sand_system_audit_event (org_id, event_time DESC, id DESC);
CREATE INDEX ix_sand_system_audit_event_kind_time
    ON sand_system_audit_event (event_kind, event_time DESC);
CREATE INDEX ix_sand_system_audit_event_actor_time
    ON sand_system_audit_event (actor_type, actor_id, event_time DESC);
CREATE INDEX ix_sand_system_audit_event_trace
    ON sand_system_audit_event (trace_id);
CREATE INDEX ix_sand_system_audit_event_resource
    ON sand_system_audit_event (resource_type, resource_id, event_time DESC);
CREATE INDEX ix_sand_system_audit_event_failed_time
    ON sand_system_audit_event (event_time DESC);
```

### <下一序号>_create_audit_event.down.sql（MySQL 候选）

```sql
DROP TABLE IF EXISTS sand_system_audit_event;
```

### <下一序号+1>_create_audit_chain_head.sql（MySQL 候选）

```sql
-- 候选草案，未经迁移评审不得执行。
CREATE TABLE IF NOT EXISTS sand_system_audit_chain_head (
    chain_key   varchar(64) NOT NULL,
    head_seq    bigint      NOT NULL,
    head_hash   char(64)    NOT NULL,
    create_time datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    update_time datetime(6) NULL,
    CONSTRAINT pk_sand_system_audit_chain_head PRIMARY KEY (chain_key),
    CONSTRAINT ck_sand_system_audit_chain_head_key CHECK (chain_key REGEXP '^org:[1-9][0-9]*$'),
    CONSTRAINT ck_sand_system_audit_chain_head_seq CHECK (head_seq >= 0),
    CONSTRAINT ck_sand_system_audit_chain_head_hash CHECK (head_hash REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='审计哈希链头；仅审计存储的审计专用事务推进';
```

### <下一序号+2>_create_audit_checkpoint.sql（MySQL 候选）

```sql
-- 候选草案，未经迁移评审不得执行。
CREATE TABLE IF NOT EXISTS sand_system_audit_checkpoint (
    chain_key   varchar(64) NOT NULL,
    chain_seq   bigint      NOT NULL,
    chain_hash  char(64)    NOT NULL,
    verify_time datetime(6) NOT NULL,
    CONSTRAINT pk_sand_system_audit_checkpoint PRIMARY KEY (chain_key),
    CONSTRAINT ck_sand_system_audit_checkpoint_key CHECK (chain_key REGEXP '^org:[1-9][0-9]*$'),
    CONSTRAINT ck_sand_system_audit_checkpoint_seq CHECK (chain_seq > 0),
    CONSTRAINT ck_sand_system_audit_checkpoint_hash CHECK (chain_hash REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='审计链可信检查点；只允许校验器单调前进';
```

### <下一序号+2>_create_audit_checkpoint.down.sql（MySQL 候选）

```sql
DROP TABLE IF EXISTS sand_system_audit_checkpoint;
```

### <下一序号+1>_create_audit_chain_head.down.sql（MySQL 候选）

```sql
DROP TABLE IF EXISTS sand_system_audit_chain_head;
```

## 7. 正式采纳前必须完成的迁移评审项

1. 与当时主线已合并迁移重新核对序号、命名扫描和 `tools/naming_check.py sql`。
2. 用双库集成库跑升级、回退、再升级；MySQL DDL 隐式提交按执行器半成品库纪律处理。
3. 核对运行账号授权：事件表只授予 `INSERT`/`SELECT`；链头表只授予审计写入账号
   `INSERT`/`SELECT`/`UPDATE`；检查点表只授予校验账号 `SELECT`/单调推进所需 `INSERT`/`UPDATE`；迁移 DDL 只给 CLI 迁移账号。
4. 核对增长与留存：审计事件属不可预见持续增长表，使用应用层雪花 bigint；
   列表查询走雪花游标，不做深 OFFSET 与全量 COUNT。保留期限和清理任务需单独设计。
5. 若要把 `sand_system_audit_log` 旧操作日志并入新事件链，必须另写数据迁移方案；
   禁止原地改写旧审计行或把旧明文敏感差异复制进新链。

## 8. 设计取舍索引

- D4/D5：雪花 bigint 应用层发号；每批在审计专用独立连接的事务内原子落盘并持久确认。
- D6/S 组：查询索引按组织、类型、操作人、trace、资源与失败事件分列；payload 原文不进 JSON 查询。
- E1：`org_id` 只是证据链隔离字段，不改变 1.x 单租户业务边界。
- P6：常驻内存不保存审计事件；持久出箱同时有条数与总字节硬上限，准入在数据库行锁事务内序列化；专用 relay 停机在退出前同步排空，强杀后由下一进程重放。
- Q3/M-08：`AuditEventSinkInterface` 是统一审计落盘端口，默认库表实现可替换为 WORM/列式库。
- O 组：刷盘失败与链校验失败必须进入运行日志/告警；链核验 CLI 与留存清理是后续运维任务。
