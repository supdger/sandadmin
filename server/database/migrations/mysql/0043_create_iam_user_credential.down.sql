-- sandadmin 1.x 宿主 · 迁移 0043 回退
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移。
-- 删除 iam_user_credential；表内数据不可由本脚本恢复，靠升级前备份。

DROP TABLE IF EXISTS iam_user_credential;
