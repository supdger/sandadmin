-- sandadmin 1.x 宿主 · 迁移 0034
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 配置中心、树形字典与流式导入导出支撑结构：配置当前值与事件账本、
-- 导入幂等认领、导出任务组织隔离登记；不写业务数据。

ALTER TABLE sand_system_dict_type
    ADD COLUMN kind varchar(8) NOT NULL DEFAULT 'enum' AFTER name,
    ADD COLUMN revision bigint NOT NULL DEFAULT 1 AFTER kind,
    ADD CONSTRAINT ck_sand_system_dict_type_kind CHECK (kind IN ('enum', 'tree'));

ALTER TABLE sand_system_dict_item
    ADD COLUMN parent_value varchar(64) NULL AFTER value;
CREATE INDEX ix_sand_system_dict_item_parent
    ON sand_system_dict_item (type_id, parent_value);

CREATE TABLE sand_system_config_value (
    id           bigint NOT NULL AUTO_INCREMENT,
    scope        varchar(16) NOT NULL,
    owner_key    varchar(64) NOT NULL,
    config_key   varchar(128) NOT NULL,
    value_text   text NOT NULL,
    create_time  datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time  datetime NULL,
    CONSTRAINT pk_sand_system_config_value PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_config_value_scope UNIQUE (scope, owner_key, config_key),
    CONSTRAINT ck_sand_system_config_value_scope CHECK (scope IN ('platform', 'org'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='动态配置当前值；secret 只存密文';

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
CREATE INDEX ix_sand_system_config_event_scope
    ON sand_system_config_event (scope, owner_key, id);

CREATE TABLE sand_system_import_claim (
    id           bigint NOT NULL AUTO_INCREMENT,
    org_key      varchar(64) NOT NULL,
    kind         varchar(64) NOT NULL,
    claim_hash   char(64) NOT NULL,
    claim_token  char(64) NOT NULL,
    create_time  datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_import_claim PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_import_claim_scope UNIQUE (org_key, kind, claim_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='导入幂等认领；claim_token 判定并发首次写入者';
CREATE INDEX ix_sand_system_import_claim_org
    ON sand_system_import_claim (org_key, kind, id);

CREATE TABLE sand_system_export_task (
    id           bigint NOT NULL,
    org_key      varchar(64) NOT NULL,
    kind         varchar(64) NOT NULL,
    state        varchar(16) NOT NULL,
    create_time  datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_export_task PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_export_task_state CHECK (state IN ('queued', 'running', 'succeeded', 'failed', 'cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='导出任务组织隔离登记；id 使用应用雪花编号';
CREATE INDEX ix_sand_system_export_task_org
    ON sand_system_export_task (org_key, id);
