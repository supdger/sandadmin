-- sandadmin 1.x 宿主 · 迁移 0109
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；N09 网页申请通道安全绑定补齐。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN expected_state_version bigint NULL COMMENT '启停操作获批时的插件状态版本前提';
