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
  create_time timestamp(6) NOT NULL,
  update_time timestamp(6),
  delete_time timestamp(6),
  CONSTRAINT uk_sand_workflow_token_org_node UNIQUE (org_id, instance_id, node_key, epoch, branch_key),
  CONSTRAINT ck_sand_workflow_token_state CHECK (state IN ('active', 'waiting', 'arrived', 'completed', 'cancelled'))
);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_token_org_instance ON sand_workflow_token (org_id, instance_id, state);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_token_org_join ON sand_workflow_token (org_id, instance_id, join_key, state);
COMMENT ON TABLE sand_workflow_token IS '工作流执行游标';
COMMENT ON COLUMN sand_workflow_token.epoch IS '退回后重新进入节点的执行轮次';
