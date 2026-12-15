-- sandadmin 1.x 宿主 · 迁移 0046
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

CREATE TABLE sand_system_export_task (
    id           bigint NOT NULL,
    org_key      varchar(64) NOT NULL,
    kind         varchar(64) NOT NULL,
    state        varchar(16) NOT NULL,
    create_time  timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_export_task PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_export_task_state CHECK (state IN ('queued', 'running', 'succeeded', 'failed', 'cancelled'))
);

COMMENT ON TABLE sand_system_export_task IS '导出任务组织隔离登记；id 使用应用雪花编号';
