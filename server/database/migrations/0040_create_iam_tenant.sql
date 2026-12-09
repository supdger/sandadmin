-- sandadmin 1.x 宿主 · 迁移 0040
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandIAM 独立产品身份体系第一阶段：iam_* 表与平台后台 sand_system_* 完全隔离。

CREATE TABLE IF NOT EXISTS iam_tenant (
    id           bigint        NOT NULL,
    code         varchar(64)   NOT NULL,
    name         varchar(128)  NOT NULL,
    status       smallint      NOT NULL DEFAULT 1,
    create_time  timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time  timestamptz(0) NULL,
    CONSTRAINT pk_iam_tenant PRIMARY KEY (id),
    CONSTRAINT uk_iam_tenant_code UNIQUE (code),
    CONSTRAINT ck_iam_tenant_code CHECK (code ~ '^[a-z][a-z0-9_-]{1,63}$'),
    CONSTRAINT ck_iam_tenant_status CHECK (status IN (1, 2))
);
COMMENT ON TABLE iam_tenant IS 'SandIAM 租户；平台后台账号体系不使用本表';
COMMENT ON COLUMN iam_tenant.id IS '应用层雪花编号，接口输出字符串';
COMMENT ON COLUMN iam_tenant.status IS '1 启用 / 2 停用';
