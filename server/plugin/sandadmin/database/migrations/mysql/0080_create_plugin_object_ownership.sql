-- sandadmin 1.x 宿主 · 迁移 0080
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 数据库对象所有权账本

CREATE TABLE sand_system_plugin_object (
    id                  bigint NOT NULL AUTO_INCREMENT,
    plugin_code         varchar(64)  NOT NULL,
    connection_name     varchar(64)  NOT NULL DEFAULT 'default',
    database_identity   varchar(128) NOT NULL,
    schema_name         varchar(64)  NOT NULL,
    object_type         varchar(24)  NOT NULL,
    object_name         varchar(128) NOT NULL,
    migration_namespace varchar(128) NOT NULL,
    migration_version   varchar(128) NOT NULL,
    definition_hash     char(64)     NOT NULL,
    created_request_id  bigint       NULL,
    ownership_state     varchar(16)  NOT NULL DEFAULT 'active',
    create_time         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_plugin_object PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_plugin_object_identity
        UNIQUE (database_identity, schema_name, object_type, object_name),
    CONSTRAINT ck_sand_system_plugin_object_code
        CHECK (REGEXP_LIKE(plugin_code, '^[a-z0-9][a-z0-9_-]{0,63}$')),
    CONSTRAINT ck_sand_system_plugin_object_type
        CHECK (object_type IN ('table', 'view', 'sequence', 'index')),
    CONSTRAINT ck_sand_system_plugin_object_state
        CHECK (ownership_state IN ('active', 'retained', 'purged')),
    CONSTRAINT ck_sand_system_plugin_object_definition_hash
        CHECK (REGEXP_LIKE(definition_hash, '^[0-9a-f]{64}$'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='插件数据库对象所有权；禁止按前缀推导删除权；purged 行保留为离线清理证据';
