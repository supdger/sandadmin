-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS sand_workflow_task (
  id bigint NOT NULL PRIMARY KEY,
  org_id bigint NOT NULL,
  instance_id bigint NOT NULL,
  token_id bigint NOT NULL,
  node_key varchar(80) NOT NULL,
  node_name varchar(120) NOT NULL,
  epoch int NOT NULL,
  sign_mode varchar(10) NOT NULL,
  ratio_percent int,
  assignee_id bigint NOT NULL,
  seat_key varchar(120) NOT NULL,
  state varchar(20) NOT NULL,
  timeout_action varchar(20) NOT NULL DEFAULT 'none',
  due_time datetime(6),
  reminded_time datetime(6),
  escalate_to bigint,
  acted_by bigint,
  acted_time datetime(6),
  comment varchar(1000),
  create_key varchar(160) NOT NULL,
  version int NOT NULL DEFAULT 1,
  create_time datetime(6) NOT NULL,
  update_time datetime(6),
  delete_time datetime(6),
  CONSTRAINT uk_sand_workflow_task_org_key UNIQUE (org_id, create_key),
  CONSTRAINT ck_sand_workflow_task_state CHECK (state IN ('pending', 'approved', 'returned', 'transferred', 'cancelled')),
  CONSTRAINT ck_sand_workflow_task_sign_mode CHECK (sign_mode IN ('any', 'all', 'ratio')),
  CONSTRAINT ck_sand_workflow_task_timeout CHECK (timeout_action IN ('none', 'remind', 'escalate', 'approve'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='工作流节点任务';
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_task' AND index_name = 'ix_sand_workflow_task_org_assignee') = 0, 'CREATE INDEX ix_sand_workflow_task_org_assignee ON sand_workflow_task (org_id, assignee_id, state)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_task' AND index_name = 'ix_sand_workflow_task_org_instance') = 0, 'CREATE INDEX ix_sand_workflow_task_org_instance ON sand_workflow_task (org_id, instance_id, state)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
SET @create_index_sql = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_task' AND index_name = 'ix_sand_workflow_task_org_due') = 0, 'CREATE INDEX ix_sand_workflow_task_org_due ON sand_workflow_task (org_id, state, due_time)', 'DO 0');
PREPARE create_index_statement FROM @create_index_sql;
EXECUTE create_index_statement;
DEALLOCATE PREPARE create_index_statement;
