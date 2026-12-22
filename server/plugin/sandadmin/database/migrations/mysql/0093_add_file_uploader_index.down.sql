-- sandadmin 1.x 宿主 · 迁移 0093 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0093_add_file_uploader_index。

ALTER TABLE sand_system_file
    RENAME INDEX ix_sand_system_file_uploader_id TO fk_sand_system_file_uploader;
