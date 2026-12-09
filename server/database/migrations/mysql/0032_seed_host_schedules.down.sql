-- sandadmin 1.x 宿主 · 迁移 0032 回退
-- 测试库回退：删除本迁移登记的宿主调度行；执行历史经外键级联删除。
-- 若管理员后来改过这些行，本回退同样会删除该配置，生产环境不执行回退脚本。

DELETE FROM sand_system_schedule
WHERE code IN ('host.log-cleanup', 'host.message-cleanup');
