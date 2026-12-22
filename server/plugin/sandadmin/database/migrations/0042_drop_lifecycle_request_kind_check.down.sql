-- sandadmin 1.x 宿主 · 迁移 0042 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0042_drop_lifecycle_request_kind_check。
-- 若已登记 plugin_enable/plugin_disable 申请，恢复旧枚举会被数据库拒绝；此类行不删，靠升级前备份恢复。

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_kind
        CHECK (kind IN ('plugin_install', 'plugin_upgrade', 'plugin_uninstall',
                        'plugin_upgrade_batch', 'system_upgrade'));
