-- sandadmin 1.x 宿主 · 迁移 0018
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；SandAI 工具闸门审计；只存脱敏后参数与结果摘要，不存原文。

CREATE TABLE sand_ai_tool_audit (
    id            bigint       NOT NULL,
    org_id        bigint       NOT NULL,
    actor_id      bigint       NOT NULL,
    request_id    varchar(128) NOT NULL,
    tool          varchar(64)  NOT NULL,
    tier          varchar(16)  NOT NULL,
    state         varchar(16)  NOT NULL,
    error_code    varchar(64)  NULL,
    input_digest  char(64)     NOT NULL,
    output_digest char(64)     NOT NULL,
    latency_ms    integer      NOT NULL,
    create_time   datetime(0)  NOT NULL,
    CONSTRAINT pk_sand_ai_tool_audit PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_tool_audit_tier CHECK (tier IN ('read', 'write', 'high_risk')),
    CONSTRAINT ck_sand_ai_tool_audit_state CHECK (state IN ('succeeded', 'failed', 'rejected')),
    CONSTRAINT ck_sand_ai_tool_audit_latency CHECK (latency_ms >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='SandAI 工具调用审计；input_digest/output_digest 为脱敏后规范化 JSON 的 SHA-256';
