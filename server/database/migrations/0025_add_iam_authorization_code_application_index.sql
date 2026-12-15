-- sandadmin 1.x 宿主 · 迁移 0025
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 按应用审计授权码，并支撑应用外键。

CREATE INDEX ix_iam_authorization_code_application ON iam_authorization_code (application_id);
