-- sandadmin 1.x 宿主 · 迁移 0004
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：无；MODIFY 重述完整列属性。
-- 基线把 sand_system_announcement.level 建成 varchar(8)，装不下枚举值 important（9 个字符）。
-- 只加宽列，不改已发布的 0001，CHECK 取值不变；MODIFY 重述完整列属性。

ALTER TABLE sand_system_announcement
    MODIFY COLUMN level varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'normal';
