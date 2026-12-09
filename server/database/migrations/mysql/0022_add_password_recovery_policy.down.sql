-- sandadmin 1.x 宿主 · 增量迁移 0022 回退
-- 目标数据库：MySQL 8.4+；仅用于测试库验证与应急窗口，生产不执行回退脚本。
-- 删除找回令牌、出箱与历史密码摘要表会丢失对应审计性安全数据，属不可逆步骤，生产靠升级前备份恢复。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚。

DROP TABLE IF EXISTS sand_system_password_history;
DROP TABLE IF EXISTS sand_system_recovery_outbox;
DROP TABLE IF EXISTS sand_system_recovery_outbox_mutex;
DROP TABLE IF EXISTS sand_system_recovery_ticket;

-- 旧结构没有 expired 取值； downgrade 时保留强制改密要求，归入策略升级原因。
UPDATE sand_system_user SET must_change_reason = 'policy_upgrade' WHERE must_change_reason = 'expired';

ALTER TABLE sand_system_user
    DROP CHECK ck_sand_system_user_contact_version;
ALTER TABLE sand_system_user
    DROP COLUMN contact_version;
ALTER TABLE sand_system_user
    DROP CHECK ck_sand_system_user_must_change_reason;
ALTER TABLE sand_system_user
    ADD CONSTRAINT ck_sand_system_user_must_change_reason
    CHECK (must_change_reason IS NULL
           OR must_change_reason IN ('temp', 'policy_upgrade', 'system_upgrade'));
