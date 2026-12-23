-- target_version: 0.1.0
-- change_kind: compatible
-- 迁移版本（release_version）：0.1.0
-- MySQL 8.4+；主键由应用层雪花发号。
CREATE TABLE IF NOT EXISTS sand_probe_dependent_record (
    id          bigint       NOT NULL,
    title       varchar(128) NOT NULL,
    content     text         NOT NULL,
    status      smallint     NOT NULL DEFAULT 1,
    create_time datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time datetime     NULL,
    CONSTRAINT pk_sand_probe_dependent_record PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
