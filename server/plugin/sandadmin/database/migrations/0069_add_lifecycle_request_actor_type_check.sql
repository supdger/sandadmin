-- sandadmin 1.x 宿主 · 迁移 0069
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；为 sand_system_lifecycle_request.actor_type 增加取值约束。

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_actor_type CHECK (actor_type IN ('user', 'cli', 'deployment'));
