-- sandadmin 1.x 宿主 · 迁移 0021
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；SandAI 高危工具一次性确认令牌核销表；单行 DELETE 影响行数原子核销。

CREATE TABLE sand_ai_confirmation (
    nonce_hash  char(64)    NOT NULL,
    expire_time datetime(0) NOT NULL,
    create_time datetime(0) NOT NULL,
    CONSTRAINT pk_sand_ai_confirmation PRIMARY KEY (nonce_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='SandAI 高危工具一次性确认令牌；只存随机数摘要';
