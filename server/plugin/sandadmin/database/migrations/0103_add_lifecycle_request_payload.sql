-- sandadmin 1.x 宿主 · 迁移 0103
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；为 sand_system_lifecycle_request 增加执行输入快照。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN payload jsonb NULL;

COMMENT ON COLUMN sand_system_lifecycle_request.payload IS '执行输入快照（受控包路径、摘要、签名与授权快照），认领时逐项复核';
