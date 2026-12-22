-- sandadmin 1.x 宿主 · 迁移 0046
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚
-- N07 申请单记录认领尝试序号

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN attempt_no integer NOT NULL DEFAULT 0;
