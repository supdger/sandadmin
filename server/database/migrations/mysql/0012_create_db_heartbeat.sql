-- sandadmin 1.x 宿主 · 迁移 0012
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。

CREATE TABLE sand_system_db_heartbeat (
    id             smallint     NOT NULL,
    epoch_key      char(32)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '授权部署拓扑代次',
    sequence_no    bigint       NOT NULL COMMENT '单调心跳序号',
    heartbeat_time datetime(3)  NOT NULL COMMENT '写主数据库 UTC 时间',
    create_time    datetime(3)  NOT NULL,
    update_time    datetime(3)  NOT NULL,
    delete_time    datetime(3)  NULL,
    CONSTRAINT pk_sand_system_db_heartbeat PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_db_heartbeat_id CHECK (id = 1),
    CONSTRAINT ck_sand_system_db_heartbeat_epoch_key CHECK (epoch_key REGEXP '^[0-9a-f]{32}$'),
    CONSTRAINT ck_sand_system_db_heartbeat_sequence_no CHECK (sequence_no > 0),
    CONSTRAINT ck_sand_system_db_heartbeat_delete_time CHECK (delete_time IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin COMMENT='复制心跳；单行；只在已验证写主推进';
