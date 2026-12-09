-- sandadmin 1.x 宿主 · 迁移 0032
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 登记宿主内置定时任务；schedule 为 NULL 表示使用代码清单里的默认时间。
-- 已存在的行保留管理员启停与时间覆盖，不重复改写。

INSERT INTO sand_system_schedule (code, plugin_code, enabled, schedule, next_run_time)
VALUES
    ('host.log-cleanup', NULL, TRUE, NULL, NULL),
    ('host.message-cleanup', NULL, TRUE, NULL, NULL)
ON CONFLICT (code) DO NOTHING;
