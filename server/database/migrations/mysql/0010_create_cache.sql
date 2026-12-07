-- sandadmin 1.x 宿主 · 迁移 0010
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：时间列用 UTC datetime(3)；payload 用 blob，长度谓词用 OCTET_LENGTH；
-- id 无自增无默认，由应用在受保护事务内消费雪花号显式写入。
-- 可重建缓存副本表：只在 Redis 故障窗口服务白名单预热数据的兜底点查，非权威源。

CREATE TABLE sand_system_cache (
    id          bigint          NOT NULL,
    cache_key   varbinary(32)   NOT NULL,
    payload     blob            NULL,
    expire_time datetime(3)     NOT NULL,
    create_time datetime(3)     NOT NULL,
    update_time datetime(3)     NOT NULL,
    delete_time datetime(3)     NULL,
    CONSTRAINT pk_sand_system_cache PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_cache_cache_key UNIQUE (cache_key),
    CONSTRAINT ck_sand_system_cache_id CHECK (id > 0),
    CONSTRAINT ck_sand_system_cache_cache_key CHECK (OCTET_LENGTH(cache_key) = 32),
    CONSTRAINT ck_sand_system_cache_payload CHECK (payload IS NULL OR OCTET_LENGTH(payload) <= 32768),
    CONSTRAINT ck_sand_system_cache_expire_time CHECK (expire_time > update_time),
    CONSTRAINT ck_sand_system_cache_delete_time CHECK (delete_time IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='可重建缓存副本；仅服务白名单预热数据的故障兜底点查，非权威源';
