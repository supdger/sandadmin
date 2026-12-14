-- sandadmin 1.x 宿主 · 迁移 0040
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4 LTS+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 配置/字典导入导出任务文件与导入预检批次；批次内容只在短时效内保存，过期拒绝确认。

ALTER TABLE sand_system_export_task
    ADD COLUMN file_name varchar(255) NULL COMMENT '下载展示文件名；导入批次时为原上传文件名',
    ADD COLUMN file_path varchar(1024) NULL COMMENT '服务端私有存储路径，不直接对外',
    ADD COLUMN finish_time datetime NULL COMMENT '任务完成时间；未完成为 NULL',
    ADD COLUMN error_message varchar(500) NULL COMMENT '失败摘要；不含配置值内容';

CREATE TABLE sand_system_import_batch (
    id           bigint       NOT NULL,
    org_key      varchar(64)  NOT NULL,
    file_name    varchar(255) NOT NULL,
    payload_json json         NOT NULL,
    state        varchar(16)  NOT NULL,
    expire_time  datetime     NOT NULL,
    create_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_import_batch PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_import_batch_state CHECK (state IN ('pending', 'confirmed', 'expired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_sand_system_import_batch_org
    ON sand_system_import_batch (org_key, id);
