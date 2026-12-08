-- sandadmin 1.x 宿主 · 迁移 0018
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4+；DDL 逐语句隐式提交，本文件不写事务语句。
-- 登记宿主内置定时任务；schedule 为 NULL 表示使用代码清单里的默认时间。
-- 已存在的行保留管理员启停与时间覆盖，不重复改写。

INSERT IGNORE INTO sand_system_schedule (code, plugin_code, enabled, schedule, next_run_time)
VALUES
    ('host.log-cleanup', NULL, TRUE, NULL, NULL),
    ('host.message-cleanup', NULL, TRUE, NULL, NULL);
