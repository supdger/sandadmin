-- sandadmin 1.x 宿主 · 迁移 0036 回退
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 删除插件五态生命周期账本。
-- 丢数据项：生命周期状态与升级回滚元数据随 DROP TABLE 删除、不可逆，数据恢复靠升级前备份。

DROP TABLE IF EXISTS sand_system_plugin_lifecycle;
