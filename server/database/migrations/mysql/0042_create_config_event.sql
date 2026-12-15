-- sandadmin 1.x 宿主 · 迁移 0042
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

CREATE TABLE sand_system_config_event (
    id           bigint NOT NULL AUTO_INCREMENT,
    scope        varchar(16) NOT NULL,
    owner_key    varchar(64) NOT NULL,
    config_key   varchar(128) NOT NULL,
    action       varchar(16) NOT NULL,
    create_time  datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_config_event PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_config_event_scope CHECK (scope IN ('platform', 'org')),
    CONSTRAINT ck_sand_system_config_event_action CHECK (action IN ('write', 'remove'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='配置变更事件账本；行数作为热刷新版本号';
