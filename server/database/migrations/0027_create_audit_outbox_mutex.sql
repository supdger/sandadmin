-- sandadmin 1.x 宿主 · 迁移 0027
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。


CREATE TABLE IF NOT EXISTS sand_system_audit_outbox_mutex (
    scope       varchar(16)    NOT NULL,
    create_time timestamptz(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time timestamptz(6) NULL,
    CONSTRAINT pk_sand_system_audit_outbox_mutex PRIMARY KEY (scope),
    CONSTRAINT ck_sand_system_audit_outbox_mutex_scope CHECK (scope = 'global')
);
COMMENT ON TABLE sand_system_audit_outbox_mutex IS '审计出箱容量互斥行；只用于序列化准入检查与写入';
INSERT INTO sand_system_audit_outbox_mutex (scope) VALUES ('global')
ON CONFLICT (scope) DO NOTHING;
