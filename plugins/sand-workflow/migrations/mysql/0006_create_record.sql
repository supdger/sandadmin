-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS sand_workflow_record (
  id bigint NOT NULL PRIMARY KEY,
  org_id bigint NOT NULL,
  instance_id bigint NOT NULL,
  task_id bigint,
  action varchar(20) NOT NULL,
  actor_id bigint NOT NULL,
  target_user_id bigint,
  target_node varchar(80),
  comment varchar(1000),
  request_id varchar(128) NOT NULL,
  create_time datetime(6) NOT NULL,
  update_time datetime(6),
  delete_time datetime(6),
  CONSTRAINT uk_sand_workflow_record_org_request UNIQUE (org_id, request_id),
  CONSTRAINT ck_sand_workflow_record_action CHECK (action IN ('approve', 'return', 'transfer', 'withdraw', 'terminate', 'remind', 'escalate', 'auto_approve'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='工作流审批与流转记录';
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_record' AND index_name = 'ix_sand_workflow_record_org_instance') = 0, 'CREATE INDEX ix_sand_workflow_record_org_instance ON sand_workflow_record (org_id, instance_id)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_record' AND index_name = 'ix_sand_workflow_record_org_task') = 0, 'CREATE INDEX ix_sand_workflow_record_org_task ON sand_workflow_record (org_id, task_id)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
