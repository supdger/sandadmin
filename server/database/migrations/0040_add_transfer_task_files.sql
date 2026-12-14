-- sandadmin 1.x 宿主 · 迁移 0040
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 配置/字典导入导出任务文件与导入预检批次；批次内容只在短时效内保存，过期拒绝确认。

ALTER TABLE sand_system_export_task
    ADD COLUMN IF NOT EXISTS file_name varchar(255) NULL,
    ADD COLUMN IF NOT EXISTS file_path varchar(1024) NULL,
    ADD COLUMN IF NOT EXISTS finish_time timestamptz(0) NULL,
    ADD COLUMN IF NOT EXISTS error_message varchar(500) NULL;
COMMENT ON COLUMN sand_system_export_task.file_name IS '下载展示文件名；导入批次时为原上传文件名';
COMMENT ON COLUMN sand_system_export_task.file_path IS '服务端私有存储路径，不直接对外';
COMMENT ON COLUMN sand_system_export_task.finish_time IS '任务完成时间；未完成为 NULL';
COMMENT ON COLUMN sand_system_export_task.error_message IS '失败摘要；不含配置值内容';

CREATE TABLE IF NOT EXISTS sand_system_import_batch (
    id           bigint       NOT NULL,
    org_key      varchar(64)  NOT NULL,
    file_name    varchar(255) NOT NULL,
    payload_json jsonb        NOT NULL,
    state        varchar(16)  NOT NULL,
    expire_time  timestamptz(0) NOT NULL,
    create_time  timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_import_batch PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_import_batch_state CHECK (state IN ('pending', 'confirmed', 'expired'))
);
CREATE INDEX IF NOT EXISTS ix_sand_system_import_batch_org
    ON sand_system_import_batch (org_key, id);
COMMENT ON TABLE sand_system_import_batch IS '配置/字典导入预检批次；payload_json 为待确认导入原文，过期不可确认';
