-- sandadmin 1.x 宿主 · 迁移 0013
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。

CREATE TABLE sand_system_db_sticky (
    id          varbinary(32)  NOT NULL COMMENT '部署域、连接名和主体长度前缀编码的 SHA-256',
    write_token varbinary(16)  NOT NULL COMMENT '一次成功候选写的随机确认令牌',
    expire_time datetime(3)    NULL COMMENT '粘滞截止；NULL 表示写已提交但确认未完成',
    create_time datetime(3)    NOT NULL,
    update_time datetime(3)    NOT NULL,
    delete_time datetime(3)    NULL,
    CONSTRAINT pk_sand_system_db_sticky PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_db_sticky_id CHECK (LENGTH(id) = 32),
    CONSTRAINT ck_sand_system_db_sticky_write_token CHECK (LENGTH(write_token) = 16),
    CONSTRAINT ck_sand_system_db_sticky_delete_time CHECK (delete_time IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin COMMENT='写后读粘滞；按已认证主体和逻辑连接区分';
