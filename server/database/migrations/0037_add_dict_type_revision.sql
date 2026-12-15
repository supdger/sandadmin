-- sandadmin 1.x 宿主 · 迁移 0037
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

ALTER TABLE sand_system_dict_type
    ADD COLUMN revision bigint NOT NULL DEFAULT 1;

COMMENT ON COLUMN sand_system_dict_type.revision IS '乐观并发版本号；每次保存单调递增';
