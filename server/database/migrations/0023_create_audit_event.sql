-- sandadmin 1.x 宿主 · 迁移 0023
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。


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
