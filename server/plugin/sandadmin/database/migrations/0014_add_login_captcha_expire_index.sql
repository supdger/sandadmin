-- sandadmin 1.x 宿主 · 迁移 0014
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；过期验证码清理由到期索引支撑。

CREATE INDEX ix_sand_system_login_captcha_expire_time
    ON sand_system_login_captcha (expire_time, id);
