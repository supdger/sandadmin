-- sandadmin 1.x 宿主 · 迁移 0041
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；给登录会话增加 sudo 二次验证窗口截止点。

ALTER TABLE sand_system_session
    ADD COLUMN sudo_until_time datetime NULL COMMENT 'sudo 二次验证窗口截止点；NULL 表示未提权，吊销会话即失效';
