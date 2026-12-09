-- sandadmin 1.x 宿主 · 迁移 0026
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4 LTS+；迁移执行器逐语句执行；MySQL DDL 隐式提交，失败时按账本指引人工恢复。


CREATE TABLE IF NOT EXISTS sand_system_audit_outbox (
    id           bigint       NOT NULL,
    payload      mediumtext   NOT NULL,
    attempts     integer      NOT NULL DEFAULT 0,
    last_error   varchar(255) NULL,
    create_time  datetime(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    update_time  datetime(6)  NULL,
    deliver_time datetime(6)  NULL,
    CONSTRAINT pk_sand_system_audit_outbox PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_audit_outbox_attempts CHECK (attempts >= 0),
    CONSTRAINT ck_sand_system_audit_outbox_payload_size CHECK (octet_length(payload) <= 131072)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='审计事件持久出箱；未投递记录由 relay 重试，不丢进程崩溃前已受理事件';
CREATE INDEX ix_sand_system_audit_outbox_pending_id
    ON sand_system_audit_outbox (deliver_time, id);
