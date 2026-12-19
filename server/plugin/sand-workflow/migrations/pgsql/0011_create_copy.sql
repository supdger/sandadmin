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
  read_time timestamp(6),
  create_key varchar(180) NOT NULL,
  create_time timestamp(6) NOT NULL,
  update_time timestamp(6),
  delete_time timestamp(6),
  CONSTRAINT uk_sand_workflow_copy_org_key UNIQUE (org_id, create_key)
);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_copy_org_recipient ON sand_workflow_copy (org_id, recipient_id, id);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_copy_org_instance ON sand_workflow_copy (org_id, instance_id, id);
COMMENT ON TABLE sand_workflow_copy IS '工作流抄送记录';
COMMENT ON COLUMN sand_workflow_copy.create_key IS '抄送创建幂等键';
