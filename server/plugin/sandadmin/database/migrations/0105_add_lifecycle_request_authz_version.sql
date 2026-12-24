-- sandadmin 1.x 宿主 · 迁移 0105
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；N09 网页申请通道安全绑定补齐。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN authz_version integer NULL;
COMMENT ON COLUMN sand_system_lifecycle_request.authz_version IS '申请登记时的授权版本，执行前复核撤权';
