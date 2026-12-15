-- sandadmin 1.x 宿主 · 迁移 0012 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0012_add_dept_version。
ALTER TABLE sand_system_dept DROP COLUMN version;
