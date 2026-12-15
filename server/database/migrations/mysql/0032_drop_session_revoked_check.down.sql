-- sandadmin 1.x 宿主 · 迁移 0032 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4 LTS+；由统一迁移执行器执行，本文件不写事务或会话控制语句。

ALTER TABLE sand_system_session
    ADD CONSTRAINT ck_sand_system_session_revoked
        CHECK ((revoked_time IS NULL AND revoked_reason IS NULL)
               OR (revoked_time IS NOT NULL AND revoked_reason IN
                   ('logout', 'kicked', 'password_changed',
                    'password_reset', 'user_disabled', 'user_deleted')));
