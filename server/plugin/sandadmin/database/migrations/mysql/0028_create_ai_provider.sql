-- sandadmin 1.x 宿主 · 迁移 0028
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；SandAI 模型供应商配置；API Key 只存宿主信封加密密文。

CREATE TABLE sand_ai_provider (
    id             bigint       NOT NULL,
    org_id         bigint       NOT NULL,
    name           varchar(64)  NOT NULL,
    driver         varchar(32)  NOT NULL,
    endpoint       varchar(512) NOT NULL,
    model          varchar(128) NOT NULL,
    key_ciphertext text         NOT NULL,
    key_last4      varchar(8)   NOT NULL,
    status         tinyint      NOT NULL DEFAULT 1,
    version        integer      NOT NULL DEFAULT 1,
    created_by     bigint       NULL,
    updated_by     bigint       NULL,
    create_time    datetime(0)  NOT NULL,
    update_time    datetime(0)  NOT NULL,
    delete_time    datetime(0)  NULL,
    CONSTRAINT pk_sand_ai_provider PRIMARY KEY (id),
    CONSTRAINT uk_sand_ai_provider_org_name UNIQUE (org_id, name),
    CONSTRAINT ck_sand_ai_provider_driver CHECK (driver IN ('openai', 'anthropic')),
    CONSTRAINT ck_sand_ai_provider_status CHECK (status IN (1, 2)),
    CONSTRAINT ck_sand_ai_provider_version CHECK (version >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='SandAI 模型供应商配置；key_ciphertext 为主密钥包裹密文，接口只回末四位';
