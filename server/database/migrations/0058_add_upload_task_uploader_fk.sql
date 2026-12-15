-- sandadmin 1.x 宿主 · 迁移 0058
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

ALTER TABLE sand_system_upload_task
    ADD CONSTRAINT fk_sand_system_upload_task_uploader
        FOREIGN KEY (uploader_id) REFERENCES sand_system_user (id) ON DELETE RESTRICT;
