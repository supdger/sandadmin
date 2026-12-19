-- target: 0.2.0
-- kind: compatible
SET @drop_column_sql = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'sand_workflow_record' AND column_name = 'payload_hash') > 0, 'ALTER TABLE sand_workflow_record DROP COLUMN payload_hash', 'DO 0');
PREPARE drop_column_statement FROM @drop_column_sql;
EXECUTE drop_column_statement;
DEALLOCATE PREPARE drop_column_statement;
