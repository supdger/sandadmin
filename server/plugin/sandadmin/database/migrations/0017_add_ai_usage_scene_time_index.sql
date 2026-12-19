-- sandadmin 1.x 宿主 · 迁移 0017
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；按场景与时间统计用量。

CREATE INDEX ix_sand_ai_usage_scene_time
    ON sand_ai_usage (scene, create_time);
