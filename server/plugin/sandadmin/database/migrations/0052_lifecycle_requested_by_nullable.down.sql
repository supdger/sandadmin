-- sandadmin 1.x 宿主 · 迁移 0052
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚
-- N07 CLI/system 主体无用户行时允许 requested_by 为空（逆向验证）

ALTER TABLE sand_system_lifecycle_request
    ALTER COLUMN requested_by SET NOT NULL;
