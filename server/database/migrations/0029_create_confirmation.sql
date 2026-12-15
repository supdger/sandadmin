-- sandadmin 1.x 宿主 · 迁移 0029
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

CREATE TABLE sand_ai_confirmation (
    id          bigint        NOT NULL,
    nonce_hash  char(64)      NOT NULL,
    expire_time timestamptz(0) NOT NULL,
    create_time timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_confirmation PRIMARY KEY (id),
    CONSTRAINT uk_sand_ai_confirmation_nonce_hash UNIQUE (nonce_hash)
);
