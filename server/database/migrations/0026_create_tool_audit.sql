-- sandadmin 1.x 宿主 · 迁移 0026
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

CREATE TABLE sand_ai_tool_audit (
    id            bigint        NOT NULL,
    org_id        bigint        NOT NULL,
    actor_id      bigint        NOT NULL,
    request_id    varchar(128)  NOT NULL,
    tool          varchar(64)   NOT NULL,
    tier          varchar(16)   NOT NULL,
    state         varchar(16)   NOT NULL,
    error_code    varchar(64)   NULL,
    input_digest  char(64)      NOT NULL,
    output_digest char(64)      NOT NULL,
    latency_ms    integer       NOT NULL,
    create_time   timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_tool_audit PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_tool_audit_tier CHECK (tier IN ('read', 'write', 'high_risk')),
    CONSTRAINT ck_sand_ai_tool_audit_state CHECK (state IN ('succeeded', 'failed', 'rejected')),
    CONSTRAINT ck_sand_ai_tool_audit_latency CHECK (latency_ms >= 0)
);
