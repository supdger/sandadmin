-- target: 0.2.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS sand_workflow_copy (
  id bigint NOT NULL PRIMARY KEY,
  org_id bigint NOT NULL,
  instance_id bigint NOT NULL,
  task_id bigint,
  node_key varchar(80) NOT NULL,
  node_name varchar(120) NOT NULL,
  recipient_id bigint NOT NULL,
  read_time datetime(6),
  create_key varchar(180) NOT NULL,
  create_time datetime(6) NOT NULL,
  update_time datetime(6),
  delete_time datetime(6),
  CONSTRAINT uk_sand_workflow_copy_org_key UNIQUE (org_id, create_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='工作流抄送记录';
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_copy' AND index_name = 'ix_sand_workflow_copy_org_recipient') = 0, 'CREATE INDEX ix_sand_workflow_copy_org_recipient ON sand_workflow_copy (org_id, recipient_id, id)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_copy' AND index_name = 'ix_sand_workflow_copy_org_instance') = 0, 'CREATE INDEX ix_sand_workflow_copy_org_instance ON sand_workflow_copy (org_id, instance_id, id)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
