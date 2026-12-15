-- sandadmin 1.x 宿主 · 迁移 0044
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

CREATE TABLE sand_system_import_claim (
    id           bigint NOT NULL AUTO_INCREMENT,
    org_key      varchar(64) NOT NULL,
    kind         varchar(64) NOT NULL,
    claim_hash   char(64) NOT NULL,
    claim_token  char(64) NOT NULL,
    create_time  datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_import_claim PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_import_claim_scope UNIQUE (org_key, kind, claim_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='导入幂等认领；claim_token 判定并发首次写入者';
