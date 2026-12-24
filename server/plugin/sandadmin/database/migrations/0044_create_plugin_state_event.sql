-- sandadmin 1.x 宿主 · 迁移 0044
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；事务内执行。建立插件状态与装配代次事件账本，为状态与装配代次保留审计账本。
CREATE TABLE sand_system_plugin_state_event (
    id            bigint GENERATED ALWAYS AS IDENTITY,
    event_type    varchar(16)  NOT NULL,
    plugin_code   varchar(64)  NULL,
    state_version bigint       NOT NULL DEFAULT 0,
    release_id    varchar(128) NOT NULL DEFAULT '',
    create_time   timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_plugin_state_event PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_plugin_state_event_type CHECK (event_type IN ('state', 'assembly')),
    CONSTRAINT ck_sand_system_plugin_state_event_state_version CHECK (state_version >= 0)
);
COMMENT ON TABLE sand_system_plugin_state_event IS '插件状态与装配代次事件账本；只增不改；全局单调版本由运行态单行计数器维护';
COMMENT ON COLUMN sand_system_plugin_state_event.event_type IS 'state=插件状态推进；assembly=活动装配代次发布';
COMMENT ON COLUMN sand_system_plugin_state_event.state_version IS '状态事件记录插件持久单调版本；装配事件固定为 0';
COMMENT ON COLUMN sand_system_plugin_state_event.release_id IS '装配事件记录当前活动装配代次；状态事件冗余记录写入时装配代次';
