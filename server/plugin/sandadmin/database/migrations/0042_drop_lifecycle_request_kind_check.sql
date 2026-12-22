-- sandadmin 1.x 宿主 · 迁移 0042
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；为扩展生命周期申请种类先撤销旧枚举检查。

ALTER TABLE sand_system_lifecycle_request
    DROP CONSTRAINT ck_sand_system_lifecycle_request_kind;
