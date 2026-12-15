-- sandadmin 1.x 宿主 · 迁移 0034 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由统一迁移执行器执行，本文件不写事务或会话控制语句。
-- 结构单元：drop_user_must_change_reason_check；由第三步安全迁移按数据库底座一文件一结构单元口径拆分。

ALTER TABLE sand_system_user
    ADD CONSTRAINT ck_sand_system_user_must_change_reason
        CHECK (must_change_reason IS NULL
               OR must_change_reason IN ('temp', 'policy_upgrade', 'system_upgrade'));
