-- sandadmin 1.x 宿主 · 迁移 0014 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0014_add_login_captcha_expire_index。
DROP INDEX ix_sand_system_login_captcha_expire_time ON sand_system_login_captcha;
