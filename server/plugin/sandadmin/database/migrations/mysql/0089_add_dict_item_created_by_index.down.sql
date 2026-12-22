-- sandadmin 1.x 宿主 · 迁移 0089 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0089_add_dict_item_created_by_index。

ALTER TABLE sand_system_dict_item
    RENAME INDEX ix_sand_system_dict_item_created_by TO fk_sand_system_dict_item_created_by;
