-- sandadmin 1.x 宿主 · 迁移 0031
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4 LTS+；由统一迁移执行器执行，本文件不写事务或会话控制语句。
-- 结构单元：add_session_sudo_scope_check；由第三步安全迁移按数据库底座一文件一结构单元口径拆分。

ALTER TABLE sand_system_session
    ADD CONSTRAINT ck_sand_system_session_sudo_scope CHECK ((sudo_until_time IS NULL AND sudo_scope IS NULL) OR (sudo_until_time IS NOT NULL AND sudo_scope IN ('general', 'mfa_rebind')));
