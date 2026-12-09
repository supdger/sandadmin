-- sandadmin 1.x 宿主 · 迁移 0027
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4 LTS+；迁移执行器逐语句执行；MySQL DDL 隐式提交，失败时按账本指引人工恢复。


CREATE TABLE IF NOT EXISTS sand_system_audit_outbox_mutex (
    scope       varchar(16) NOT NULL,
    create_time datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    update_time datetime(6) NULL,
    CONSTRAINT pk_sand_system_audit_outbox_mutex PRIMARY KEY (scope),
    CONSTRAINT ck_sand_system_audit_outbox_mutex_scope CHECK (scope = 'global')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='审计出箱容量互斥行；只用于序列化准入检查与写入';
INSERT IGNORE INTO sand_system_audit_outbox_mutex (scope) VALUES ('global');
