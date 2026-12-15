-- sandadmin 1.x 宿主 · 迁移 0042
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

CREATE TABLE sand_system_config_event (
    id           bigint NOT NULL,
    scope        varchar(16) NOT NULL,
    owner_key    varchar(64) NOT NULL,
    config_key   varchar(128) NOT NULL,
    action       varchar(16) NOT NULL,
    create_time  timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_config_event PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_config_event_scope CHECK (scope IN ('platform', 'org')),
    CONSTRAINT ck_sand_system_config_event_action CHECK (action IN ('write', 'remove'))
);

COMMENT ON TABLE sand_system_config_event IS '配置变更事件账本；id 使用应用雪花编号，行数作为热刷新版本号';
