-- sandadmin 1.x 宿主 · 迁移 0045
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：jsonb/timestamptz 对应 json/datetime；二级索引在 CREATE TABLE 后登记。

CREATE TABLE IF NOT EXISTS iam_token_family (
    id              bigint       NOT NULL,
    tenant_id       bigint       NOT NULL,
    application_id  bigint       NOT NULL,
    user_id         bigint       NOT NULL,
    scope           varchar(256) NOT NULL,
    state           varchar(16)  NOT NULL DEFAULT 'active',
    revoked_reason  varchar(32)  NULL,
    auth_time       datetime     NOT NULL,
    revoke_time     datetime     NULL,
    create_time     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_token_family PRIMARY KEY (id),
    CONSTRAINT ck_iam_token_family_state CHECK (state IN ('active', 'revoked')),
    CONSTRAINT ck_iam_token_family_revoked_link CHECK ((state = 'revoked') = (revoke_time IS NOT NULL)),
    CONSTRAINT fk_iam_token_family_tenant FOREIGN KEY (tenant_id) REFERENCES iam_tenant (id) ON DELETE RESTRICT,
    CONSTRAINT fk_iam_token_family_application FOREIGN KEY (application_id) REFERENCES iam_application (id) ON DELETE RESTRICT,
    CONSTRAINT fk_iam_token_family_user FOREIGN KEY (user_id) REFERENCES iam_end_user (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='SandIAM 令牌家族；Refresh Token 重放整族吊销';


CREATE INDEX ix_iam_token_family_user_id ON iam_token_family (user_id);
CREATE INDEX ix_iam_token_family_application ON iam_token_family (application_id);
