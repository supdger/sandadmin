-- sandadmin 1.x 宿主 · 迁移 0035
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；SandAI 知识库集合；按组织与业务作用域隔离，engine 选择检索实现。

CREATE TABLE sand_ai_knowledge_collection (
    id          bigint       NOT NULL,
    org_id      bigint       NOT NULL,
    scope       varchar(64)  NOT NULL,
    name        varchar(64)  NOT NULL,
    title       varchar(120) NOT NULL,
    engine      varchar(32)  NOT NULL DEFAULT 'database',
    status      tinyint      NOT NULL DEFAULT 1,
    version     integer      NOT NULL DEFAULT 1,
    created_by  bigint       NULL,
    create_time datetime(0)  NOT NULL,
    update_time datetime(0)  NOT NULL,
    delete_time datetime(0)  NULL,
    CONSTRAINT pk_sand_ai_knowledge_collection PRIMARY KEY (id),
    CONSTRAINT uk_sand_ai_knowledge_collection_scope_name UNIQUE (org_id, scope, name),
    CONSTRAINT ck_sand_ai_knowledge_collection_scope CHECK (scope REGEXP '^[a-z][a-z0-9_]{0,31}([.:][a-z0-9_]{1,31})*$'),
    CONSTRAINT ck_sand_ai_knowledge_collection_engine CHECK (engine REGEXP '^[a-z][a-z0-9_]{0,31}$'),
    CONSTRAINT ck_sand_ai_knowledge_collection_status CHECK (status IN (1, 2)),
    CONSTRAINT ck_sand_ai_knowledge_collection_version CHECK (version >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='SandAI 知识库集合；scope 为业务作用域，如 lvxu:statute';
