-- sandadmin 1.x 宿主 · 迁移 0035 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4 LTS+；删表会丢数据，不可逆，靠升级前备份；只允许测试库或刚上线未写数据窗口经人工确认执行。

DROP TABLE IF EXISTS sand_open_webhook_delivery;
DROP TABLE IF EXISTS sand_open_webhook_subscription;
DROP TABLE IF EXISTS sand_open_api_key;
