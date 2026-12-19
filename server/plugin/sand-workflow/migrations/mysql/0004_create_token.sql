-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS sand_workflow_token (
  id bigint NOT NULL PRIMARY KEY,
  org_id bigint NOT NULL,
  instance_id bigint NOT NULL,
  node_key varchar(80) NOT NULL,
  branch_key varchar(128) NOT NULL DEFAULT '',
  epoch int NOT NULL DEFAULT 1,
  state varchar(20) NOT NULL,
  parent_id bigint,
  join_key varchar(80),
  path_json text NOT NULL,
  version int NOT NULL DEFAULT 1,
  create_time datetime(6) NOT NULL,
  update_time datetime(6),
  delete_time datetime(6),
  CONSTRAINT uk_sand_workflow_token_org_node UNIQUE (org_id, instance_id, node_key, epoch, branch_key),
  CONSTRAINT ck_sand_workflow_token_state CHECK (state IN ('active', 'waiting', 'arrived', 'completed', 'cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='工作流执行游标';
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_token' AND index_name = 'ix_sand_workflow_token_org_instance') = 0, 'CREATE INDEX ix_sand_workflow_token_org_instance ON sand_workflow_token (org_id, instance_id, state)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_token' AND index_name = 'ix_sand_workflow_token_org_join') = 0, 'CREATE INDEX ix_sand_workflow_token_org_join ON sand_workflow_token (org_id, instance_id, join_key, state)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
