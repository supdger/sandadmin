-- sandadmin 1.x 宿主 · 迁移 0009
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：时间列用 UTC datetime(3)，长度谓词用 CHAR_LENGTH/OCTET_LENGTH；
-- id 为 int AUTO_INCREMENT（有符号），与 PG IDENTITY 同语义。
-- 登记资源的数据库写入租约表：每把锁一行，fence_token 单调递增承载 fencing 代数。

CREATE TABLE sand_system_lock (
    id          int             NOT NULL AUTO_INCREMENT,
    lock_key    varchar(128)    NOT NULL,
    owner_id    varchar(32)     NULL,
    lease_token varbinary(32)   NULL,
    expire_time datetime(3)     NULL,
    fence_token bigint          NOT NULL DEFAULT 0,
    create_time datetime(3)     NOT NULL,
    update_time datetime(3)     NOT NULL,
    delete_time datetime(3)     NULL,
    CONSTRAINT pk_sand_system_lock PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_lock_lock_key UNIQUE (lock_key),
    CONSTRAINT ck_sand_system_lock_fence_token CHECK (fence_token >= 0),
    CONSTRAINT ck_sand_system_lock_lease CHECK (
        (owner_id IS NULL AND lease_token IS NULL AND expire_time IS NULL)
        OR (
            owner_id IS NOT NULL AND CHAR_LENGTH(owner_id) = 32
            AND lease_token IS NOT NULL AND OCTET_LENGTH(lease_token) = 32
            AND expire_time IS NOT NULL
            AND fence_token > 0
            AND expire_time > update_time
        )
    ),
    CONSTRAINT ck_sand_system_lock_delete_time CHECK (delete_time IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='登记资源的数据库写入租约；fence_token 单调递增，行永久保留不做 TTL 清理';
