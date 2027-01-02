-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS sand_workflow_definition (
  id bigint NOT NULL PRIMARY KEY,
  org_id bigint NOT NULL,
  code varchar(80) NOT NULL,
  name varchar(120) NOT NULL,
  description varchar(500),
  status smallint NOT NULL DEFAULT 1,
  current_version_id bigint,
  created_by bigint NOT NULL,
  updated_by bigint,
  version int NOT NULL DEFAULT 1,
  create_time datetime(6) NOT NULL,
  update_time datetime(6),
  delete_time datetime(6),
  CONSTRAINT uk_sand_workflow_definition_org_code UNIQUE (org_id, code),
  CONSTRAINT ck_sand_workflow_definition_status CHECK (status IN (1, 2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='工作流流程定义';
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_definition' AND index_name = 'ix_sand_workflow_definition_org_status') = 0, 'CREATE INDEX ix_sand_workflow_definition_org_status ON sand_workflow_definition (org_id, status)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
