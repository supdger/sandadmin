-- sandadmin 1.x 宿主 · 迁移 0044
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- MySQL 8.4+；事务内执行。建立插件状态与装配代次事件账本，为状态与装配代次保留审计账本。
CREATE TABLE sand_system_plugin_state_event (
    id            bigint       NOT NULL AUTO_INCREMENT,
    event_type    varchar(16)  NOT NULL,
    plugin_code   varchar(64)  NULL,
    state_version bigint       NOT NULL DEFAULT 0,
    release_id    varchar(128) NOT NULL DEFAULT '',
    create_time   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_plugin_state_event PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_plugin_state_event_type CHECK (event_type IN ('state', 'assembly')),
    CONSTRAINT ck_sand_system_plugin_state_event_state_version CHECK (state_version >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='插件状态与装配代次事件账本；只增不改；全局单调版本由运行态单行计数器维护';
