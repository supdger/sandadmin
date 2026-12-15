-- sandadmin 1.x 宿主 · 迁移 0043
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4 LTS+；由统一迁移执行器执行，本文件不写事务或会话控制语句。
-- 结构单元：create_password_history；由第三步安全迁移按数据库底座一文件一结构单元口径拆分。

CREATE TABLE sand_system_password_history ( id bigint NOT NULL, user_id bigint NOT NULL, password_hash varchar(255) NOT NULL, create_time datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, CONSTRAINT pk_sand_system_password_history PRIMARY KEY (id), CONSTRAINT ck_sand_system_password_history_password_hash CHECK (password_hash LIKE '$argon2id$%'), CONSTRAINT fk_sand_system_password_history_user FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE , KEY ix_sand_system_password_history_user_fk (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='历史密码 Argon2id 摘要；用于改密防复用，不存明文';
