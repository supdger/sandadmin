-- sandadmin 1.x 宿主 · 迁移 0021
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- 语义差异：jsonb 对应 json；用表达式默认值回填既有行，后续迁移再撤掉默认值。

ALTER TABLE iam_application
    ADD COLUMN allowed_scopes json NOT NULL DEFAULT (JSON_ARRAY('openid', 'profile', 'email', 'phone'))
    COMMENT '客户端已授权 scope 白名单 JSON 数组';
