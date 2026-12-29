-- sandadmin 1.x 宿主 · 迁移 0045
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- MySQL 8.4+；事务内执行。建立单行插件运行态指针，保存全局单调版本与活动装配代次。
CREATE TABLE sand_system_plugin_runtime_state (
    id                             smallint     NOT NULL,
    global_state_version           bigint       NOT NULL DEFAULT 0,
    assembly_release_id            varchar(128) NOT NULL DEFAULT '',
    previous_assembly_release_id   varchar(128) NOT NULL DEFAULT '',
    update_time                    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_plugin_runtime_state PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_plugin_runtime_state_singleton CHECK (id = 1),
    CONSTRAINT ck_sand_system_plugin_runtime_state_version CHECK (global_state_version >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='插件运行态单行指针；全局状态版本与活动装配代次只在事务内原子推进';
