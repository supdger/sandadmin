-- sandadmin 1.x 宿主 · 迁移 0022 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0022_add_ai_confirmation_expire_time_index。
DROP INDEX ix_sand_ai_confirmation_expire_time;
