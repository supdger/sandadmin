-- sandadmin 1.x 宿主 · 迁移 0012 回退
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 删除机器令牌表并去掉会话 credential_version。机器令牌明文本就不可恢复；
-- 回退后旧会话只剩用户当前版本口径，数据恢复靠升级前备份。

DROP TABLE sand_system_api_token;

ALTER TABLE sand_system_session DROP CONSTRAINT ck_sand_system_session_credential_version;
ALTER TABLE sand_system_session DROP COLUMN sudo_until_time;
ALTER TABLE sand_system_session DROP COLUMN credential_version;
