-- sandadmin 1.x 宿主 · 迁移 0042
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4 LTS+；由迁移执行器逐语句执行；DDL 隐式提交，失败时按回退脚本清理。
-- SandAI 对话工作台持久化：会话、消息与工具调用全部按 org_id 隔离，主键用应用雪花编号。

CREATE TABLE IF NOT EXISTS sand_ai_conversation (
    id                bigint      NOT NULL,
    org_id            bigint      NOT NULL,
    user_id           bigint      NOT NULL,
    title             varchar(80) NOT NULL,
    state             varchar(16) NOT NULL DEFAULT 'active',
    message_count     integer     NOT NULL DEFAULT 0,
    context_clear_time datetime   NULL,
    create_time       datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time       datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_ai_conversation PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_conversation_state CHECK (state IN ('active', 'archived')),
    CONSTRAINT ck_sand_ai_conversation_count CHECK (message_count >= 0),
    CONSTRAINT uk_sand_ai_conversation_org_id UNIQUE (org_id, id),
    CONSTRAINT fk_sand_ai_conversation_org
        FOREIGN KEY (org_id) REFERENCES sand_system_org (id) ON DELETE CASCADE,
    CONSTRAINT fk_sand_ai_conversation_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'CREATE INDEX ix_sand_ai_conversation_org_user ON sand_ai_conversation (org_id, user_id, id)',
        'DO 0'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_ai_conversation'
      AND INDEX_NAME = 'ix_sand_ai_conversation_org_user'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;

CREATE TABLE IF NOT EXISTS sand_ai_message (
    id              bigint      NOT NULL,
    org_id          bigint      NOT NULL,
    conversation_id bigint      NOT NULL,
    role            varchar(16) NOT NULL,
    content         text        NOT NULL,
    a2ui_surface_id varchar(128) NULL,
    create_time     datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_ai_message PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_message_role CHECK (role IN ('user', 'assistant', 'tool', 'system')),
    CONSTRAINT uk_sand_ai_message_org_id UNIQUE (org_id, id),
    CONSTRAINT fk_sand_ai_message_conversation
        FOREIGN KEY (org_id, conversation_id) REFERENCES sand_ai_conversation (org_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'CREATE INDEX ix_sand_ai_message_conversation ON sand_ai_message (conversation_id, id)',
        'DO 0'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_ai_message'
      AND INDEX_NAME = 'ix_sand_ai_message_conversation'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;
SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'CREATE INDEX ix_sand_ai_message_org ON sand_ai_message (org_id, conversation_id, id)',
        'DO 0'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_ai_message'
      AND INDEX_NAME = 'ix_sand_ai_message_org'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;

CREATE TABLE IF NOT EXISTS sand_ai_tool_call (
    id          bigint       NOT NULL,
    org_id      bigint       NOT NULL,
    message_id  bigint       NOT NULL,
    name        varchar(128) NOT NULL,
    state       varchar(24)  NOT NULL,
    summary     varchar(500) NOT NULL,
    detail      text         NULL,
    create_time datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finish_time datetime    NULL,
    CONSTRAINT pk_sand_ai_tool_call PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_tool_call_state CHECK (state IN ('running', 'succeeded', 'failed', 'waiting_confirm')),
    CONSTRAINT fk_sand_ai_tool_call_message
        FOREIGN KEY (org_id, message_id) REFERENCES sand_ai_message (org_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'CREATE INDEX ix_sand_ai_tool_call_message ON sand_ai_tool_call (message_id, id)',
        'DO 0'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_ai_tool_call'
      AND INDEX_NAME = 'ix_sand_ai_tool_call_message'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;
SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'CREATE INDEX ix_sand_ai_tool_call_org ON sand_ai_tool_call (org_id, message_id, id)',
        'DO 0'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_ai_tool_call'
      AND INDEX_NAME = 'ix_sand_ai_tool_call_org'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;
