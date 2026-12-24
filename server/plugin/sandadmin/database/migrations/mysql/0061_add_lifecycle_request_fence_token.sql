-- sandadmin 1.x 宿主 · 迁移 0061
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；sand_system_lifecycle_request 新增 fence_token 列。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN fence_token bigint NULL COMMENT '当前生命周期执行租约 fencing 代次';
