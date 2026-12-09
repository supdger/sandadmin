-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS sand_workflow_instance (
  id bigint NOT NULL PRIMARY KEY,
  org_id bigint NOT NULL,
  definition_id bigint NOT NULL,
  version_id bigint NOT NULL,
  title varchar(150) NOT NULL,
  variables_json jsonb NOT NULL,
  state varchar(20) NOT NULL,
  business_type varchar(64) NOT NULL DEFAULT '',
  business_id varchar(128) NOT NULL DEFAULT '',
  request_id varchar(128) NOT NULL,
  started_by bigint NOT NULL,
  ended_time timestamp(6),
  version int NOT NULL DEFAULT 1,
  create_time timestamp(6) NOT NULL,
  update_time timestamp(6),
  delete_time timestamp(6),
  CONSTRAINT uk_sand_workflow_instance_org_request UNIQUE (org_id, started_by, request_id),
  CONSTRAINT ck_sand_workflow_instance_state CHECK (state IN ('running', 'completed', 'withdrawn', 'terminated'))
);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_instance_org_state ON sand_workflow_instance (org_id, state);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_instance_org_starter ON sand_workflow_instance (org_id, started_by);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_instance_org_business ON sand_workflow_instance (org_id, business_type, business_id);
COMMENT ON TABLE sand_workflow_instance IS '工作流流程实例';
COMMENT ON COLUMN sand_workflow_instance.request_id IS '发起幂等键';
