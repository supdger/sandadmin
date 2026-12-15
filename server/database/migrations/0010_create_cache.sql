-- sandadmin 1.x 宿主 · 迁移 0010
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 可重建缓存副本表：只在 Redis 故障窗口服务白名单预热数据的兜底点查，
-- 不是权威源、不设源表加载器；id 由应用在受保护事务内消费雪花号写入，
-- 同键刷新保留原 id，过期行由维护进程硬删。

CREATE TABLE sand_system_cache (
    id          bigint          NOT NULL,
    cache_key   bytea           NOT NULL,
    payload     bytea           NULL,
    expire_time timestamptz(3)  NOT NULL,
    create_time timestamptz(3)  NOT NULL,
    update_time timestamptz(3)  NOT NULL,
    delete_time timestamptz(3)  NULL,
    CONSTRAINT pk_sand_system_cache PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_cache_cache_key UNIQUE (cache_key),
    CONSTRAINT ck_sand_system_cache_id CHECK (id > 0),
    CONSTRAINT ck_sand_system_cache_cache_key CHECK (octet_length(cache_key) = 32),
    CONSTRAINT ck_sand_system_cache_payload CHECK (payload IS NULL OR octet_length(payload) <= 32768),
    CONSTRAINT ck_sand_system_cache_expire_time CHECK (expire_time > update_time),
    CONSTRAINT ck_sand_system_cache_delete_time CHECK (delete_time IS NULL)
);
COMMENT ON TABLE sand_system_cache IS '可重建缓存副本；仅服务白名单预热数据的故障兜底点查，非权威源';
COMMENT ON COLUMN sand_system_cache.id IS '雪花主键，应用在受保护事务内发号写入，同键刷新保留原值';
COMMENT ON COLUMN sand_system_cache.cache_key IS '完整版本键摘要，预映像 SHA-256 恰 32 字节';
COMMENT ON COLUMN sand_system_cache.payload IS '编码载荷，UTF-8 JSON；NULL 为空值占位，非空最多 32768 字节';
COMMENT ON COLUMN sand_system_cache.expire_time IS '排他到期点，必须晚于本行更新时间';
