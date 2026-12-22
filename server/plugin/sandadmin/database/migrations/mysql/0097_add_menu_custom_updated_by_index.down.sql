-- sandadmin 1.x 宿主 · 迁移 0097 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0097_add_menu_custom_updated_by_index。

ALTER TABLE sand_system_menu_custom
    RENAME INDEX ix_sand_system_menu_custom_updated_by TO fk_sand_system_menu_custom_updated_by;
