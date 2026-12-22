-- sandadmin 1.x 宿主 · 迁移 0089 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0089_add_dict_item_created_by_index。

DROP INDEX ix_sand_system_dict_item_created_by;
