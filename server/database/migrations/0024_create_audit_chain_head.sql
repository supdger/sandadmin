-- sandadmin 1.x 宿主 · 迁移 0024
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。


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
