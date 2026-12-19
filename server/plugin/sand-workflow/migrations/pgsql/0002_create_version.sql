-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS sand_workflow_version (
  id bigint NOT NULL PRIMARY KEY,
  org_id bigint NOT NULL,
  definition_id bigint NOT NULL,
  revision int NOT NULL,
  schema_json jsonb NOT NULL,
  checksum char(64) NOT NULL,
  request_id varchar(128) NOT NULL,
  state varchar(20) NOT NULL DEFAULT 'published',
  published_by bigint NOT NULL,
  publish_time timestamp(6) NOT NULL,
  create_time timestamp(6) NOT NULL,
  update_time timestamp(6),
  delete_time timestamp(6),
  CONSTRAINT uk_sand_workflow_version_org_no UNIQUE (org_id, definition_id, revision),
  CONSTRAINT uk_sand_workflow_version_org_request UNIQUE (org_id, definition_id, request_id),
  CONSTRAINT ck_sand_workflow_version_state CHECK (state IN ('published', 'retired'))
);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_version_org_definition ON sand_workflow_version (org_id, definition_id);
COMMENT ON TABLE sand_workflow_version IS '工作流不可变发布版本';
COMMENT ON COLUMN sand_workflow_version.schema_json IS '发布后不可变的流程 JSON';
