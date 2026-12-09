-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS sand_workflow_instance (
  id bigint NOT NULL PRIMARY KEY,
  org_id bigint NOT NULL,
  definition_id bigint NOT NULL,
  version_id bigint NOT NULL,
  title varchar(150) NOT NULL,
  variables_json json NOT NULL,
  state varchar(20) NOT NULL,
  business_type varchar(64) NOT NULL DEFAULT '',
  business_id varchar(128) NOT NULL DEFAULT '',
  request_id varchar(128) NOT NULL,
  started_by bigint NOT NULL,
  ended_time datetime(6),
  version int NOT NULL DEFAULT 1,
  create_time datetime(6) NOT NULL,
  update_time datetime(6),
  delete_time datetime(6),
  CONSTRAINT uk_sand_workflow_instance_org_request UNIQUE (org_id, started_by, request_id),
  CONSTRAINT ck_sand_workflow_instance_state CHECK (state IN ('running', 'completed', 'withdrawn', 'terminated'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='工作流流程实例';
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_instance' AND index_name = 'ix_sand_workflow_instance_org_state') = 0, 'CREATE INDEX ix_sand_workflow_instance_org_state ON sand_workflow_instance (org_id, state)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_instance' AND index_name = 'ix_sand_workflow_instance_org_starter') = 0, 'CREATE INDEX ix_sand_workflow_instance_org_starter ON sand_workflow_instance (org_id, started_by)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_instance' AND index_name = 'ix_sand_workflow_instance_org_business') = 0, 'CREATE INDEX ix_sand_workflow_instance_org_business ON sand_workflow_instance (org_id, business_type, business_id)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
