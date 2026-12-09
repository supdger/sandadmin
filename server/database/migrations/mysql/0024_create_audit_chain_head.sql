-- sandadmin 1.x 宿主 · 迁移 0024
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4 LTS+；迁移执行器逐语句执行；MySQL DDL 隐式提交，失败时按账本指引人工恢复。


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
