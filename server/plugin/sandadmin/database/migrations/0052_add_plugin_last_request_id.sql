-- sandadmin 1.x 宿主 · 迁移 0052
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_plugin 新增 last_request_id 列。

ALTER TABLE sand_system_plugin
    ADD COLUMN last_request_id bigint NULL;
COMMENT ON COLUMN sand_system_plugin.last_request_id IS '最近关联的生命周期申请 ID';
