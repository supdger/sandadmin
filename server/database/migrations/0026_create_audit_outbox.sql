-- sandadmin 1.x 宿主 · 迁移 0026
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由统一迁移执行器执行，本文件不写事务或会话控制语句。

CREATE TABLE sand_system_audit_outbox ( id bigint NOT NULL, payload text NOT NULL, attempts integer NOT NULL DEFAULT 0, last_error varchar(255) NULL, create_time timestamptz(6) NOT NULL DEFAULT CURRENT_TIMESTAMP, update_time timestamptz(6) NULL, deliver_time timestamptz(6) NULL, CONSTRAINT pk_sand_system_audit_outbox PRIMARY KEY (id), CONSTRAINT ck_sand_system_audit_outbox_attempts CHECK (attempts >= 0), CONSTRAINT ck_sand_system_audit_outbox_payload_size CHECK (octet_length(payload) <= 131072), CONSTRAINT ck_sand_system_audit_outbox_payload_event_id CHECK ((payload::jsonb ->> 'id') IS NOT NULL AND (payload::jsonb ->> 'id')::bigint = id) );
COMMENT ON TABLE sand_system_audit_outbox IS '审计事件持久出箱；未投递记录由 relay 重试，不丢进程崩溃前已受理事件';
