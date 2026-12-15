-- sandadmin 1.x 宿主 · 迁移 0022 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4 LTS+；由统一迁移执行器执行，本文件不写事务或会话控制语句。
-- 结构单元：add_password_recovery_policy；由第三步安全迁移按数据库底座一文件一结构单元口径拆分。

ALTER TABLE sand_system_user DROP COLUMN contact_version;
