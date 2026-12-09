-- sandadmin 1.x 宿主 · 迁移 0021 回退
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 删除双因素与 sudo 扩展结构，并还原会话吊销原因 CHECK；表内安全材料随 DROP 删除，恢复靠升级前备份。

DROP TABLE IF EXISTS sand_system_mfa_recovery_code;
DROP TABLE IF EXISTS sand_system_mfa_credential;
ALTER TABLE sand_system_role DROP COLUMN must_enroll_mfa;

UPDATE sand_system_session SET revoked_reason = 'password_reset'
WHERE revoked_reason = 'mfa_reset';

ALTER TABLE sand_system_session DROP CONSTRAINT ck_sand_system_session_revoked;
ALTER TABLE sand_system_session
    ADD CONSTRAINT ck_sand_system_session_revoked
        CHECK ((revoked_time IS NULL AND revoked_reason IS NULL)
               OR (revoked_time IS NOT NULL AND revoked_reason IN
                   ('logout', 'kicked', 'password_changed',
                    'password_reset', 'user_disabled', 'user_deleted')));
ALTER TABLE sand_system_session
    DROP CONSTRAINT ck_sand_system_session_access_scope,
    DROP CONSTRAINT ck_sand_system_session_sudo_scope,
    DROP COLUMN access_scope,
    DROP COLUMN sudo_scope,
    DROP COLUMN sudo_until_time;
