-- sandadmin 1.x 宿主 · 迁移 0002
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：无；列注释落为数据库 COMMENT。
-- 增量迁移：sand_system_dict_type 增加 extension_key 列与普通索引，只新增不改存量结构。

ALTER TABLE sand_system_dict_type
    ADD COLUMN extension_key varchar(128) NULL
        COMMENT '插件来源标识，格式 <plugin_code>.<组key>；NULL=系统自带或管理员手工创建';

CREATE INDEX ix_sand_system_dict_type_extension_key ON sand_system_dict_type (extension_key);
