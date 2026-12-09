-- sandadmin 1.x 宿主 · 迁移 0036
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 插件五态生命周期账本：org_key + plugin_code 隔离，upgrading 暂态保留升级前
-- 稳定态与版本，进程中断后的恢复路径能据此回滚；不写插件业务数据。

CREATE TABLE sand_system_plugin_lifecycle (
    id               bigint NOT NULL AUTO_INCREMENT,
    org_key          varchar(64) NOT NULL,
    plugin_code      varchar(64) NOT NULL,
    state            varchar(16) NOT NULL,
    version          varchar(32) NULL,
    target_version   varchar(32) NULL,
    rollback_state   varchar(16) NULL,
    rollback_version varchar(32) NULL,
    create_time      datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time      datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_plugin_lifecycle PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_plugin_lifecycle_org_plugin UNIQUE (org_key, plugin_code),
    CONSTRAINT ck_sand_system_plugin_lifecycle_org
        CHECK (REGEXP_LIKE(org_key, '^[a-z0-9][a-z0-9_-]{0,63}$')),
    CONSTRAINT ck_sand_system_plugin_lifecycle_plugin
        CHECK (REGEXP_LIKE(plugin_code, '^sand-[a-z0-9]+(-[a-z0-9]+)*$')),
    CONSTRAINT ck_sand_system_plugin_lifecycle_state
        CHECK (state IN ('installed', 'enabled', 'disabled', 'upgrading', 'uninstalled')),
    CONSTRAINT ck_sand_system_plugin_lifecycle_versions
        CHECK ((version IS NULL OR REGEXP_LIKE(version,
                '^(0|[1-9][0-9]*)[.](0|[1-9][0-9]*)[.](0|[1-9][0-9]*)$'))
               AND (target_version IS NULL OR REGEXP_LIKE(target_version,
                '^(0|[1-9][0-9]*)[.](0|[1-9][0-9]*)[.](0|[1-9][0-9]*)$'))
               AND (rollback_version IS NULL OR REGEXP_LIKE(rollback_version,
                '^(0|[1-9][0-9]*)[.](0|[1-9][0-9]*)[.](0|[1-9][0-9]*)$'))),
    CONSTRAINT ck_sand_system_plugin_lifecycle_rollback_state
        CHECK (rollback_state IS NULL OR rollback_state IN ('installed', 'enabled', 'disabled')),
    CONSTRAINT ck_sand_system_plugin_lifecycle_shape
        CHECK ((state = 'uninstalled'
                AND version IS NULL AND target_version IS NULL
                AND rollback_state IS NULL AND rollback_version IS NULL)
               OR (state IN ('installed', 'enabled', 'disabled')
                AND version IS NOT NULL AND target_version IS NULL
                AND rollback_state IS NULL AND rollback_version IS NULL)
               OR (state = 'upgrading'
                AND version IS NOT NULL AND target_version IS NOT NULL
                AND rollback_state IN ('installed', 'enabled', 'disabled')
                AND rollback_version IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='插件五态生命周期账本；upgrading 保留升级前稳定态与版本供回滚恢复';
