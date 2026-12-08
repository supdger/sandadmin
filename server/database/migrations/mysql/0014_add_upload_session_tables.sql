-- sandadmin 1.x 宿主 · 迁移 0014
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 新增分片上传会话与分片账本，承接原候选契约；不改既有文件行，旧扁平对象键继续按兼容读取路径可读。

CREATE TABLE sand_system_upload_task (
    id             bigint       NOT NULL AUTO_INCREMENT,
    session_key    char(32)     NOT NULL,                -- 服务端生成的 32 位十六进制会话键
    org_id         bigint       NOT NULL,                -- 组织边界；对象键统一 org/<org_id>/ 前缀
    original_name  varchar(255) NOT NULL,
    extension      varchar(16)  NOT NULL DEFAULT '',
    size_bytes     bigint       NOT NULL,
    chunk_size     int          NOT NULL,
    chunk_count    int          NOT NULL,
    sha256         char(64)     NOT NULL,
    state          varchar(16)  NOT NULL DEFAULT 'open', -- open/completed/aborted/expired
    uploader_id    bigint       NOT NULL,
    visibility     varchar(8)   NOT NULL DEFAULT 'private',
    storage_key    varchar(255) NULL,                    -- completed 后最终对象键；chunk 索引下另算暂存键
    file_id        bigint       NULL,
    create_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    complete_time  datetime     NULL,
    abort_time     datetime     NULL,
    expire_time    datetime     NOT NULL,
    CONSTRAINT pk_sand_system_upload_task PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_upload_task_session_key UNIQUE (session_key),
    CONSTRAINT ck_sand_system_upload_task_session CHECK (REGEXP_LIKE(session_key, '^[0-9a-f]{32}$')),
    CONSTRAINT ck_sand_system_upload_task_org CHECK (org_id > 0),
    CONSTRAINT ck_sand_system_upload_task_size CHECK (size_bytes > 0),
    CONSTRAINT ck_sand_system_upload_task_chunk_size CHECK (chunk_size > 0),
    CONSTRAINT ck_sand_system_upload_task_chunk_count CHECK (chunk_count > 0),
    CONSTRAINT ck_sand_system_upload_task_sha256 CHECK (REGEXP_LIKE(sha256, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_sand_system_upload_task_state CHECK (state IN ('open', 'completed', 'aborted', 'expired')),
    CONSTRAINT ck_sand_system_upload_task_visibility CHECK (visibility IN ('public', 'private')),
    CONSTRAINT ck_sand_system_upload_task_storage_key
        CHECK (storage_key IS NULL OR REGEXP_LIKE(storage_key, '^org/[1-9][0-9]*/[A-Za-z0-9][A-Za-z0-9/_-]{0,247}$')),
    CONSTRAINT ck_sand_system_upload_task_completion
        CHECK ((state = 'completed' AND complete_time IS NOT NULL AND file_id IS NOT NULL AND storage_key IS NOT NULL)
            OR (state <> 'completed')),
    CONSTRAINT fk_sand_system_upload_task_uploader
        FOREIGN KEY (uploader_id) REFERENCES sand_system_user (id) ON DELETE RESTRICT,
    CONSTRAINT fk_sand_system_upload_task_file
        FOREIGN KEY (file_id) REFERENCES sand_system_file (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='分片上传会话账本；终态只允许条件转换写入，过期清理由调度执行';
CREATE INDEX ix_sand_system_upload_task_org_state
    ON sand_system_upload_task (org_id, state, expire_time);
CREATE INDEX ix_sand_system_upload_task_uploader_state
    ON sand_system_upload_task (uploader_id, state);
CREATE INDEX ix_sand_system_upload_task_expire_open
    ON sand_system_upload_task (expire_time, state);

CREATE TABLE sand_system_upload_chunk (
    session_key   char(32)     NOT NULL,
    chunk_index   int          NOT NULL,
    size_bytes    int          NOT NULL,
    sha256        char(64)     NOT NULL,
    create_time   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_upload_chunk PRIMARY KEY (session_key, chunk_index),
    CONSTRAINT ck_sand_system_upload_chunk_session CHECK (REGEXP_LIKE(session_key, '^[0-9a-f]{32}$')),
    CONSTRAINT ck_sand_system_upload_chunk_index CHECK (chunk_index >= 0),
    CONSTRAINT ck_sand_system_upload_chunk_size CHECK (size_bytes >= 0),
    CONSTRAINT ck_sand_system_upload_chunk_sha256 CHECK (REGEXP_LIKE(sha256, '^[0-9a-f]{64}$')),
    CONSTRAINT fk_sand_system_upload_chunk_task
        FOREIGN KEY (session_key) REFERENCES sand_system_upload_task (session_key) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='上传会话分片到账记录；同分片重复写入按主键幂等去重';
