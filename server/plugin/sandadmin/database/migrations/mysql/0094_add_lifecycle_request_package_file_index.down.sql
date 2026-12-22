-- sandadmin 1.x 宿主 · 迁移 0094 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0094_add_lifecycle_request_package_file_index。

ALTER TABLE sand_system_lifecycle_request
    RENAME INDEX ix_sand_system_lifecycle_request_package_file_id TO fk_sand_system_lifecycle_request_package_file;
