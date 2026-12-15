-- sandadmin 1.x 宿主 · 迁移 0036
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

ALTER TABLE sand_system_dict_type
    ADD COLUMN kind varchar(8) NOT NULL DEFAULT 'enum';

COMMENT ON COLUMN sand_system_dict_type.kind IS '值域形态：enum 枚举 / tree 树形';
