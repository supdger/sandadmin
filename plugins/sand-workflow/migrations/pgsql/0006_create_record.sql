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
  create_time timestamp(6) NOT NULL,
  update_time timestamp(6),
  delete_time timestamp(6),
  CONSTRAINT uk_sand_workflow_record_org_request UNIQUE (org_id, request_id),
  CONSTRAINT ck_sand_workflow_record_action CHECK (action IN ('approve', 'return', 'transfer', 'withdraw', 'terminate', 'remind', 'escalate', 'auto_approve'))
);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_record_org_instance ON sand_workflow_record (org_id, instance_id);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_record_org_task ON sand_workflow_record (org_id, task_id);
COMMENT ON TABLE sand_workflow_record IS '工作流审批与流转记录';
COMMENT ON COLUMN sand_workflow_record.request_id IS '动作幂等键';
