-- sandadmin 1.x 宿主 · 迁移 0017
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

CREATE TABLE sand_system_upload_chunk (
    id            bigint       NOT NULL,
    session_key   char(32)     NOT NULL,
    chunk_index   integer      NOT NULL,
    size_bytes    integer      NOT NULL,
    sha256        char(64)     NOT NULL,
    create_time   timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time   timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_upload_chunk PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_upload_chunk_session_index UNIQUE (session_key, chunk_index),
    CONSTRAINT ck_sand_system_upload_chunk_session CHECK (session_key ~ '^[0-9a-f]{32}$'),
    CONSTRAINT ck_sand_system_upload_chunk_index CHECK (chunk_index >= 0),
    CONSTRAINT ck_sand_system_upload_chunk_size CHECK (size_bytes >= 0),
    CONSTRAINT ck_sand_system_upload_chunk_sha256 CHECK (sha256 ~ '^[0-9a-f]{64}$')
);

COMMENT ON TABLE sand_system_upload_chunk IS '上传会话分片到账记录；id 使用应用雪花编号，同分片重复写入按唯一约束幂等去重';
