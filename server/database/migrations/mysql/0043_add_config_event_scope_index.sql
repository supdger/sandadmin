-- sandadmin 1.x 宿主 · 迁移 0043
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

CREATE INDEX ix_sand_system_config_event_scope
    ON sand_system_config_event (scope, owner_key, id);
