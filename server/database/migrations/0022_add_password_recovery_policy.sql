-- sandadmin 1.x 宿主 · 迁移 0022
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由统一迁移执行器执行，本文件不写事务或会话控制语句。

ALTER TABLE sand_system_user
    ADD COLUMN contact_version bigint NOT NULL DEFAULT 1 CONSTRAINT ck_sand_system_user_contact_version CHECK (contact_version >= 1);
COMMENT ON COLUMN sand_system_user.contact_version IS '登录名/手机号/邮箱版本；变更时递增并作废找回票据';
