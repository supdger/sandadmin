-- sandadmin 1.x 宿主 · 迁移 0094
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；把 InnoDB 外键自动支撑索引固定为与 PostgreSQL 对等的显式名称。

ALTER TABLE sand_system_lifecycle_request
    RENAME INDEX fk_sand_system_lifecycle_request_package_file TO ix_sand_system_lifecycle_request_package_file_id;
