-- sandadmin 1.x 宿主 · 迁移 0044
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

CREATE TABLE sand_system_import_claim (
    id           bigint NOT NULL,
    org_key      varchar(64) NOT NULL,
    kind         varchar(64) NOT NULL,
    claim_hash   char(64) NOT NULL,
    claim_token  char(64) NOT NULL,
    create_time  timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_import_claim PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_import_claim_scope UNIQUE (org_key, kind, claim_hash)
);

COMMENT ON TABLE sand_system_import_claim IS '导入幂等认领；id 使用应用雪花编号，claim_token 判定并发首次写入者';
