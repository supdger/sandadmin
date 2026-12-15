-- sandadmin 1.x 宿主 · 迁移 0058 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

ALTER TABLE sand_system_upload_task DROP CONSTRAINT fk_sand_system_upload_task_uploader;
