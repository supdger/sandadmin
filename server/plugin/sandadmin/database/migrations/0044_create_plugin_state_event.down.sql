-- sandadmin 1.x 宿主 · 迁移 0044 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0044_create_plugin_state_event。
DROP TABLE sand_system_plugin_state_event;
