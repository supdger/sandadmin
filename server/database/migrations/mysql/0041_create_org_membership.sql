-- sandadmin 1.x 宿主 · 迁移 0041
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4 LTS+；由迁移执行器逐语句执行；DDL 隐式提交，失败时按回退脚本清理。
-- 平台后台组织与成员关系。组织是部署内租户上下文，不是部门；成员关系只判定能否进入组织。

CREATE TABLE IF NOT EXISTS sand_system_org (
    id          bigint       NOT NULL AUTO_INCREMENT,
    code        varchar(64)  NOT NULL,
    name        varchar(64)  NOT NULL,
    status      smallint     NOT NULL DEFAULT 1,
    create_time datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    delete_time datetime     NULL,
    CONSTRAINT pk_sand_system_org PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_org_code UNIQUE (code),
    CONSTRAINT ck_sand_system_org_code CHECK (code REGEXP '^[a-z0-9][a-z0-9_-]{0,63}$'),
    CONSTRAINT ck_sand_system_org_status CHECK (status IN (1, 2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sand_system_org_member (
    org_id      bigint      NOT NULL,
    user_id     bigint      NOT NULL,
    is_default  boolean     NOT NULL DEFAULT false,
    status      smallint    NOT NULL DEFAULT 1,
    create_time datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_org_member PRIMARY KEY (org_id, user_id),
    CONSTRAINT ck_sand_system_org_member_status CHECK (status IN (1, 2)),
    CONSTRAINT fk_sand_system_org_member_org
        FOREIGN KEY (org_id) REFERENCES sand_system_org (id) ON DELETE CASCADE,
    CONSTRAINT fk_sand_system_org_member_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'CREATE INDEX ix_sand_system_org_member_user ON sand_system_org_member (user_id, is_default, org_id)',
        'DO 0'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_system_org_member'
      AND INDEX_NAME = 'ix_sand_system_org_member_user'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;

INSERT IGNORE INTO sand_system_org (code, name, status) VALUES ('default', '默认组织', 1);
INSERT IGNORE INTO sand_system_org_member (org_id, user_id, is_default, status)
SELECT o.id, u.id, true, 1
FROM sand_system_org o
CROSS JOIN sand_system_user u
WHERE o.code = 'default' AND u.delete_time IS NULL;
