-- sandadmin 1.x 宿主 · 迁移 0021
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；SandAI 高危工具一次性确认令牌核销表；单行 DELETE 影响行数原子核销。

CREATE TABLE sand_ai_confirmation (
    nonce_hash  char(64)       NOT NULL,
    expire_time timestamptz(0) NOT NULL,
    create_time timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_confirmation PRIMARY KEY (nonce_hash)
);
COMMENT ON TABLE sand_ai_confirmation IS 'SandAI 高危工具一次性确认令牌；只存随机数摘要';
