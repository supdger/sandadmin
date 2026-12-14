-- target: 0.2.0
-- kind: compatible
ALTER TABLE sand_workflow_record ADD COLUMN IF NOT EXISTS payload_hash varchar(64);
COMMENT ON COLUMN sand_workflow_record.payload_hash IS '动作载荷 SHA-256 摘要，用于识别同键不同载荷';
