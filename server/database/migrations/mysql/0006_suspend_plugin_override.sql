-- sandadmin 1.x 宿主 · 迁移 0006
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：源库索引过滤条件只做性能过滤，MySQL 建同列全表普通索引。
-- 不勾「删除数据」卸载时，定时任务和扩展位覆盖要停用，但不能删 schedule 行：
-- sand_system_schedule_run 的外键会把执行历史一起级联删掉。
-- suspend_time 非空表示因插件卸载而停用；重新安装时清空，enabled 与排序保留。

ALTER TABLE sand_system_schedule
    ADD COLUMN suspend_time datetime NULL
        COMMENT '插件卸载且未删数据时写入；重新安装清空。非空时调度器不得认领';

ALTER TABLE sand_system_plugin_extension
    ADD COLUMN suspend_time datetime NULL
        COMMENT '插件卸载且未删数据时写入；重新安装清空。非空时覆盖不参与合并';

CREATE INDEX ix_sand_system_schedule_next_run_time
    ON sand_system_schedule (next_run_time);
