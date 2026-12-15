-- sandadmin 1.x 宿主 · 迁移 0034 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4 LTS+；由统一迁移执行器执行，本文件不写事务或会话控制语句。

ALTER TABLE sand_system_user
    ADD CONSTRAINT ck_sand_system_user_must_change_reason
        CHECK (must_change_reason IS NULL
               OR must_change_reason IN ('temp', 'policy_upgrade', 'system_upgrade'));
