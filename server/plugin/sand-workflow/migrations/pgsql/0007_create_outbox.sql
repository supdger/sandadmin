-- target: 0.1.0
-- kind: compatible
CREATE TABLE IF NOT EXISTS sand_workflow_outbox (
  id bigint NOT NULL PRIMARY KEY,
  org_id bigint NOT NULL,
  instance_id bigint NOT NULL,
  event_key varchar(180) NOT NULL,
  event_type varchar(40) NOT NULL,
  payload_json jsonb NOT NULL,
  state varchar(20) NOT NULL DEFAULT 'pending',
  attempt_count int NOT NULL DEFAULT 0,
  create_time timestamp(6) NOT NULL,
  update_time timestamp(6),
  delete_time timestamp(6),
  CONSTRAINT uk_sand_workflow_outbox_org_event UNIQUE (org_id, event_key),
  CONSTRAINT ck_sand_workflow_outbox_state CHECK (state IN ('pending', 'sent', 'failed'))
);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_outbox_org_state ON sand_workflow_outbox (org_id, state, id);
CREATE INDEX IF NOT EXISTS ix_sand_workflow_outbox_org_instance ON sand_workflow_outbox (org_id, instance_id);
COMMENT ON TABLE sand_workflow_outbox IS '工作流流转事件出箱';
COMMENT ON COLUMN sand_workflow_outbox.event_key IS '事件幂等键';
