-- target: 0.2.0
-- kind: compatible
SET @add_column_sql = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_record' AND column_name = 'payload_hash') = 0, 'ALTER TABLE sand_workflow_record ADD COLUMN payload_hash varchar(64) NULL COMMENT ''动作载荷 SHA-256 摘要，用于识别同键不同载荷'' AFTER request_id', 'DO 0');
PREPARE add_column_statement FROM @add_column_sql;
EXECUTE add_column_statement;
DEALLOCATE PREPARE add_column_statement;
