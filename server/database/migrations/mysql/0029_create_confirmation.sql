-- sandadmin 1.x 宿主 · 迁移 0029
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

CREATE TABLE sand_ai_confirmation (
    id          bigint   NOT NULL,
    nonce_hash  char(64) NOT NULL,
    expire_time datetime NOT NULL,
    create_time datetime NOT NULL,
    CONSTRAINT pk_sand_ai_confirmation PRIMARY KEY (id),
    CONSTRAINT uk_sand_ai_confirmation_nonce_hash UNIQUE (nonce_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
