-- sandadmin 1.x 宿主 · 迁移 0019
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4 LTS+；由统一迁移执行器执行，本文件不写事务或会话控制语句。
-- 结构单元：create_mfa_recovery_code；由第三步安全迁移按数据库底座一文件一结构单元口径拆分。

CREATE TABLE sand_system_mfa_recovery_code ( id bigint NOT NULL AUTO_INCREMENT, user_id bigint NOT NULL, code_hash char(64) NOT NULL, create_time datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, used_time datetime NULL, revoked_time datetime NULL, CONSTRAINT pk_sand_system_mfa_recovery_code PRIMARY KEY (id), CONSTRAINT uk_sand_system_mfa_recovery_code_user_hash UNIQUE (user_id, code_hash), CONSTRAINT ck_sand_system_mfa_recovery_code_hash CHECK (REGEXP_LIKE(code_hash, '^[0-9a-f]{64}$')), CONSTRAINT ck_sand_system_mfa_recovery_code_use_revoke CHECK (used_time IS NULL OR revoked_time IS NULL), CONSTRAINT fk_sand_system_mfa_recovery_code_user FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE , KEY ix_sand_system_mfa_recovery_code_user_fk (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='平台后台账号一次性恢复码摘要；只存 SHA-256，不存明文';
