-- sandadmin 1.x 宿主 · 迁移 0013
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 写后读粘滞标记与业务提交同库；id 是部署域、连接名、已认证主体长度前缀编码后的 SHA-256。

CREATE TABLE sand_system_db_sticky (
    id          bytea           NOT NULL,
    write_token bytea           NOT NULL,
    expire_time timestamptz(3)  NULL,
    create_time timestamptz(3)  NOT NULL,
    update_time timestamptz(3)  NOT NULL,
    delete_time timestamptz(3)  NULL,
    CONSTRAINT pk_sand_system_db_sticky PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_db_sticky_id CHECK (octet_length(id) = 32),
    CONSTRAINT ck_sand_system_db_sticky_write_token CHECK (octet_length(write_token) = 16),
    CONSTRAINT ck_sand_system_db_sticky_delete_time CHECK (delete_time IS NULL)
);
COMMENT ON TABLE sand_system_db_sticky IS '写后读粘滞；按已认证主体和逻辑连接区分';
COMMENT ON COLUMN sand_system_db_sticky.id IS '部署域、连接名和主体长度前缀编码的 SHA-256';
COMMENT ON COLUMN sand_system_db_sticky.write_token IS '一次成功候选写的随机确认令牌';
COMMENT ON COLUMN sand_system_db_sticky.expire_time IS '粘滞截止；NULL 表示写已提交但确认未完成';
