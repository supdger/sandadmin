-- sandadmin 1.x 宿主 · 迁移 0060
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；sand_system_lifecycle_request 新增 actor_ref 列。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN actor_ref varchar(128) NULL COMMENT '可审计操作者标识（如用户 ID、CLI 主体或部署批次）';
