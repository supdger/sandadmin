-- sandadmin 1.x 宿主 · 迁移 0045
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；sand_system_plugin 新增 state_version 列。

ALTER TABLE sand_system_plugin
    ADD COLUMN state_version bigint NOT NULL DEFAULT 1 COMMENT '插件状态变更单调版本号，用于多 Worker 失效判定';
