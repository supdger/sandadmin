-- sandadmin 1.x 宿主 · 迁移 0062
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；sand_system_lifecycle_request 新增 attempt_no 列。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN attempt_no int NOT NULL DEFAULT 0 COMMENT '执行器认领尝试次数';
