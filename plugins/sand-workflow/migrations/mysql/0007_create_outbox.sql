-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS sand_workflow_outbox (
  id bigint NOT NULL PRIMARY KEY,
  org_id bigint NOT NULL,
  instance_id bigint NOT NULL,
  event_key varchar(180) NOT NULL,
  event_type varchar(40) NOT NULL,
  payload_json json NOT NULL,
  state varchar(20) NOT NULL DEFAULT 'pending',
  attempt_count int NOT NULL DEFAULT 0,
  create_time datetime(6) NOT NULL,
  update_time datetime(6),
  delete_time datetime(6),
  CONSTRAINT uk_sand_workflow_outbox_org_event UNIQUE (org_id, event_key),
  CONSTRAINT ck_sand_workflow_outbox_state CHECK (state IN ('pending', 'sent', 'failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='工作流流转事件出箱';
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_outbox' AND index_name = 'ix_sand_workflow_outbox_org_state') = 0, 'CREATE INDEX ix_sand_workflow_outbox_org_state ON sand_workflow_outbox (org_id, state, id)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_outbox' AND index_name = 'ix_sand_workflow_outbox_org_instance') = 0, 'CREATE INDEX ix_sand_workflow_outbox_org_instance ON sand_workflow_outbox (org_id, instance_id)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
