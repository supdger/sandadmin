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
  create_time timestamp(6) NOT NULL,
  update_time timestamp(6),
  delete_time timestamp(6),
  CONSTRAINT uk_sand_workflow_definition_org_code UNIQUE (org_id, code),
  CONSTRAINT ck_sand_workflow_definition_status CHECK (status IN (1, 2))
);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_definition_org_status ON sand_workflow_definition (org_id, status);
COMMENT ON TABLE sand_workflow_definition IS '工作流流程定义';
COMMENT ON COLUMN sand_workflow_definition.org_id IS '组织隔离号';
COMMENT ON COLUMN sand_workflow_definition.version IS '乐观锁版本';
