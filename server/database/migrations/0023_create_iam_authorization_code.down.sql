-- sandadmin 1.x 宿主 · 迁移 0023 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 删除 iam_authorization_code；表内数据不可由本脚本恢复，靠升级前备份。

DROP TABLE IF EXISTS iam_authorization_code;
