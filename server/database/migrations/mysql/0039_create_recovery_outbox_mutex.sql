-- sandadmin 1.x 宿主 · 迁移 0039
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4 LTS+；由统一迁移执行器执行，本文件不写事务或会话控制语句。
-- 结构单元：create_recovery_outbox_mutex；由第三步安全迁移按数据库底座一文件一结构单元口径拆分。

CREATE TABLE sand_system_recovery_outbox_mutex ( scope varchar(16) NOT NULL, CONSTRAINT pk_sand_system_recovery_outbox_mutex PRIMARY KEY (scope) ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
