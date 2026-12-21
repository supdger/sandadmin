-- sandadmin 1.x 宿主 · 迁移 0059
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；sand_system_lifecycle_request 新增 actor_type 列。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN actor_type varchar(16) NOT NULL DEFAULT 'user' COMMENT '操作者类型（user/cli/deployment）';
