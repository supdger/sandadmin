-- sandadmin 1.x 宿主 · 迁移 0046
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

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
