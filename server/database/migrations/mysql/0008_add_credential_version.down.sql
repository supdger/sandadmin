-- sandadmin 1.x 宿主 · 迁移 0008 回退
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，不能依赖单事务整体回滚。
-- 删除机器令牌表并去掉会话 credential_version。机器令牌明文本就不可恢复；
-- 回退后旧会话只剩用户当前版本口径，数据恢复靠升级前备份。

DROP TABLE sand_system_api_token;

ALTER TABLE sand_system_session DROP CHECK ck_sand_system_session_credential_version;
ALTER TABLE sand_system_session DROP COLUMN sudo_until_time;
ALTER TABLE sand_system_session DROP COLUMN credential_version;
