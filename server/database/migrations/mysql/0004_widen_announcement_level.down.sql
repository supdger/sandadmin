-- sandadmin 1.x 宿主 · 迁移 0004 回退
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名回退迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：无；MODIFY 重述完整列属性。
-- 把 sand_system_announcement.level 收回 varchar(8)；MODIFY 重述完整列属性。
-- 收窄是丢数据方向：已写入的超长 level 值会让本脚本报错；已丢长度不在这里恢复，靠升级前备份。

ALTER TABLE sand_system_announcement
    MODIFY COLUMN level varchar(8) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'normal';
