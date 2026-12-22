-- sandadmin 1.x 宿主 · 迁移 0073
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；扩展 sand_system_lifecycle_request.kind 约束，覆盖启用、停用、恢复与离线清理动作。

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_kind
        CHECK (kind IN ('plugin_install', 'plugin_upgrade', 'plugin_uninstall', 'plugin_upgrade_batch', 'system_upgrade', 'plugin_enable', 'plugin_disable', 'plugin_recover', 'plugin_purge_offline'));
