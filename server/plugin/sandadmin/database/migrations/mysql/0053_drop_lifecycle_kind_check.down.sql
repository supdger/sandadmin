-- sandadmin 1.x 宿主 · 迁移 0053
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07  expand-contract：先解除旧申请类型约束（逆向验证）

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_kind
        CHECK (kind IN ('plugin_install', 'plugin_upgrade', 'plugin_uninstall', 'plugin_upgrade_batch', 'system_upgrade'));
