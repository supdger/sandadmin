-- sandadmin 1.x 宿主 · 迁移 0078
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；新增插件数据库对象所有权登记表 sand_system_plugin_object。

CREATE TABLE sand_system_plugin_object (
    id                  int          NOT NULL AUTO_INCREMENT COMMENT '对象所有权登记自增主键',
    plugin_code         varchar(64)  NOT NULL COMMENT '对象归属插件标识',
    connection_name     varchar(64)  NOT NULL COMMENT '目标数据库连接名',
    database_identity   varchar(128) NOT NULL COLLATE utf8mb4_0900_bin COMMENT '目标数据库物理身份标识',
    schema_name         varchar(64)  NOT NULL COLLATE utf8mb4_0900_bin COMMENT '对象所属 schema 名称',
    object_type         varchar(24)  NOT NULL COLLATE utf8mb4_0900_bin COMMENT '对象类型（table/index/sequence/view/constraint/type）',
    object_name         varchar(128) NOT NULL COLLATE utf8mb4_0900_bin COMMENT '数据库规范化对象名称',
    migration_namespace varchar(64)  NOT NULL COMMENT '创建该对象的迁移命名空间',
    migration_version   char(4)      NOT NULL COMMENT '创建该对象的 4 位迁移版本号',
    definition_hash     char(64)     NOT NULL COMMENT '审定结构定义 SHA-256 摘要',
    created_request_id  bigint       NULL COMMENT '创建该对象时的生命周期申请 ID',
    ownership_state     varchar(16)  NOT NULL DEFAULT 'active' COMMENT '所有权状态（active/retained/purged）',
    create_time         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '登记创建时间',
    update_time         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '登记更新时间',
    CONSTRAINT pk_sand_system_plugin_object PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_plugin_object_identity
        UNIQUE (database_identity, schema_name, object_type, object_name),
    CONSTRAINT ck_sand_system_plugin_object_state
        CHECK (ownership_state IN ('active', 'retained', 'purged')),
    CONSTRAINT ck_sand_system_plugin_object_type
        CHECK (object_type IN ('table', 'index', 'sequence', 'view', 'constraint', 'type')),
    CONSTRAINT ck_sand_system_plugin_object_identity_trim
        CHECK (database_identity = TRIM(TRAILING ' ' FROM database_identity)
               AND schema_name = TRIM(TRAILING ' ' FROM schema_name)
               AND object_type = TRIM(TRAILING ' ' FROM object_type)
               AND object_name = TRIM(TRAILING ' ' FROM object_name)),
    CONSTRAINT ck_sand_system_plugin_object_version
        CHECK (REGEXP_LIKE(migration_version, '^[0-9]{4}$')),
    CONSTRAINT ck_sand_system_plugin_object_hash
        CHECK (REGEXP_LIKE(definition_hash, '^[0-9a-f]{64}$')),
    CONSTRAINT fk_sand_system_plugin_object_request
        FOREIGN KEY (created_request_id) REFERENCES sand_system_lifecycle_request (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='插件数据库对象所有权登记；由宿主依据经核验迁移结果写入，禁止插件自报前缀取得删表权';
