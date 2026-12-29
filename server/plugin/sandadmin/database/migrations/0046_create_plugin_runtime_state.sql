-- sandadmin 1.x 宿主 · 迁移 0045
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；事务内执行。建立单行插件运行态指针，保存全局单调版本与活动装配代次。
CREATE TABLE sand_system_plugin_runtime_state (
    id                             smallint     NOT NULL,
    global_state_version           bigint       NOT NULL DEFAULT 0,
    assembly_release_id            varchar(128) NOT NULL DEFAULT '',
    previous_assembly_release_id   varchar(128) NOT NULL DEFAULT '',
    update_time                    timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_plugin_runtime_state PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_plugin_runtime_state_singleton CHECK (id = 1),
    CONSTRAINT ck_sand_system_plugin_runtime_state_version CHECK (global_state_version >= 0)
);
COMMENT ON TABLE sand_system_plugin_runtime_state IS '插件运行态单行指针；全局状态版本与活动装配代次只在事务内原子推进';
COMMENT ON COLUMN sand_system_plugin_runtime_state.global_state_version IS '跨插件全局单调状态版本；只增不降，用于证明运行态缓存新鲜';
COMMENT ON COLUMN sand_system_plugin_runtime_state.assembly_release_id IS '当前活动装配代次；切换必须满足 expected_previous_release_id 原子条件';
