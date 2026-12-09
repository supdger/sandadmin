-- sandadmin 1.x 宿主 · 迁移 0040
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：jsonb/timestamptz 对应 json/datetime；二级索引在 CREATE TABLE 后登记。

CREATE TABLE IF NOT EXISTS iam_tenant (
    id           bigint       NOT NULL,
    code         varchar(64)  NOT NULL,
    name         varchar(128) NOT NULL,
    status       smallint     NOT NULL DEFAULT 1,
    create_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time  datetime     NULL,
    CONSTRAINT pk_iam_tenant PRIMARY KEY (id),
    CONSTRAINT uk_iam_tenant_code UNIQUE (code),
    CONSTRAINT ck_iam_tenant_code CHECK (code REGEXP '^[a-z][a-z0-9_-]{1,63}$'),
    CONSTRAINT ck_iam_tenant_status CHECK (status IN (1, 2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='SandIAM 租户；平台后台账号体系不使用本表';
