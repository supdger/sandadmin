-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS sand_workflow_version (
  id bigint NOT NULL PRIMARY KEY,
  org_id bigint NOT NULL,
  definition_id bigint NOT NULL,
  revision int NOT NULL,
  schema_json json NOT NULL,
  checksum char(64) NOT NULL,
  request_id varchar(128) NOT NULL,
  state varchar(20) NOT NULL DEFAULT 'published',
  published_by bigint NOT NULL,
  publish_time datetime(6) NOT NULL,
  create_time datetime(6) NOT NULL,
  update_time datetime(6),
  delete_time datetime(6),
  CONSTRAINT uk_sand_workflow_version_org_no UNIQUE (org_id, definition_id, revision),
  CONSTRAINT uk_sand_workflow_version_org_request UNIQUE (org_id, definition_id, request_id),
  CONSTRAINT ck_sand_workflow_version_state CHECK (state IN ('published', 'retired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='工作流不可变发布版本';
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_version' AND index_name = 'ix_sand_workflow_version_org_definition') = 0, 'CREATE INDEX ix_sand_workflow_version_org_definition ON sand_workflow_version (org_id, definition_id)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
