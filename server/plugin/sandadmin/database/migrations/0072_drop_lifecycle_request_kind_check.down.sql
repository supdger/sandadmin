-- sandadmin 1.x 宿主 · 迁移 0072 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0072_drop_lifecycle_request_kind_check。

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_kind
        CHECK (kind IN ('plugin_install', 'plugin_upgrade', 'plugin_uninstall', 'plugin_upgrade_batch', 'system_upgrade'));
