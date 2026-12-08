-- sandadmin 1.x 宿主 · 迁移 0012
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 复制心跳单行表：只在已验证写主上推进，副本按同一复制流读取已应用心跳。

CREATE TABLE sand_system_db_heartbeat (
    id             smallint        NOT NULL,
    epoch_key      char(32)        NOT NULL COLLATE "C",
    sequence_no    bigint          NOT NULL,
    heartbeat_time timestamptz(3)  NOT NULL,
    create_time    timestamptz(3)  NOT NULL,
    update_time    timestamptz(3)  NOT NULL,
    delete_time    timestamptz(3)  NULL,
    CONSTRAINT pk_sand_system_db_heartbeat PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_db_heartbeat_id CHECK (id = 1),
    CONSTRAINT ck_sand_system_db_heartbeat_epoch_key CHECK (epoch_key ~ '^[0-9a-f]{32}$'),
    CONSTRAINT ck_sand_system_db_heartbeat_sequence_no CHECK (sequence_no > 0),
    CONSTRAINT ck_sand_system_db_heartbeat_delete_time CHECK (delete_time IS NULL)
);
COMMENT ON TABLE sand_system_db_heartbeat IS '复制心跳；单行；只在已验证写主推进';
COMMENT ON COLUMN sand_system_db_heartbeat.epoch_key IS '授权部署拓扑代次';
COMMENT ON COLUMN sand_system_db_heartbeat.sequence_no IS '单调心跳序号';
COMMENT ON COLUMN sand_system_db_heartbeat.heartbeat_time IS '写主数据库时间';
