-- sandadmin 1.x 宿主 · 迁移 0043
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；生命周期申请登记启停插件两类申请。

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_kind
        CHECK (kind IN ('plugin_install', 'plugin_upgrade', 'plugin_uninstall',
                        'plugin_enable', 'plugin_disable',
                        'plugin_upgrade_batch', 'system_upgrade'));
