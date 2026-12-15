-- sandadmin 1.x 宿主 · 迁移 0025
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4 LTS+；由统一迁移执行器执行，本文件不写事务或会话控制语句。
-- 结构单元：create_audit_checkpoint；由第三步安全迁移按数据库底座一文件一结构单元口径拆分。

CREATE TABLE sand_system_audit_checkpoint ( chain_key varchar(64) NOT NULL, chain_seq bigint NOT NULL, chain_hash char(64) NOT NULL, verify_time datetime(6) NOT NULL, CONSTRAINT pk_sand_system_audit_checkpoint PRIMARY KEY (chain_key), CONSTRAINT ck_sand_system_audit_checkpoint_key CHECK (chain_key REGEXP '^org:[1-9][0-9]*$'), CONSTRAINT ck_sand_system_audit_checkpoint_seq CHECK (chain_seq > 0), CONSTRAINT ck_sand_system_audit_checkpoint_hash CHECK (chain_hash REGEXP '^[0-9a-f]{64}$') ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='审计链可信检查点；只允许校验器单调前进';
