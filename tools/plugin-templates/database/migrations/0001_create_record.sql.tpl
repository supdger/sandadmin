-- target_version: 0.1.0
-- change_kind: compatible
-- 双库通用写法：PostgreSQL 15+ 与 MySQL 8.4+ 都可执行；主键由应用层雪花发号。
CREATE TABLE IF NOT EXISTS {{TABLE_NAME}} (
    id BIGINT PRIMARY KEY,
    title VARCHAR(128) NOT NULL,
    content TEXT NOT NULL,
    status SMALLINT NOT NULL DEFAULT 1,
    create_time TIMESTAMP NOT NULL,
    update_time TIMESTAMP NOT NULL,
    delete_time TIMESTAMP NULL
);
