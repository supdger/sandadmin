-- sandadmin 1.x 宿主 · 迁移 0041
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

CREATE TABLE sand_system_config_value (
    id           int unsigned NOT NULL AUTO_INCREMENT,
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
