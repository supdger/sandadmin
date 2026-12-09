-- sandadmin 1.x 宿主 · 迁移 0034 回退
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名回退迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 删除配置中心、树形字典扩展与导入导出支撑结构。
-- 丢数据项：配置值、配置事件、导入幂等认领、导出任务状态、树形父级与字典并发版本随回退删除、不可逆，数据恢复靠升级前备份。

DROP TABLE IF EXISTS sand_system_export_task;
DROP TABLE IF EXISTS sand_system_import_claim;
DROP TABLE IF EXISTS sand_system_config_event;
DROP TABLE IF EXISTS sand_system_config_value;
DROP INDEX ix_sand_system_dict_item_parent ON sand_system_dict_item;
ALTER TABLE sand_system_dict_item DROP COLUMN parent_value;
ALTER TABLE sand_system_dict_type DROP CONSTRAINT ck_sand_system_dict_type_kind;
ALTER TABLE sand_system_dict_type DROP COLUMN revision;
ALTER TABLE sand_system_dict_type DROP COLUMN kind;
